<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Test\TestCase\Command;

use Cake\Chronos\Chronos;
use Cake\Console\CommandFactoryInterface;
use Cake\Console\ConsoleIo;
use Cake\Console\TestSuite\ConsoleIntegrationTestTrait;
use Cake\Console\TestSuite\StubConsoleOutput;
use Cake\Core\Configure;
use Cake\TestSuite\TestCase;
use Crustum\Scheduling\Command\ScheduleWorkCommand;
use Crustum\Scheduling\Schedule;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use SignalHandler\Signal\Signal;
use SignalHandler\Signal\SignalRegistry;
use Symfony\Component\Process\Process;
use TestApp\Application;

class ScheduleWorkCommandTest extends TestCase
{
    use ConsoleIntegrationTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setAppNamespace();
        $this->configApplication(
            Application::class,
            [PLUGIN_TESTS . 'TestApp' . DS . 'config'],
        );

        Configure::write('Scheduling.definitions', []);
    }

    protected function tearDown(): void
    {
        Chronos::setTestNow();
        parent::tearDown();
    }

    public function testIntervalOptionIsNotAccepted(): void
    {
        $this->exec('schedule work --interval=5');

        $this->assertExitError();
    }

    public function testBuildRunCommandIncludesOutputFileRedirect(): void
    {
        $command = $this->createCommand();
        $method = new ReflectionMethod($command, 'buildRunCommand');
        $built = $method->invoke($command, true, false, '/tmp/work.log');

        $this->assertStringContainsString('schedule run', $built);
        $this->assertStringContainsString('--verbose', $built);
        $this->assertStringContainsString('>>', $built);
        $this->assertStringContainsString('work.log', $built);
        $this->assertStringContainsString('2>&1', $built);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testWorkDrainsInFlightExecutionBeforeQuitting(): void
    {
        Chronos::setTestNow('2026-01-15 12:00:30');
        try {
            $out = new StubConsoleOutput();
            $io = new ConsoleIo($out, $out);
            $command = $this->createCommand();
            $execution = $this->createExecutionMock(['scheduled task ran', ''], [true, false]);

            $command->onTick = function (ScheduleWorkCommand $command): void {
                if ($command->ticks === 1) {
                    $command->markShouldQuit();
                }
            };

            $method = new ReflectionMethod($command, 'work');
            $status = $method->invoke($command, 'schedule run', $io, [$execution]);

            $this->assertSame(ScheduleWorkCommand::CODE_SUCCESS, $status);
            $this->assertStringContainsString('scheduled task ran', implode('', $out->messages()));
        } finally {
            Chronos::setTestNow();
        }
    }

    public function testWorkStartsNoNewExecutionAfterQuitSignal(): void
    {
        Chronos::setTestNow('2026-01-15 12:00:00');
        try {
            $out = new StubConsoleOutput();
            $io = new ConsoleIo($out, $out);
            $command = $this->createCommand();
            $command->markShouldQuit();

            $method = new ReflectionMethod($command, 'work');
            $status = $method->invoke($command, 'schedule run', $io, []);

            $this->assertSame(ScheduleWorkCommand::CODE_SUCCESS, $status);
            $this->assertSame(1, $command->ticks);
        } finally {
            Chronos::setTestNow();
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testWorkStopsAfterMaxRuns(): void
    {
        Chronos::setTestNow('2026-01-15 12:00:00');
        try {
            $out = new StubConsoleOutput();
            $io = new ConsoleIo($out, $out);
            $command = $this->createCommand();
            $command->setMaxRuns(1);
            $execution = $this->createExecutionMock([''], [false]);
            $command->queueExecutions([$execution]);

            $method = new ReflectionMethod($command, 'work');
            $status = $method->invoke($command, 'schedule run', $io, []);

            $this->assertSame(ScheduleWorkCommand::CODE_SUCCESS, $status);
            $this->assertSame(1, $command->launchedCount());
        } finally {
            Chronos::setTestNow();
        }
    }

    /**
     * @dataProvider stopSignals
     */
    #[DataProvider('stopSignals')]
    public function testStopSignalMarksWorkerToQuit(int $signal): void
    {
        if (!SignalRegistry::isSupported()) {
            $this->markTestSkipped('Signal handling is not supported on this platform.');
        }

        $previousHandlers = $this->detachExistingSignalHandlers();
        $command = $this->createCommand();
        $command->callListenForSignals();

        try {
            $this->assertFalse($command->shouldQuitState());

            $command->fireSignal($signal);

            $this->assertTrue($command->shouldQuitState());
        } finally {
            $command->unbindSignals();
            $this->restoreSignalHandlers($previousHandlers);
        }
    }

    /**
     * @return array<string, array{int}>
     */
    public static function stopSignals(): array
    {
        return [
            'SIGINT' => [Signal::SIGINT],
            'SIGTERM' => [Signal::SIGTERM],
            'SIGQUIT' => [Signal::SIGQUIT],
        ];
    }

    /**
     * Detach handlers installed by the test runner (or earlier tests) so
     * the registry under test captures none of them: manually dispatching
     * a signal must only reach the command's own callback, never the
     * runner's interrupt handler.
     *
     * @return array<int, mixed>
     */
    protected function detachExistingSignalHandlers(): array
    {
        if (!function_exists('pcntl_signal_get_handler') || !function_exists('pcntl_signal')) {
            return [];
        }

        $previous = [];
        foreach ([Signal::SIGINT, Signal::SIGTERM, Signal::SIGQUIT] as $handledSignal) {
            $previous[$handledSignal] = pcntl_signal_get_handler($handledSignal);
            pcntl_signal($handledSignal, SIG_DFL);
        }

        return $previous;
    }

    /**
     * Restore handlers detached by detachExistingSignalHandlers().
     *
     * @param array<int, mixed> $previous
     * @return void
     */
    protected function restoreSignalHandlers(array $previous): void
    {
        if (!function_exists('pcntl_signal')) {
            return;
        }

        foreach ($previous as $handledSignal => $handler) {
            pcntl_signal($handledSignal, $handler);
        }
    }

    protected function createCommand(): ScheduleWorkCommandTestStub
    {
        return new ScheduleWorkCommandTestStub(new Schedule(), $this->createStub(CommandFactoryInterface::class));
    }

    /**
     * @param array<int, string> $outputs Incremental output values per poll
     * @param array<int, bool> $running Is-running values per poll
     */
    protected function createExecutionMock(array $outputs, array $running): Process
    {
        $execution = $this->getMockBuilder(Process::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['start', 'getIncrementalOutput', 'getIncrementalErrorOutput', 'isRunning'])
            ->getMock();
        $outputIndex = 0;
        $runningIndex = 0;
        $execution->method('start')->willReturnSelf();
        $execution->method('getIncrementalOutput')->willReturnCallback(
            function () use (&$outputIndex, $outputs): string {
                $value = $outputs[min($outputIndex, count($outputs) - 1)];

                $outputIndex++;

                return $value;
            },
        );
        $execution->method('getIncrementalErrorOutput')->willReturn('');
        $execution->method('isRunning')->willReturnCallback(
            function () use (&$runningIndex, $running): bool {
                $value = $running[min($runningIndex, count($running) - 1)];

                $runningIndex++;

                return $value;
            },
        );

        return $execution;
    }
}

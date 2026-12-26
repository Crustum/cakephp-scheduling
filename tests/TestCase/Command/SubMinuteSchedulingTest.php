<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Test\TestCase\Command;

use Cake\Chronos\Chronos;
use Cake\Console\CommandFactoryInterface;
use Cake\Console\TestSuite\ConsoleIntegrationTestTrait;
use Cake\Core\Configure;
use Cake\Event\EventManager;
use Cake\TestSuite\TestCase;
use Closure;
use Crustum\Scheduling\Command\ScheduleRunCommand;
use Crustum\Scheduling\Schedule;
use PHPUnit\Framework\Attributes\DataProvider;
use TestApp\Application;

class SubMinuteSchedulingTest extends TestCase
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
        Schedule::$pausable = true;
        Schedule::$interruptible = true;
        Schedule::resume();
        Schedule::clearInterruptSignal();
    }

    protected function tearDown(): void
    {
        Chronos::setTestNow();
        Schedule::setMaintenanceCallback(null);
        Schedule::resume();
        Schedule::clearInterruptSignal();
        parent::tearDown();
    }

    public function testItDoesNotWaitWhenNothingIsScheduled(): void
    {
        $stub = $this->runSchedule(new Schedule());

        $this->assertExitSuccess();
        $this->assertSame(0, $stub->sleepTicks);
    }

    public function testItDoesNotWaitWhenNoRepeatableEventsAreScheduled(): void
    {
        $runs = 0;
        $schedule = new Schedule();
        $schedule->call(function () use (&$runs): void {
            $runs++;
        })->everyMinute();

        $stub = $this->runSchedule($schedule);

        $this->assertExitSuccess();
        $this->assertSame(1, $runs);
        $this->assertSame(0, $stub->sleepTicks);
    }

    /**
     * @dataProvider frequencyProvider
     */
    #[DataProvider('frequencyProvider')]
    public function testItRunsSubMinuteCallbacks(string $frequency, int $expectedRuns): void
    {
        $runs = 0;
        $schedule = new Schedule();
        $schedule->call(function () use (&$runs): void {
            $runs++;
        })->{$frequency}();

        $stub = $this->runSchedule($schedule);

        $this->assertExitSuccess();
        $this->assertSame(600, $stub->sleepTicks);
        $this->assertSame($expectedRuns, $runs);
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function frequencyProvider(): array
    {
        return [
            'everySecond' => ['everySecond', 60],
            'everyTwoSeconds' => ['everyTwoSeconds', 30],
            'everyFiveSeconds' => ['everyFiveSeconds', 12],
            'everyTenSeconds' => ['everyTenSeconds', 6],
            'everyFifteenSeconds' => ['everyFifteenSeconds', 4],
            'everyTwentySeconds' => ['everyTwentySeconds', 3],
            'everyThirtySeconds' => ['everyThirtySeconds', 2],
        ];
    }

    public function testItRunsMultipleSubMinuteCallbacks(): void
    {
        $everySecondRuns = 0;
        $everyThirtySecondsRuns = 0;
        $schedule = new Schedule();
        $schedule->call(function () use (&$everySecondRuns): void {
            $everySecondRuns++;
        })->everySecond();
        $schedule->call(function () use (&$everyThirtySecondsRuns): void {
            $everyThirtySecondsRuns++;
        })->everyThirtySeconds();

        $stub = $this->runSchedule($schedule);

        $this->assertExitSuccess();
        $this->assertSame(600, $stub->sleepTicks);
        $this->assertSame(60, $everySecondRuns);
        $this->assertSame(2, $everyThirtySecondsRuns);
    }

    public function testSubMinuteSchedulingCanBeInterrupted(): void
    {
        $runs = 0;
        $schedule = new Schedule();
        $schedule->call(function () use (&$runs): void {
            $runs++;
        })->everySecond();

        $startedAt = Chronos::now()->setTime(
            (int)Chronos::now()->format('H'),
            (int)Chronos::now()->format('i'),
            0,
            0,
        );
        $fired = false;
        $stub = $this->runSchedule($schedule, function () use ($startedAt, &$fired): void {
            if (!$fired && $this->elapsedSeconds($startedAt) >= 30) {
                $fired = true;
                Schedule::interrupt();
            }
        });

        $this->assertExitSuccess();
        $this->assertSame(300, $stub->sleepTicks);
        $this->assertSame(30, $runs);
    }

    public function testSubMinuteEventsCanRunWhenScheduleIsPaused(): void
    {
        $runs = 0;
        $schedule = new Schedule();
        $schedule->call(function () use (&$runs): void {
            $runs++;
        })->everySecond()->evenWhenPaused();

        $startedAt = Chronos::now()->setTime(
            (int)Chronos::now()->format('H'),
            (int)Chronos::now()->format('i'),
            0,
            0,
        );
        $fired = false;
        $stub = $this->runSchedule($schedule, function () use ($startedAt, &$fired): void {
            if (!$fired && $this->elapsedSeconds($startedAt) >= 30) {
                $fired = true;
                Schedule::pause();
            }
        });

        $this->assertExitSuccess();
        $this->assertSame(600, $stub->sleepTicks);
        $this->assertSame(60, $runs);
    }

    public function testSubMinuteEventsStopOnceScheduleIsPaused(): void
    {
        $runs = 0;
        $schedule = new Schedule();
        $schedule->call(function () use (&$runs): void {
            $runs++;
        })->everySecond();

        $startedAt = Chronos::now()->setTime(
            (int)Chronos::now()->format('H'),
            (int)Chronos::now()->format('i'),
            0,
            0,
        );
        $fired = false;
        $stub = $this->runSchedule($schedule, function () use ($startedAt, &$fired): void {
            if (!$fired && $this->elapsedSeconds($startedAt) >= 30) {
                $fired = true;
                Schedule::pause();
            }
        });

        $this->assertExitSuccess();
        $this->assertSame(600, $stub->sleepTicks);
        $this->assertSame(30, $runs);
    }

    public function testSubMinuteSchedulingRespectsFilters(): void
    {
        $runs = 0;
        $schedule = new Schedule();
        $schedule->call(function () use (&$runs): void {
            $runs++;
        })->everySecond()->when(static fn(): bool => (int)Chronos::now()->format('s') % 2 === 0);

        $stub = $this->runSchedule($schedule);

        $this->assertExitSuccess();
        $this->assertSame(600, $stub->sleepTicks);
        $this->assertSame(30, $runs);
    }

    public function testSubMinuteSchedulingCanRunOnOneServer(): void
    {
        $runs = 0;
        $name = 'subminute-solo-' . uniqid();
        $schedule = new Schedule();
        $schedule->call(function () use (&$runs): void {
            $runs++;
        })->everySecond()->name($name)->onOneServer();

        $startedAt = Chronos::now()->setTime(
            (int)Chronos::now()->format('H'),
            (int)Chronos::now()->format('i'),
            0,
            0,
        );

        $stub = $this->runSchedule($schedule, null, $startedAt);
        $this->assertSame(600, $stub->sleepTicks);
        $this->assertSame(60, $runs);

        $skipped = [];
        $listener = function ($event) use (&$skipped): void {
            $skipped[] = $event;
        };
        EventManager::instance()->on('Scheduling.ScheduledTaskSkipped', $listener);

        try {
            $secondSchedule = new Schedule();
            $secondSchedule->call(function () use (&$runs): void {
                $runs++;
            })->everySecond()->name($name)->onOneServer();

            $secondStub = $this->runSchedule($secondSchedule, null, $startedAt);
            $this->assertSame(600, $secondStub->sleepTicks);
            $this->assertSame(60, $runs);
            $this->assertNotEmpty($skipped);
        } finally {
            EventManager::instance()->off('Scheduling.ScheduledTaskSkipped', $listener);
        }
    }

    public function testSubMinuteEventsStopOnceMaintenanceModeIsEnabled(): void
    {
        $runs = 0;
        $schedule = new Schedule();
        $schedule->call(function () use (&$runs): void {
            $runs++;
        })->everySecond();

        $startedAt = Chronos::now()->setTime(
            (int)Chronos::now()->format('H'),
            (int)Chronos::now()->format('i'),
            0,
            0,
        );
        Schedule::setMaintenanceCallback(
            fn(): bool => $this->elapsedSeconds($startedAt) >= 30 && $this->elapsedSeconds($startedAt) < 40,
        );

        try {
            $stub = $this->runSchedule($schedule, null, $startedAt);

            $this->assertExitSuccess();
            $this->assertSame(600, $stub->sleepTicks);
            $this->assertSame(30, $runs);
        } finally {
            Schedule::setMaintenanceCallback(null);
        }
    }

    public function testSubMinuteEventsCanRunInMaintenanceMode(): void
    {
        $runs = 0;
        $schedule = new Schedule();
        $schedule->call(function () use (&$runs): void {
            $runs++;
        })->everySecond()->evenInMaintenanceMode();

        $startedAt = Chronos::now()->setTime(
            (int)Chronos::now()->format('H'),
            (int)Chronos::now()->format('i'),
            0,
            0,
        );
        Schedule::setMaintenanceCallback(
            fn(): bool => $this->elapsedSeconds($startedAt) >= 30,
        );

        try {
            $stub = $this->runSchedule($schedule, null, $startedAt);

            $this->assertExitSuccess();
            $this->assertSame(600, $stub->sleepTicks);
            $this->assertSame(60, $runs);
        } finally {
            Schedule::setMaintenanceCallback(null);
        }
    }

    protected function elapsedSeconds(Chronos $startedAt): int
    {
        return Chronos::now()->getTimestamp() - $startedAt->getTimestamp();
    }

    /**
     * Run `schedule run` with the test-clock command stub.
     *
     * @param \Crustum\Scheduling\Schedule $schedule The schedule to run
     * @param null|callable $onSleep Hook invoked on each sleep tick
     * @param \Cake\Chronos\Chronos|null $startedAt The frozen run start
     * @return \Crustum\Scheduling\Test\TestCase\Command\ScheduleRunCommandTestStub
     */
    protected function runSchedule(Schedule $schedule, ?callable $onSleep = null, ?Chronos $startedAt = null): ScheduleRunCommandTestStub
    {
        $startedAt ??= Chronos::now()->setTime(
            (int)Chronos::now()->format('H'),
            (int)Chronos::now()->format('i'),
            0,
            0,
        );
        Chronos::setTestNow($startedAt);

        $stub = new ScheduleRunCommandTestStub($schedule, $this->createStub(CommandFactoryInterface::class));
        $stub->advanceClock = true;
        $stub->onSleep = $onSleep === null ? null : Closure::fromCallable($onSleep);

        $this->mockService(Schedule::class, fn(): Schedule => $schedule);
        $this->mockService(ScheduleRunCommand::class, fn(): ScheduleRunCommandTestStub => $stub);

        $this->exec('schedule run');

        return $stub;
    }
}

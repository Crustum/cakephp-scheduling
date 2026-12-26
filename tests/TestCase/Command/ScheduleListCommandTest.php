<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Test\TestCase\Command;

use Cake\Chronos\Chronos;
use Cake\Console\TestSuite\ConsoleIntegrationTestTrait;
use Cake\Core\Configure;
use Cake\TestSuite\TestCase;
use Crustum\Scheduling\CommandBuilder;
use Crustum\Scheduling\Schedule;
use ReflectionFunction;
use TestApp\Application;

class ScheduleListCommandTest extends TestCase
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

        // Override the default configuration to have no scheduled events
        Configure::write('Scheduling.definitions', []);
    }

    public function testListWithNoEvents(): void
    {
        $schedule = new Schedule();
        $this->mockService(Schedule::class, fn(): Schedule => $schedule);

        $this->exec('schedule list');

        $this->assertExitSuccess();
        $this->assertOutputContains('No scheduled events are defined');
    }

    public function testListWithEvents(): void
    {
        $schedule = new Schedule();
        $schedule->command('echo "daily"')->daily();
        $schedule->command('echo "hourly"')->hourly();

        $this->mockService(Schedule::class, fn(): Schedule => $schedule);

        $this->exec('schedule list');

        $this->assertExitSuccess();
        $this->assertOutputContains('Found 2 scheduled event(s)');
        $this->assertOutputContains('echo "daily"');
        $this->assertOutputContains('echo "hourly"');
    }

    public function testListSortsByNextRunWithNextOption(): void
    {
        Chronos::setTestNow('2026-01-15 12:00:00');

        try {
            $schedule = new Schedule();
            $schedule->command('echo "later"')->dailyAt('01:00');
            $schedule->command('echo "sooner"')->dailyAt('13:00');

            $this->mockService(Schedule::class, fn(): Schedule => $schedule);

            $this->exec('schedule list --next');

            $this->assertExitSuccess();
            $output = $this->_out->output();
            $soonerPosition = strpos($output, 'sooner');
            $laterPosition = strpos($output, 'later');
            $this->assertNotFalse($soonerPosition);
            $this->assertNotFalse($laterPosition);
            $this->assertLessThan($laterPosition, $soonerPosition);
        } finally {
            Chronos::setTestNow();
        }
    }

    public function testListWithVerboseOutput(): void
    {
        $schedule = new Schedule();
        $schedule->command('echo "test"')->daily()->description('Test command');

        $this->mockService(Schedule::class, fn(): Schedule => $schedule);

        $this->exec('schedule list --verbose');

        $this->assertExitSuccess();
        $this->assertOutputContains('Test command');
    }

    public function testListVerboseShowsSingleServerFlag(): void
    {
        $schedule = new Schedule();
        $schedule->command('echo "solo"')->daily()->name('solo-task')->onOneServer();

        $this->mockService(Schedule::class, fn(): Schedule => $schedule);

        $this->exec('schedule list --verbose');

        $this->assertExitSuccess();
        $this->assertOutputContains('Single server only');
    }

    public function testListConvertsExpressionToDisplayTimezone(): void
    {
        Chronos::setTestNow('2026-01-15 12:00:00');

        $schedule = new Schedule();
        $schedule->command('echo "daily"')->dailyAt('08:00')->timezone('America/Los_Angeles');

        $this->mockService(Schedule::class, fn(): Schedule => $schedule);

        $this->exec('schedule list --timezone=UTC');

        $this->assertExitSuccess();
        $this->assertOutputContains('0 16 * * *');

        Chronos::setTestNow();
    }

    public function testListSplitsExpressionWhenMixedCarry(): void
    {
        Chronos::setTestNow('2026-01-15 12:00:00');

        $schedule = new Schedule();
        $schedule->command('echo "twice"')->cron('0 13,17 1 * *')->timezone('America/Los_Angeles');

        $this->mockService(Schedule::class, fn(): Schedule => $schedule);

        $this->exec('schedule list --timezone=UTC');

        $this->assertExitSuccess();
        $this->assertOutputContains('0 21 1 * *');
        $this->assertOutputContains('0 1 2 * *');
        $this->assertOutputContains('Found 1 scheduled event(s)');

        Chronos::setTestNow();
    }

    public function testListMergesMixedCarryWhenDaysAreWildcards(): void
    {
        Chronos::setTestNow('2026-01-15 12:00:00');

        $schedule = new Schedule();
        $schedule->command('echo "twice"')->twiceDaily(13, 17)->timezone('America/Los_Angeles');

        $this->mockService(Schedule::class, fn(): Schedule => $schedule);

        $this->exec('schedule list --timezone=UTC');

        $this->assertExitSuccess();
        $this->assertOutputContains('0 1,21 * * *');

        Chronos::setTestNow();
    }

    public function testListUsesOffsetAtNextRunDateAcrossDst(): void
    {
        Chronos::setTestNow('2023-10-29');

        $schedule = new Schedule();
        $schedule->command('echo "oct"')->cron('0 0 30 10 *')->timezone('Europe/London');
        $schedule->command('echo "jun"')->cron('0 0 30 6 *')->timezone('Europe/London');

        $this->mockService(Schedule::class, fn(): Schedule => $schedule);

        $this->exec('schedule list --timezone=UTC');

        $this->assertExitSuccess();
        $this->assertOutputContains('0 0 30 10 *');
        $this->assertOutputContains('0 23 29 6 *');

        Chronos::setTestNow();
    }

    public function testListJsonOutputsEmptyArrayWhenNoEvents(): void
    {
        $schedule = new Schedule();
        $this->mockService(Schedule::class, fn(): Schedule => $schedule);

        $this->exec('schedule list --json');

        $this->assertExitSuccess();
        $this->assertSame('[]', trim($this->_out->output()));
    }

    public function testListJsonUsesPerEventTimezone(): void
    {
        Chronos::setTestNow('2023-01-01 00:00:00 UTC');
        $previousTimezone = Configure::read('App.defaultTimezone');
        Configure::write('App.defaultTimezone', 'UTC');

        try {
            $schedule = new Schedule();
            $schedule->command('inspire')->cron('0 9 * * *')->timezone('Europe/Zurich');
            $schedule->command('inspire')->daily();

            $this->mockService(Schedule::class, fn(): Schedule => $schedule);

            $this->exec('schedule list --json');

            $this->assertExitSuccess();

            $data = json_decode($this->_out->output(), true);
            $this->assertIsArray($data);
            $this->assertCount(2, $data);
            $this->assertSame('0 9 * * *', $data[0]['expression']);
            $this->assertSame('Europe/Zurich', $data[0]['timezone']);
            $this->assertSame('UTC', $data[1]['timezone']);
            $this->assertArrayHasKey('next_due_date', $data[0]);
            $this->assertArrayHasKey('has_mutex', $data[0]);
            $this->assertArrayNotHasKey('environments', $data[0]);
        } finally {
            Chronos::setTestNow();
            Configure::write('App.defaultTimezone', $previousTimezone);
        }
    }

    public function testListJsonNormalizesCommandUnlessVerbose(): void
    {
        Chronos::setTestNow('2026-01-15 12:00:00');

        try {
            $schedule = new Schedule();
            $schedule->command('inspire')->everyMinute();

            $this->mockService(Schedule::class, fn(): Schedule => $schedule);

            $this->exec('schedule list --json');
            $this->assertExitSuccess();
            $data = json_decode($this->_out->output(), true);
            $this->assertSame(
                'php ' . CommandBuilder::getCakeScriptPath() . ' inspire',
                $data[0]['command'],
            );

            $this->exec('schedule list --json --verbose');
            $this->assertExitSuccess();
            $verboseData = json_decode($this->_out->output(), true);
            $this->assertStringContainsString(PHP_BINARY, $verboseData[0]['command']);
        } finally {
            Chronos::setTestNow();
        }
    }

    public function testListJsonShowsClosureLocation(): void
    {
        Chronos::setTestNow('2026-01-15 12:00:00');

        try {
            $callback = function (): void {
            };
            $schedule = new Schedule();
            $schedule->call($callback)->everyMinute();
            $schedule->call(fn(): null => null)->name('named-task')->everyMinute();

            $this->mockService(Schedule::class, fn(): Schedule => $schedule);

            $this->exec('schedule list --json');
            $this->assertExitSuccess();

            $data = json_decode($this->_out->output(), true);
            $this->assertIsArray($data);
            $reflection = new ReflectionFunction($callback);
            $expectedLocation = str_replace(ROOT . DS, '', (string)$reflection->getFileName())
                . ':' . $reflection->getStartLine();
            $this->assertSame('Closure at: ' . $expectedLocation, $data[0]['command']);
            $this->assertSame('named-task', $data[1]['command']);
        } finally {
            Chronos::setTestNow();
        }
    }

    public function testListJsonRepeatableNextDueUsesCeilRule(): void
    {
        Chronos::setTestNow('2026-01-15 12:00:30 UTC');
        $previousTimezone = Configure::read('App.defaultTimezone');
        Configure::write('App.defaultTimezone', 'UTC');

        try {
            $schedule = new Schedule();
            $schedule->command('echo "tick"')->everyMinute()->everySecond()->timezone('UTC');

            $this->mockService(Schedule::class, fn(): Schedule => $schedule);

            $this->exec('schedule list --json');
            $this->assertExitSuccess();

            $data = json_decode($this->_out->output(), true);
            $this->assertSame('2026-01-15 12:00:31 +00:00', $data[0]['next_due_date']);
        } finally {
            Chronos::setTestNow();
            Configure::write('App.defaultTimezone', $previousTimezone);
        }
    }

    public function testListNumbersRowsPerEvent(): void
    {
        Chronos::setTestNow('2026-01-15 12:00:00');

        try {
            $schedule = new Schedule();
            $schedule->command('echo "twice"')->cron('0 13,17 1 * *')->timezone('America/Los_Angeles');
            $schedule->command('echo "next"')->daily();

            $this->mockService(Schedule::class, fn(): Schedule => $schedule);

            $this->exec('schedule list --timezone=UTC');
            $this->assertExitSuccess();

            $output = strip_tags($this->_out->output());
            $this->assertSame(2, preg_match_all('/^1\. /m', $output));
            $this->assertSame(1, preg_match_all('/^2\. /m', $output));
        } finally {
            Chronos::setTestNow();
        }
    }

    public function testListJsonConvertsExpressionsToTimezoneOption(): void
    {
        Chronos::setTestNow('2026-01-15 12:00:00');

        try {
            $schedule = new Schedule();
            $schedule->command('inspire')->cron('0 9 * * *')->timezone('Europe/Zurich');

            $this->mockService(Schedule::class, fn(): Schedule => $schedule);

            $this->exec('schedule list --timezone=UTC --json');

            $this->assertExitSuccess();

            $data = json_decode($this->_out->output(), true);
            $this->assertIsArray($data);
            $this->assertSame('0 8 * * *', $data[0]['expression']);
            $this->assertSame('UTC', $data[0]['timezone']);
        } finally {
            Chronos::setTestNow();
        }
    }
}

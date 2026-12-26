<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Test\TestCase\Command;

use Cake\Cache\Cache;
use Cake\Chronos\Chronos;
use Cake\Console\TestSuite\ConsoleIntegrationTestTrait;
use Cake\Core\Configure;
use Cake\Event\EventManager;
use Cake\TestSuite\TestCase;
use Crustum\Scheduling\Schedule;
use TestApp\Application;

class SchedulePauseResumeCommandTest extends TestCase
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

        Schedule::$pausable = true;
        Schedule::$interruptible = true;
        Schedule::resume();
        Schedule::clearInterruptSignal();
        Configure::write('Scheduling.definitions', []);
    }

    protected function tearDown(): void
    {
        Schedule::$pausable = true;
        Schedule::$interruptible = true;
        Schedule::resume();
        Schedule::clearInterruptSignal();
        parent::tearDown();
    }

    public function testPauseAndResume(): void
    {
        $this->exec('schedule pause');
        $this->assertExitSuccess();
        $this->assertOutputContains('Scheduled task processing has been paused.');
        $this->assertTrue(Schedule::isPaused());

        $this->exec('schedule resume');
        $this->assertExitSuccess();
        $this->assertOutputContains('Scheduled task processing has resumed.');
        $this->assertFalse(Schedule::isPaused());
    }

    public function testPauseAndResumeDispatchEvents(): void
    {
        $captured = [];
        $listener = function ($event) use (&$captured): void {
            $captured[] = $event->getName();
        };
        $manager = EventManager::instance();
        $manager->on('Scheduling.SchedulePaused', $listener);
        $manager->on('Scheduling.ScheduleResumed', $listener);

        try {
            $this->exec('schedule pause');
            $this->assertExitSuccess();

            $this->exec('schedule resume');
            $this->assertExitSuccess();

            $this->assertSame(
                ['Scheduling.SchedulePaused', 'Scheduling.ScheduleResumed'],
                $captured,
            );
        } finally {
            $manager->off('Scheduling.SchedulePaused', $listener);
            $manager->off('Scheduling.ScheduleResumed', $listener);
        }
    }

    public function testStaticPauseAndResumeDispatchEvents(): void
    {
        $captured = [];
        $listener = function ($event) use (&$captured): void {
            $captured[] = $event->getName();
        };
        $manager = EventManager::instance();
        $manager->on('Scheduling.SchedulePaused', $listener);
        $manager->on('Scheduling.ScheduleResumed', $listener);

        try {
            Schedule::pause();
            $this->assertTrue(Schedule::isPaused());

            Schedule::resume();
            $this->assertFalse(Schedule::isPaused());

            $this->assertSame(
                ['Scheduling.SchedulePaused', 'Scheduling.ScheduleResumed'],
                $captured,
            );
        } finally {
            $manager->off('Scheduling.SchedulePaused', $listener);
            $manager->off('Scheduling.ScheduleResumed', $listener);
        }
    }

    public function testContinueAliasResumesSchedule(): void
    {
        $this->exec('schedule pause');
        $this->assertTrue(Schedule::isPaused());

        $this->exec('schedule continue');
        $this->assertExitSuccess();
        $this->assertOutputContains('Scheduled task processing has resumed.');
        $this->assertFalse(Schedule::isPaused());
    }

    public function testStaticPauseAndInterruptRespectDisabledFlags(): void
    {
        Schedule::$pausable = false;
        Schedule::pause();
        $this->assertNull(
            Cache::read(Schedule::PAUSED_CACHE_KEY, Schedule::controlCacheStore()),
        );

        Schedule::$interruptible = false;
        Schedule::interrupt();
        $this->assertNull(
            Cache::read(Schedule::INTERRUPT_CACHE_KEY, Schedule::controlCacheStore()),
        );
    }

    public function testPauseWarnsWhenDisabled(): void
    {
        Schedule::$pausable = false;

        $this->exec('schedule pause');
        $this->assertExitError();
        $this->assertErrorContains('Schedule pausing is currently disabled.');
        $this->assertFalse(Schedule::isPaused());
    }

    public function testInterruptSetsSignal(): void
    {
        $runStartedAt = Chronos::now();

        $this->exec('schedule interrupt');
        $this->assertExitSuccess();
        $this->assertOutputContains('Broadcasting schedule interrupt signal.');
        $this->assertTrue(Schedule::shouldInterrupt($runStartedAt));
    }

    public function testInterruptObservedSinceRunStart(): void
    {
        $runStartedAt = Chronos::now();
        Schedule::interrupt();

        $this->assertTrue((new Schedule())->hasBeenInterruptedSince($runStartedAt));
        $this->assertTrue(Schedule::shouldInterrupt($runStartedAt));
    }

    public function testStaleInterruptDoesNotAffectNewRuns(): void
    {
        Cache::write(
            Schedule::INTERRUPT_CACHE_KEY,
            (int)(microtime(true) * 1000) - 60_000,
            Schedule::controlCacheStore(),
        );

        $this->assertFalse(Schedule::shouldInterrupt(Chronos::now()));
        $this->assertFalse((new Schedule())->hasBeenInterruptedSince(Chronos::now()));
    }

    public function testInterruptSignalStoredAsStringIsObserved(): void
    {
        $since = Chronos::now()->subSeconds(5);
        $timestampMs = (int)$since->format('U') * 1000 + (int)$since->format('v') + 1000;
        Cache::write(
            Schedule::INTERRUPT_CACHE_KEY,
            (string)$timestampMs,
            Schedule::controlCacheStore(),
        );

        $this->assertTrue(Schedule::shouldInterrupt($since));
        $this->assertTrue((new Schedule())->hasBeenInterruptedSince($since));
        $this->assertFalse(Schedule::shouldInterrupt(Chronos::now()->addSeconds(5)));
    }

    public function testWithoutInterruptionPollingDisablesChecks(): void
    {
        Schedule::pause();
        Schedule::interrupt();
        Schedule::withoutInterruptionPolling();

        $this->assertFalse(Schedule::isPaused());
        $this->assertFalse(Schedule::shouldInterrupt(Chronos::now()));
    }

    public function testInterruptErrorsWhenDisabled(): void
    {
        Schedule::$interruptible = false;

        $this->exec('schedule interrupt');

        $this->assertExitError();
        $this->assertErrorContains('Schedule interrupting is currently disabled.');
        $this->assertNull(
            Cache::read(Schedule::INTERRUPT_CACHE_KEY, Schedule::controlCacheStore()),
        );
    }

    public function testPausedRunSkipsEventsUnlessEvenWhenPaused(): void
    {
        Schedule::pause();

        $schedule = new Schedule();
        $ran = false;
        $schedule->call(function () use (&$ran): void {
            $ran = true;
        })->everyMinute();

        $this->mockService(Schedule::class, fn(): Schedule => $schedule);

        $this->exec('schedule run -v');
        $this->assertExitSuccess();
        $this->assertFalse($ran);

        $ranWhenPaused = false;
        $schedule2 = new Schedule();
        $schedule2->call(function () use (&$ranWhenPaused): void {
            $ranWhenPaused = true;
        })->everyMinute()->evenWhenPaused();

        $this->mockService(Schedule::class, fn(): Schedule => $schedule2);

        $this->exec('schedule run -v');
        $this->assertExitSuccess();
        $this->assertTrue($ranWhenPaused);
    }
}

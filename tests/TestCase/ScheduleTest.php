<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Test\TestCase;

use Cake\Chronos\Chronos;
use Cake\Event\EventManager;
use Cake\TestSuite\TestCase;
use Crustum\Scheduling\CacheEventMutex;
use Crustum\Scheduling\CallbackEvent;
use Crustum\Scheduling\Command\BaseSchedulerCommand;
use Crustum\Scheduling\CommandBuilder;
use Crustum\Scheduling\Event;
use Crustum\Scheduling\Event\ScheduledTaskFailed;
use Crustum\Scheduling\Event\ScheduledTaskFinished;
use Crustum\Scheduling\Schedule;
use RuntimeException;

class ScheduleTest extends TestCase
{
    private function createSchedule(): Schedule
    {
        return new Schedule();
    }

    public function testScheduleAddsEventsCorrectly(): void
    {
        $schedule = $this->createSchedule();
        $schedule->command('php -v')->daily();
        $schedule->command('php -m')->hourly();

        $events = $schedule->events();

        $this->assertCount(2, $events);
        $this->assertStringContainsString('php -v', $events[0]->getCommand());
        $this->assertStringContainsString('php -m', $events[1]->getCommand());
    }

    public function testScheduleFiltersDueEvents(): void
    {
        $schedule = $this->createSchedule();
        $schedule->command('php -v')->daily()->at('10:30');
        $schedule->command('php -m')->hourly()->at('15');

        // Mock current time as 10:30
        Chronos::setTestNow('2024-01-01 10:30:00');
        $dueEvents = $schedule->dueEvents();

        $this->assertCount(1, $dueEvents);
        $this->assertStringContainsString('php -v', $dueEvents[0]->getCommand());

        // Reset test time
        Chronos::setTestNow();
    }

    public function testScheduleHandlesRepeatableEvents(): void
    {
        $schedule = $this->createSchedule();
        $event1 = $schedule->command('php -v')->daily();
        $event1->repeatSeconds = 10;
        $schedule->command('php -m')->daily();

        $events = $schedule->events();

        $this->assertCount(2, $events);
        $this->assertTrue($events[0]->isRepeatable());
        $this->assertFalse($events[1]->isRepeatable());
    }

    public function testScheduleHandlesOverlappingEvents(): void
    {
        $schedule = $this->createSchedule();
        $event = $schedule->command('php -v')->daily();
        $event->withoutOverlapping();

        // Test that serverShouldRun method exists and can be called
        $shouldRun = $schedule->serverShouldRun($event, Chronos::now());

        $this->assertIsBool($shouldRun);
    }

    public function testScheduleHandlesCallbackEvents(): void
    {
        $schedule = $this->createSchedule();
        $callback = (fn(): string => 'test result');

        $event = $schedule->call($callback);

        $this->assertInstanceOf(Event::class, $event);
        $this->assertInstanceOf(CallbackEvent::class, $event);
    }

    public function testScheduleGroupAppliesBaseAttributesAndAllowsOverrides(): void
    {
        $schedule = $this->createSchedule();
        $schedule->daily()->group(function (Schedule $schedule): void {
            $schedule->command('php -v');
            $schedule->command('php -m')->twiceDaily();
            $schedule->command('php -i');
        });

        $events = $schedule->events();

        $this->assertCount(3, $events);
        $this->assertSame('0 0 * * *', $events[0]->getExpression());
        $this->assertSame('0 1,13 * * *', $events[1]->getExpression());
        $this->assertSame('0 0 * * *', $events[2]->getExpression());
    }

    public function testUseCacheAcceptsStringStore(): void
    {
        $mutex = new CacheEventMutex();
        $schedule = new Schedule(null, $mutex);
        $schedule->useCache('custom_store');

        $this->assertSame('custom_store', $mutex->store);
    }

    public function testUseCacheAcceptsBackedEnumStore(): void
    {
        $mutex = new CacheEventMutex();
        $schedule = new Schedule(null, $mutex);
        $schedule->useCache(TestCacheStoreEnum::Custom);

        $this->assertSame('custom_store', $mutex->store);
    }

    public function testGroupForwardsReleaseOnTerminationSignals(): void
    {
        $schedule = $this->createSchedule();
        $schedule->withoutOverlapping(60, false)->group(function (Schedule $schedule): void {
            $schedule->command('echo test')->everyMinute();
        });

        $event = $schedule->events()[0];
        $this->assertTrue($event->withoutOverlapping);
        $this->assertFalse($event->releaseOnTerminationSignals);
        $this->assertEquals(60, $event->expiresAt);
    }

    public function testGroupDeferredLifecycleCallbacks(): void
    {
        $beforeCalled = false;
        $schedule = $this->createSchedule();
        $schedule->before(function () use (&$beforeCalled): void {
            $beforeCalled = true;
        })->group(function (Schedule $schedule): void {
            $schedule->call(function (): void {
            })->everyMinute();
        });

        $event = $schedule->events()[0];
        $event->callBeforeCallbacks();

        $this->assertTrue($beforeCalled);
    }

    public function testGroupAttributesAppliedOnceWhenEventHasOwnAttributes(): void
    {
        $filterCalls = 0;
        $schedule = $this->createSchedule();
        $schedule->when(function () use (&$filterCalls): bool {
            $filterCalls++;

            return true;
        })->daily()->group(function (Schedule $schedule): void {
            $schedule->hourly()->command('php -v');
            $schedule->command('php -m');
        });

        $events = $schedule->events();

        $events[0]->filtersPass();
        $this->assertSame(1, $filterCalls);

        $events[1]->filtersPass();
        $this->assertSame(2, $filterCalls);
    }

    public function testGroupPendingMergeTransfersMonitorAttributes(): void
    {
        $schedule = $this->createSchedule();
        $schedule->useMonitoring()->monitorName('grouped-task')->graceTimeInMinutes(30)->storeOutputInDb()
            ->group(function (Schedule $schedule): void {
                $schedule->command('php -v')->everyMinute();
            });

        $event = $schedule->events()[0];

        $this->assertTrue($event->shouldMonitor());
        $this->assertSame('grouped-task', $event->getMonitorName());
        $this->assertSame(30, $event->getGraceTimeInMinutes());
        $this->assertTrue($event->shouldStoreOutputInDb());
    }

    public function testAlwaysOnOneServerDisabledByDefault(): void
    {
        $schedule = $this->createSchedule();
        $schedule->command('php -v')->daily()->name('named-task');

        $this->assertFalse($schedule->events()[0]->onOneServer);
    }

    public function testAlwaysOnOneServerAppliesToEventsExceptUnnamedClosures(): void
    {
        Schedule::alwaysOnOneServer(true);

        try {
            $schedule = $this->createSchedule();
            $schedule->command('php -v')->daily()->name('named-task');
            $schedule->call(fn(): string => 'result')->everyMinute();

            $events = $schedule->events();

            $this->assertTrue($events[0]->onOneServer);
            $this->assertFalse($events[1]->onOneServer);
        } finally {
            Schedule::alwaysOnOneServer(false);
        }
    }

    public function testCommandWithExistingCakePrefixIsNotDuplicated(): void
    {
        $schedule = $this->createSchedule();

        $plain = $schedule->command('foo bar');
        $prefixed = $schedule->command(CommandBuilder::getCakeCommandPrefix() . 'foo bar');
        $bare = $schedule->command(CommandBuilder::getCakeScriptPath() . ' foo bar');

        $this->assertSame($plain->getCommand(), $prefixed->getCommand());
        $this->assertSame($plain->getCommand(), $bare->getCommand());
        $this->assertSame($plain->mutexName(), $prefixed->mutexName());
        $this->assertSame($plain->mutexName(), $bare->mutexName());
    }

    public function testWithAttributesCarriesMetadataToEvents(): void
    {
        $schedule = $this->createSchedule();
        $event = $schedule->daily()->withAttributes(['team' => 'platform'])->command('php -v');

        $this->assertSame(['team' => 'platform'], $event->attributes);

        $event->withAttributes(['owner' => 'ops']);
        $this->assertSame(['team' => 'platform', 'owner' => 'ops'], $event->attributes);
        $this->assertSame(['team' => 'platform', 'owner' => 'ops'], $event->getAttributes());
    }

    public function testSendOutputToInsideGroupAppliesToEveryEvent(): void
    {
        $schedule = $this->createSchedule();

        $schedule->daily()->sendOutputTo('/tmp/group-output.log')->group(function (Schedule $group): void {
            $group->command('php -v');
            $group->command('php -m');
        });

        $events = $schedule->events();
        $this->assertCount(2, $events);
        $this->assertSame('/tmp/group-output.log', $events[0]->output);
        $this->assertSame('/tmp/group-output.log', $events[1]->output);
    }

    public function testEmailOutputToThroughPendingEnsuresCapture(): void
    {
        $schedule = $this->createSchedule();
        $event = $schedule->daily()->emailOutputTo('ops@example.com')->command('php -v');

        $this->assertNotSame($event->getDefaultOutput(), $event->output);
    }

    public function testScheduleTimezoneAcceptsBackedEnum(): void
    {
        $schedule = new Schedule(TimezoneEnum::EuropeLondon);
        $event = $schedule->command('php -v');

        $this->assertSame('Europe/London', $event->timezone);
    }

    public function testWhenTaskRunsLongerThan(): void
    {
        $schedule = $this->createSchedule();
        $task = $schedule->command('php -v');

        $called = 0;
        $schedule->whenTaskRunsLongerThan(5.0, function ($event, $runtime) use ($task, &$called): void {
            if ($event === $task) {
                $called++;
            }
        });

        $command = $this->createStub(BaseSchedulerCommand::class);
        EventManager::instance()->dispatch(new ScheduledTaskFinished($command, $task, 1.0));
        $this->assertSame(0, $called);

        EventManager::instance()->dispatch(new ScheduledTaskFinished($command, $task, 10.0));
        $this->assertSame(1, $called);

        EventManager::instance()->off('Scheduling.ScheduledTaskFinished');
        EventManager::instance()->off('Scheduling.ScheduledTaskFailed');
    }

    public function testWhenTaskRunsLongerThanDoesNotFireTwiceForFailingTask(): void
    {
        $schedule = $this->createSchedule();
        $task = $schedule->command('php -v');
        $task->exitCode = 1;

        $called = 0;
        $schedule->whenTaskRunsLongerThan(5.0, function ($event, $runtime) use ($task, &$called): void {
            if ($event === $task) {
                $called++;
            }
        });

        $command = $this->createStub(BaseSchedulerCommand::class);

        try {
            EventManager::instance()->dispatch(new ScheduledTaskFinished($command, $task, 10.0));
            $this->assertSame(0, $called);

            EventManager::instance()->dispatch(new ScheduledTaskFailed($command, $task, new RuntimeException('nope'), 10.0));
            $this->assertSame(1, $called);
        } finally {
            EventManager::instance()->off('Scheduling.ScheduledTaskFinished');
            EventManager::instance()->off('Scheduling.ScheduledTaskFailed');
        }
    }

    public function testWhenTaskRunsLongerThanHandlesFailedTasks(): void
    {
        $schedule = $this->createSchedule();
        $task = $schedule->command('php -v');

        $called = 0;
        $schedule->whenTaskRunsLongerThan(5.0, function ($event, $runtime) use ($task, &$called): void {
            if ($event === $task) {
                $called++;
            }
        });

        $command = $this->createStub(BaseSchedulerCommand::class);
        EventManager::instance()->dispatch(new ScheduledTaskFailed($command, $task, new RuntimeException('nope')));
        $this->assertSame(0, $called);

        EventManager::instance()->dispatch(new ScheduledTaskFailed($command, $task, new RuntimeException('nope'), 10.0));
        $this->assertSame(1, $called);

        EventManager::instance()->off('Scheduling.ScheduledTaskFinished');
        EventManager::instance()->off('Scheduling.ScheduledTaskFailed');
    }
}

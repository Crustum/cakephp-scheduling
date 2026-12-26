<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Test\TestCase\Command;

use Cake\Chronos\Chronos;
use Cake\Console\CommandFactoryInterface;
use Cake\Console\TestSuite\ConsoleIntegrationTestTrait;
use Cake\Core\Configure;
use Cake\Event\EventManager;
use Cake\TestSuite\TestCase;
use Crustum\Scheduling\CacheSchedulingMutex;
use Crustum\Scheduling\EventMutexInterface;
use Crustum\Scheduling\Schedule;
use Crustum\Scheduling\ScheduledTaskSkipReasonEnum;
use TestApp\Application;

class ScheduleRunCommandTest extends TestCase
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

    public function testRunWithNoDueEvents(): void
    {
        $this->exec('schedule run -v');
        $this->assertExitSuccess();
        $this->assertOutputContains('No scheduled events are due to run.');
    }

    public function testRunWithDueEventWindows(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            $this->markTestSkipped('Windows-specific test');
        }

        // Create a real schedule with a command that runs every minute
        $schedule = new Schedule();
        $schedule->exec(PHP_BINARY . ' -r "echo 1;"')->everyMinute();

        // Override the container to use our real schedule
        $this->mockService(Schedule::class, fn(): Schedule => $schedule);

        $this->exec('schedule run -v');

        $this->assertExitSuccess();
        $this->assertOutputContains(
            'Running scheduled command: ' . PHP_BINARY . ' -r "echo 1;"',
        );
    }

    public function testRunWithDueEventUnix(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Unix-specific test');
        }

        // Create a real schedule with a command that runs every minute
        $schedule = new Schedule();
        $schedule->exec(PHP_BINARY . " -r 'echo 1;'")->everyMinute();

        // Override the container to use our real schedule
        $this->mockService(Schedule::class, fn(): Schedule => $schedule);

        $this->exec('schedule run -v');

        $this->assertExitSuccess();
        $this->assertOutputContains(
            'Running scheduled command: ' . PHP_BINARY . " -r 'echo 1;'",
        );
    }

    public function testSkippedEventDispatchedWhenRanOnAnotherServer(): void
    {
        $captured = [];
        $listener = function ($event) use (&$captured): void {
            $captured[] = $event;
        };
        EventManager::instance()->on('Scheduling.ScheduledTaskSkipped', $listener);

        try {
            $ran = false;
            $schedule = new Schedule();
            $task = $schedule->call(function () use (&$ran): void {
                $ran = true;
            })->name('solo-task')->onOneServer()->everyMinute();

            (new CacheSchedulingMutex())->create($task, Chronos::now());

            $this->mockService(Schedule::class, fn(): Schedule => $schedule);

            $this->exec('schedule run');

            $this->assertExitSuccess();
            $this->assertFalse($ran);
            $this->assertCount(1, $captured);
            $this->assertSame(
                ScheduledTaskSkipReasonEnum::RanOnAnotherServer->value,
                $captured[0]->getData('reason'),
            );
        } finally {
            EventManager::instance()->off('Scheduling.ScheduledTaskSkipped', $listener);
            Schedule::resume();
        }
    }

    public function testSkippedEventDispatchedWhenConditionNotMet(): void
    {
        $captured = [];
        $listener = function ($event) use (&$captured): void {
            $captured[] = $event;
        };
        EventManager::instance()->on('Scheduling.ScheduledTaskSkipped', $listener);

        try {
            $schedule = new Schedule();
            $schedule->call(fn(): null => null)->everyMinute()->when(fn(): bool => false);

            $this->mockService(Schedule::class, fn(): Schedule => $schedule);

            $this->exec('schedule run');

            $this->assertExitSuccess();
            $this->assertCount(1, $captured);
            $this->assertSame(
                ScheduledTaskSkipReasonEnum::ConditionNotMet->value,
                $captured[0]->getData('reason'),
            );
        } finally {
            EventManager::instance()->off('Scheduling.ScheduledTaskSkipped', $listener);
        }
    }

    public function testRunWithFailingCallbackDispatchesFailedEvent(): void
    {
        $failed = [];
        $finished = [];
        $failedListener = function ($event) use (&$failed): void {
            $failed[] = $event;
        };
        $finishedListener = function ($event) use (&$finished): void {
            $finished[] = $event;
        };
        EventManager::instance()->on('Scheduling.ScheduledTaskFailed', $failedListener);
        EventManager::instance()->on('Scheduling.ScheduledTaskFinished', $finishedListener);

        try {
            $schedule = new Schedule();
            $schedule->call(fn(): bool => false)->everyMinute();

            $this->mockService(Schedule::class, fn(): Schedule => $schedule);

            $this->exec('schedule run');

            $this->assertExitSuccess();
            $this->assertCount(1, $failed);
            $this->assertCount(1, $finished);
        } finally {
            EventManager::instance()->off('Scheduling.ScheduledTaskFailed', $failedListener);
            EventManager::instance()->off('Scheduling.ScheduledTaskFinished', $finishedListener);
        }
    }

    public function testSuccessfulTaskDispatchesStartingAndFinishedOnly(): void
    {
        [$events, $detach] = $this->captureLifecycleEvents();

        try {
            $schedule = new Schedule();
            $task = $schedule->call(fn(): null => null)->everyMinute();

            $this->mockService(Schedule::class, fn(): Schedule => $schedule);
            $this->exec('schedule run');

            $this->assertExitSuccess();
            $this->assertCount(1, $events->starting);
            $this->assertSame($task, $events->starting[0]->getData('event'));
            $this->assertCount(1, $events->finished);
            $this->assertCount(0, $events->failed);
        } finally {
            $detach();
        }
    }

    public function testFailingExecCommandDispatchesFailedWithExitCode(): void
    {
        [$events, $detach] = $this->captureLifecycleEvents();

        try {
            $schedule = new Schedule();
            $task = $schedule->exec($this->exitCommand(1))->everyMinute();

            $this->mockService(Schedule::class, fn(): Schedule => $schedule);
            $this->exec('schedule run');

            $this->assertExitSuccess();
            $this->assertCount(1, $events->starting);
            $this->assertCount(1, $events->finished);
            $this->assertCount(1, $events->failed);
            $this->assertSame($task, $events->failed[0]->getData('event'));
            $this->assertStringContainsString(
                'failed with exit code [1]',
                $events->failed[0]->getData('exception')->getMessage(),
            );
            $this->assertIsFloat($events->failed[0]->getData('runtime'));
        } finally {
            $detach();
        }
    }

    public function testFailingBackgroundCommandDoesNotDispatchFailed(): void
    {
        [$events, $detach] = $this->captureLifecycleEvents();

        try {
            $schedule = new Schedule();
            $schedule->exec($this->exitCommand(1))->everyMinute()->runInBackground();

            $this->mockService(Schedule::class, fn(): Schedule => $schedule);
            $this->exec('schedule run');

            $this->assertExitSuccess();
            $this->assertCount(1, $events->starting);
            $this->assertCount(1, $events->finished);
            $this->assertCount(0, $events->failed);
        } finally {
            $detach();
        }
    }

    public function testSuccessfulBackgroundCommandDoesNotDispatchFailed(): void
    {
        [$events, $detach] = $this->captureLifecycleEvents();

        try {
            $schedule = new Schedule();
            $schedule->exec($this->exitCommand(0))->everyMinute()->runInBackground();

            $this->mockService(Schedule::class, fn(): Schedule => $schedule);
            $this->exec('schedule run');

            $this->assertExitSuccess();
            $this->assertCount(1, $events->starting);
            $this->assertCount(1, $events->finished);
            $this->assertCount(0, $events->failed);
        } finally {
            $detach();
        }
    }

    public function testOverlappingTaskFinishedEventIndicatesSkipped(): void
    {
        [$events, $detach] = $this->captureLifecycleEvents();

        try {
            $mutex = $this->createStub(EventMutexInterface::class);
            $mutex->method('create')->willReturn(false);
            $mutex->method('exists')->willReturn(false);

            $ran = false;
            $schedule = new Schedule(null, $mutex);
            $task = $schedule->call(function () use (&$ran): void {
                $ran = true;
            })->name('overlap-sequence')->withoutOverlapping()->everyMinute();

            $this->mockService(Schedule::class, fn(): Schedule => $schedule);
            $this->exec('schedule run');

            $this->assertExitSuccess();
            $this->assertFalse($ran);
            $this->assertCount(1, $events->starting);
            $this->assertSame($task, $events->starting[0]->getData('event'));
            $this->assertCount(1, $events->finished);
            $this->assertTrue($events->finished[0]->getData('event')->skippedBecauseOverlapping);
            $this->assertCount(0, $events->failed);
            $this->assertCount(0, $events->skipped);
        } finally {
            $detach();
        }
    }

    public function testRepeatEventsDoesNotMutateStartedAt(): void
    {
        $now = Chronos::now();
        if ((int)$now->second > 45) {
            $this->markTestSkipped('Repeat loop test needs room within the current minute.');
        }
        $startedAt = $now->setTime((int)$now->format('H'), (int)$now->format('i'), 0, 0);
        $startedAtString = $startedAt->format('Y-m-d H:i:s.u');

        try {
            $schedule = new Schedule();
            $event = $schedule->call(function (): bool {
                Schedule::interrupt();

                return true;
            })->everySecond();
            $event->filtersPass();

            $command = $this->createRunCommand($schedule);
            $command->repeatEventsPublic([$event], $startedAt);

            $this->assertSame($startedAtString, $startedAt->format('Y-m-d H:i:s.u'));
        } finally {
            Schedule::clearInterruptSignal();
        }
    }

    /**
     * Capture lifecycle events dispatched during a run.
     *
     * @return array{0: object, 1: \Closure} The event bag and the detach callback
     */
    private function captureLifecycleEvents(): array
    {
        $bag = new class {
            /**
             * @var array<\Cake\Event\Event>
             */
            public array $starting = [];

            /**
             * @var array<\Cake\Event\Event>
             */
            public array $finished = [];

            /**
             * @var array<\Cake\Event\Event>
             */
            public array $failed = [];

            /**
             * @var array<\Cake\Event\Event>
             */
            public array $skipped = [];
        };

        $listeners = [];
        $map = [
            'Scheduling.ScheduledTaskStarting' => 'starting',
            'Scheduling.ScheduledTaskFinished' => 'finished',
            'Scheduling.ScheduledTaskFailed' => 'failed',
            'Scheduling.ScheduledTaskSkipped' => 'skipped',
        ];
        foreach ($map as $name => $property) {
            $listener = function ($event) use ($bag, $property): void {
                $bag->{$property}[] = $event;
            };
            EventManager::instance()->on($name, $listener);
            $listeners[$name] = $listener;
        }

        $detach = static function () use ($listeners): void {
            foreach ($listeners as $name => $listener) {
                EventManager::instance()->off($name, $listener);
            }
        };

        return [$bag, $detach];
    }

    private function exitCommand(int $code): string
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            return PHP_BINARY . ' -r "exit(' . $code . ');"';
        }

        return PHP_BINARY . " -r 'exit($code);'";
    }

    public function testRepeatLoopFailureIsReported(): void
    {
        $now = Chronos::now();
        if ((int)$now->second > 45) {
            $this->markTestSkipped('Repeat loop test needs room within the current minute.');
        }
        $startedAt = $now->setTime((int)$now->format('H'), (int)$now->format('i'), 0, 0);

        try {
            $schedule = new Schedule();
            $event = $schedule->call(function (): bool {
                Schedule::interrupt();

                return false;
            })->everySecond();
            $event->filtersPass();

            $command = $this->createRunCommand($schedule);
            $hasError = $command->repeatEventsPublic([$event], $startedAt);

            $this->assertTrue($hasError);
        } finally {
            Schedule::clearInterruptSignal();
        }
    }

    public function testRepeatLoopDispatchesSkippedWhenRanOnAnotherServer(): void
    {
        $captured = [];
        $listener = function ($skippedEvent) use (&$captured): void {
            $captured[] = $skippedEvent;
            Schedule::interrupt();
        };
        EventManager::instance()->on('Scheduling.ScheduledTaskSkipped', $listener);

        try {
            $now = Chronos::now();
            if ((int)$now->second > 45) {
                $this->markTestSkipped('Repeat loop test needs room within the current minute.');
            }
            $startedAt = $now->setTime((int)$now->format('H'), (int)$now->format('i'), 0, 0);
            $schedule = new Schedule();
            $ran = false;
            $event = $schedule->call(function () use (&$ran): void {
                $ran = true;
            })->name('repeat-solo')->everySecond()->onOneServer();
            $event->filtersPass();

            (new CacheSchedulingMutex())->create($event, $startedAt);

            $command = $this->createRunCommand($schedule);
            $command->repeatEventsPublic([$event], $startedAt);

            $this->assertFalse($ran);
            $this->assertNotEmpty($captured);
            $this->assertSame(
                ScheduledTaskSkipReasonEnum::RanOnAnotherServer->value,
                $captured[0]->getData('reason'),
            );
        } finally {
            EventManager::instance()->off('Scheduling.ScheduledTaskSkipped', $listener);
            Schedule::clearInterruptSignal();
        }
    }

    protected function createRunCommand(Schedule $schedule): ScheduleRunCommandTestStub
    {
        return new ScheduleRunCommandTestStub($schedule, $this->createStub(CommandFactoryInterface::class));
    }

    public function testSkippedEventDispatchedWhenPaused(): void
    {
        $captured = [];
        $listener = function ($event) use (&$captured): void {
            $captured[] = $event;
        };
        EventManager::instance()->on('Scheduling.ScheduledTaskSkipped', $listener);

        try {
            Schedule::pause();

            $schedule = new Schedule();
            $schedule->call(fn(): null => null)->everyMinute();

            $this->mockService(Schedule::class, fn(): Schedule => $schedule);

            $this->exec('schedule run');

            $this->assertExitSuccess();
            $this->assertCount(1, $captured);
            $this->assertSame(
                ScheduledTaskSkipReasonEnum::Paused->value,
                $captured[0]->getData('reason'),
            );
        } finally {
            EventManager::instance()->off('Scheduling.ScheduledTaskSkipped', $listener);
            Schedule::resume();
        }
    }
}

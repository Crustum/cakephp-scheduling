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
            $this->assertCount(0, $finished);
        } finally {
            EventManager::instance()->off('Scheduling.ScheduledTaskFailed', $failedListener);
            EventManager::instance()->off('Scheduling.ScheduledTaskFinished', $finishedListener);
        }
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

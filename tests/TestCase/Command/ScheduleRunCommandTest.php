<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Test\TestCase\Command;

use Cake\Console\TestSuite\ConsoleIntegrationTestTrait;
use Cake\Core\Configure;
use Cake\Event\EventManager;
use Cake\TestSuite\TestCase;
use Crustum\Scheduling\CacheSchedulingMutex;
use Crustum\Scheduling\CommandBuilder;
use Crustum\Scheduling\Schedule;
use Crustum\Scheduling\ScheduledTaskSkipReasonEnum;

class ScheduleRunCommandTest extends TestCase
{
    use ConsoleIntegrationTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setAppNamespace();
        $this->configApplication(
            \TestApp\Application::class,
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
        $schedule->command('echo "test"')->everyMinute();

        // Override the container to use our real schedule
        $this->mockService(Schedule::class, fn(): \Crustum\Scheduling\Schedule => $schedule);

        $this->exec('schedule run -v');

        $this->assertExitSuccess();
        $this->assertOutputContains(
            'Running scheduled command: ' . CommandBuilder::getCakeCommandPrefix() . 'echo "test"'
        );
    }

    public function testRunWithDueEventUnix(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Unix-specific test');
        }

        // Create a real schedule with a command that runs every minute
        $schedule = new Schedule();
        $schedule->command('echo "test"')->everyMinute();

        // Override the container to use our real schedule
        $this->mockService(Schedule::class, fn(): \Crustum\Scheduling\Schedule => $schedule);

        $this->exec('schedule run -v');

        $this->assertExitSuccess();
        $this->assertOutputContains(
            'Running scheduled command: ' . CommandBuilder::getCakeCommandPrefix() . 'echo "test"'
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

            (new CacheSchedulingMutex())->create($task, \Cake\Chronos\Chronos::now());

            $this->mockService(Schedule::class, fn(): \Crustum\Scheduling\Schedule => $schedule);

            $this->exec('schedule run');

            $this->assertExitSuccess();
            $this->assertFalse($ran);
            $this->assertCount(1, $captured);
            $this->assertSame(
                ScheduledTaskSkipReasonEnum::RanOnAnotherServer->value,
                $captured[0]->getData('reason')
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

            $this->mockService(Schedule::class, fn(): \Crustum\Scheduling\Schedule => $schedule);

            $this->exec('schedule run');

            $this->assertExitSuccess();
            $this->assertCount(1, $captured);
            $this->assertSame(
                ScheduledTaskSkipReasonEnum::ConditionNotMet->value,
                $captured[0]->getData('reason')
            );
        } finally {
            EventManager::instance()->off('Scheduling.ScheduledTaskSkipped', $listener);
        }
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

            $this->mockService(Schedule::class, fn(): \Crustum\Scheduling\Schedule => $schedule);

            $this->exec('schedule run');

            $this->assertExitSuccess();
            $this->assertCount(1, $captured);
            $this->assertSame(
                ScheduledTaskSkipReasonEnum::Paused->value,
                $captured[0]->getData('reason')
            );
        } finally {
            EventManager::instance()->off('Scheduling.ScheduledTaskSkipped', $listener);
            Schedule::resume();
        }
    }
}

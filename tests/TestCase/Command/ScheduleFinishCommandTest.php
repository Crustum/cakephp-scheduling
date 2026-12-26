<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Test\TestCase\Command;

use Cake\Console\CommandFactoryInterface;
use Cake\Console\CommandHiddenInterface;
use Cake\Console\TestSuite\ConsoleIntegrationTestTrait;
use Cake\Core\Configure;
use Cake\Event\EventManager;
use Cake\TestSuite\TestCase;
use Crustum\Scheduling\Command\ScheduleFinishCommand;
use Crustum\Scheduling\Schedule;
use TestApp\Application;

class ScheduleFinishCommandTest extends TestCase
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
        putenv('SCHEDULING_STARTED_AT');
    }

    protected function tearDown(): void
    {
        putenv('SCHEDULING_STARTED_AT');
        parent::tearDown();
    }

    public function testFinishCommandIsHidden(): void
    {
        $command = new ScheduleFinishCommand(new Schedule(), $this->createStub(CommandFactoryInterface::class));

        $this->assertInstanceOf(CommandHiddenInterface::class, $command);
    }

    public function testFinishExitCodeArgumentIsOptional(): void
    {
        $afterRan = false;
        $schedule = new Schedule();
        $event = $schedule->exec('php -v')->everyMinute();
        $event->then(function () use (&$afterRan): void {
            $afterRan = true;
        });

        $this->mockService(Schedule::class, fn(): Schedule => $schedule);

        $this->exec('schedule finish ' . $event->mutexName());

        $this->assertExitSuccess();
        $this->assertTrue($afterRan);
        $this->assertSame(0, $event->exitCode);
    }

    public function testFinishPropagatesRuntimeFromEnvironment(): void
    {
        putenv('SCHEDULING_STARTED_AT=' . (microtime(true) - 2));

        $captured = [];
        $listener = function ($finishedEvent) use (&$captured): void {
            $captured[] = $finishedEvent;
        };
        EventManager::instance()->on('Scheduling.ScheduledBackgroundTaskFinished', $listener);

        try {
            $schedule = new Schedule();
            $event = $schedule->exec('php -v')->everyMinute();

            $this->mockService(Schedule::class, fn(): Schedule => $schedule);

            $this->exec('schedule finish ' . $event->mutexName() . ' 3');

            $this->assertExitSuccess();
            $this->assertCount(1, $captured);
            $runtime = $captured[0]->getData('runtime');
            $this->assertIsFloat($runtime);
            $this->assertEqualsWithDelta(2.0, $runtime, 0.5);
            $this->assertSame(3, $event->exitCode);
        } finally {
            EventManager::instance()->off('Scheduling.ScheduledBackgroundTaskFinished', $listener);
        }
    }

    public function testFinishWithoutEnvironmentReportsNullRuntime(): void
    {
        $captured = [];
        $listener = function ($finishedEvent) use (&$captured): void {
            $captured[] = $finishedEvent;
        };
        EventManager::instance()->on('Scheduling.ScheduledBackgroundTaskFinished', $listener);

        try {
            $schedule = new Schedule();
            $event = $schedule->exec('php -v')->everyMinute();

            $this->mockService(Schedule::class, fn(): Schedule => $schedule);

            $this->exec('schedule finish ' . $event->mutexName() . ' 0');

            $this->assertExitSuccess();
            $this->assertCount(1, $captured);
            $this->assertNull($captured[0]->getData('runtime'));
        } finally {
            EventManager::instance()->off('Scheduling.ScheduledBackgroundTaskFinished', $listener);
        }
    }

    public function testFinishVerboseLineOnlyWhenMatched(): void
    {
        $schedule = new Schedule();
        $schedule->exec('php -v')->everyMinute();

        $this->mockService(Schedule::class, fn(): Schedule => $schedule);

        $this->exec('schedule finish no-such-mutex 0 --verbose');

        $this->assertExitSuccess();
        $this->assertOutputNotContains('Background task finished');
    }
}

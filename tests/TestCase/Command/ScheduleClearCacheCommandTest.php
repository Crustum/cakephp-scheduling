<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Test\TestCase\Command;

use Cake\Console\TestSuite\ConsoleIntegrationTestTrait;
use Cake\Core\Configure;
use Cake\TestSuite\TestCase;
use Crustum\Scheduling\Schedule;
use TestApp\Application;

class ScheduleClearCacheCommandTest extends TestCase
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

    public function testClearReleasesExistingMutex(): void
    {
        $schedule = new Schedule();
        $event = $schedule->command('test:command')->everyMinute()->withoutOverlapping();
        $this->mockService(Schedule::class, fn(): Schedule => $schedule);

        $this->assertTrue($event->mutex->create($event));
        $this->assertTrue($event->mutex->exists($event));

        $this->exec('schedule clear');

        $this->assertExitSuccess();
        $this->assertOutputContains('Deleting mutex for');
        $this->assertFalse($event->mutex->exists($event));
    }

    public function testClearWithNoMutexesReportsNoneFound(): void
    {
        $schedule = new Schedule();
        $schedule->command('test:command')->everyMinute()->withoutOverlapping();
        $this->mockService(Schedule::class, fn(): Schedule => $schedule);

        $this->exec('schedule clear');

        $this->assertExitSuccess();
        $this->assertOutputContains('No mutex files were found.');
    }
}

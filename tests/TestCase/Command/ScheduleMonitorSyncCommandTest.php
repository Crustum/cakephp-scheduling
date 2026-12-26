<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Test\TestCase\Command;

use Cake\Console\TestSuite\ConsoleIntegrationTestTrait;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\TestCase;
use Crustum\Scheduling\Schedule;
use TestApp\Application;

class ScheduleMonitorSyncCommandTest extends TestCase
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
    }

    public function testSyncCommandExecutesSuccessfully(): void
    {
        $schedule = new Schedule();
        $schedule->command('test:command')->everyMinute()->useMonitoring()->monitorName('test-command');
        $this->mockService(Schedule::class, fn(): Schedule => $schedule);

        $this->exec('schedule monitor sync');

        $this->assertExitSuccess();
        $this->assertOutputContains('Starting schedule sync...');
        $this->assertOutputContains('Successfully synced');
    }

    public function testSyncCommandCreatesTasks(): void
    {
        $schedule = new Schedule();
        $schedule->command('test:command')->everyMinute()->useMonitoring()->monitorName('test-command');
        $this->mockService(Schedule::class, fn(): Schedule => $schedule);

        $this->exec('schedule monitor sync');

        $this->assertExitSuccess();

        $table = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');
        $task = $table->find()->where(['name' => 'test-command'])->first();

        $this->assertNotNull($task);
    }

    public function testSyncCommandWithDryRun(): void
    {
        $taskName = 'test-dry-run-' . uniqid();
        $schedule = new Schedule();
        $schedule->command('test:command')->everyMinute()->useMonitoring()->monitorName($taskName);
        $this->mockService(Schedule::class, fn(): Schedule => $schedule);

        $this->exec('schedule monitor sync --dry-run');

        $this->assertExitSuccess();
        $this->assertOutputContains('DRY RUN');
        $this->assertOutputContains($taskName);

        $table = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');
        $task = $table->find()->where(['name' => $taskName])->first();
        $this->assertNull($task);
    }

    public function testSyncCommandWithKeepOldKeepsOldTasks(): void
    {
        $table = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');
        $oldTask = $table->newEntity([
            'name' => 'old-kept-task',
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
        ]);
        $table->saveOrFail($oldTask);

        $schedule = new Schedule();
        $schedule->command('test:command')->everyMinute()->useMonitoring()->monitorName('test-command');
        $this->mockService(Schedule::class, fn(): Schedule => $schedule);

        $this->exec('schedule monitor sync --keep-old');

        $this->assertExitSuccess();

        $keptTask = $table->find()->where(['name' => 'old-kept-task'])->first();
        $this->assertNotNull($keptTask);
    }

    public function testSyncCommandDeduplicatesByName(): void
    {
        $schedule = new Schedule();
        $schedule->command('test:command1')->everyMinute()->useMonitoring()->monitorName('dup-task');
        $schedule->command('test:command2')->hourly()->useMonitoring()->monitorName('dup-task');
        $this->mockService(Schedule::class, fn(): Schedule => $schedule);

        $this->exec('schedule monitor sync');

        $this->assertExitSuccess();
        $this->assertOutputContains('synced 1 tasks');

        $table = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');
        $tasks = $table->find()->where(['name' => 'dup-task'])->toArray();
        $this->assertCount(1, $tasks);
    }

    public function testSyncCommandUpdatesExistingTasks(): void
    {
        $table = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');
        $taskName = 'test-update-' . uniqid();
        $task = $table->newEntity([
            'name' => $taskName,
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
        ]);
        $table->saveOrFail($task);

        $schedule = new Schedule();
        $schedule->command('test:command')->daily()->useMonitoring()->monitorName($taskName);
        $this->mockService(Schedule::class, fn(): Schedule => $schedule);

        $this->exec('schedule monitor sync');

        $this->assertExitSuccess();

        $updatedTask = $table->find()->where(['name' => $taskName])->first();
        $this->assertNotNull($updatedTask);
        $this->assertEquals('0 0 * * *', $updatedTask->get('cron_expression'));
    }

    public function testSyncCommandRemovesOldTasks(): void
    {
        $table = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');
        $oldTask = $table->newEntity([
            'name' => 'old-task',
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
        ]);
        $table->saveOrFail($oldTask);

        $schedule = new Schedule();
        $schedule->command('test:command')->everyMinute()->useMonitoring()->monitorName('test-command');
        $this->mockService(Schedule::class, fn(): Schedule => $schedule);

        $this->exec('schedule monitor sync');

        $this->assertExitSuccess();

        $removedTask = $table->find()->where(['name' => 'old-task'])->first();
        $this->assertNull($removedTask);
    }
}

<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Test\TestCase\Command;

use Cake\Console\TestSuite\ConsoleIntegrationTestTrait;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\TestCase;
use Crustum\Scheduling\Schedule;
use TestApp\Application;

class ScheduleMonitorListCommandTest extends TestCase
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

    public function testListCommandWithNoTasks(): void
    {
        $this->exec('schedule monitor list');

        $this->assertExitSuccess();
        $this->assertOutputContains('No monitored tasks found');
    }

    public function testListCommandShowsTasks(): void
    {
        $table = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');
        $task = $table->newEntity([
            'name' => 'test-command-list',
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
        ]);
        $table->saveOrFail($task);

        $this->exec('schedule monitor list');

        $this->assertExitSuccess();
        $this->assertOutputContains('test-command-list');
        $this->assertOutputContains('Statistics:');
    }

    public function testListCommandWithJsonFormat(): void
    {
        $table = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');
        $task = $table->newEntity([
            'name' => 'test-command-json',
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
        ]);
        $table->saveOrFail($task);

        $this->exec('schedule monitor list --format=json');

        $this->assertExitSuccess();
        $output = $this->_out->output();
        $this->assertStringContainsString('test-command-json', $output);
    }

    public function testListCommandWithJsonFormatOutputsValidJson(): void
    {
        $table = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');
        $taskName = 'test-command-json-valid-' . uniqid();
        $task = $table->newEntity([
            'name' => $taskName,
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
        ]);
        $table->saveOrFail($task);

        $this->exec('schedule monitor list --format=json');

        $this->assertExitSuccess();
        $data = json_decode(trim($this->_out->output()), true);
        $this->assertIsArray($data);
        $names = array_column($data, 'name');
        $this->assertContains($taskName, $names);
        foreach ($data as $row) {
            if ($row['name'] === $taskName) {
                $this->assertNull($row['last_started']);
                $this->assertNull($row['last_finished']);
            }
        }
    }

    public function testListCommandWithJsonFormatEmptyOutputsEmptyArray(): void
    {
        $this->exec('schedule monitor list --format=json --type=nonexistent-type');

        $this->assertExitSuccess();
        $this->assertSame('[]', trim($this->_out->output()));
    }

    public function testListCommandFiltersByStatus(): void
    {
        $table = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');
        $failedTask = $table->newEntity([
            'name' => 'failed-task',
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
            'last_failed' => DateTime::now(),
        ]);
        $table->saveOrFail($failedTask);

        $this->exec('schedule monitor list --status=failed');

        $this->assertExitSuccess();
        $this->assertOutputContains('failed-task');
    }

    public function testListCommandFiltersByType(): void
    {
        $table = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');
        $commandTask = $table->newEntity([
            'name' => 'command-task',
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
        ]);
        $table->saveOrFail($commandTask);

        $execTask = $table->newEntity([
            'name' => 'exec-task',
            'type' => 'exec',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
        ]);
        $table->saveOrFail($execTask);

        $this->exec('schedule monitor list --type=cake_command');

        $this->assertExitSuccess();
        $this->assertOutputContains('command-task');
        $this->assertOutputNotContains('exec-task');
    }

    public function testListCommandFiltersByRecent(): void
    {
        $table = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');
        $recentTask = $table->newEntity([
            'name' => 'recent-task',
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
            'last_started' => DateTime::now(),
        ]);
        $table->saveOrFail($recentTask);

        $oldTask = $table->newEntity([
            'name' => 'old-task',
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
            'last_started' => DateTime::now()->subDays(2),
        ]);
        $table->saveOrFail($oldTask);

        $this->exec('schedule monitor list --recent=24');

        $this->assertExitSuccess();
        $this->assertOutputContains('recent-task');
    }

    public function testListRejectsInvalidRecentValues(): void
    {
        $this->exec('schedule monitor list --recent=abc');

        $this->assertExitError();
        $this->assertErrorContains('positive number of hours');

        $this->exec('schedule monitor list --recent=0');

        $this->assertExitError();
    }

    public function testListFiltersByUnknownStatus(): void
    {
        $table = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');
        $table->deleteAll(['id >' => 0]);

        $neverRan = $table->newEntity([
            'name' => 'never-ran-task',
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
        ]);
        $table->saveOrFail($neverRan);

        $completed = $table->newEntity([
            'name' => 'done-task',
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
            'last_finished' => DateTime::now(),
        ]);
        $table->saveOrFail($completed);

        $this->exec('schedule monitor list --status=unknown');

        $this->assertExitSuccess();
        $this->assertOutputContains('never-ran-task');
        $this->assertOutputNotContains('done-task');
    }

    public function testListStatisticsDescribeFilteredRows(): void
    {
        $table = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');
        $table->deleteAll(['id >' => 0]);

        $failed = $table->newEntity([
            'name' => 'only-failed',
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
            'last_failed' => DateTime::now(),
        ]);
        $table->saveOrFail($failed);

        $completed = $table->newEntity([
            'name' => 'only-completed',
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
            'last_finished' => DateTime::now(),
        ]);
        $table->saveOrFail($completed);

        $this->exec('schedule monitor list --status=failed');

        $this->assertExitSuccess();
        $this->assertOutputContains('only-failed');
        $this->assertOutputContains('Statistics: 1 total, 0 running, 1 failed, 0 completed, 0 overdue');
    }

    public function testListShowsLiveScheduleDiagnostics(): void
    {
        $table = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');
        $table->deleteAll(['id >' => 0]);

        $schedule = new Schedule();
        $schedule->command('report:send')->everyMinute()->useMonitoring()->monitorName('ready-report');
        $schedule->call(fn(): null => null)->everyMinute()->useMonitoring();
        $schedule->command('report:one')->everyMinute()->useMonitoring()->monitorName('dup-task');
        $schedule->command('report:two')->everyMinute()->useMonitoring()->monitorName('dup-task');

        $this->mockService(Schedule::class, fn(): Schedule => $schedule);

        $this->exec('schedule monitor list');

        $this->assertExitSuccess();
        $this->assertOutputContains('Tasks ready for monitoring');
        $this->assertOutputContains('ready-report');
        $this->assertOutputContains('Unnamed monitored tasks');
        $this->assertOutputContains('Duplicate monitored task names');
        $this->assertOutputContains('dup-task');
    }

    public function testListJsonIncludesNextRun(): void
    {
        $table = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');
        $taskName = 'next-run-' . uniqid();
        $task = $table->newEntity([
            'name' => $taskName,
            'type' => 'cake_command',
            'cron_expression' => '0 9 * * *',
            'timezone' => 'UTC',
            'grace_time_in_minutes' => 5,
        ]);
        $table->saveOrFail($task);

        $this->exec('schedule monitor list --format=json');

        $this->assertExitSuccess();
        $data = json_decode(trim($this->_out->output()), true);
        $this->assertIsArray($data);
        foreach ($data as $row) {
            if ($row['name'] === $taskName) {
                $this->assertNotNull($row['next_run']);

                return;
            }
        }
        $this->fail('Task row not found in JSON output');
    }
}

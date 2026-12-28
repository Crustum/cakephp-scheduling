<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Test\TestCase\Model\Table;

use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\TestCase;
use Crustum\Scheduling\Model\Entity\MonitoredScheduledTaskLogItem;
use Crustum\Scheduling\Model\Table\MonitoredScheduledTasksTable;

class MonitoredScheduledTasksTableTest extends TestCase
{
    protected MonitoredScheduledTasksTable $table;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setAppNamespace();

        $this->table = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');
        $this->table->deleteAll([]);

        $logTable = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTaskLogItems');
        $logTable->deleteAll([]);
    }

    public function testMarkAsStarting(): void
    {
        $task = $this->table->newEntity([
            'name' => 'test-mark-starting-' . uniqid(),
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
        ]);
        $this->table->saveOrFail($task);

        $taskName = $task->get('name');
        $result = $this->table->markAsStarting($taskName, ['memory' => 1024]);

        $this->assertTrue($result);

        $updatedTask = $this->table->getByName($taskName);
        $this->assertNotNull($updatedTask);
        $this->assertNotNull($updatedTask->get('last_started'));

        $logTable = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTaskLogItems');
        $logItem = $logTable->find()
            ->where([
                'monitored_scheduled_task_id' => $updatedTask->get('id'),
                'type' => MonitoredScheduledTaskLogItem::TYPE_STARTING,
            ])
            ->first();

        $this->assertNotNull($logItem);
    }

    public function testMarkAsFinished(): void
    {
        $task = $this->table->newEntity([
            'name' => 'test-mark-finished-' . uniqid(),
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
            'last_started' => DateTime::now(),
        ]);
        $this->table->saveOrFail($task);

        $taskName = $task->get('name');
        $result = $this->table->markAsFinished($taskName, [
            'runtime' => 1.5,
            'exit_code' => 0,
        ]);

        $this->assertTrue($result);

        $updatedTask = $this->table->getByName($taskName);
        $this->assertNotNull($updatedTask);
        $this->assertNotNull($updatedTask->get('last_finished'));
    }

    public function testMarkAsFailed(): void
    {
        $task = $this->table->newEntity([
            'name' => 'test-mark-failed-' . uniqid(),
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
            'last_started' => DateTime::now(),
        ]);
        $this->table->saveOrFail($task);

        $taskName = $task->get('name');
        $result = $this->table->markAsFailed($taskName, [
            'failure_message' => 'Test failure',
            'exit_code' => 1,
        ]);

        $this->assertTrue($result);

        $updatedTask = $this->table->getByName($taskName);
        $this->assertNotNull($updatedTask);
        $this->assertNotNull($updatedTask->get('last_failed'));
    }

    public function testMarkAsSkipped(): void
    {
        $task = $this->table->newEntity([
            'name' => 'test-mark-skipped-' . uniqid(),
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
        ]);
        $this->table->saveOrFail($task);

        $taskName = $task->get('name');
        $result = $this->table->markAsSkipped($taskName, [
            'skip_reason' => 'Filter condition not met',
        ]);

        $this->assertTrue($result);

        $updatedTask = $this->table->getByName($taskName);
        $this->assertNotNull($updatedTask);
        $this->assertNotNull($updatedTask->get('last_skipped'));
    }

    public function testFindRunning(): void
    {
        $runningTask = $this->table->newEntity([
            'name' => 'running-task-' . uniqid(),
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
            'last_started' => DateTime::now(),
        ]);
        $this->table->saveOrFail($runningTask);

        $completedTask = $this->table->newEntity([
            'name' => 'completed-task',
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
            'last_started' => DateTime::now()->subMinutes(10),
            'last_finished' => DateTime::now(),
        ]);
        $this->table->saveOrFail($completedTask);

        $query = $this->table->find();
        $runningQuery = $this->table->findRunning($query, []);
        $runningTasks = $runningQuery->toArray();

        $this->assertCount(1, $runningTasks);
        $this->assertEquals($runningTask->get('name'), $runningTasks[0]->get('name'));
    }

    public function testFindFailed(): void
    {
        $failedTask = $this->table->newEntity([
            'name' => 'failed-task-' . uniqid(),
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
            'last_failed' => DateTime::now(),
        ]);
        $this->table->saveOrFail($failedTask);

        $query = $this->table->find();
        $failedQuery = $this->table->findFailed($query, []);
        $failedTasks = $failedQuery->toArray();

        $this->assertCount(1, $failedTasks);
        $this->assertEquals($failedTask->get('name'), $failedTasks[0]->get('name'));
    }

    public function testFindCompleted(): void
    {
        $completedTask = $this->table->newEntity([
            'name' => 'completed-task-' . uniqid(),
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
            'last_finished' => DateTime::now(),
        ]);
        $this->table->saveOrFail($completedTask);

        $query = $this->table->find();
        $completedQuery = $this->table->findCompleted($query, []);
        $completedTasks = $completedQuery->toArray();

        $this->assertCount(1, $completedTasks);
        $this->assertEquals($completedTask->get('name'), $completedTasks[0]->get('name'));
    }

    public function testFindRunningAfterRestartAfterSuccess(): void
    {
        $task = $this->table->newEntity([
            'name' => 'restart-task-' . uniqid(),
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
            'last_started' => DateTime::now(),
            'last_finished' => DateTime::now()->subMinutes(10),
        ]);
        $this->table->saveOrFail($task);

        $runningTasks = $this->table->findRunning($this->table->find(), [])->toArray();

        $this->assertCount(1, $runningTasks);
        $this->assertEquals($task->get('name'), $runningTasks[0]->get('name'));
    }

    public function testFindCompletedAfterPreviousFailure(): void
    {
        $task = $this->table->newEntity([
            'name' => 'recovered-task-' . uniqid(),
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
            'last_failed' => DateTime::now()->subMinutes(20),
            'last_finished' => DateTime::now(),
        ]);
        $this->table->saveOrFail($task);

        $completedTasks = $this->table->findCompleted($this->table->find(), [])->toArray();

        $this->assertCount(1, $completedTasks);
        $this->assertEquals($task->get('name'), $completedTasks[0]->get('name'));
    }

    public function testFindFailedExcludesCurrentlyRunningRetry(): void
    {
        $task = $this->table->newEntity([
            'name' => 'retry-task-' . uniqid(),
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
            'last_started' => DateTime::now(),
            'last_finished' => DateTime::now()->subMinutes(30),
            'last_failed' => DateTime::now()->subMinutes(20),
        ]);
        $this->table->saveOrFail($task);

        $failedTasks = $this->table->findFailed($this->table->find(), [])->toArray();

        $this->assertCount(0, $failedTasks);
    }

    public function testFindOverdue(): void
    {
        $overdueTask = $this->table->newEntity([
            'name' => 'overdue-task-' . uniqid(),
            'type' => 'cake_command',
            'cron_expression' => '0 * * * *',
            'grace_time_in_minutes' => 5,
            'last_finished' => DateTime::now()->subHours(2),
        ]);
        $this->table->saveOrFail($overdueTask);

        $overdueTasks = $this->table->findOverdue($this->table->find(), [])->toArray();

        $this->assertCount(1, $overdueTasks);
        $this->assertEquals($overdueTask->get('name'), $overdueTasks[0]->get('name'));
    }

    public function testFindOverdueNotOverdueWithinGrace(): void
    {
        $task = $this->table->newEntity([
            'name' => 'not-overdue-' . uniqid(),
            'type' => 'cake_command',
            'cron_expression' => '0 0 * * *',
            'grace_time_in_minutes' => 5,
            'last_finished' => DateTime::now()->subMinutes(10),
        ]);
        $this->table->saveOrFail($task);

        $overdueTasks = $this->table->findOverdue($this->table->find(), [])->toArray();

        $this->assertCount(0, $overdueTasks);
    }

    public function testFindOverdueUsesPerTaskGraceTime(): void
    {
        $longGraceTask = $this->table->newEntity([
            'name' => 'long-grace-' . uniqid(),
            'type' => 'cake_command',
            'cron_expression' => '0 * * * *',
            'grace_time_in_minutes' => 180,
            'last_finished' => DateTime::now()->subHours(2),
        ]);
        $this->table->saveOrFail($longGraceTask);

        $shortGraceTask = $this->table->newEntity([
            'name' => 'short-grace-' . uniqid(),
            'type' => 'cake_command',
            'cron_expression' => '0 * * * *',
            'grace_time_in_minutes' => 5,
            'last_finished' => DateTime::now()->subHours(2),
        ]);
        $this->table->saveOrFail($shortGraceTask);

        $overdueTasks = $this->table->findOverdue($this->table->find(), [])->toArray();

        $this->assertCount(1, $overdueTasks);
        $this->assertEquals($shortGraceTask->get('name'), $overdueTasks[0]->get('name'));
    }

    public function testFindOverdueGraceOptionOverridesPerTaskGrace(): void
    {
        $task = $this->table->newEntity([
            'name' => 'override-grace-' . uniqid(),
            'type' => 'cake_command',
            'cron_expression' => '0 * * * *',
            'grace_time_in_minutes' => 5,
            'last_finished' => DateTime::now()->subHours(2),
        ]);
        $this->table->saveOrFail($task);

        $overdueTasks = $this->table->findOverdue($this->table->find(), ['grace_time_minutes' => 180])->toArray();

        $this->assertCount(0, $overdueTasks);
    }

    public function testGetStatistics(): void
    {
        $task1 = $this->table->newEntity([
            'name' => 'task1-' . uniqid(),
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
            'last_started' => DateTime::now(),
        ]);
        $this->table->saveOrFail($task1);

        $task2 = $this->table->newEntity([
            'name' => 'task2-' . uniqid(),
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
            'last_failed' => DateTime::now(),
        ]);
        $this->table->saveOrFail($task2);

        $stats = $this->table->getStatistics();

        $this->assertArrayHasKey('total', $stats);
        $this->assertArrayHasKey('running', $stats);
        $this->assertArrayHasKey('failed', $stats);
        $this->assertArrayHasKey('completed', $stats);
        $this->assertArrayHasKey('overdue', $stats);
    }

    public function testGetByName(): void
    {
        $taskName = 'test-get-by-name-' . uniqid();
        $task = $this->table->newEntity([
            'name' => $taskName,
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
        ]);
        $this->table->saveOrFail($task);

        $found = $this->table->getByName($taskName);

        $this->assertNotNull($found);
        $this->assertEquals($taskName, $found->get('name'));
    }
}

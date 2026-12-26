<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Test\TestCase\Command;

use Cake\Console\TestSuite\ConsoleIntegrationTestTrait;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\TestCase;
use TestApp\Application;

class ScheduleMonitorPruneCommandTest extends TestCase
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

    public function testPruneUsesConfigDefaultDays(): void
    {
        $taskId = $this->createTask();
        $oldId = $this->createLogItem($taskId, DateTime::now()->subDays(31));
        $recentId = $this->createLogItem($taskId, DateTime::now()->subDays(10));

        $this->exec('schedule monitor prune');

        $this->assertExitSuccess();
        $this->assertOutputContains('older than 30 days');

        $logTable = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTaskLogItems');
        $this->assertNull($logTable->find()->where(['id' => $oldId])->first());
        $this->assertNotNull($logTable->find()->where(['id' => $recentId])->first());
    }

    public function testPruneRejectsNegativeDays(): void
    {
        $this->exec('schedule monitor prune --days=-5');

        $this->assertExitError();
    }

    public function testPruneRejectsNonNumericDays(): void
    {
        $this->exec('schedule monitor prune --days=abc');

        $this->assertExitError();
    }

    protected function createTask(): int
    {
        $table = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');
        $task = $table->newEntity([
            'name' => 'test-prune-' . uniqid(),
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
        ]);
        $table->saveOrFail($task);

        return (int)$task->get('id');
    }

    protected function createLogItem(int $taskId, DateTime $created): int
    {
        $logTable = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTaskLogItems');
        $item = $logTable->newEntity([
            'monitored_scheduled_task_id' => $taskId,
            'type' => 'finished',
            'meta' => [],
        ]);
        $logTable->saveOrFail($item);
        $logTable->updateAll(['created' => $created], ['id' => $item->get('id')]);

        return (int)$item->get('id');
    }
}

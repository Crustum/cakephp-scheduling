<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Test\TestCase\Command;

use Cake\Console\TestSuite\ConsoleIntegrationTestTrait;
use Cake\Core\Configure;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\TestCase;
use Crustum\Scheduling\Model\Entity\MonitoredScheduledTask;
use Crustum\Scheduling\Model\Entity\MonitoredScheduledTaskLogItem;
use Crustum\Scheduling\Schedule;
use TestApp\Application;

class ScheduleRunMonitorSeamTest extends TestCase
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

    public function testRunRecordsMonitoredSuccessEndToEnd(): void
    {
        $taskName = 'seam-success-' . uniqid();
        $schedule = new Schedule();
        $schedule->call(fn(): bool => true)->everyMinute()->useMonitoring()->monitorName($taskName);

        $this->mockService(Schedule::class, fn(): Schedule => $schedule);
        $this->exec('schedule run');

        $this->assertExitSuccess();

        $task = $this->taskByName($taskName);
        $this->assertNotNull($task);
        $this->assertNotNull($task->get('last_started'));
        $this->assertNotNull($task->get('last_finished'));
        $this->assertNull($task->get('last_failed'));

        $types = $this->logTypes((int)$task->get('id'));
        $this->assertSame(['starting', 'finished'], $types);
    }

    public function testRunRecordsMonitoredFailureEndToEnd(): void
    {
        $taskName = 'seam-failure-' . uniqid();
        $schedule = new Schedule();
        $schedule->call(fn(): bool => false)->everyMinute()->useMonitoring()->monitorName($taskName);

        $this->mockService(Schedule::class, fn(): Schedule => $schedule);
        $this->exec('schedule run');

        $this->assertExitSuccess();

        $task = $this->taskByName($taskName);
        $this->assertNotNull($task);
        $this->assertNotNull($task->get('last_failed'));
        $this->assertNull($task->get('last_finished'));

        $types = $this->logTypes((int)$task->get('id'));
        $this->assertSame(['starting', 'failed'], $types);

        $logItem = $this->latestLogItem((int)$task->get('id'));
        $this->assertNotNull($logItem);
        $this->assertSame(1, $logItem->get('meta')['exit_code']);
    }

    public function testBackgroundFailureIsRecordedAtFinishEndToEnd(): void
    {
        $taskName = 'seam-background-' . uniqid();
        $schedule = new Schedule();
        $event = $schedule->exec($this->exitCommand(3))
            ->everyMinute()
            ->runInBackground()
            ->useMonitoring()
            ->monitorName($taskName);

        $this->mockService(Schedule::class, fn(): Schedule => $schedule);
        $this->exec('schedule run');
        $this->assertExitSuccess();

        $task = $this->taskByName($taskName);
        $this->assertNotNull($task);
        $this->assertNotNull($task->get('last_started'));
        $this->assertNull($task->get('last_finished'));
        $this->assertNull($task->get('last_failed'));

        $this->exec('schedule finish ' . $event->mutexName() . ' 3');
        $this->assertExitSuccess();

        $task = $this->taskByName($taskName);
        $this->assertNotNull($task);
        $this->assertNotNull($task->get('last_failed'));
        $this->assertNull($task->get('last_finished'));

        $logItem = $this->latestLogItem((int)$task->get('id'));
        $this->assertNotNull($logItem);
        $this->assertSame('failed', $logItem->get('type'));
        $this->assertSame(3, $logItem->get('meta')['exit_code']);
    }

    public function testUnmonitoredTaskLeavesNoMonitoredRows(): void
    {
        $taskName = 'seam-unmonitored-' . uniqid();
        $schedule = new Schedule();
        $schedule->call(fn(): bool => true)->everyMinute()->monitorName($taskName);

        $this->mockService(Schedule::class, fn(): Schedule => $schedule);
        $this->exec('schedule run');

        $this->assertExitSuccess();
        $this->assertNull($this->taskByName($taskName));
    }

    protected function taskByName(string $name): ?MonitoredScheduledTask
    {
        /** @var \Crustum\Scheduling\Model\Table\MonitoredScheduledTasksTable $table */
        $table = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');

        return $table->getByName($name);
    }

    /**
     * @return array<int, string>
     */
    protected function logTypes(int $taskId): array
    {
        $logTable = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTaskLogItems');

        return $logTable->find()
            ->where(['monitored_scheduled_task_id' => $taskId])
            ->orderBy(['id' => 'ASC'])
            ->all()
            ->extract('type')
            ->toArray();
    }

    protected function latestLogItem(int $taskId): ?MonitoredScheduledTaskLogItem
    {
        $logTable = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTaskLogItems');

        return $logTable->find()
            ->where(['monitored_scheduled_task_id' => $taskId])
            ->orderByDesc('id')
            ->first();
    }

    private function exitCommand(int $code): string
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            return PHP_BINARY . ' -r "exit(' . $code . ');"';
        }

        return PHP_BINARY . " -r 'exit($code);'";
    }
}

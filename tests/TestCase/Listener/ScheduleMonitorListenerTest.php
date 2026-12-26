<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Test\TestCase\Listener;

use Cake\Event\EventManager;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\TestCase;
use Crustum\Scheduling\Command\BaseSchedulerCommand;
use Crustum\Scheduling\Event;
use Crustum\Scheduling\Event\ScheduledBackgroundTaskFinished;
use Crustum\Scheduling\Event\ScheduledTaskFailed;
use Crustum\Scheduling\Event\ScheduledTaskFinished;
use Crustum\Scheduling\Event\ScheduledTaskSkipped;
use Crustum\Scheduling\Event\ScheduledTaskStarting;
use Crustum\Scheduling\EventMutexInterface;
use Crustum\Scheduling\Listener\ScheduleMonitorListener;
use Crustum\Scheduling\SchedulingMonitor;
use Exception;

class ScheduleMonitorListenerTest extends TestCase
{
    protected ScheduleMonitorListener $listener;

    protected EventManager $eventManager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setAppNamespace();

        $this->listener = new ScheduleMonitorListener();
        $this->eventManager = EventManager::instance();
        $this->eventManager->on($this->listener);
    }

    protected function tearDown(): void
    {
        $this->eventManager->off($this->listener);
        parent::tearDown();
    }

    public function testBeforeTaskCreatesLogItem(): void
    {
        $table = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');
        $taskName = 'test-before-task-' . uniqid();
        $task = $table->newEntity([
            'name' => $taskName,
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
        ]);
        $table->saveOrFail($task);

        $mutex = $this->createStub(EventMutexInterface::class);
        $scheduledEvent = new Event($mutex, 'test:command');
        $scheduledEvent->useMonitoring()->monitorName($taskName);

        $command = $this->createStub(BaseSchedulerCommand::class);
        $event = new ScheduledTaskStarting($command, $scheduledEvent);

        $this->eventManager->dispatch($event);

        $updatedTask = $table->getByName($taskName);
        $this->assertNotNull($updatedTask);
        $this->assertNotNull($updatedTask->get('last_started'));

        $logTable = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTaskLogItems');
        $logItems = $logTable->find()
            ->where(['monitored_scheduled_task_id' => $updatedTask->get('id')])
            ->toArray();

        $this->assertNotEmpty($logItems);
    }

    public function testAfterTaskMarksAsFinished(): void
    {
        $table = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');
        $taskName = 'test-after-task-' . uniqid();
        $task = $table->newEntity([
            'name' => $taskName,
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
            'last_started' => DateTime::now(),
        ]);
        $table->saveOrFail($task);

        $mutex = $this->createStub(EventMutexInterface::class);
        $scheduledEvent = new Event($mutex, 'test:command');
        $scheduledEvent->useMonitoring()->monitorName($taskName);

        $command = $this->createStub(BaseSchedulerCommand::class);
        $event = new ScheduledTaskFinished($command, $scheduledEvent, 1.5);

        $this->eventManager->dispatch($event);

        $updatedTask = $table->getByName($taskName);
        $this->assertNotNull($updatedTask);
        $this->assertNotNull($updatedTask->get('last_finished'));
    }

    public function testNonZeroExitIsRecordedOnceAsFailed(): void
    {
        $table = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');
        $taskName = 'test-exit-code-' . uniqid();
        $task = $table->newEntity([
            'name' => $taskName,
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
            'last_started' => DateTime::now(),
        ]);
        $table->saveOrFail($task);

        $mutex = $this->createStub(EventMutexInterface::class);
        $scheduledEvent = new Event($mutex, 'test:command');
        $scheduledEvent->useMonitoring()->monitorName($taskName);
        $scheduledEvent->exitCode = 7;

        $command = $this->createStub(BaseSchedulerCommand::class);
        $this->eventManager->dispatch(new ScheduledTaskFinished($command, $scheduledEvent, 1.5));
        $this->eventManager->dispatch(
            new ScheduledTaskFailed($command, $scheduledEvent, new Exception('failed', 7), 1.5),
        );

        $updatedTask = $table->getByName($taskName);
        $this->assertNotNull($updatedTask);
        $this->assertNotNull($updatedTask->get('last_failed'));
        $this->assertNull($updatedTask->get('last_finished'));

        $logTable = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTaskLogItems');
        $logItems = $logTable->find()
            ->where(['monitored_scheduled_task_id' => $task->get('id')])
            ->toArray();

        $this->assertCount(1, $logItems);
        $this->assertSame('failed', $logItems[0]->get('type'));
        $meta = $logItems[0]->get('meta');
        $this->assertSame(7, $meta['exit_code']);
    }

    public function testTaskFailedRecordsTaskExitCode(): void
    {
        $table = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');
        $taskName = 'test-failed-exit-' . uniqid();
        $task = $table->newEntity([
            'name' => $taskName,
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
            'last_started' => DateTime::now(),
        ]);
        $table->saveOrFail($task);

        $mutex = $this->createStub(EventMutexInterface::class);
        $scheduledEvent = new Event($mutex, 'test:command');
        $scheduledEvent->useMonitoring()->monitorName($taskName);
        $scheduledEvent->exitCode = 3;

        $command = $this->createStub(BaseSchedulerCommand::class);
        $event = new ScheduledTaskFailed($command, $scheduledEvent, new Exception('Test failure'));

        $this->eventManager->dispatch($event);

        $logTable = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTaskLogItems');
        $logItem = $logTable->find()
            ->where(['monitored_scheduled_task_id' => $task->get('id')])
            ->orderByDesc('created')
            ->first();

        $this->assertNotNull($logItem);
        $meta = $logItem->get('meta');
        $this->assertSame(3, $meta['exit_code']);
    }

    public function testTaskFailedMarksAsFailed(): void
    {
        $table = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');
        $taskName = 'test-failed-task-' . uniqid();
        $task = $table->newEntity([
            'name' => $taskName,
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
            'last_started' => DateTime::now(),
        ]);
        $table->saveOrFail($task);

        $mutex = $this->createStub(EventMutexInterface::class);
        $scheduledEvent = new Event($mutex, 'test:command');
        $scheduledEvent->useMonitoring()->monitorName($taskName);

        $command = $this->createStub(BaseSchedulerCommand::class);
        $exception = new Exception('Test failure');
        $event = new ScheduledTaskFailed($command, $scheduledEvent, $exception);

        $this->eventManager->dispatch($event);

        $updatedTask = $table->getByName($taskName);
        $this->assertNotNull($updatedTask);
        $this->assertNotNull($updatedTask->get('last_failed'));
    }

    public function testTaskSkippedMarksAsSkipped(): void
    {
        $table = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');
        $taskName = 'test-skipped-task-' . uniqid();
        $task = $table->newEntity([
            'name' => $taskName,
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
        ]);
        $table->saveOrFail($task);

        $mutex = $this->createStub(EventMutexInterface::class);
        $scheduledEvent = new Event($mutex, 'test:command');
        $scheduledEvent->useMonitoring()->monitorName($taskName);

        $event = new ScheduledTaskSkipped($scheduledEvent);

        $this->eventManager->dispatch($event);

        $updatedTask = $table->getByName($taskName);
        $this->assertNotNull($updatedTask);
        $this->assertNotNull($updatedTask->get('last_skipped'));
    }

    public function testBeforeTaskSkipsNonMonitoredTasks(): void
    {
        $table = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');

        $mutex = $this->createStub(EventMutexInterface::class);
        $commandString = 'test-non-monitored-' . uniqid();
        $scheduledEvent = new Event($mutex, $commandString);
        $scheduledEvent->disableMonitoring();

        $command = $this->createStub(BaseSchedulerCommand::class);
        $event = new ScheduledTaskStarting($command, $scheduledEvent);

        $this->eventManager->dispatch($event);

        $taskName = SchedulingMonitor::generateNameFromCommand($commandString);
        $task = $table->find()->where(['name' => $taskName])->first();
        $this->assertNull($task);
    }

    public function testAfterTaskStoresOutputWhenEnabled(): void
    {
        $table = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');
        $taskName = 'test-output-task-' . uniqid();
        $task = $table->newEntity([
            'name' => $taskName,
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
            'last_started' => DateTime::now(),
        ]);
        $table->saveOrFail($task);

        $outputFile = TMP . 'test_output_' . uniqid() . '.txt';
        file_put_contents($outputFile, 'Test output content');

        $mutex = $this->createStub(EventMutexInterface::class);
        $scheduledEvent = new Event($mutex, 'test:command');
        $scheduledEvent->useMonitoring()->monitorName($taskName);
        $scheduledEvent->storeOutputInDb();
        $scheduledEvent->output = $outputFile;

        $command = $this->createStub(BaseSchedulerCommand::class);
        $event = new ScheduledTaskFinished($command, $scheduledEvent, 1.5);

        $this->eventManager->dispatch($event);

        $logTable = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTaskLogItems');
        $logItem = $logTable->find()
            ->where(['monitored_scheduled_task_id' => $task->get('id')])
            ->orderByDesc('created')
            ->first();

        $this->assertNotNull($logItem);
        $meta = $logItem->get('meta');
        $this->assertArrayHasKey('output', $meta);
        $this->assertEquals('Test output content', $meta['output']);

        unlink($outputFile);
    }

    public function testAfterTaskDoesNotStoreOutputWhenDisabled(): void
    {
        $table = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');
        $taskName = 'test-no-output-task-' . uniqid();
        $task = $table->newEntity([
            'name' => $taskName,
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
            'last_started' => DateTime::now(),
        ]);
        $table->saveOrFail($task);

        $outputFile = TMP . 'test_output_' . uniqid() . '.txt';
        file_put_contents($outputFile, 'Test output content');

        $mutex = $this->createStub(EventMutexInterface::class);
        $scheduledEvent = new Event($mutex, 'test:command');
        $scheduledEvent->useMonitoring()->monitorName($taskName);
        $scheduledEvent->output = $outputFile;

        $command = $this->createStub(BaseSchedulerCommand::class);
        $event = new ScheduledTaskFinished($command, $scheduledEvent, 1.5);

        $this->eventManager->dispatch($event);

        $logTable = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTaskLogItems');
        $logItem = $logTable->find()
            ->where(['monitored_scheduled_task_id' => $task->get('id')])
            ->orderByDesc('created')
            ->first();

        $this->assertNotNull($logItem);
        $meta = $logItem->get('meta');
        $this->assertArrayNotHasKey('output', $meta);

        unlink($outputFile);
    }

    public function testForegroundFinishedForBackgroundTaskIsIgnored(): void
    {
        $table = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');
        $taskName = 'test-bg-launch-' . uniqid();
        $task = $table->newEntity([
            'name' => $taskName,
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
        ]);
        $table->saveOrFail($task);

        $mutex = $this->createStub(EventMutexInterface::class);
        $scheduledEvent = new Event($mutex, 'test:command');
        $scheduledEvent->useMonitoring()->monitorName($taskName);
        $scheduledEvent->runInBackground = true;

        $command = $this->createStub(BaseSchedulerCommand::class);
        $this->eventManager->dispatch(new ScheduledTaskFinished($command, $scheduledEvent, 1.5));

        $updatedTask = $table->getByName($taskName);
        $this->assertNotNull($updatedTask);
        $this->assertNull($updatedTask->get('last_finished'));
    }

    public function testBackgroundTaskFinishedMarksFailedWithRealExitCode(): void
    {
        $table = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');
        $taskName = 'test-bg-failed-' . uniqid();
        $task = $table->newEntity([
            'name' => $taskName,
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
        ]);
        $table->saveOrFail($task);

        $mutex = $this->createStub(EventMutexInterface::class);
        $scheduledEvent = new Event($mutex, 'test:command');
        $scheduledEvent->useMonitoring()->monitorName($taskName);
        $scheduledEvent->runInBackground = true;
        $scheduledEvent->exitCode = 7;

        $command = $this->createStub(BaseSchedulerCommand::class);
        $this->eventManager->dispatch(new ScheduledBackgroundTaskFinished($command, $scheduledEvent, 2.5));

        $updatedTask = $table->getByName($taskName);
        $this->assertNotNull($updatedTask);
        $this->assertNotNull($updatedTask->get('last_failed'));
        $this->assertNull($updatedTask->get('last_finished'));

        $logTable = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTaskLogItems');
        $logItem = $logTable->find()
            ->where(['monitored_scheduled_task_id' => $task->get('id')])
            ->orderByDesc('created')
            ->first();

        $this->assertNotNull($logItem);
        $meta = $logItem->get('meta');
        $this->assertSame(7, $meta['exit_code']);
        $this->assertEquals(2500.0, $meta['runtime']);
    }

    public function testOverlappingFinishedMarksSkipped(): void
    {
        $table = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');
        $taskName = 'test-overlap-finish-' . uniqid();
        $task = $table->newEntity([
            'name' => $taskName,
            'type' => 'cake_command',
            'cron_expression' => '* * * * *',
            'grace_time_in_minutes' => 5,
        ]);
        $table->saveOrFail($task);

        $mutex = $this->createStub(EventMutexInterface::class);
        $scheduledEvent = new Event($mutex, 'test:command');
        $scheduledEvent->useMonitoring()->monitorName($taskName);
        $scheduledEvent->skippedBecauseOverlapping = true;

        $command = $this->createStub(BaseSchedulerCommand::class);
        $this->eventManager->dispatch(new ScheduledTaskFinished($command, $scheduledEvent, 1.5));

        $updatedTask = $table->getByName($taskName);
        $this->assertNotNull($updatedTask);
        $this->assertNotNull($updatedTask->get('last_skipped'));
        $this->assertNull($updatedTask->get('last_finished'));
    }
}

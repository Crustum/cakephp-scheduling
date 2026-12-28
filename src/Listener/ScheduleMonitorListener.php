<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Listener;

use Cake\Event\EventInterface;
use Cake\Event\EventListenerInterface;
use Cake\ORM\TableRegistry;
use Crustum\Scheduling\Event;
use Crustum\Scheduling\SchedulingMonitor;
use LogicException;

/**
 * Schedule Monitor Listener
 *
 * Listens to scheduling events and tracks task lifecycle for monitoring.
 */
class ScheduleMonitorListener implements EventListenerInterface
{
    /**
     * Return a list of events this listener implements.
     *
     * @return array<string, mixed>
     */
    public function implementedEvents(): array
    {
        return [
            'Scheduling.ScheduledTaskStarting' => 'beforeTask',
            'Scheduling.ScheduledTaskFinished' => 'afterTask',
            'Scheduling.ScheduledTaskFailed' => 'taskFailed',
            'Scheduling.ScheduledTaskSkipped' => 'taskSkipped',
            'Scheduling.ScheduledBackgroundTaskFinished' => 'backgroundTaskFinished',
        ];
    }

    /**
     * Handle task start event.
     *
     * @param \Cake\Event\EventInterface $event The event
     * @return void
     */
    public function beforeTask(EventInterface $event): void
    {
        $task = $event->getData('event');

        if (!$task->shouldMonitor()) {
            return;
        }

        $taskName = $this->getTaskName($task);

        if ($taskName) {
            /** @var \Crustum\Scheduling\Model\Table\MonitoredScheduledTasksTable $MonitoredTasks */
            $MonitoredTasks = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');
            $MonitoredTasks->markAsStarting($taskName, [
                'memory' => memory_get_usage(true),
            ]);
        }
    }

    /**
     * Handle task completion event.
     *
     * @param \Cake\Event\EventInterface $event The event
     * @return void
     */
    public function afterTask(EventInterface $event): void
    {
        $task = $event->getData('event');

        if (!$task->shouldMonitor()) {
            return;
        }

        if ($task->runInBackground) {
            return;
        }

        if (($task->exitCode ?? 0) !== 0) {
            return;
        }

        $taskName = $this->getTaskName($task);

        if (!$taskName) {
            return;
        }

        /** @var \Crustum\Scheduling\Model\Table\MonitoredScheduledTasksTable $MonitoredTasks */
        $MonitoredTasks = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');

        if ($task->skippedBecauseOverlapping) {
            $MonitoredTasks->markAsSkipped($taskName, [
                'skip_reason' => 'overlapping',
            ]);

            return;
        }

        $runtime = $event->getData('runtime') ?? 0;

        $MonitoredTasks->markAsFinished($taskName, $this->finishedMeta($task, (float)$runtime));
    }

    /**
     * Handle background task completion event.
     *
     * Background tasks are recorded here, at actual completion, rather
     * than when the foreground launch-time finished event fires.
     *
     * @param \Cake\Event\EventInterface $event The event
     * @return void
     */
    public function backgroundTaskFinished(EventInterface $event): void
    {
        $task = $event->getData('event');

        if (!$task->shouldMonitor()) {
            return;
        }

        $taskName = $this->getTaskName($task);

        if (!$taskName) {
            return;
        }

        /** @var \Crustum\Scheduling\Model\Table\MonitoredScheduledTasksTable $MonitoredTasks */
        $MonitoredTasks = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');

        $runtimeSeconds = $event->getData('runtime');
        $runtimeMs = is_numeric($runtimeSeconds) ? round((float)$runtimeSeconds * 1000.0, 2) : 0.0;
        $exitCode = $task->exitCode ?? 0;
        $meta = $this->finishedMeta($task, $runtimeMs);

        if ($exitCode !== 0) {
            $meta['failure_message'] = sprintf('Background task failed with exit code [%d].', $exitCode);
            $MonitoredTasks->markAsFailed($taskName, $meta);

            return;
        }

        $MonitoredTasks->markAsFinished($taskName, $meta);
    }

    /**
     * Build the metadata recorded for a finished task.
     *
     * @param \Crustum\Scheduling\Event $task The scheduled task
     * @param float $runtimeMs The runtime in milliseconds
     * @return array<string, mixed> The metadata
     */
    protected function finishedMeta(Event $task, float $runtimeMs): array
    {
        $meta = [
            'runtime' => $runtimeMs,
            'exit_code' => $task->exitCode ?? 0,
            'memory' => memory_get_usage(true),
        ];

        if ($task->shouldStoreOutputInDb()) {
            $output = $this->getTaskOutput($task);
            if ($output !== null) {
                $meta['output'] = $output;
            }
        }

        return $meta;
    }

    /**
     * Handle task failure event.
     *
     * @param \Cake\Event\EventInterface $event The event
     * @return void
     */
    public function taskFailed(EventInterface $event): void
    {
        $task = $event->getData('event');

        if (!$task->shouldMonitor()) {
            return;
        }

        $taskName = $this->getTaskName($task);

        if ($taskName) {
            $exception = $event->getData('exception');
            /** @var \Crustum\Scheduling\Model\Table\MonitoredScheduledTasksTable $MonitoredTasks */
            $MonitoredTasks = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');

            $exitCode = $task->exitCode ?? null;
            if (!$exitCode) {
                $exitCode = $exception ? (int)$exception->getCode() : 0;
            }
            if (!$exitCode) {
                $exitCode = 1;
            }

            $meta = [
                'failure_message' => $exception ? $exception->getMessage() : 'Unknown error',
                'exit_code' => $exitCode,
                'runtime' => $event->getData('runtime') ?? 0,
                'memory' => memory_get_usage(true),
            ];

            if ($task->shouldStoreOutputInDb()) {
                $output = $this->getTaskOutput($task);
                if ($output !== null) {
                    $meta['output'] = $output;
                }
            }

            $MonitoredTasks->markAsFailed($taskName, $meta);
        }
    }

    /**
     * Handle task skip event.
     *
     * @param \Cake\Event\EventInterface $event The event
     * @return void
     */
    public function taskSkipped(EventInterface $event): void
    {
        $task = $event->getData('event');

        if (!$task->shouldMonitor()) {
            return;
        }

        $taskName = $this->getTaskName($task);

        if ($taskName) {
            $reason = $event->getData('reason') ?? 'Unknown';
            /** @var \Crustum\Scheduling\Model\Table\MonitoredScheduledTasksTable $MonitoredTasks */
            $MonitoredTasks = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');
            $MonitoredTasks->markAsSkipped($taskName, [
                'skip_reason' => $reason,
            ]);
        }
    }

    /**
     * Get the task name for monitoring.
     *
     * @param mixed $task The task object
     * @return string|null
     */
    protected function getTaskName(mixed $task): ?string
    {
        if (!$task) {
            return null;
        }

        $command = null;
        if (is_object($task) && method_exists($task, 'getCommand')) {
            try {
                $command = $task->getCommand();
            } catch (LogicException) {
                $command = null;
            }
        }

        return SchedulingMonitor::generateEventName($task, $command);
    }

    /**
     * Get the task output for storage.
     *
     * @param \Crustum\Scheduling\Event $task The scheduled task
     * @return string|null
     */
    private function getTaskOutput(Event $task): ?string
    {
        if ($task->output === $task->getDefaultOutput()) {
            return null;
        }

        if (empty($task->output) || !is_file($task->output)) {
            return null;
        }

        $output = file_get_contents($task->output);

        return $output ?: null;
    }
}

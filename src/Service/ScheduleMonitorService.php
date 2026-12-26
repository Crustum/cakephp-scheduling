<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Service;

use Cake\Core\Configure;
use Cake\ORM\TableRegistry;
use Crustum\Scheduling\Event;
use Crustum\Scheduling\Model\Table\MonitoredScheduledTasksTable;
use Crustum\Scheduling\Schedule;
use Crustum\Scheduling\SchedulingMonitor;
use DateTimeZone;
use Exception;
use LogicException;

/**
 * Schedule Monitor Service
 *
 * Handles synchronization of scheduled tasks with the monitoring database.
 */
class ScheduleMonitorService
{
    /**
     * The schedule instance.
     *
     * @var \Crustum\Scheduling\Schedule
     */
    protected Schedule $schedule;

    /**
     * Constructor.
     *
     * @param \Crustum\Scheduling\Schedule $schedule The schedule instance
     */
    public function __construct(Schedule $schedule)
    {
        $this->schedule = $schedule;
    }

    /**
     * Sync monitored tasks with the database.
     *
     * @param bool $keepOld Whether to keep monitored tasks that are no longer in the schedule
     * @return array<string, mixed> Sync results
     */
    public function syncMonitoredTasks(bool $keepOld = false): array
    {
        /** @var \Crustum\Scheduling\Model\Table\MonitoredScheduledTasksTable $monitoredTasksTable */
        $monitoredTasksTable = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');

        [$taskDataByName, $duplicates] = $this->collectTaskData();

        $createdCount = 0;
        $updatedCount = 0;

        foreach ($taskDataByName as $taskData) {
            $existingTask = $monitoredTasksTable->find()
                ->where(['name' => $taskData['name']])
                ->first();

            if ($existingTask) {
                $monitoredTasksTable->patchEntity($existingTask, $taskData);
                $monitoredTasksTable->saveOrFail($existingTask);
                $updatedCount++;
            } else {
                $newTask = $monitoredTasksTable->newEntity($taskData);
                $monitoredTasksTable->saveOrFail($newTask);
                $createdCount++;
            }
        }

        $removedCount = 0;
        if (!$keepOld) {
            $oldTasks = $this->findStaleTasks($monitoredTasksTable, array_keys($taskDataByName));

            foreach ($oldTasks as $oldTask) {
                if ($monitoredTasksTable->delete($oldTask)) {
                    $removedCount++;
                }
            }
        }

        return [
            'synced' => count($taskDataByName),
            'created' => $createdCount,
            'updated' => $updatedCount,
            'removed' => $removedCount,
            'duplicates' => $duplicates,
        ];
    }

    /**
     * Preview a sync without modifying the database.
     *
     * @param bool $keepOld Whether old tasks would be kept
     * @return array<string, mixed> Preview with created/updated/removed name lists
     */
    public function previewSync(bool $keepOld = false): array
    {
        /** @var \Crustum\Scheduling\Model\Table\MonitoredScheduledTasksTable $monitoredTasksTable */
        $monitoredTasksTable = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');

        [$taskDataByName, $duplicates] = $this->collectTaskData();

        $currentNames = array_keys($taskDataByName);
        $existingNames = $monitoredTasksTable->find()
            ->select(['name'])
            ->all()
            ->extract('name')
            ->toArray();

        $removed = [];
        if (!$keepOld) {
            $removed = array_values(array_diff($existingNames, $currentNames));
        }

        return [
            'created' => array_values(array_diff($currentNames, $existingNames)),
            'updated' => array_values(array_intersect($currentNames, $existingNames)),
            'removed' => $removed,
            'duplicates' => $duplicates,
        ];
    }

    /**
     * Collect the monitoring data for all monitored events, keyed by task name.
     *
     * The first event wins when several events resolve to the same monitor name.
     *
     * @return array{0: array<string, array<string, mixed>>, 1: int} Task data by name and duplicate count
     */
    protected function collectTaskData(): array
    {
        $taskDataByName = [];
        $duplicates = 0;

        foreach ($this->schedule->events() as $event) {
            $taskData = $this->extractEventData($event);
            if (!$taskData) {
                continue;
            }

            if (isset($taskDataByName[$taskData['name']])) {
                $duplicates++;
                continue;
            }

            $taskDataByName[$taskData['name']] = $taskData;
        }

        return [$taskDataByName, $duplicates];
    }

    /**
     * Find monitored tasks that are no longer in the schedule.
     *
     * @param \Crustum\Scheduling\Model\Table\MonitoredScheduledTasksTable $monitoredTasksTable The table
     * @param array<int, string> $currentNames Names in the current schedule
     * @return array<\Cake\Datasource\EntityInterface> Stale task entities
     */
    protected function findStaleTasks(MonitoredScheduledTasksTable $monitoredTasksTable, array $currentNames): array
    {
        if ($currentNames !== []) {
            return $monitoredTasksTable->find()
                ->whereNotInList('name', $currentNames)
                ->toArray();
        }

        return $monitoredTasksTable->find()->toArray();
    }

    /**
     * Extract monitoring data from a schedule event.
     *
     * @param \Crustum\Scheduling\Event $event The schedule event
     * @return array<string, mixed>|null
     */
    protected function extractEventData(Event $event): ?array
    {
        try {
            if (!$event->shouldMonitor()) {
                return null;
            }

            $command = null;
            try {
                $command = $event->getCommand();
            } catch (LogicException) {
                $command = null;
            }

            $name = SchedulingMonitor::generateEventName($event, $command);
            if ($name === null) {
                return null;
            }

            $cronExpression = $this->getCronExpression($event);
            if (!$cronExpression) {
                return null;
            }

            $timezone = $this->getEventTimezone($event);
            $graceTime = $event->getGraceTimeInMinutes() ?? Configure::read('Scheduling.grace_time_in_minutes', 5);
            $type = $this->getEventType($event, $command);

            return [
                'name' => $name,
                'type' => $type,
                'cron_expression' => $cronExpression,
                'timezone' => $timezone,
                'grace_time_in_minutes' => $graceTime,
            ];
        } catch (Exception) {
            return null;
        }
    }

    /**
     * Get the cron expression for the event.
     *
     * @param \Crustum\Scheduling\Event $event The event
     * @return string|null
     */
    protected function getCronExpression(Event $event): ?string
    {
        if ($event->repeatSeconds) {
            return sprintf('*/%d * * * * *', $event->repeatSeconds);
        }

        return $event->expression;
    }

    /**
     * Get the timezone for the event.
     *
     * @param \Crustum\Scheduling\Event $event The event
     * @return string|null
     */
    protected function getEventTimezone(Event $event): ?string
    {
        if ($event->timezone instanceof DateTimeZone) {
            return $event->timezone->getName();
        }

        return $event->timezone;
    }

    /**
     * Get the event type based on the event and command.
     *
     * @param \Crustum\Scheduling\Event $event The event
     * @param string|null $command The command string
     * @return string
     */
    protected function getEventType(Event $event, ?string $command): string
    {
        if ($command === null) {
            return SchedulingMonitor::EVENT_TYPE_CALLBACK;
        }

        return SchedulingMonitor::getEventType($event, $command);
    }
}

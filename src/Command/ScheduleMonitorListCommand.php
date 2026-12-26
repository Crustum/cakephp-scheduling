<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Command;

use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\ORM\TableRegistry;
use Cron\CronExpression;
use Crustum\Scheduling\Model\Entity\MonitoredScheduledTask;
use Crustum\Scheduling\Model\Table\MonitoredScheduledTasksTable;
use Crustum\Scheduling\SchedulingMonitor;
use DateTimeImmutable;
use DateTimeInterface;
use Exception;
use LogicException;
use Override;
use Throwable;

/**
 * Schedule Monitor List Command
 *
 * Lists all monitored scheduled tasks with their status.
 */
class ScheduleMonitorListCommand extends BaseSchedulerCommand
{
    /**
     * @inheritDoc
     */
    public static function defaultName(): string
    {
        return 'schedule monitor list';
    }

    /**
     * @inheritDoc
     */
    #[Override]
    public static function getDescription(): string
    {
        return 'List all monitored scheduled tasks';
    }

    /**
     * Hook method for defining this command's option parser.
     *
     * @param \Cake\Console\ConsoleOptionParser $parser The parser to be defined
     * @return \Cake\Console\ConsoleOptionParser The built parser.
     */
    protected function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        $parser->addOption('status', [
            'help' => 'Filter by status (running, failed, completed, overdue, unknown)',
            'choices' => ['running', 'failed', 'completed', 'overdue', 'unknown'],
        ])
            ->addOption('type', [
                'help' => 'Filter by task type',
            ])
            ->addOption('recent', [
                'help' => 'Show only tasks with recent activity (hours)',
                'default' => null,
            ])
            ->addOption('format', [
                'help' => 'Output format (table, json)',
                'choices' => ['table', 'json'],
                'default' => 'table',
            ]);

        return $parser;
    }

    /**
     * Implement this method with your command's logic.
     *
     * @param \Cake\Console\Arguments $args The command arguments.
     * @param \Cake\Console\ConsoleIo $io The console io
     * @return int|null The exit code or null for success
     */
    public function execute(Arguments $args, ConsoleIo $io): ?int
    {
        try {
            /** @var \Crustum\Scheduling\Model\Table\MonitoredScheduledTasksTable $MonitoredTasks */
            $MonitoredTasks = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');
            $query = $MonitoredTasks->find()
                ->contain(['MonitoredScheduledTaskLogItems' => static fn($q) => $q->orderByDesc('created')->limit(1)]);

            $status = $args->getOption('status');
            if ($status) {
                switch ($status) {
                    case 'running':
                        $query = $MonitoredTasks->findRunning($query, []);
                        break;
                    case 'failed':
                        $query = $MonitoredTasks->findFailed($query, []);
                        break;
                    case 'completed':
                        $query = $MonitoredTasks->findCompleted($query, []);
                        break;
                    case 'overdue':
                        $query = $MonitoredTasks->findOverdue($query, []);
                        break;
                    case 'unknown':
                        $query = $query->where([
                            'last_started IS' => null,
                            'last_finished IS' => null,
                            'last_failed IS' => null,
                        ]);
                        break;
                }
            }

            $type = $args->getOption('type');
            if ($type) {
                $query = $MonitoredTasks->findByType($query, ['type' => $type]);
            }

            $recent = $args->getOption('recent');
            if ($recent !== null) {
                $recentString = (string)$recent;
                if (!ctype_digit($recentString) || (int)$recentString < 1) {
                    $io->error('Recent must be a positive number of hours.');

                    return static::CODE_ERROR;
                }

                $query = $MonitoredTasks->findRecent($query, ['hours' => (int)$recentString]);
            }

            $tasks = $query->orderByDesc('last_started')->toArray();

            $format = $args->getOption('format');

            if (empty($tasks)) {
                if ($format === 'json') {
                    $io->out('[]');
                } else {
                    $io->info('No monitored tasks found');
                    $this->outputLiveDiagnostics($io, $MonitoredTasks);
                }

                return static::CODE_SUCCESS;
            }

            if ($format === 'json') {
                $this->outputJson($io, $tasks);

                return static::CODE_SUCCESS;
            }

            $this->outputTable($io, $tasks);

            $stats = $this->statisticsForTasks($MonitoredTasks, $tasks);
            $io->out('');
            $io->info(sprintf(
                'Statistics: %d total, %d running, %d failed, %d completed, %d overdue',
                $stats['total'],
                $stats['running'],
                $stats['failed'],
                $stats['completed'],
                $stats['overdue'],
            ));

            $this->outputLiveDiagnostics($io, $MonitoredTasks);

            return static::CODE_SUCCESS;
        } catch (Exception $exception) {
            $io->error(sprintf('Error listing tasks: %s', $exception->getMessage()));

            return static::CODE_ERROR;
        }
    }

    /**
     * Output tasks in table format.
     *
     * @param \Cake\Console\ConsoleIo $io The console io
     * @param array<\Crustum\Scheduling\Model\Entity\MonitoredScheduledTask> $tasks The tasks
     * @return void
     */
    private function outputTable(ConsoleIo $io, array $tasks): void
    {
        $headers = ['Name', 'Type', 'Status', 'Last Started', 'Last Finished', 'Last Failed', 'Next Run', 'Cron Expression'];
        $rows = [$headers];

        /** @var \Crustum\Scheduling\Model\Table\MonitoredScheduledTasksTable $MonitoredTasks */
        $MonitoredTasks = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');

        foreach ($tasks as $task) {
            $statusInfo = $MonitoredTasks->getTaskStatusInfo($task);

            $nextRun = $this->nextRunForTask($task);

            $rows[] = [
                $statusInfo['name'],
                $statusInfo['type'],
                $statusInfo['status'],
                $statusInfo['last_started'],
                $statusInfo['last_finished'],
                $statusInfo['last_failed'],
                $nextRun !== null ? $nextRun->format('Y-m-d H:i:s') : 'Unknown',
                $statusInfo['cron_expression'],
            ];
        }

        $io->helper('Table')->output($rows);
    }

    /**
     * Output tasks in JSON format.
     *
     * @param \Cake\Console\ConsoleIo $io The console io
     * @param array<\Crustum\Scheduling\Model\Entity\MonitoredScheduledTask> $tasks The tasks
     * @return void
     */
    private function outputJson(ConsoleIo $io, array $tasks): void
    {
        /** @var \Crustum\Scheduling\Model\Table\MonitoredScheduledTasksTable $MonitoredTasks */
        $MonitoredTasks = TableRegistry::getTableLocator()->get('Crustum/Scheduling.MonitoredScheduledTasks');

        $data = [];
        foreach ($tasks as $task) {
            $statusInfo = $MonitoredTasks->getTaskStatusInfo($task);
            $data[] = [
                'name' => $statusInfo['name'],
                'type' => $statusInfo['type'],
                'status' => $statusInfo['status'],
                'cron_expression' => $statusInfo['cron_expression'],
                'timezone' => $task->get('timezone'),
                'grace_time_in_minutes' => $statusInfo['grace_time_in_minutes'],
                'next_run' => $this->formatJsonDate($this->nextRunForTask($task)),
                'last_started' => $this->formatJsonDate($task->get('last_started')),
                'last_finished' => $this->formatJsonDate($task->get('last_finished')),
                'last_failed' => $this->formatJsonDate($task->get('last_failed')),
                'last_skipped' => $this->formatJsonDate($task->get('last_skipped')),
                'created' => $this->formatJsonDate($task->get('created')),
                'modified' => $this->formatJsonDate($task->get('modified')),
            ];
        }

        $io->out(json_encode($data, JSON_PRETTY_PRINT) ?: '{}');
    }

    /**
     * Compute statistics over the displayed (filtered) tasks.
     *
     * @param \Crustum\Scheduling\Model\Table\MonitoredScheduledTasksTable $MonitoredTasks The table
     * @param array<\Crustum\Scheduling\Model\Entity\MonitoredScheduledTask> $tasks The displayed tasks
     * @return array{total: int, running: int, failed: int, completed: int, overdue: int} The statistics
     */
    private function statisticsForTasks(MonitoredScheduledTasksTable $MonitoredTasks, array $tasks): array
    {
        $stats = ['total' => count($tasks), 'running' => 0, 'failed' => 0, 'completed' => 0, 'overdue' => 0];

        foreach ($tasks as $task) {
            $statusInfo = $MonitoredTasks->getTaskStatusInfo($task);
            $status = $statusInfo['status'];
            if (isset($stats[$status])) {
                $stats[$status]++;
            }
            if (!empty($statusInfo['is_overdue'])) {
                $stats['overdue']++;
            }
        }

        return $stats;
    }

    /**
     * Get the next run date for a monitored task.
     *
     * @param \Crustum\Scheduling\Model\Entity\MonitoredScheduledTask $task The task
     * @return \DateTimeInterface|null The next run date, or null when it cannot be computed
     */
    private function nextRunForTask(MonitoredScheduledTask $task): ?DateTimeInterface
    {
        $cronExpression = $task->get('cron_expression');
        if (!is_string($cronExpression) || $cronExpression === '') {
            return null;
        }

        try {
            $timezone = $task->get('timezone');

            return (new CronExpression($cronExpression))->getNextRunDate(
                new DateTimeImmutable('now'),
                0,
                false,
                is_string($timezone) && $timezone !== '' ? $timezone : null,
            );
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Output diagnostics comparing the live schedule with monitored rows.
     *
     * @param \Cake\Console\ConsoleIo $io The console io
     * @param \Crustum\Scheduling\Model\Table\MonitoredScheduledTasksTable $MonitoredTasks The table
     * @return void
     */
    private function outputLiveDiagnostics(ConsoleIo $io, MonitoredScheduledTasksTable $MonitoredTasks): void
    {
        $databaseNames = $MonitoredTasks->find()
            ->select(['name'])
            ->all()
            ->extract('name')
            ->toArray();

        $liveNames = [];
        $unnamed = [];
        foreach ($this->getSchedule()->events() as $event) {
            if (!$event->shouldMonitor()) {
                continue;
            }

            $command = null;
            try {
                $command = $event->getCommand();
            } catch (LogicException) {
                $command = null;
            }

            $name = SchedulingMonitor::generateEventName($event, $command);
            if ($name === null) {
                $unnamed[] = $event->getSummaryForDisplay();

                continue;
            }

            $liveNames[] = $name;
        }

        $ready = array_values(array_diff(array_unique($liveNames), $databaseNames));
        $duplicates = array_values(array_filter(
            array_count_values($liveNames),
            static fn(int $count): bool => $count > 1,
        ));

        if ($ready !== []) {
            $io->out('');
            $io->info('Tasks ready for monitoring (run "schedule monitor sync" to start monitoring):');
            foreach ($ready as $name) {
                $io->out('  - ' . $name);
            }
        }

        if ($unnamed !== []) {
            $io->out('');
            $io->info('Unnamed monitored tasks (set a monitor name or description):');
            foreach ($unnamed as $summary) {
                $io->out('  - ' . $summary);
            }
        }

        if ($duplicates !== []) {
            $io->out('');
            $io->info('Duplicate monitored task names:');
            foreach (array_keys($duplicates) as $name) {
                $io->out('  - ' . $name);
            }
        }
    }

    /**
     * Format a date value for JSON output as ISO 8601, or null when unset.
     *
     * @param mixed $value The date value
     * @return string|null
     */
    private function formatJsonDate(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::ATOM);
        }

        return null;
    }
}

<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Command;

use Cake\Chronos\Chronos;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Crustum\Scheduling\Event;
use Crustum\Scheduling\Event\ScheduledTaskFailed;
use Crustum\Scheduling\Event\ScheduledTaskFinished;
use Crustum\Scheduling\Event\ScheduledTaskSkipped;
use Crustum\Scheduling\Event\ScheduledTaskStarting;
use Crustum\Scheduling\Schedule;
use Crustum\Scheduling\ScheduledTaskSkipReasonEnum;
use Crustum\Scheduling\Service\ScheduleMonitorService;
use Exception;
use SignalHandler\Command\Trait\SignalHandlerTrait;
use Throwable;

/**
 * Schedule Work Command
 *
 * Continuously runs the scheduler in development mode.
 */
class ScheduleWorkCommand extends BaseSchedulerCommand
{
    use SignalHandlerTrait;

    /**
     * Whether the command is running
     *
     * @var bool
     */
    protected bool $isRunning = false;

    /**
     * @inheritDoc
     */
    public static function defaultName(): string
    {
        return 'schedule work';
    }

    /**
     * Get the description.
     *
     * @return string
     */
    public static function getDescription(): string
    {
        return 'Continuously run the scheduler in development mode';
    }

    /**
     * Hook method for defining this command's option parser.
     *
     * @param \Cake\Console\ConsoleOptionParser $parser The parser to be defined
     * @return \Cake\Console\ConsoleOptionParser The built parser.
     */
    protected function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        $parser = parent::buildOptionParser($parser);
        $parser->setDescription(self::getDescription())
            ->addOption('interval', [
                'short' => 'i',
                'help' => 'The interval in seconds between scheduler runs (default: 60)',
                'default' => '60',
            ])
            ->addOption('max-runs', [
                'short' => 'm',
                'help' => 'Maximum number of runs before stopping (0 = unlimited)',
                'default' => '0',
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
        $interval = (int)$args->getOption('interval');
        $maxRuns = (int)$args->getOption('max-runs');
        $verbose = (bool)$args->getOption('verbose');

        if ($interval < 1) {
            $io->error('Interval must be at least 1 second.');

            return static::CODE_ERROR;
        }

        $io->info('Starting scheduler worker...');
        $io->info(sprintf('Interval: %d seconds', $interval));
        $io->info(sprintf('Max runs: %s', $maxRuns === 0 ? 'unlimited' : (string)$maxRuns));
        $io->info('Press Ctrl+C to stop.');
        $io->out('');

        $runCount = 0;
        $startTime = time();

        $this->bindGracefulTermination(function (int $signal) use ($io): void {
            $this->handleGracefulTermination($signal, $io);
        });

        $this->isRunning = true;

        try {
            $schedule = $this->getSchedule();
            $service = new ScheduleMonitorService($schedule);
            $service->syncMonitoredTasks();
            if ($verbose) {
                $io->info('Synced monitored tasks');
            }
        } catch (Exception $exception) {
            $io->warning(sprintf('Failed to sync monitored tasks: %s', $exception->getMessage()));
        }

        $lastExecutionStartedAt = Chronos::now()->subMinutes(10);

        while ($this->isRunning) {
            usleep(100_000);

            $now = Chronos::now();

            $currentMinute = $now->format('Y-m-d H:i');
            $lastMinute = $lastExecutionStartedAt->format('Y-m-d H:i');

            if ($now->second === 0 && $currentMinute !== $lastMinute) {
                $runCount++;

                if ($verbose) {
                    $io->info(sprintf('Run #%d at %s', $runCount, $now->format('Y-m-d H:i:s')));
                }

                try {
                    $this->runScheduler($io, $verbose);
                } catch (Throwable $e) {
                    $io->error(sprintf('Scheduler run failed: %s', $e->getMessage()));

                    if ($verbose) {
                        $io->out('Stack trace:');
                        $io->out($e->getTraceAsString());
                    }
                }

                $lastExecutionStartedAt = $now;

                if ($maxRuns > 0 && $runCount >= $maxRuns) {
                    $io->info(sprintf('Reached maximum runs (%d). Stopping.', $maxRuns));
                    break;
                }
            }
        }

        $this->unbindSignals();

        $totalTime = time() - $startTime;
        $io->success(sprintf('Scheduler worker stopped after %d runs in %d seconds.', $runCount, $totalTime));

        return static::CODE_SUCCESS;
    }

    /**
     * Run the scheduler once.
     *
     * @param \Cake\Console\ConsoleIo $io The console io
     * @param bool $verbose Whether to show verbose output
     * @return void
     */
    protected function runScheduler(ConsoleIo $io, bool $verbose): void
    {
        $schedule = $this->getSchedule();
        $dueEvents = $schedule->dueEvents();

        if ($dueEvents === []) {
            if ($verbose) {
                $io->info('No scheduled events are due to run.');
            }

            return;
        }

        if ($verbose) {
            $io->info(sprintf('Running %d scheduled event(s)...', count($dueEvents)));
        }

        $startedAt = microtime(true);
        $paused = Schedule::isPaused();

        foreach ($dueEvents as $event) {
            if ($event->isRepeatable()) {
                continue;
            }

            if ($paused && !$event->runsWhenPaused()) {
                $this->dispatchSchedulerEvent(new ScheduledTaskSkipped(
                    $event,
                    ScheduledTaskSkipReasonEnum::Paused,
                ));
                if ($verbose) {
                    $io->info(sprintf('Skipping [%s] - scheduler is paused.', $event->getSummaryForDisplay()));
                }

                continue;
            }

            if (!$event->filtersPass()) {
                $this->dispatchSchedulerEvent(new ScheduledTaskSkipped(
                    $event,
                    ScheduledTaskSkipReasonEnum::ConditionNotMet,
                ));
                if ($verbose) {
                    $io->info(sprintf('Skipping [%s] - filters did not pass.', $event->getSummaryForDisplay()));
                }

                continue;
            }

            if ($event->onOneServer && !$schedule->serverShouldRun($event, Chronos::now())) {
                $this->dispatchSchedulerEvent(new ScheduledTaskSkipped(
                    $event,
                    ScheduledTaskSkipReasonEnum::RanOnAnotherServer,
                ));
                if ($verbose) {
                    $io->info(sprintf(
                        'Skipping [%s] because the command already ran on another server.',
                        $event->getSummaryForDisplay(),
                    ));
                }

                continue;
            }

            $this->runEvent($event, $io, $verbose);
        }

        $repeatableEvents = array_filter($dueEvents, static fn($event) => $event->isRepeatable());

        if ($verbose) {
            $io->info(sprintf(
                'Found %d repeatable events out of %d total events',
                count($repeatableEvents),
                count($dueEvents),
            ));
        }

        if ($repeatableEvents !== []) {
            $this->repeatEvents($repeatableEvents, $io, $verbose);
        }

        $runtime = round((microtime(true) - $startedAt) * 1000.0, 2);

        if ($verbose) {
            $io->success(sprintf('Scheduled events completed in %sms.', $runtime));
        }
    }

    /**
     * Run repeatable events in a tight loop for the rest of the minute.
     *
     * @param array<\Crustum\Scheduling\Event> $events The repeatable events
     * @param \Cake\Console\ConsoleIo $io The console io
     * @param bool $verbose Whether to show verbose output
     * @return void
     */
    protected function repeatEvents(array $events, ConsoleIo $io, bool $verbose): void
    {
        $startedAt = Chronos::now();
        $endOfMinute = $startedAt->setTime(
            (int)$startedAt->hour,
            (int)$startedAt->minute,
            59,
            999_999,
        );

        if ($verbose) {
            $io->info(sprintf(
                'Running %d repeatable event(s) until %s...',
                count($events),
                $endOfMinute->format('H:i:s'),
            ));
            foreach ($events as $event) {
                $io->info(sprintf('  - %s (repeat every %ds)', $event->getSummaryForDisplay(), $event->repeatSeconds));
            }
        }

        while ($this->isRunning && Chronos::now()->lessThanOrEquals($endOfMinute)) {
            $paused = Schedule::isPaused();

            foreach ($events as $event) {
                if (!$this->isRunning || Schedule::shouldInterrupt($startedAt)) {
                    return;
                }

                if (!$event->shouldRepeatNow()) {
                    continue;
                }

                if (Chronos::now()->greaterThan($endOfMinute)) {
                    return;
                }

                if ($paused && !$event->runsWhenPaused()) {
                    $this->dispatchSchedulerEvent(new ScheduledTaskSkipped(
                        $event,
                        ScheduledTaskSkipReasonEnum::Paused,
                    ));

                    continue;
                }

                if ($event->shouldSkipDueToOverlapping()) {
                    $event->skippedBecauseOverlapping = true;
                    if ($verbose) {
                        $io->info(sprintf(
                            'Skipping repeatable [%s] - overlapping execution.',
                            $event->getSummaryForDisplay(),
                        ));
                    }

                    continue;
                }

                if (!$event->filtersPass()) {
                    $this->dispatchSchedulerEvent(new ScheduledTaskSkipped(
                        $event,
                        ScheduledTaskSkipReasonEnum::ConditionNotMet,
                    ));
                    if ($verbose) {
                        $io->info(sprintf(
                            'Skipping repeatable [%s] - other filters did not pass.',
                            $event->getSummaryForDisplay(),
                        ));
                    }

                    continue;
                }

                if ($event->onOneServer) {
                    $schedule = $this->getSchedule();
                    if (!$schedule->serverShouldRun($event, Chronos::now())) {
                        $this->dispatchSchedulerEvent(new ScheduledTaskSkipped(
                            $event,
                            ScheduledTaskSkipReasonEnum::RanOnAnotherServer,
                        ));
                        if ($verbose) {
                            $io->info(sprintf(
                                'Skipping repeatable [%s] because the command already ran on another server.',
                                $event->getSummaryForDisplay(),
                            ));
                        }

                        continue;
                    }
                }

                $this->runEvent($event, $io, $verbose);
            }

            if (!$this->isRunning) {
                break;
            }

            usleep(100_000);
        }

        if ($verbose) {
            $runtime = round((microtime(true) - (float)$startedAt->getTimestamp()) * 1000.0, 2);
            $io->info(sprintf('Repeatable events loop completed in %sms.', $runtime));
        }
    }

    /**
     * Run a single scheduled event.
     *
     * @param \Crustum\Scheduling\Event $event The event to run
     * @param \Cake\Console\ConsoleIo $io The console io
     * @param bool $verbose Whether to show verbose output
     * @return void
     */
    protected function runEvent(Event $event, ConsoleIo $io, bool $verbose): void
    {
        $summary = $event->getSummaryForDisplay();

        if ($verbose) {
            $io->info(sprintf('Running scheduled command: %s', $summary));
        }

        $this->dispatchSchedulerEvent(new ScheduledTaskStarting($this, $event));

        $startedAt = microtime(true);

        try {
            $event->run();
            $runtime = round((microtime(true) - $startedAt) * 1000.0, 2);

            if (
                !$event->runInBackground
                && !$event->skippedBecauseOverlapping
                && ($event->exitCode ?? 0) !== 0
            ) {
                $exception = new Exception(
                    sprintf('Scheduled command [%s] failed with exit code [%d].', $summary, $event->exitCode),
                    $event->exitCode,
                );

                $this->dispatchSchedulerEvent(new ScheduledTaskFailed(
                    $this,
                    $event,
                    $exception,
                    $runtime,
                ));

                $io->error(sprintf('Failed to run scheduled command: %s - %s', $summary, $exception->getMessage()));

                return;
            }

            $this->dispatchSchedulerEvent(new ScheduledTaskFinished($this, $event, $runtime));

            if ($verbose) {
                $io->success(sprintf('Successfully ran scheduled command: %s (%sms)', $summary, $runtime));
            }
        } catch (Throwable $throwable) {
            $this->dispatchSchedulerEvent(new ScheduledTaskFailed(
                $this,
                $event,
                $throwable,
                round((microtime(true) - $startedAt) * 1000.0, 2),
            ));

            $io->error(sprintf('Failed to run scheduled command: %s - %s', $summary, $throwable->getMessage()));
        }
    }

    /**
     * Handle graceful termination signal.
     *
     * @param int $signal The signal received
     * @param \Cake\Console\ConsoleIo $io The console io
     * @return void
     */
    protected function handleGracefulTermination(int $signal, ConsoleIo $io): void
    {
        $io->out('');
        $io->info('Received termination signal. Stopping scheduler worker...');

        $this->isRunning = false;
    }
}

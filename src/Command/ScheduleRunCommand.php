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
use Throwable;

/**
 * Schedule Run Command
 *
 * Main command executed by cron to run due scheduled events.
 */
class ScheduleRunCommand extends BaseSchedulerCommand
{
    /**
     * @inheritDoc
     */
    public static function defaultName(): string
    {
        return 'schedule run';
    }

    /**
     * Get the description.
     *
     * @return string
     */
    public static function getDescription(): string
    {
        return 'Run the scheduled events';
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
        $parser->setDescription(self::getDescription());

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
        $commandStartedAt = Chronos::now();
        $schedule = $this->getSchedule();
        $verbose = (bool)$args->getOption('verbose');
        $quiet = (bool)$args->getOption('quiet');

        try {
            $service = new ScheduleMonitorService($schedule);
            $service->syncMonitoredTasks(keepOld: true);
        } catch (Throwable $throwable) {
            if (!$quiet) {
                $io->warning(sprintf('Failed to sync monitored tasks: %s', $throwable->getMessage()));
            }
        }

        $dueEvents = $schedule->dueEvents();

        if ($dueEvents === []) {
            if ($verbose) {
                $io->info('No scheduled events are due to run.');
            }

            return static::CODE_SUCCESS;
        }

        $io->info(sprintf('Running %d scheduled event(s)...', count($dueEvents)));

        $startedAt = microtime(true);

        $paused = Schedule::isPaused();

        foreach ($dueEvents as $event) {
            if ($paused && !$event->runsWhenPaused()) {
                $this->dispatchSchedulerEvent(new ScheduledTaskSkipped($event, ScheduledTaskSkipReasonEnum::Paused));
                continue;
            }

            if (!$event->filtersPass()) {
                $this->dispatchSchedulerEvent(new ScheduledTaskSkipped(
                    $event,
                    ScheduledTaskSkipReasonEnum::ConditionNotMet,
                ));
                continue;
            }

            if ($event->onOneServer && !$schedule->serverShouldRun($event, $commandStartedAt)) {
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
            $this->repeatEvents($repeatableEvents, $io, $verbose, $commandStartedAt);
        }

        $runtime = round((microtime(true) - $startedAt) * 1000.0, 2);
        $io->success(sprintf('Scheduled events completed in %sms.', $runtime));

        // Task failures surface through events and error output; the run
        // command itself only fails when the scheduler cannot proceed.
        return static::CODE_SUCCESS;
    }

    /**
     * Run a single scheduled event.
     *
     * @param \Crustum\Scheduling\Event $event The event to run
     * @param \Cake\Console\ConsoleIo $io The console io
     * @param bool $verbose Whether to show verbose output
     * @return bool True if successful, false if failed
     */
    protected function runEvent(Event $event, ConsoleIo $io, bool $verbose): bool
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

            $this->dispatchSchedulerEvent(new ScheduledTaskFinished($this, $event, $runtime));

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

                return false;
            }

            if ($verbose) {
                if ($event->skippedBecauseOverlapping) {
                    $io->info(sprintf('Skipped scheduled command due to overlapping: %s', $summary));
                } else {
                    $io->success(sprintf('Successfully ran scheduled command: %s (%sms)', $summary, $runtime));
                }
            }

            return true;
        } catch (Throwable $throwable) {
            $this->dispatchSchedulerEvent(new ScheduledTaskFailed(
                $this,
                $event,
                $throwable,
                round((microtime(true) - $startedAt) * 1000.0, 2),
            ));

            $io->error(sprintf('Failed to run scheduled command: %s - %s', $summary, $throwable->getMessage()));

            return false;
        }
    }

    /**
     * Run the given repeating events in a tight loop.
     *
     * @param array<\Crustum\Scheduling\Event> $events The repeatable events
     * @param \Cake\Console\ConsoleIo $io The console io
     * @param bool $verbose Whether to show verbose output
     * @param \Cake\Chronos\Chronos $startedAt The command start time
     * @return bool True when any repeat run failed
     */
    protected function repeatEvents(array $events, ConsoleIo $io, bool $verbose, Chronos $startedAt): bool
    {
        $hasError = false;
        $hasEnteredMaintenanceMode = false;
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

        while (Chronos::now()->lessThanOrEquals($endOfMinute)) {
            $paused = Schedule::isPaused();

            foreach ($events as $event) {
                if (Schedule::shouldInterrupt($startedAt)) {
                    return $hasError;
                }

                if (!$event->shouldRepeatNow()) {
                    continue;
                }

                if (Chronos::now()->greaterThan($endOfMinute)) {
                    return $hasError;
                }

                $hasEnteredMaintenanceMode = $hasEnteredMaintenanceMode || Schedule::isInMaintenanceMode();

                if ($hasEnteredMaintenanceMode && !$event->runsInMaintenanceMode()) {
                    continue;
                }

                if ($paused && !$event->runsWhenPaused()) {
                    $this->dispatchSchedulerEvent(new ScheduledTaskSkipped(
                        $event,
                        ScheduledTaskSkipReasonEnum::Paused,
                    ));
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
                    if (!$schedule->serverShouldRun($event, $startedAt)) {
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

                if (!$this->runEvent($event, $io, $verbose)) {
                    $hasError = true;
                }
            }

            $this->sleep();
        }

        if ($verbose) {
            $io->info('Finished running repeatable events for this minute.');
        }

        return $hasError;
    }

    /**
     * Sleep briefly between repeat loop polls.
     *
     * @return void
     */
    protected function sleep(): void
    {
        usleep(100_000);
    }
}

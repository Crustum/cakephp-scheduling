<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Command;

use Cake\Chronos\Chronos;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\Core\Configure;
use Closure;
use Cron\CronExpression;
use Crustum\Scheduling\CallbackEvent;
use Crustum\Scheduling\CommandBuilder;
use Crustum\Scheduling\CronExpressionTimezoneConverter;
use Crustum\Scheduling\Event;
use DateTimeZone;
use ReflectionFunction;

/**
 * Schedule List Command
 *
 * Lists all scheduled events with their expressions, next run dates, and mutex status.
 */
class ScheduleListCommand extends BaseSchedulerCommand
{
    /**
     * @inheritDoc
     */
    public static function defaultName(): string
    {
        return 'schedule list';
    }

    /**
     * Get the description.
     *
     * @return string
     */
    public static function getDescription(): string
    {
        return 'List all scheduled events';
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
            ->addOption('timezone', [
                'help' => 'The timezone that times and expressions should be displayed in',
                'default' => null,
            ])
            ->addOption('json', [
                'help' => 'Output the scheduled events as JSON',
                'boolean' => true,
                'default' => false,
            ])
            ->addOption('next', [
                'help' => 'Sort the listed tasks by their next due date',
                'boolean' => true,
                'default' => false,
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
        $schedule = $this->getSchedule();
        $events = $schedule->events();

        if ($events === []) {
            if ((bool)$args->getOption('json')) {
                $io->out('[]');

                return static::CODE_SUCCESS;
            }

            $io->info('No scheduled events are defined.');

            return static::CODE_SUCCESS;
        }

        $displayTimezone = $this->resolveDisplayTimezone($args);

        if ((bool)$args->getOption('next')) {
            usort(
                $events,
                fn(Event $a, Event $b): int => $this->getNextDueDateForEvent($a, $displayTimezone)
                    <=> $this->getNextDueDateForEvent($b, $displayTimezone),
            );
        }

        if ((bool)$args->getOption('json')) {
            $this->displayJson($events, $io, $args, $displayTimezone);

            return static::CODE_SUCCESS;
        }

        $io->info(sprintf('Found %d scheduled event(s):', count($events)));
        $io->out('');

        $verbose = (bool)$args->getOption('verbose');
        $index = 0;

        foreach ($events as $event) {
            $index++;
            $expressions = CronExpressionTimezoneConverter::forEvent($event, $displayTimezone);

            foreach ($expressions as $expression) {
                $this->displayEvent($event, $index, $io, $verbose, $expression, $displayTimezone);
            }
        }

        return static::CODE_SUCCESS;
    }

    /**
     * Resolve the timezone used for list display.
     *
     * @param \Cake\Console\Arguments $args The command arguments
     * @return \DateTimeZone
     */
    protected function resolveDisplayTimezone(Arguments $args): DateTimeZone
    {
        $timezone = $args->getOption('timezone')
            ?: Configure::read('App.defaultTimezone')
            ?: date_default_timezone_get();

        return new DateTimeZone((string)$timezone);
    }

    /**
     * Output the scheduled events as JSON, one row per converted expression.
     *
     * When no explicit `--timezone` option is given each event is rendered in
     * its own timezone; otherwise the given display timezone wins for every row.
     *
     * @param array<\Crustum\Scheduling\Event> $events The scheduled events
     * @param \Cake\Console\ConsoleIo $io The console io
     * @param \Cake\Console\Arguments $args The command arguments
     * @param \DateTimeZone $displayTimezone The display timezone
     * @return void
     */
    protected function displayJson(array $events, ConsoleIo $io, Arguments $args, DateTimeZone $displayTimezone): void
    {
        $rows = [];

        $verbose = (bool)$args->getOption('verbose');

        foreach ($events as $event) {
            $timezone = $args->getOption('timezone') !== null
                ? $displayTimezone
                : CronExpressionTimezoneConverter::resolveEventTimezone($event, $displayTimezone);

            $nextDueDate = $this->getNextDueDateForEvent($event, $timezone);

            $command = $this->resolveListCommand($event, $verbose);

            foreach (CronExpressionTimezoneConverter::forEvent($event, $timezone) as $expression) {
                $rows[] = [
                    'expression' => $expression,
                    'command' => $command,
                    'description' => $event->getDescription(),
                    'next_due_date' => $nextDueDate->format('Y-m-d H:i:s P'),
                    'next_due_date_human' => $nextDueDate->diffForHumans(),
                    'timezone' => $timezone->getName(),
                    'has_mutex' => $event->mutex->exists($event),
                    'repeat_seconds' => $event->isRepeatable() ? $event->repeatSeconds : null,
                    'on_one_server' => $event->onOneServer,
                ];
            }
        }

        $io->out((string)json_encode($rows, JSON_UNESCAPED_SLASHES));
    }

    /**
     * Display information about a single event expression row.
     *
     * @param \Crustum\Scheduling\Event $event The event
     * @param int $index The event index
     * @param \Cake\Console\ConsoleIo $io The console io
     * @param bool $verbose Whether to show verbose information
     * @param string $expression The display cron expression
     * @param \DateTimeZone $displayTimezone The display timezone
     * @return void
     */
    protected function displayEvent(
        Event $event,
        int $index,
        ConsoleIo $io,
        bool $verbose,
        string $expression,
        DateTimeZone $displayTimezone,
    ): void {
        $summary = $event instanceof CallbackEvent
            ? $this->resolveCallbackCommand($event)
            : $event->getSummaryForDisplay();
        $repeatExpression = $this->getRepeatExpression($event);
        $nextRun = $this->getNextDueDateForEvent($event, $displayTimezone);

        $io->out(sprintf('<info>%d.</info> %s', $index, $summary));
        $io->out(sprintf('    Expression: %s%s', $expression, $repeatExpression));
        $io->out(sprintf('    Next Run: %s', $nextRun->format('Y-m-d H:i:s T')));

        if ($verbose) {
            $this->displayVerboseInfo($event, $io);
        }

        $io->out('');
    }

    /**
     * Display verbose information about an event.
     *
     * @param \Crustum\Scheduling\Event $event The event
     * @param \Cake\Console\ConsoleIo $io The console io
     * @return void
     */
    protected function displayVerboseInfo(Event $event, ConsoleIo $io): void
    {
        if ($event->withoutOverlapping) {
            $mutexExists = $event->mutex->exists($event);
            $status = $mutexExists ? '<error>LOCKED</error>' : '<success>FREE</success>';
            $io->out(sprintf('    Mutex: %s (expires in %d minutes)', $status, $event->expiresAt));
        }

        if ($event->onOneServer) {
            $io->out('    Server: Single server only');
        }

        if ($event->timezone) {
            $timezone = is_string($event->timezone) ? $event->timezone : $event->timezone->getName();
            $io->out(sprintf('    Event Timezone: %s', $timezone));
        }

        if ($event->user) {
            $io->out(sprintf('    User: %s', $event->user));
        }

        if ($event->evenInMaintenanceMode) {
            $io->out('    Maintenance: Runs even in maintenance mode');
        }

        if ($event->evenWhenPaused) {
            $io->out('    Pause: Runs even when scheduler is paused');
        }

        if ($event->runInBackground) {
            $io->out('    Execution: Background');
        }

        if ($event->repeatSeconds) {
            $io->out(sprintf('    Repeat: Every %d seconds', $event->repeatSeconds));
        }

        if ($event->output !== $event->getDefaultOutput()) {
            $io->out(sprintf('    Output: %s', $event->output));
        }
    }

    /**
     * Resolve the command text for list output.
     *
     * Callback events use their display summary with closure locations
     * expanded; other events use the stored command, normalized to a stable
     * form unless verbose output was requested.
     *
     * @param \Crustum\Scheduling\Event $event The event
     * @param bool $verbose Whether verbose output was requested
     * @return string The command text
     */
    protected function resolveListCommand(Event $event, bool $verbose): string
    {
        if ($event instanceof CallbackEvent) {
            return $this->resolveCallbackCommand($event);
        }

        $command = $event->command ?? '';

        return $verbose ? $command : CommandBuilder::normalizeCommandForComparison($command);
    }

    /**
     * Resolve the display command for a callback event.
     *
     * Anonymous callbacks are reported by their definition location so
     * several callbacks stay distinguishable in list output.
     *
     * @param \Crustum\Scheduling\CallbackEvent $event The callback event
     * @return string The command text
     */
    protected function resolveCallbackCommand(CallbackEvent $event): string
    {
        $summary = $event->getSummaryForDisplay();

        if (!in_array($summary, ['Closure', 'Callback'], true)) {
            return $summary;
        }

        return 'Closure at: ' . $this->getClosureLocation($event);
    }

    /**
     * Get the file and line location of a callback event's callback.
     *
     * @param \Crustum\Scheduling\CallbackEvent $event The callback event
     * @return string The location text
     */
    protected function getClosureLocation(CallbackEvent $event): string
    {
        $callback = $event->getCallback();

        if ($callback instanceof Closure) {
            $function = new ReflectionFunction($callback);
            $fileName = (string)($function->getFileName() ?: '');
            if (defined('ROOT') && str_starts_with($fileName, ROOT . DIRECTORY_SEPARATOR)) {
                $fileName = substr($fileName, strlen(ROOT) + 1);
            }

            return sprintf('%s:%d', $fileName, $function->getStartLine());
        }

        if (is_string($callback)) {
            return $callback;
        }

        if (is_array($callback)) {
            $className = is_string($callback[0]) ? $callback[0] : $callback[0]::class;

            return sprintf('%s::%s', $className, $callback[1]);
        }

        return sprintf('%s::__invoke', $callback::class);
    }

    /**
     * Get the next due date for an event in the display timezone.
     *
     * Repeatable events whose current minute is active report the next
     * repeat slot within the minute instead of the next cron occurrence.
     *
     * @param \Crustum\Scheduling\Event $event The event
     * @param \DateTimeZone $timezone The display timezone
     * @return \Cake\Chronos\Chronos The next due date
     */
    protected function getNextDueDateForEvent(Event $event, DateTimeZone $timezone): Chronos
    {
        $eventTimezone = $event->timezone instanceof DateTimeZone
            ? $event->timezone
            : new DateTimeZone(is_string($event->timezone) && $event->timezone !== '' ? $event->timezone : date_default_timezone_get());
        $now = Chronos::now()->setTimezone($eventTimezone);
        $expression = new CronExpression($event->getExpression());

        $nextDueDate = Chronos::instance($expression->getNextRunDate($now))->setTimezone($timezone);

        if (!$event->isRepeatable()) {
            return $nextDueDate;
        }

        $previousDueDate = Chronos::instance(
            $expression->getPreviousRunDate($now, 0, true),
        )->setTimezone($timezone);

        $startOfMinute = $now->setTime((int)$now->format('H'), (int)$now->format('i'), 0, 0);
        if ($startOfMinute->getTimestamp() !== $previousDueDate->getTimestamp()) {
            return $nextDueDate;
        }

        $repeatSeconds = (int)$event->repeatSeconds;
        $ceilTimestamp = (int)ceil(((int)$now->format('U') + 0.999999) / $repeatSeconds) * $repeatSeconds;

        return Chronos::createFromTimestamp($ceilTimestamp)->setTimezone($timezone);
    }

    /**
     * Get the repeat expression for an event.
     *
     * @param \Crustum\Scheduling\Event $event The event
     * @return string The repeat expression
     */
    protected function getRepeatExpression(Event $event): string
    {
        return $event->isRepeatable() ? " (every {$event->repeatSeconds}s)" : '';
    }
}

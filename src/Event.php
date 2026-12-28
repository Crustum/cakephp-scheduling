<?php
declare(strict_types=1);

namespace Crustum\Scheduling;

use Cake\Chronos\Chronos;
use Cake\Event\Event as CakeEvent;
use Cake\Event\EventManager;
use Cake\Http\Client;
use Cake\Log\Log;
use Cake\Mailer\Mailer;
use Closure;
use Cron\CronExpression;
use DateTimeInterface;
use DateTimeZone;
use LogicException;
use SignalHandler\Signal\Signal;
use SignalHandler\Signal\SignalRegistry;
use Stringable;
use Symfony\Component\Process\Process;
use Throwable;
use UnitEnum;

/**
 * Event
 *
 * Represents a scheduled event that can be executed.
 */
class Event
{
    use ManageAttributesTrait;
    use ManageFrequenciesTrait;

    /**
     * Environment variable carrying the background execution start time.
     */
    public const STARTED_AT_ENV = 'SCHEDULING_STARTED_AT';

    /**
     * The command string.
     *
     * @var string|null
     */
    public ?string $command = null;

    /**
     * Get the command string.
     *
     * @return string The command string
     * @throws \LogicException If command is not set
     */
    public function getCommand(): string
    {
        if ($this->command === null) {
            throw new LogicException('Command is not set for this event.');
        }

        return $this->command;
    }

    /**
     * The location that output should be sent to.
     *
     * @var string
     */
    public string $output = '/dev/null';

    /**
     * Indicates whether output should be appended.
     *
     * @var bool
     */
    public bool $shouldAppendOutput = false;

    /**
     * The array of callbacks to be run before the event is started.
     *
     * @var array<callable>
     */
    protected array $beforeCallbacks = [];

    /**
     * The array of callbacks to be run after the event is finished.
     *
     * @var array<callable>
     */
    protected array $afterCallbacks = [];

    /**
     * The output-aware callbacks to be run after the event is finished.
     *
     * @var array<callable>
     */
    protected array $afterCallbacksWithOutput = [];

    /**
     * The output-aware callbacks to be run after a successful event.
     *
     * @var array<callable>
     */
    protected array $successCallbacksWithOutput = [];

    /**
     * The output-aware callbacks to be run after a failed event.
     *
     * @var array<callable>
     */
    protected array $failureCallbacksWithOutput = [];

    /**
     * The event mutex implementation.
     *
     * @var \Crustum\Scheduling\EventMutexInterface
     */
    public EventMutexInterface $mutex;

    /**
     * Signal registry bound for the current run, when termination-signal
     * mutex release is active. Unregistered when the run finishes so
     * handlers do not accumulate across runs in the same process.
     *
     * @var \SignalHandler\Signal\SignalRegistry|null
     */
    protected ?SignalRegistry $signalRegistry = null;

    /**
     * The last time the event was checked for eligibility to run.
     * Utilized by sub-minute repeated events.
     *
     * @var \Cake\Chronos\Chronos|null
     */
    protected ?Chronos $lastChecked = null;

    /**
     * The exit status code of the command.
     *
     * @var int|null
     */
    public ?int $exitCode = null;

    /**
     * Indicates whether the event was skipped because of overlapping.
     *
     * @var bool
     */
    public bool $skippedBecauseOverlapping = false;

    /**
     * Create a new event instance.
     *
     * @param \Crustum\Scheduling\EventMutexInterface $mutex The mutex implementation
     * @param string $command The command to execute
     * @param \DateTimeZone|string|null $timezone The timezone
     */
    public function __construct(EventMutexInterface $mutex, string $command, DateTimeZone|UnitEnum|string|null $timezone = null)
    {
        $this->mutex = $mutex;
        $this->command = $command;
        $this->timezone = $timezone === null ? null : $this->normalizeTimezone($timezone);

        $this->output = $this->getDefaultOutput();

        $this->applyStoreOutputConfig();
    }

    /**
     * Get the default output depending on the OS.
     *
     * @return string The default output path
     */
    public function getDefaultOutput(): string
    {
        return DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
    }

    /**
     * Run the given event.
     *
     * @return mixed The exit code, or null when the event was skipped
     * @throws \Throwable
     */
    public function run(): mixed
    {
        $this->skippedBecauseOverlapping = false;

        if ($this->shouldSkipDueToOverlapping()) {
            $this->skippedBecauseOverlapping = true;

            return null;
        }

        $this->ensureMutexIsReleasedOnSignal();

        try {
            if ($this->isRepeatable()) {
                $this->lastChecked = Chronos::now();
                if ($this->timezone) {
                    $this->lastChecked = $this->lastChecked->setTimezone($this->timezone);
                }
            }

            $exitCode = $this->start();

            if (!$this->runInBackground) {
                $this->finish($exitCode);
            }

            return $exitCode;
        } finally {
            $this->signalRegistry?->unregister();
            $this->signalRegistry = null;
        }
    }

    /**
     * Determine if the event should skip because another process is overlapping.
     *
     * @return bool True if should skip
     */
    public function shouldSkipDueToOverlapping(): bool
    {
        if (!$this->withoutOverlapping) {
            return false;
        }

        $customExpiresAt = null;
        if ($this->isRepeatable()) {
            $customExpiresAt = $this->repeatSeconds * 2;
        }

        $created = $this->mutex->create($this, $customExpiresAt);

        if ($this->isRepeatable() && $created) {
            $this->lastChecked = Chronos::now();
            if ($this->timezone) {
                $this->lastChecked = $this->lastChecked->setTimezone($this->timezone);
            }
        }

        return !$created;
    }

    /**
     * Determine if the event has been configured to repeat multiple times per minute.
     *
     * @return bool True if repeatable
     */
    public function isRepeatable(): bool
    {
        return $this->repeatSeconds !== null;
    }

    /**
     * Determine if the event is ready to repeat.
     *
     * @return bool True if should repeat now
     */
    public function shouldRepeatNow(): bool
    {
        if (!$this->isRepeatable()) {
            return false;
        }

        if (!$this->lastChecked instanceof Chronos) {
            return false;
        }

        return $this->lastChecked->diffInSeconds(Chronos::now(), false) >= $this->repeatSeconds;
    }

    /**
     * Run the command process.
     *
     * @return int The exit code
     * @throws \Throwable
     */
    protected function start(): int
    {
        try {
            $this->callBeforeCallbacks();

            return $this->execute();
        } catch (Throwable $throwable) {
            $this->removeMutex();

            throw $throwable;
        }
    }

    /**
     * Run the command process.
     *
     * @return int The exit code
     */
    protected function execute(): int
    {
        $env = $this->runInBackground
            ? [self::STARTED_AT_ENV => (string)microtime(true)]
            : null;

        $process = Process::fromShellCommandline(
            $this->buildCommand(),
            ROOT,
            $env,
            null,
            null,
        );

        if (!$this->runInBackground) {
            return $this->runForegroundProcess($process);
        }

        return $process->run();
    }

    /**
     * Run a foreground process with output handling.
     *
     * @param \Symfony\Component\Process\Process $process The process
     * @return int The exit code
     */
    protected function runForegroundProcess(Process $process): int
    {
        if ($this->output !== $this->getDefaultOutput()) {
            return $process->run();
        }

        $process->run(static function ($type, $buffer) use ($process): void {
            if ($type === $process::ERR) {
                Log::error('Scheduled command error: ' . trim($buffer));
            }
        });

        return $process->getExitCode() ?? 1;
    }

    /**
     * Mark the command process as finished and run callbacks/cleanup.
     *
     * @param int $exitCode The exit code
     * @return void
     */
    public function finish(int $exitCode): void
    {
        $this->exitCode = $exitCode;

        try {
            $this->callAfterCallbacks();
            $this->callAfterCallbacksWithOutput();
        } finally {
            $this->removeMutex();
        }
    }

    /**
     * Call all of the "before" callbacks for the event.
     *
     * @return void
     */
    public function callBeforeCallbacks(): void
    {
        foreach ($this->beforeCallbacks as $callback) {
            $this->callEventCallback($callback);
        }
    }

    /**
     * Call all of the "after" callbacks for the event.
     *
     * @return void
     */
    public function callAfterCallbacks(): void
    {
        foreach ($this->afterCallbacks as $callback) {
            $this->callEventCallback($callback);
        }
    }

    /**
     * Call the given event callback.
     *
     * @param callable $callback The callback
     * @return mixed
     */
    protected function callEventCallback(callable $callback): mixed
    {
        return call_user_func_array($callback, $this->callbackArguments($callback));
    }

    /**
     * Call an output-aware callback with the captured command output.
     *
     * @param callable $callback The callback
     * @return mixed
     */
    protected function callOutputCallback(callable $callback): mixed
    {
        return call_user_func_array(
            $callback,
            $this->callbackArguments($callback, [], $this->capturedOutput()),
        );
    }

    /**
     * Call all output-aware after callbacks.
     *
     * @return void
     */
    protected function callAfterCallbacksWithOutput(): void
    {
        if (
            $this->afterCallbacksWithOutput === []
            && $this->successCallbacksWithOutput === []
            && $this->failureCallbacksWithOutput === []
        ) {
            return;
        }

        foreach ($this->afterCallbacksWithOutput as $callback) {
            $this->callOutputCallback($callback);
        }

        if ($this->exitCode === 0) {
            foreach ($this->successCallbacksWithOutput as $callback) {
                $this->callOutputCallback($callback);
            }
        }

        if ($this->exitCode !== 0) {
            foreach ($this->failureCallbacksWithOutput as $callback) {
                $this->callOutputCallback($callback);
            }
        }
    }

    /**
     * Get the captured command output as a stringable value.
     *
     * @return \Stringable The captured output
     */
    protected function capturedOutput(): Stringable
    {
        $contents = is_file($this->output) ? (string)file_get_contents($this->output) : '';

        return new class ($contents) implements Stringable {
            /**
             * @param string $output The captured output
             */
            public function __construct(
                private string $output,
            ) {
            }

            /**
             * @return string
             */
            public function __toString(): string
            {
                return $this->output;
            }
        };
    }

    /**
     * Build the arguments for a callback invocation.
     *
     * Closures receive this event as the first argument (output-aware
     * callbacks receive the captured output first and the event second);
     * closures that declare no parameters simply ignore the extra
     * arguments. Other callables receive the supplied parameters as-is.
     *
     * @param callable $callback The callback
     * @param array<string|int, mixed> $parameters Supplied parameters by name or position
     * @param \Stringable|null $output The captured output, when provided
     * @return array<int, mixed> The positional arguments
     */
    protected function callbackArguments(callable $callback, array $parameters = [], ?Stringable $output = null): array
    {
        if ($output instanceof Stringable) {
            return [$output, $this];
        }

        if ($callback instanceof Closure) {
            return [$this];
        }

        return array_values($parameters);
    }

    /**
     * Build the command string.
     *
     * @return string The built command
     */
    public function buildCommand(): string
    {
        return new CommandBuilder()->buildCommand($this);
    }

    /**
     * Determine if the given event should run based on the Cron expression.
     *
     * @return bool True if due
     */
    public function isDue(): bool
    {
        if (!$this->expressionPasses()) {
            return false;
        }

        if (Schedule::isInMaintenanceMode() && !$this->runsInMaintenanceMode()) {
            return false;
        }

        return true;
    }

    /**
     * Determine if the event runs in maintenance mode.
     *
     * @return bool True if runs in maintenance mode
     */
    public function runsInMaintenanceMode(): bool
    {
        return $this->evenInMaintenanceMode;
    }

    /**
     * Determine if the event runs when the scheduler is paused.
     *
     * @return bool
     */
    public function runsWhenPaused(): bool
    {
        return $this->evenWhenPaused;
    }

    /**
     * Determine if the Cron expression passes.
     *
     * @return bool True if expression passes
     */
    protected function expressionPasses(): bool
    {
        $date = Chronos::now();

        if ($this->timezone) {
            $date = $date->setTimezone($this->timezone);
        }

        return new CronExpression($this->expression)->isDue($date->toDateTimeString());
    }

    /**
     * Determine if the filters pass for the event.
     *
     * @return bool True if filters pass
     */
    public function filtersPass(): bool
    {
        $this->lastChecked = Chronos::now();
        if ($this->timezone) {
            $this->lastChecked = $this->lastChecked->setTimezone($this->timezone);
        }

        foreach ($this->filters as $callback) {
            if (!$this->callEventCallback($callback)) {
                return false;
            }
        }

        return array_all($this->rejects, fn(callable $callback): bool => !$this->callEventCallback($callback));
    }

    /**
     * Register a callback to be called before the operation.
     *
     * @param callable $callback The callback
     * @return $this
     */
    public function before(callable $callback): static
    {
        $this->beforeCallbacks[] = $callback;

        return $this;
    }

    /**
     * Register a callback to be called after the operation.
     *
     * @param callable $callback The callback
     * @return $this
     */
    public function after(callable $callback): static
    {
        return $this->then($callback);
    }

    /**
     * Register a callback to be called after the operation.
     *
     * @param callable $callback The callback
     * @return $this
     */
    public function then(callable $callback): static
    {
        $this->afterCallbacks[] = $callback;

        return $this;
    }

    /**
     * Register a callback to be called after the operation with the captured output.
     *
     * @param callable $callback The callback
     * @return $this
     */
    public function thenWithOutput(callable $callback): static
    {
        $this->ensureOutputIsBeingCaptured();
        $this->afterCallbacksWithOutput[] = $callback;

        return $this;
    }

    /**
     * Register a callback to be called if the operation succeeds.
     *
     * @param callable $callback The callback
     * @return $this
     */
    public function onSuccess(callable $callback): static
    {
        return $this->then(function () use ($callback): void {
            if ($this->exitCode === 0) {
                $this->callEventCallback($callback);
            }
        });
    }

    /**
     * Register a callback to be called if the operation succeeds, with the captured output.
     *
     * @param callable $callback The callback
     * @return $this
     */
    public function onSuccessWithOutput(callable $callback): static
    {
        $this->ensureOutputIsBeingCaptured();
        $this->successCallbacksWithOutput[] = $callback;

        return $this;
    }

    /**
     * Register a callback to be called if the operation fails.
     *
     * @param callable $callback The callback
     * @return $this
     */
    public function onFailure(callable $callback): static
    {
        return $this->then(function () use ($callback): void {
            if ($this->exitCode !== 0) {
                $this->callEventCallback($callback);
            }
        });
    }

    /**
     * Register a callback to be called if the operation fails, with the captured output.
     *
     * @param callable $callback The callback
     * @return $this
     */
    public function onFailureWithOutput(callable $callback): static
    {
        $this->ensureOutputIsBeingCaptured();
        $this->failureCallbacksWithOutput[] = $callback;

        return $this;
    }

    /**
     * Ensure that the output of the command is stored on disk in a log file.
     *
     * @return $this
     */
    public function storeOutput(): static
    {
        $this->ensureOutputIsBeingCaptured();

        return $this;
    }

    /**
     * E-mail the results of the scheduled operation.
     *
     * @param array<int, string>|string $addresses The recipient addresses
     * @param bool $onlyIfOutputExists Whether to send only when output exists
     * @return $this
     */
    public function emailOutputTo(string|array $addresses, bool $onlyIfOutputExists = true): static
    {
        $this->ensureOutputIsBeingCaptured();
        $addresses = (array)$addresses;

        return $this->then(function () use ($addresses, $onlyIfOutputExists): void {
            $this->emailOutput(new Mailer(), $addresses, $onlyIfOutputExists);
        });
    }

    /**
     * E-mail the results of the scheduled operation if it produces output.
     *
     * @param array<int, string>|string $addresses The recipient addresses
     * @return $this
     */
    public function emailWrittenOutputTo(string|array $addresses): static
    {
        return $this->emailOutputTo($addresses, true);
    }

    /**
     * E-mail the results of the scheduled operation if it fails.
     *
     * @param array<int, string>|string $addresses The recipient addresses
     * @return $this
     */
    public function emailOutputOnFailure(string|array $addresses): static
    {
        $this->ensureOutputIsBeingCaptured();
        $addresses = (array)$addresses;

        return $this->onFailure(function () use ($addresses): void {
            $this->emailOutput(new Mailer(), $addresses, false);
        });
    }

    /**
     * E-mail the output of the event to the recipients.
     *
     * @param \Cake\Mailer\Mailer $mailer The mailer
     * @param array<int, string> $addresses The recipient addresses
     * @param bool $onlyIfOutputExists Whether to send only when output exists
     * @return void
     */
    protected function emailOutput(Mailer $mailer, array $addresses, bool $onlyIfOutputExists = true): void
    {
        $text = is_file($this->output) ? (string)file_get_contents($this->output) : '';

        if ($onlyIfOutputExists && $text === '') {
            return;
        }

        $mailer->setTo($addresses)
            ->setSubject($this->getEmailSubject())
            ->deliver($text);
    }

    /**
     * Get the e-mail subject line for output results.
     *
     * @return string
     */
    protected function getEmailSubject(): string
    {
        if ($this->description) {
            return $this->description;
        }

        return sprintf('Scheduled Job Output For [%s]', $this->command);
    }

    /**
     * Register a callback to ping a given URL before the operation.
     *
     * @param string $url The URL to ping
     * @return $this
     */
    public function pingBefore(string $url): static
    {
        return $this->before($this->pingCallback($url));
    }

    /**
     * Register a callback to ping a given URL before the operation if the given condition is true.
     *
     * @param bool $value The condition value
     * @param string $url The URL to ping
     * @return $this
     */
    public function pingBeforeIf(bool $value, string $url): static
    {
        return $value ? $this->pingBefore($url) : $this;
    }

    /**
     * Register a callback to ping a given URL after the operation.
     *
     * @param string $url The URL to ping
     * @return $this
     */
    public function thenPing(string $url): static
    {
        return $this->then($this->pingCallback($url));
    }

    /**
     * Register a callback to ping a given URL after the operation if the given condition is true.
     *
     * @param bool $value The condition value
     * @param string $url The URL to ping
     * @return $this
     */
    public function thenPingIf(bool $value, string $url): static
    {
        return $value ? $this->thenPing($url) : $this;
    }

    /**
     * Register a callback to ping a given URL if the operation succeeds.
     *
     * @param string $url The URL to ping
     * @return $this
     */
    public function pingOnSuccess(string $url): static
    {
        return $this->onSuccess($this->pingCallback($url));
    }

    /**
     * Register a callback to ping a given URL if the operation succeeds and if the given condition is true.
     *
     * @param bool $value The condition value
     * @param string $url The URL to ping
     * @return $this
     */
    public function pingOnSuccessIf(bool $value, string $url): static
    {
        return $value ? $this->onSuccess($this->pingCallback($url)) : $this;
    }

    /**
     * Register a callback to ping a given URL if the operation fails.
     *
     * @param string $url The URL to ping
     * @return $this
     */
    public function pingOnFailure(string $url): static
    {
        return $this->onFailure($this->pingCallback($url));
    }

    /**
     * Register a callback to ping a given URL if the operation fails and if the given condition is true.
     *
     * @param bool $value The condition value
     * @param string $url The URL to ping
     * @return $this
     */
    public function pingOnFailureIf(bool $value, string $url): static
    {
        return $value ? $this->onFailure($this->pingCallback($url)) : $this;
    }

    /**
     * Get the callback that pings the given URL.
     *
     * @param string $url The URL to ping
     * @return \Closure The ping callback
     */
    protected function pingCallback(string $url): Closure
    {
        return function () use ($url): void {
            try {
                $this->pingUrl($url);
            } catch (Throwable $throwable) {
                Log::error('Scheduled event ping failed: ' . $throwable->getMessage());
            }
        };
    }

    /**
     * Ping the given URL.
     *
     * @param string $url The URL to ping
     * @return void
     */
    protected function pingUrl(string $url): void
    {
        $response = $this->pingHttpClient()->get($url, [], ['timeout' => 30]);

        if (!$response->isOk()) {
            Log::error(sprintf('Scheduled event ping to [%s] failed with status [%s].', $url, (string)$response->getStatusCode()));
        }
    }

    /**
     * Get the HTTP client used to send pings.
     *
     * @return \Cake\Http\Client The HTTP client
     */
    protected function pingHttpClient(): Client
    {
        return new Client();
    }

    /**
     * Get the summary of the event for display.
     *
     * @return string The summary
     */
    public function getSummaryForDisplay(): string
    {
        if (is_string($this->description)) {
            return $this->description;
        }

        return $this->buildCommand();
    }

    /**
     * Determine the next due date for an event.
     *
     * @param \DateTimeInterface|string $currentTime The current time
     * @param int $nth The nth occurrence
     * @param bool $allowCurrentDate Whether to allow current date
     * @return \Cake\Chronos\Chronos The next run date
     */
    public function nextRunDate(
        DateTimeInterface|string $currentTime = 'now',
        int $nth = 0,
        bool $allowCurrentDate = false,
    ): Chronos {
        $timezone = $this->timezone instanceof DateTimeZone ? $this->timezone->getName() : $this->timezone;

        return Chronos::instance(
            (new CronExpression($this->getExpression()))
                ->getNextRunDate($currentTime, $nth, $allowCurrentDate, $timezone),
        );
    }

    /**
     * Get the Cron expression for the event.
     *
     * @return string The cron expression
     */
    public function getExpression(): string
    {
        return $this->expression;
    }

    /**
     * Get the mutex name for the scheduled command.
     *
     * @return string The mutex name
     */
    public function mutexName(): string
    {
        $customName = $this->resolveCustomMutexName();
        if ($customName !== null) {
            return $customName;
        }

        return 'schedule-'
            . sha1($this->expression . CommandBuilder::normalizeCommandForComparison($this->command ?? ''));
    }

    /**
     * Resolve the mutex name from the custom resolver, when one is set.
     *
     * A closure resolver receives the event; a string resolver is called
     * when it names a function and used as a literal name otherwise.
     *
     * @return string|null The custom mutex name, or null when no resolver is set
     */
    protected function resolveCustomMutexName(): ?string
    {
        if ($this->mutexNameResolver === null) {
            return null;
        }

        if ($this->mutexNameResolver instanceof Closure) {
            return (string)($this->mutexNameResolver)($this);
        }

        if (is_callable($this->mutexNameResolver)) {
            return (string)call_user_func($this->mutexNameResolver, $this);
        }

        return $this->mutexNameResolver;
    }

    /**
     * Delete the mutex for the event.
     *
     * @return void
     */
    protected function removeMutex(): void
    {
        if ($this->withoutOverlapping) {
            $this->mutex->forget($this);
        }
    }

    /**
     * Ensure the mutex is released if the process receives a termination signal.
     *
     * @return void
     */
    protected function ensureMutexIsReleasedOnSignal(): void
    {
        if (
            !$this->releaseOnTerminationSignals
            || $this->runInBackground
            || !SignalRegistry::isSupported()
        ) {
            return;
        }

        $registry = new SignalRegistry();
        $this->signalRegistry = $registry;
        $release = function () use ($registry): void {
            $this->removeMutex();
            $registry->unregister();
            $this->signalRegistry = null;
            exit(1);
        };

        foreach (
            [
            Signal::SIGTERM,
            Signal::SIGINT,
            Signal::SIGQUIT,
            ] as $signal
        ) {
            $registry->register($signal, $release);
        }
    }

    /**
     * Dispatch a scheduler event.
     *
     * @param \Cake\Event\Event $event The event to dispatch
     * @return void
     */
    protected function dispatchSchedulerEvent(CakeEvent $event): void
    {
        EventManager::instance()->dispatch($event);
    }
}

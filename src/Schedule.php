<?php
declare(strict_types=1);

namespace Crustum\Scheduling;

use BackedEnum;
use BadMethodCallException;
use Cake\Cache\Cache;
use Cake\Chronos\Chronos;
use Cake\Core\Configure;
use Cake\Event\EventManager;
use Cake\Log\Log;
use Closure;
use Crustum\Scheduling\Command\BaseSchedulerCommand;
use Crustum\Scheduling\Event\SchedulePaused;
use Crustum\Scheduling\Event\ScheduleResumed;
use DateInterval;
use DateTimeInterface;
use DateTimeZone;
use RuntimeException;
use Throwable;
use UnitEnum;

/**
 * Schedule
 *
 * Central registry for all scheduled events.
 */
class Schedule
{
    /**
     * Day constants
     */
    public const SUNDAY = 0;

    public const MONDAY = 1;

    public const TUESDAY = 2;

    public const WEDNESDAY = 3;

    public const THURSDAY = 4;

    public const FRIDAY = 5;

    public const SATURDAY = 6;

    /**
     * All of the events on the schedule.
     *
     * @var array<\Crustum\Scheduling\Event>
     */
    protected array $events = [];

    /**
     * The event mutex implementation.
     *
     * @var \Crustum\Scheduling\EventMutexInterface
     */
    protected EventMutexInterface $eventMutex;

    /**
     * The scheduling mutex implementation.
     *
     * @var \Crustum\Scheduling\SchedulingMutexInterface
     */
    protected SchedulingMutexInterface $schedulingMutex;

    /**
     * The timezone the date should be evaluated on.
     *
     * @var \DateTimeZone|string|null
     */
    protected DateTimeZone|string|null $timezone = null;

    /**
     * The cache of mutex results.
     *
     * @var array<string, bool>
     */
    protected array $mutexCache = [];

    /**
     * The attributes to pass to the event.
     *
     * @var \Crustum\Scheduling\PendingEventAttributes|null
     */
    protected ?PendingEventAttributes $attributes = null;

    /**
     * The schedule group attributes stack.
     *
     * @var array<int, \Crustum\Scheduling\PendingEventAttributes>
     */
    protected array $groupStack = [];

    /**
     * Whether the schedule may be paused via cache.
     *
     * @var bool
     */
    public static bool $pausable = true;

    /**
     * Whether the schedule may be interrupted via cache.
     *
     * @var bool
     */
    public static bool $interruptible = true;

    /**
     * The callback reporting whether maintenance mode is currently active.
     *
     * @var \Closure|null
     */
    protected static ?Closure $maintenanceCallback = null;

    /**
     * Indicates if every event should only run on one server for each cron expression.
     *
     * @var bool
     */
    public static bool $alwaysOnOneServer = false;

    /**
     * Cache key used when the schedule is paused.
     *
     * @var string
     */
    public const PAUSED_CACHE_KEY = 'scheduling:paused';

    /**
     * Cache key used when the schedule run should interrupt.
     *
     * @var string
     */
    public const INTERRUPT_CACHE_KEY = 'scheduling:interrupt';

    /**
     * Create a new schedule instance.
     *
     * @param \DateTimeZone|string|null $timezone The timezone
     * @param \Crustum\Scheduling\EventMutexInterface|null $eventMutex The event mutex
     * @param \Crustum\Scheduling\SchedulingMutexInterface|null $schedulingMutex The scheduling mutex
     */
    public function __construct(
        DateTimeZone|UnitEnum|string|null $timezone = null,
        ?EventMutexInterface $eventMutex = null,
        ?SchedulingMutexInterface $schedulingMutex = null,
    ) {
        $this->timezone = $timezone instanceof UnitEnum ? $this->enumToString($timezone) : $timezone;
        $this->eventMutex = $eventMutex ?? new CacheEventMutex();
        $this->schedulingMutex = $schedulingMutex ?? new CacheSchedulingMutex();
    }

    /**
     * Add a new callback event to the schedule.
     *
     * @param callable|string $callback The callback
     * @param array<mixed> $parameters The parameters
     * @return \Crustum\Scheduling\CallbackEvent
     */
    public function call(string|callable $callback, array $parameters = []): CallbackEvent
    {
        $event = new CallbackEvent(
            $this->eventMutex,
            $callback,
            $parameters,
            $this->timezone,
        );
        $this->events[] = $event;
        $this->mergePendingAttributes($event);

        return $event;
    }

    /**
     * Add a new CakePHP command event to the schedule.
     *
     * @param string $command The command
     * @param array<mixed> $parameters The parameters
     * @return \Crustum\Scheduling\Event
     */
    public function command(string $command, array $parameters = []): Event
    {
        $remainder = CommandBuilder::stripCakeCommandPrefix($command);
        if ($remainder !== null) {
            $command = trim($remainder);
        }

        if ($parameters !== []) {
            $command .= ' ' . $this->compileParameters($parameters);
        }

        $cakeCommand = CommandBuilder::getCakeCommandPrefix();

        return $this->exec($cakeCommand . $command);
    }

    /**
     * Add a new command event to the schedule.
     *
     * @param string $command The command
     * @param array<mixed> $parameters The parameters
     * @return \Crustum\Scheduling\Event
     */
    public function exec(string $command, array $parameters = []): Event
    {
        if ($parameters !== []) {
            $command .= ' ' . $this->compileParameters($parameters);
        }

        $event = new Event($this->eventMutex, $command, $this->timezone);
        $this->events[] = $event;
        $this->mergePendingAttributes($event);

        return $event;
    }

    /**
     * Create new schedule group.
     *
     * @param \Closure $events The events closure
     * @return void
     * @throws \RuntimeException
     */
    public function group(Closure $events): void
    {
        if (!$this->attributes instanceof PendingEventAttributes) {
            throw new RuntimeException(
                'Invoke an attribute method such as Schedule::daily() before defining a schedule group.',
            );
        }

        $this->groupStack[] = $this->attributes;
        $this->attributes = null;

        $events($this);

        array_pop($this->groupStack);
    }

    /**
     * Merge the current group attributes with the given event.
     *
     * @param \Crustum\Scheduling\Event $event The event
     * @return void
     */
    protected function mergePendingAttributes(Event $event): void
    {
        if (isset($this->attributes)) {
            $this->attributes->mergeAttributes($event);

            $this->attributes = null;

            return;
        }

        if ($this->groupStack !== []) {
            $group = end($this->groupStack);

            $group->mergeAttributes($event);
        }
    }

    /**
     * Compile parameters for a command.
     *
     * @param array<mixed> $parameters The parameters
     * @return string The compiled parameters
     */
    protected function compileParameters(array $parameters): string
    {
        $compiled = [];

        foreach ($parameters as $key => $value) {
            if (is_array($value)) {
                $compiled[] = $this->compileArrayInput($key, $value);
            } else {
                $valueString = (string)$value;
                if (!is_numeric($value) && !preg_match('/^(-.$|--.*)/i', $valueString)) {
                    $valueString = $this->escapeArgument($valueString);
                }

                $keyString = (string)$key;
                $compiled[] = is_numeric($key) ? $valueString : "{$keyString}={$valueString}";
            }
        }

        return implode(' ', $compiled);
    }

    /**
     * Compile array input for a command.
     *
     * @param string|int $key The key
     * @param array<mixed> $value The value
     * @return string The compiled input
     */
    public function compileArrayInput(string|int $key, array $value): string
    {
        $compiled = [];

        foreach ($value as $item) {
            $itemString = (string)$item;
            $compiled[] = $this->escapeArgument($itemString);
        }

        $keyString = (string)$key;
        if (str_starts_with($keyString, '--')) {
            $compiled = array_map(static fn($item): string => "{$keyString}={$item}", $compiled);
        } elseif (str_starts_with($keyString, '-')) {
            $compiled = array_map(static fn($item): string => "{$keyString} {$item}", $compiled);
        }

        return implode(' ', $compiled);
    }

    /**
     * Escape an argument for shell execution.
     *
     * @param string $argument The argument
     * @return string The escaped argument
     */
    protected function escapeArgument(string $argument): string
    {
        return CommandBuilder::escapeArgument($argument);
    }

    /**
     * Determine if the server is allowed to run this event.
     *
     * @param \Crustum\Scheduling\Event $event The event
     * @param \DateTimeInterface $time The time
     * @return bool True if server should run
     */
    public function serverShouldRun(Event $event, DateTimeInterface $time): bool
    {
        $cacheKey = $event->mutexName() . $time->format('Hi');

        return $this->mutexCache[$cacheKey] ??= $this->schedulingMutex->create($event, $time);
    }

    /**
     * Get all of the events on the schedule that are due.
     *
     * @return array<\Crustum\Scheduling\Event>
     */
    public function dueEvents(): array
    {
        return array_filter($this->events(), static fn(Event $event): bool => $event->isDue());
    }

    /**
     * Get all of the events on the schedule.
     *
     * @return array<\Crustum\Scheduling\Event>
     */
    public function events(): array
    {
        if (static::$alwaysOnOneServer) {
            foreach ($this->events as $event) {
                if ($event instanceof CallbackEvent && $event->getDescription() === null) {
                    continue;
                }

                $event->onOneServer();
            }
        }

        return $this->events;
    }

    /**
     * Configure the callback reporting whether maintenance mode is active.
     *
     * The callback receives no arguments and returns true while the
     * application is in maintenance mode. It may consult any host-owned
     * signal (a cache flag, a lock file, a database row, ...); keep it
     * cheap, as it is evaluated for every due check. Passing null (the
     * default) disables maintenance mode entirely.
     *
     * @param callable|null $callback The maintenance callback, or null to disable
     * @return void
     */
    public static function setMaintenanceCallback(?callable $callback): void
    {
        static::$maintenanceCallback = $callback === null ? null : Closure::fromCallable($callback);
    }

    /**
     * Determine whether maintenance mode is currently active.
     *
     * @return bool True when a maintenance callback is configured and reports active
     */
    public static function isInMaintenanceMode(): bool
    {
        if (static::$maintenanceCallback === null) {
            return false;
        }

        try {
            return (bool)(static::$maintenanceCallback)();
        } catch (Throwable $throwable) {
            Log::error(sprintf('Maintenance callback failed: %s', $throwable->getMessage()));

            return false;
        }
    }

    /**
     * Disable pause and interrupt cache polling for this process.
     *
     * @return void
     */
    public static function withoutInterruptionPolling(): void
    {
        static::$pausable = false;
        static::$interruptible = false;
    }

    /**
     * Get the cache store used for schedule control flags.
     *
     * @return string
     */
    public static function controlCacheStore(): string
    {
        return (string)(Configure::read('Scheduling.mutex_store') ?? 'scheduler');
    }

    /**
     * Pause scheduled task processing.
     *
     * @param \Crustum\Scheduling\Command\BaseSchedulerCommand|null $subject The dispatching command, when called from one
     * @return void
     */
    public static function pause(?BaseSchedulerCommand $subject = null): void
    {
        if (!static::$pausable) {
            return;
        }

        Cache::write(static::PAUSED_CACHE_KEY, true, static::controlCacheStore());

        EventManager::instance()->dispatch(new SchedulePaused($subject));
    }

    /**
     * Resume scheduled task processing.
     *
     * @param \Crustum\Scheduling\Command\BaseSchedulerCommand|null $subject The dispatching command, when called from one
     * @return void
     */
    public static function resume(?BaseSchedulerCommand $subject = null): void
    {
        Cache::delete(static::PAUSED_CACHE_KEY, static::controlCacheStore());

        EventManager::instance()->dispatch(new ScheduleResumed($subject));
    }

    /**
     * Broadcast an interrupt signal for the current schedule run.
     *
     * @return void
     */
    public static function interrupt(): void
    {
        if (!static::$interruptible) {
            return;
        }

        Cache::write(
            static::INTERRUPT_CACHE_KEY,
            self::timestampMs(Chronos::now()),
            static::controlCacheStore(),
        );
    }

    /**
     * Determine if the schedule is paused.
     *
     * @return bool
     */
    public static function isPaused(): bool
    {
        if (!static::$pausable) {
            return false;
        }

        return (bool)Cache::read(static::PAUSED_CACHE_KEY, static::controlCacheStore());
    }

    /**
     * Determine if the schedule run should be interrupted.
     *
     * Anchored to the given start time so a signal broadcast after the run
     * started interrupts it, while a stale signal from an earlier run does not.
     *
     * @param \DateTimeInterface $since The run start time to compare against
     * @return bool
     */
    public static function shouldInterrupt(DateTimeInterface $since): bool
    {
        if (!static::$interruptible) {
            return false;
        }

        $interruptedAt = Cache::read(static::INTERRUPT_CACHE_KEY, static::controlCacheStore());

        return is_numeric($interruptedAt)
                && (int)$interruptedAt >= self::timestampMs($since);
    }

    /**
     * Determine if the schedule has been interrupted since the given time.
     *
     * @param \DateTimeInterface $time The time to compare against
     * @return bool True if an interrupt signal was broadcast at or after the given time
     */
    public function hasBeenInterruptedSince(DateTimeInterface $time): bool
    {
        if (!static::$interruptible) {
            return false;
        }

        $interruptedAt = Cache::read(static::INTERRUPT_CACHE_KEY, static::controlCacheStore());

        return is_numeric($interruptedAt) && (int)$interruptedAt >= self::timestampMs($time);
    }

    /**
     * Get the millisecond timestamp for the given time.
     *
     * @param \DateTimeInterface $time The time
     * @return int Milliseconds since the Unix epoch
     */
    protected static function timestampMs(DateTimeInterface $time): int
    {
        return ((int)$time->format('U') * 1000) + (int)$time->format('v');
    }

    /**
     * Ensure the interrupt signal is cleared.
     *
     * @return void
     */
    public static function clearInterruptSignal(): void
    {
        Cache::delete(static::INTERRUPT_CACHE_KEY, static::controlCacheStore());
    }

    /**
     * Indicate that every event on the schedule should only run on one server for each cron expression.
     *
     * @param bool $value Whether to enable the behavior
     * @return void
     */
    public static function alwaysOnOneServer(bool $value = true): void
    {
        static::$alwaysOnOneServer = $value;
    }

    /**
     * Register a callback to be invoked when a scheduled task runs for longer than a given amount of time.
     *
     * Threshold numerics are milliseconds (Cake runtimes are recorded in milliseconds).
     * `DateInterval` months/years are approximated (30/365 days).
     *
     * @param \DateTimeInterface|\DateInterval|float|int $threshold Threshold in milliseconds (numeric) or point/span to convert
     * @param callable $handler Callback invoked with the event and runtime in milliseconds
     * @return void
     */
    public function whenTaskRunsLongerThan(DateTimeInterface|DateInterval|float|int $threshold, callable $handler): void
    {
        if ($threshold instanceof DateTimeInterface) {
            $thresholdMs = (float)max(0, $threshold->getTimestamp() - time()) * 1000.0;
        } elseif ($threshold instanceof DateInterval) {
            $thresholdMs =
                (float)(
                    ((($threshold->y * 365) + ($threshold->m * 30) + $threshold->d) * 86_400)
                    + ($threshold->h * 3600)
                    + ($threshold->i * 60)
                    + $threshold->s
                ) * 1000.0;
        } else {
            $thresholdMs = (float)$threshold;
        }

        $listener = static function ($event) use ($thresholdMs, $handler): void {
            $task = $event->getData('event');
            if (
                $event->getName() === 'Scheduling.ScheduledTaskFinished'
                && $task !== null
                && ($task->exitCode ?? 0) !== 0
                && !$task->runInBackground
            ) {
                return;
            }

            $runtime = $event->getData('runtime');
            if (!is_numeric($runtime) || (float)$runtime <= $thresholdMs) {
                return;
            }

            $handler($event->getData('event'), (float)$runtime);
        };

        EventManager::instance()->on('Scheduling.ScheduledTaskFinished', $listener);
        EventManager::instance()->on('Scheduling.ScheduledTaskFailed', $listener);
    }

    /**
     * Specify the cache store that should be used to store mutexes.
     *
     * @param \UnitEnum|string $store The cache store
     * @return $this
     */
    public function useCache(UnitEnum|string $store)
    {
        $store = $this->enumToString($store);

        if ($this->eventMutex instanceof CacheAwareInterface) {
            $this->eventMutex->useStore($store);
        }

        if ($this->schedulingMutex instanceof CacheAwareInterface) {
            $this->schedulingMutex->useStore($store);
        }

        return $this;
    }

    /**
     * Resolve an enum or string to a string value.
     *
     * @param \UnitEnum|string $value Enum or string value
     * @return string
     */
    protected function enumToString(UnitEnum|string $value): string
    {
        if ($value instanceof BackedEnum) {
            return (string)$value->value;
        }

        if ($value instanceof UnitEnum) {
            return $value->name;
        }

        return $value;
    }

    /**
     * Dynamically handle calls into the schedule instance.
     *
     * @param string $method The method name
     * @param array<mixed> $parameters The parameters
     * @return mixed
     * @throws \BadMethodCallException
     */
    public function __call(string $method, array $parameters): mixed
    {
        if (
            method_exists(PendingEventAttributes::class, $method)
            || in_array($method, PendingEventAttributes::DEFERRED_EVENT_METHODS, true)
        ) {
            if ($this->attributes === null) {
                $this->attributes = $this->groupStack !== []
                    ? clone end($this->groupStack)
                    : new PendingEventAttributes($this);
            }

            return $this->attributes->$method(...$parameters);
        }

        throw new BadMethodCallException(sprintf(
            'Method %s::%s does not exist.',
            static::class,
            $method,
        ));
    }
}

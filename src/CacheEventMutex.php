<?php
declare(strict_types=1);

namespace Crustum\Scheduling;

use Cake\Lock\AcquiredLock;
use Cake\Lock\Lock;

/**
 * Lock Event Mutex
 *
 * Cake Lock based implementation of event mutex for preventing overlapping executions.
 * The store names a Cake Lock configuration; when no such configuration exists the
 * plugin bootstrap registers a File lock default under the same name.
 */
class CacheEventMutex implements EventMutexInterface, CacheAwareInterface
{
    /**
     * The lock configuration that should be used.
     *
     * @var string
     */
    public string $store = 'scheduler_mutex';

    /**
     * Locks acquired in this process, keyed by lock configuration and mutex name.
     *
     * Acquired locks must be retained for the process lifetime: a lock releases
     * itself when the acquired lock object is destructed, so a temporary mutex
     * instance must not let its lock fall out of scope.
     *
     * @var array<string, \Cake\Lock\AcquiredLock>
     */
    protected static array $locks = [];

    /**
     * Attempt to obtain an event mutex for the given event.
     *
     * @param \Crustum\Scheduling\Event $event The event
     * @param int|null $customTtlSeconds Custom TTL in seconds (optional)
     * @return bool True if mutex was created successfully
     */
    public function create(Event $event, ?int $customTtlSeconds = null): bool
    {
        $key = $this->store . "\0" . $event->mutexName();

        if (isset(static::$locks[$key])) {
            if (!static::$locks[$key]->isExpired() && Lock::isLocked($event->mutexName(), $this->store)) {
                return false;
            }

            static::$locks[$key]->release();
            unset(static::$locks[$key]);
        }

        $lock = Lock::acquire($event->mutexName(), $customTtlSeconds ?? $event->expiresAt * 60, $this->store);

        if (!$lock instanceof AcquiredLock) {
            return false;
        }

        static::$locks[$key] = $lock;

        return true;
    }

    /**
     * Determine if an event mutex exists for the given event.
     *
     * @param \Crustum\Scheduling\Event $event The event
     * @param int|null $customTtlSeconds Custom TTL in seconds (unused, kept for interface compatibility)
     * @return bool True if mutex exists and is still valid
     */
    public function exists(Event $event, ?int $customTtlSeconds = null): bool
    {
        return Lock::isLocked($event->mutexName(), $this->store);
    }

    /**
     * Clear the event mutex for the given event.
     *
     * @param \Crustum\Scheduling\Event $event The event
     * @return void
     */
    public function forget(Event $event): void
    {
        $name = $event->mutexName();
        $key = $this->store . "\0" . $name;

        if (isset(static::$locks[$key])) {
            static::$locks[$key]->release();
            unset(static::$locks[$key]);

            return;
        }

        Lock::forceRelease($name, $this->store);
    }

    /**
     * Specify the lock configuration that should be used.
     *
     * @param string $store The lock configuration name
     * @return static
     */
    public function useStore(string $store): static
    {
        $this->store = $store;

        return $this;
    }
}

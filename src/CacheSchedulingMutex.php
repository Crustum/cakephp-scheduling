<?php
declare(strict_types=1);

namespace Crustum\Scheduling;

use Cake\Lock\AcquiredLock;
use Cake\Lock\Lock;
use DateTimeInterface;

/**
 * Lock Scheduling Mutex
 *
 * Cake Lock based implementation of scheduling mutex for single-server execution.
 * The store names a Cake Lock configuration; when no such configuration exists the
 * plugin bootstrap registers a File lock default under the same name.
 */
class CacheSchedulingMutex implements SchedulingMutexInterface, CacheAwareInterface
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
     * instance must not let its lock fall out of scope. Expired entries are
     * pruned lazily.
     *
     * @var array<string, \Cake\Lock\AcquiredLock>
     */
    protected static array $locks = [];

    /**
     * Attempt to obtain a scheduling mutex for the given event.
     *
     * @param \Crustum\Scheduling\Event $event The event
     * @param \DateTimeInterface $time The time
     * @return bool True if mutex was created successfully
     */
    public function create(Event $event, DateTimeInterface $time): bool
    {
        $this->pruneExpired();

        $name = $event->mutexName() . $time->format('Hi');
        $key = $this->store . "\0" . $name;

        if (isset(static::$locks[$key])) {
            if (Lock::isLocked($name, $this->store)) {
                return false;
            }

            static::$locks[$key]->release();
            unset(static::$locks[$key]);
        }

        $lock = Lock::acquire($name, 3600, $this->store);

        if (!$lock instanceof AcquiredLock) {
            return false;
        }

        static::$locks[$key] = $lock;

        return true;
    }

    /**
     * Determine if a scheduling mutex exists for the given event.
     *
     * @param \Crustum\Scheduling\Event $event The event
     * @param \DateTimeInterface $time The time
     * @return bool True if mutex exists and is still valid
     */
    public function exists(Event $event, DateTimeInterface $time): bool
    {
        $this->pruneExpired();

        return Lock::isLocked($event->mutexName() . $time->format('Hi'), $this->store);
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

    /**
     * Drop retained locks whose TTL has elapsed.
     *
     * @return void
     */
    protected function pruneExpired(): void
    {
        foreach (static::$locks as $key => $lock) {
            if ($lock->isExpired()) {
                unset(static::$locks[$key]);
            }
        }
    }
}

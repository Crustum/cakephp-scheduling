<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Test\TestCase;

use Cake\Lock\Engine\FileLockEngine;
use Cake\Lock\Lock;
use Cake\TestSuite\TestCase;
use Crustum\Scheduling\CacheEventMutex;
use Crustum\Scheduling\CacheEventMutex as Mutex;
use Crustum\Scheduling\Event;

class CacheEventMutexTest extends TestCase
{
    /**
     * @var array<int, \Crustum\Scheduling\Event>
     */
    private array $events = [];

    private function createEvent(string $command): Event
    {
        $mutex = new Mutex();
        $event = new Event($mutex, $command);
        $this->events[] = $event;

        return $event;
    }

    protected function setUp(): void
    {
        parent::setUp();

        Lock::drop('test');
        Lock::setConfig('test', [
            'className' => FileLockEngine::class,
            'path' => TMP . 'scheduler_mutex_test_locks' . DS,
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->events as $event) {
            Lock::forceRelease($event->mutexName(), 'test');
        }
        $this->events = [];

        Lock::drop('test');
        parent::tearDown();
    }

    public function testMutexPreventsDuplicateExecution(): void
    {
        $mutex = new CacheEventMutex();
        $mutex->useStore('test');

        $event = $this->createEvent('php -v');

        // First creation should succeed
        $this->assertTrue($mutex->create($event));

        // Second creation from another instance should fail (already locked)
        $other = new CacheEventMutex();
        $other->useStore('test');
        $this->assertFalse($other->create($event));
    }

    public function testMutexLockIsRetainedUntilForget(): void
    {
        $mutex = new CacheEventMutex();
        $mutex->useStore('test');

        $event = $this->createEvent('php -v');

        $this->assertTrue($mutex->create($event));
        $this->assertTrue($mutex->exists($event));

        $mutex->forget($event);

        $this->assertFalse($mutex->exists($event));
        $this->assertTrue($mutex->create($event));
    }

    public function testMutexCanBeCleared(): void
    {
        $mutex = new CacheEventMutex();
        $mutex->useStore('test');

        $event = $this->createEvent('php -v');

        // Create mutex
        $this->assertTrue($mutex->create($event));
        $this->assertTrue($mutex->exists($event));

        // Clear mutex
        $mutex->forget($event);
        $this->assertFalse($mutex->exists($event));
    }

    public function testMutexForgetFromAnotherInstanceReleasesLock(): void
    {
        $mutex = new CacheEventMutex();
        $mutex->useStore('test');

        $event = $this->createEvent('php -v');

        $this->assertTrue($mutex->create($event));

        $other = new CacheEventMutex();
        $other->useStore('test');
        $other->forget($event);

        $this->assertFalse($mutex->exists($event));
    }

    public function testMutexWorksWithDifferentEvents(): void
    {
        $mutex = new CacheEventMutex();
        $mutex->useStore('test');

        $event1 = $this->createEvent('php -v');
        $event2 = $this->createEvent('php -m');

        // Both should be able to create mutexes independently
        $this->assertTrue($mutex->create($event1));
        $this->assertTrue($mutex->create($event2));

        // Both should exist
        $this->assertTrue($mutex->exists($event1));
        $this->assertTrue($mutex->exists($event2));
    }

    public function testMutexHandlesCustomTtl(): void
    {
        $mutex = new CacheEventMutex();
        $mutex->useStore('test');

        $event = $this->createEvent('php -v');

        // Create with custom TTL
        $this->assertTrue($mutex->create($event, 300)); // 5 minutes

        // Should exist
        $this->assertTrue($mutex->exists($event));
    }

    public function testExistsDoesNotAcquireTheLock(): void
    {
        $mutex = new CacheEventMutex();
        $mutex->useStore('test');

        $event = $this->createEvent('php -v');

        $this->assertFalse($mutex->exists($event));
        $this->assertFalse(Lock::isLocked($event->mutexName(), 'test'));
        $this->assertTrue($mutex->create($event));
    }

    public function testMutexNameIsConsistent(): void
    {
        new CacheEventMutex();
        $event = $this->createEvent('php -v');

        $name1 = $event->mutexName();
        $name2 = $event->mutexName();

        $this->assertSame($name1, $name2);
        $this->assertNotEmpty($name1);
    }
}

<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Test\TestCase;

use Cake\Chronos\Chronos;
use Cake\Lock\Engine\FileLockEngine;
use Cake\Lock\Lock;
use Cake\TestSuite\TestCase;
use Crustum\Scheduling\CacheEventMutex;
use Crustum\Scheduling\CacheSchedulingMutex;
use Crustum\Scheduling\Event;

class CacheSchedulingMutexTest extends TestCase
{
    /**
     * @var array<int, string>
     */
    private array $releasedKeys = [];

    private function createEvent(string $command): Event
    {
        return new Event(new CacheEventMutex(), $command);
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
        foreach ($this->releasedKeys as $key) {
            Lock::forceRelease($key, 'test');
        }
        $this->releasedKeys = [];

        Lock::drop('test');
        parent::tearDown();
    }

    public function testSchedulingMutexAllowsOnlyFirstServerInTheSameMinute(): void
    {
        $event = $this->createEvent('php -v');
        $time = Chronos::parse('2026-01-01 09:30:00');
        $this->releasedKeys[] = $event->mutexName() . $time->format('Hi');

        $first = new CacheSchedulingMutex();
        $first->useStore('test');

        $second = new CacheSchedulingMutex();
        $second->useStore('test');

        $this->assertTrue($first->create($event, $time));
        $this->assertTrue($second->exists($event, $time));
        $this->assertFalse($second->create($event, $time));
    }

    public function testSchedulingMutexAllowsDifferentMinutes(): void
    {
        $event = $this->createEvent('php -v');
        $time = Chronos::parse('2026-01-01 09:30:00');
        $later = Chronos::parse('2026-01-01 09:31:00');
        $this->releasedKeys[] = $event->mutexName() . $time->format('Hi');
        $this->releasedKeys[] = $event->mutexName() . $later->format('Hi');

        $mutex = new CacheSchedulingMutex();
        $mutex->useStore('test');

        $this->assertTrue($mutex->create($event, $time));
        $this->assertTrue($mutex->create($event, $later));
        $this->assertTrue($mutex->exists($event, $time));
        $this->assertTrue($mutex->exists($event, $later));
    }
}

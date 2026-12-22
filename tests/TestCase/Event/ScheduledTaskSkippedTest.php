<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Test\TestCase\Event;

use Cake\TestSuite\TestCase;
use Crustum\Scheduling\CacheEventMutex;
use Crustum\Scheduling\Event;
use Crustum\Scheduling\Event\ScheduledTaskSkipped;
use Crustum\Scheduling\ScheduledTaskSkipReasonEnum;

class ScheduledTaskSkippedTest extends TestCase
{
    public function testReasonDefaultsToNull(): void
    {
        $event = new Event(new CacheEventMutex(), 'php -v');

        $skipped = new ScheduledTaskSkipped($event);

        $this->assertSame('Scheduling.ScheduledTaskSkipped', $skipped->getName());
        $this->assertSame($event, $skipped->getData('event'));
        $this->assertNull($skipped->getData('reason'));
    }

    public function testReasonCarriesEnumValue(): void
    {
        $event = new Event(new CacheEventMutex(), 'php -v');

        $skipped = new ScheduledTaskSkipped($event, ScheduledTaskSkipReasonEnum::RanOnAnotherServer);

        $this->assertSame('ran_on_another_server', $skipped->getData('reason'));
    }

    public function testReasonAcceptsString(): void
    {
        $event = new Event(new CacheEventMutex(), 'php -v');

        $skipped = new ScheduledTaskSkipped($event, 'paused');

        $this->assertSame('paused', $skipped->getData('reason'));
    }
}

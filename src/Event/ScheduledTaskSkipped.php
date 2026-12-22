<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Event;

use Cake\Event\Event;
use Crustum\Scheduling\Event as ScheduledEvent;
use Crustum\Scheduling\ScheduledTaskSkipReasonEnum;

/**
 * Scheduled Task Skipped Event
 *
 * Dispatched when a scheduled task is skipped due to filters.
 *
 * @extends \Cake\Event\Event<\Crustum\Scheduling\Event>
 */
class ScheduledTaskSkipped extends Event
{
    /**
     * Create a new event instance.
     *
     * @param \Crustum\Scheduling\Event $event The scheduled event
     * @param \Crustum\Scheduling\ScheduledTaskSkipReasonEnum|string|null $reason Why the task was skipped
     */
    public function __construct(ScheduledEvent $event, ScheduledTaskSkipReasonEnum|string|null $reason = null)
    {
        parent::__construct('Scheduling.ScheduledTaskSkipped', $event, [
            'event' => $event,
            'reason' => $reason instanceof ScheduledTaskSkipReasonEnum ? $reason->value : $reason,
        ]);
    }
}

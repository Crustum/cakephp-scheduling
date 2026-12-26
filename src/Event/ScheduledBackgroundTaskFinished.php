<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Event;

use Cake\Event\Event;
use Crustum\Scheduling\Command\BaseSchedulerCommand;
use Crustum\Scheduling\Event as ScheduledEvent;

/**
 * Scheduled Background Task Finished Event
 *
 * Dispatched when a background scheduled task has finished.
 *
 * @extends \Cake\Event\Event<\Crustum\Scheduling\Command\BaseSchedulerCommand>
 */
class ScheduledBackgroundTaskFinished extends Event
{
    /**
     * Create a new event instance.
     *
     * @param \Crustum\Scheduling\Command\BaseSchedulerCommand $subject The command that triggered this event
     * @param \Crustum\Scheduling\Event $event The scheduled event
     * @param float|null $runtime The execution time in seconds, or null when the start time is unknown
     */
    public function __construct(BaseSchedulerCommand $subject, ScheduledEvent $event, ?float $runtime = null)
    {
        parent::__construct('Scheduling.ScheduledBackgroundTaskFinished', $subject, [
            'event' => $event,
            'runtime' => $runtime,
        ]);
    }
}

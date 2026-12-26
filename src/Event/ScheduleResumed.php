<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Event;

use Cake\Event\Event;
use Crustum\Scheduling\Command\BaseSchedulerCommand;

/**
 * Schedule Resumed Event
 *
 * Dispatched when scheduled task processing has been resumed.
 *
 * @extends \Cake\Event\Event<\Crustum\Scheduling\Command\BaseSchedulerCommand>
 */
class ScheduleResumed extends Event
{
    /**
     * Create a new event instance.
     *
     * @param \Crustum\Scheduling\Command\BaseSchedulerCommand|null $subject The command that resumed the schedule, when dispatched from a command
     */
    public function __construct(?BaseSchedulerCommand $subject = null)
    {
        parent::__construct('Scheduling.ScheduleResumed', $subject);
    }
}

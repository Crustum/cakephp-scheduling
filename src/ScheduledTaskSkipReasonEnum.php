<?php
declare(strict_types=1);

namespace Crustum\Scheduling;

/**
 * Scheduled Task Skip Reason
 *
 * Why a scheduled task was skipped.
 */
enum ScheduledTaskSkipReasonEnum: string
{
    case ConditionNotMet = 'condition_not_met';
    case Paused = 'paused';
    case RanOnAnotherServer = 'ran_on_another_server';
}

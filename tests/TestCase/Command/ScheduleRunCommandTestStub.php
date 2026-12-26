<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Test\TestCase\Command;

use Cake\Chronos\Chronos;
use Cake\Console\ConsoleIo;
use Cake\Console\TestSuite\StubConsoleOutput;
use Crustum\Scheduling\Command\ScheduleRunCommand;

class ScheduleRunCommandTestStub extends ScheduleRunCommand
{
    /**
     * @param array<\Crustum\Scheduling\Event> $events The repeatable events
     * @param \Cake\Chronos\Chronos $startedAt The run start time
     * @return bool True when any repeat run failed
     */
    public function repeatEventsPublic(array $events, Chronos $startedAt): bool
    {
        $out = new StubConsoleOutput();

        return $this->repeatEvents($events, new ConsoleIo($out, $out), true, $startedAt);
    }
}

<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Test\TestCase\Command;

use Cake\Chronos\Chronos;
use Cake\Console\ConsoleIo;
use Cake\Console\TestSuite\StubConsoleOutput;
use Closure;
use Crustum\Scheduling\Command\ScheduleRunCommand;

class ScheduleRunCommandTestStub extends ScheduleRunCommand
{
    public int $sleepTicks = 0;

    /**
     * @var null|\Closure
     */
    public ?Closure $onSleep = null;

    /**
     * Whether each sleep tick advances the test clock by 100 milliseconds.
     *
     * @var bool
     */
    public bool $advanceClock = false;

    /**
     * @param array<\Crustum\Scheduling\Event> $events The repeatable events
     * @param \Cake\Chronos\Chronos $startedAt The run start time
     * @return bool True when any repeat run failed
     */
    public function repeatEventsPublic(array $events, Chronos $startedAt): bool
    {
        $out = new StubConsoleOutput();
        $this->setIo(new ConsoleIo($out, $out));

        return $this->repeatEvents($events, true, $startedAt);
    }

    protected function sleep(): void
    {
        $this->sleepTicks++;

        if ($this->advanceClock) {
            Chronos::setTestNow(Chronos::now()->modify('+100 milliseconds'));
        } else {
            usleep(100_000);
        }

        if ($this->onSleep instanceof Closure) {
            ($this->onSleep)($this);
        }
    }
}

<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Test\TestCase\Command;

use Crustum\Scheduling\Command\ScheduleWorkCommand;
use SignalHandler\Signal\SignalRegistry;
use Symfony\Component\Process\Process;

class ScheduleWorkCommandTestStub extends ScheduleWorkCommand
{
    public int $ticks = 0;

    /**
     * @var null|callable
     */
    public mixed $onTick = null;

    /**
     * @var array<int, \Symfony\Component\Process\Process>
     */
    protected array $queuedExecutions = [];

    protected int $launched = 0;

    /**
     * @param array<int, \Symfony\Component\Process\Process> $executions Executions to hand out
     * @return void
     */
    public function queueExecutions(array $executions): void
    {
        $this->queuedExecutions = $executions;
    }

    public function markShouldQuit(): void
    {
        $this->shouldQuit = true;
    }

    public function setMaxRuns(int $maxRuns): void
    {
        $this->maxRuns = $maxRuns;
    }

    public function launchedCount(): int
    {
        return $this->launched;
    }

    public function callListenForSignals(): void
    {
        $this->listenForSignals();
    }

    public function shouldQuitState(): bool
    {
        return $this->shouldQuit;
    }

    public function fireSignal(int $signal): void
    {
        $registry = $this->getSignalRegistry();
        if ($registry instanceof SignalRegistry) {
            $registry->handle($signal);
        }
    }

    protected function sleep(): void
    {
        $this->ticks++;
        if ($this->onTick !== null) {
            ($this->onTick)($this);
        }
    }

    protected function createRunProcess(string $command): Process
    {
        $this->launched++;

        return array_shift($this->queuedExecutions) ?? parent::createRunProcess($command);
    }
}

<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Command;

use Cake\Chronos\Chronos;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Crustum\Scheduling\CommandBuilder;
use SignalHandler\Command\Trait\SignalHandlerTrait;
use SignalHandler\Signal\Signal;
use Symfony\Component\Process\Process;

/**
 * Schedule Work Command
 *
 * Continuously runs the scheduler in development mode by spawning a
 * separate `schedule run` process at each minute boundary.
 */
class ScheduleWorkCommand extends BaseSchedulerCommand
{
    use SignalHandlerTrait;

    /**
     * Whether a stop signal has been received.
     *
     * @var bool
     */
    protected bool $shouldQuit = false;

    /**
     * Maximum number of `schedule run` executions to launch (0 = unlimited).
     *
     * @var int
     */
    protected int $maxRuns = 0;

    /**
     * @inheritDoc
     */
    public static function defaultName(): string
    {
        return 'schedule work';
    }

    /**
     * Get the description.
     *
     * @return string
     */
    public static function getDescription(): string
    {
        return 'Continuously run the scheduler in development mode';
    }

    /**
     * Hook method for defining this command's option parser.
     *
     * @param \Cake\Console\ConsoleOptionParser $parser The parser to be defined
     * @return \Cake\Console\ConsoleOptionParser The built parser.
     */
    protected function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        $parser = parent::buildOptionParser($parser);
        $parser->setDescription(self::getDescription())
            ->addOption('run-output-file', [
                'help' => 'The file to direct `schedule run` output to',
            ])
            ->addOption('max-runs', [
                'short' => 'm',
                'help' => 'Maximum number of scheduler runs before stopping (0 = unlimited)',
                'default' => '0',
            ]);

        return $parser;
    }

    /**
     * Implement this method with your command's logic.
     *
     * @param \Cake\Console\Arguments $args The command arguments.
     * @param \Cake\Console\ConsoleIo $io The console io
     * @return int|null The exit code or null for success
     */
    public function execute(Arguments $args, ConsoleIo $io): ?int
    {
        $runOutputFile = $args->getOption('run-output-file');
        $runOutputFile = is_string($runOutputFile) && $runOutputFile !== '' ? $runOutputFile : null;

        $this->maxRuns = (int)$args->getOption('max-runs');
        if ($this->maxRuns < 0) {
            $io->error('Max runs must be at least 0.');

            return static::CODE_ERROR;
        }

        $verbose = (bool)$args->getOption('verbose');
        $quiet = (bool)$args->getOption('quiet');
        $command = $this->buildRunCommand($verbose, $quiet, $runOutputFile);

        $io->info('Running scheduled tasks.');

        $this->listenForSignals();

        try {
            return $this->work($command, $io);
        } finally {
            $this->unbindSignals();
        }
    }

    /**
     * Run the worker loop until it is signalled to stop.
     *
     * A new `schedule run` execution is launched at each minute boundary
     * while no stop has been requested. Once a stop is requested no new
     * executions are launched, and the loop returns only after every
     * in-flight execution has finished and its output has been flushed.
     *
     * @param string $command The `schedule run` command line to spawn
     * @param \Cake\Console\ConsoleIo $io The console io
     * @param array<int, \Symfony\Component\Process\Process> $executions Executions already in flight
     * @return int The exit code
     */
    protected function work(string $command, ConsoleIo $io, array $executions = []): int
    {
        $runCount = 0;
        $lastExecutionStartedAt = Chronos::now()->subMinutes(10);

        while (true) {
            $this->sleep();

            $now = Chronos::now();

            if (
                !$this->shouldQuit
                && ($this->maxRuns === 0 || $runCount < $this->maxRuns)
                && (int)$now->second === 0
                && $now->format('Y-m-d H:i') !== $lastExecutionStartedAt->format('Y-m-d H:i')
            ) {
                $execution = $this->createRunProcess($command);
                $execution->start();
                $executions[] = $execution;
                $runCount++;
                $lastExecutionStartedAt = $now;
            }

            foreach ($executions as $key => $execution) {
                $output = $execution->getIncrementalOutput() . $execution->getIncrementalErrorOutput();

                if ($output !== '') {
                    $io->out(ltrim($output, "\n"), 0);
                }

                if (!$execution->isRunning()) {
                    unset($executions[$key]);
                }
            }

            if ($this->shouldQuit && $executions === []) {
                return static::CODE_SUCCESS;
            }

            if ($this->maxRuns > 0 && $runCount >= $this->maxRuns && $executions === []) {
                return static::CODE_SUCCESS;
            }
        }
    }

    /**
     * Build the `schedule run` command line spawned by the worker.
     *
     * @param bool $verbose Whether the child should run verbosely
     * @param bool $quiet Whether the child should run quietly
     * @param string|null $runOutputFile File the child output is appended to
     * @return string The command line
     */
    protected function buildRunCommand(bool $verbose = false, bool $quiet = false, ?string $runOutputFile = null): string
    {
        $command = CommandBuilder::getCakeCommandPrefix() . 'schedule run';

        if ($verbose) {
            $command .= ' --verbose';
        }

        if ($quiet) {
            $command .= ' --quiet';
        }

        if ($runOutputFile !== null) {
            $command .= ' >> ' . CommandBuilder::escapeArgument($runOutputFile) . ' 2>&1';
        }

        return $command;
    }

    /**
     * Create (but do not start) a `schedule run` execution process.
     *
     * @param string $command The command line
     * @return \Symfony\Component\Process\Process The execution process
     */
    protected function createRunProcess(string $command): Process
    {
        $cwd = defined('ROOT') ? ROOT : getcwd();

        return Process::fromShellCommandline($command, $cwd !== false ? $cwd : null);
    }

    /**
     * Sleep for a short period before the next worker tick.
     *
     * @return void
     */
    protected function sleep(): void
    {
        usleep(100_000);
    }

    /**
     * Listen for the signals that should terminate the worker.
     *
     * Receiving a signal only marks the worker to quit: in-flight
     * executions are drained by the loop before it returns.
     *
     * @return void
     */
    protected function listenForSignals(): void
    {
        $this->bindSignals(
            [Signal::SIGINT, Signal::SIGTERM, Signal::SIGQUIT],
            function (int $signal): void {
                $this->shouldQuit = true;
            },
        );
    }
}

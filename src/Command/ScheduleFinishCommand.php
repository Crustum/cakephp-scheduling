<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Command;

use Cake\Console\Arguments;
use Cake\Console\CommandHiddenInterface;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Crustum\Scheduling\Event;
use Crustum\Scheduling\Event\ScheduledBackgroundTaskFinished;
use Override;

/**
 * Schedule Finish Command
 *
 * Handles the completion of background scheduled tasks.
 */
class ScheduleFinishCommand extends BaseSchedulerCommand implements CommandHiddenInterface
{
    /**
     * @inheritDoc
     */
    public static function defaultName(): string
    {
        return 'schedule finish';
    }

    /**
     * Get the description.
     *
     * @return string
     */
    #[Override]
    public static function getDescription(): string
    {
        return 'Handle the completion of a scheduled command';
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
            ->addArgument('mutex', [
                'help' => 'The mutex name of the completed task',
                'required' => true,
            ])
            ->addArgument('exit-code', [
                'help' => 'The exit code of the completed task',
                'required' => false,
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
        $mutexName = $args->getArgument('mutex');
        $exitCode = (int)$args->getArgument('exit-code');

        $schedule = $this->getSchedule();
        $events = $schedule->events();

        $matchingEvents = array_filter($events, static fn($event): bool => $event->mutexName() === $mutexName);

        foreach ($matchingEvents as $event) {
            $event->finish($exitCode);

            $this->dispatchSchedulerEvent(new ScheduledBackgroundTaskFinished($this, $event, $this->runtime()));

            if ($io->level() >= ConsoleIo::VERBOSE) {
                $io->info(sprintf('Background task finished: %s (exit code: %d)', $mutexName, $exitCode));
            }
        }

        return static::CODE_SUCCESS;
    }

    /**
     * Get the runtime of the background task in seconds.
     *
     * The start time is passed through the environment by the launching
     * process; when it is absent the runtime is unknown.
     *
     * @return float|null
     */
    protected function runtime(): ?float
    {
        $startedAt = getenv(Event::STARTED_AT_ENV);

        if ($startedAt === false || !is_numeric($startedAt)) {
            return null;
        }

        return round(microtime(true) - (float)$startedAt, 2);
    }
}

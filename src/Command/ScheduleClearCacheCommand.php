<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Command;

use Cake\Console\ConsoleIoInterface;
use Cake\Console\ConsoleOptionParser;
use Throwable;

/**
 * Schedule Clear Cache Command
 *
 * Clears scheduler mutex locks for the scheduler.
 */
class ScheduleClearCacheCommand extends BaseSchedulerCommand
{
    /**
     * @inheritDoc
     */
    public static function defaultName(): string
    {
        return 'schedule clear';
    }

    /**
     * Get the description.
     *
     * @return string
     */
    public static function getDescription(): string
    {
        return 'Delete the cached mutex files created by scheduler';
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
            ->addOption('pattern', [
                'short' => 'p',
                'help' => 'Clear only mutexes matching this pattern',
            ]);

        return $parser;
    }

    /**
     * Implement this method with your command's logic.
     *
     * @return int|null The exit code or null for success
     */
    public function execute(): ?int
    {
        $pattern = $this->args->getOption('pattern');

        try {
            $events = $this->getSchedule()->events();

            if ($pattern && is_string($pattern)) {
                $events = array_values(array_filter(
                    $events,
                    static function ($event) use ($pattern): bool {
                        $candidates = [
                            $event->mutexName(),
                            $event->getSummaryForDisplay(),
                            $event->getExpression(),
                            $event->getDescription() ?? '',
                            $event->command ?? '',
                        ];

                        return array_any($candidates, fn(string $candidate): bool => str_contains($candidate, $pattern));
                    },
                ));
            }

            $cleared = $this->clearMutexes($events, $this->io);

            if ($cleared === 0) {
                $this->io->info('No mutex files were found.');
            } else {
                $this->io->success(sprintf('Cleared %d scheduler mutex lock(s).', $cleared));
            }

            return static::CODE_SUCCESS;
        } catch (Throwable $throwable) {
            $this->io->error(sprintf('Failed to clear scheduler mutex locks: %s', $throwable->getMessage()));

            return static::CODE_ERROR;
        }
    }

    /**
     * Release the mutex of every event that currently holds one.
     *
     * @param array<int, \Crustum\Scheduling\Event> $events Events to clear
     * @param \Cake\Console\ConsoleIoInterface $io The console io
     * @return int Number of mutexes cleared
     */
    protected function clearMutexes(array $events, ConsoleIoInterface $io): int
    {
        $cleared = 0;

        foreach ($events as $event) {
            if ($event->mutex->exists($event)) {
                $io->info(sprintf('Deleting mutex for [%s]', $event->getSummaryForDisplay()));

                $event->mutex->forget($event);
                $cleared++;
            }
        }

        return $cleared;
    }
}

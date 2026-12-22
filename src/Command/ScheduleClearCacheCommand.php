<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Command;

use Cake\Chronos\Chronos;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\Lock\Lock;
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
        return 'Clear scheduler mutex locks';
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
            ->addOption('store', [
                'short' => 's',
                'help' => 'The lock configuration to clear (default: scheduler_mutex)',
                'default' => 'scheduler_mutex',
            ])
            ->addOption('pattern', [
                'short' => 'p',
                'help' => 'Clear only mutexes matching this pattern',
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
        $store = $args->getOption('store');
        $pattern = $args->getOption('pattern');
        $storeString = is_string($store) ? $store : 'scheduler_mutex';

        $io->info('Clearing scheduler mutex locks...');

        try {
            if ($pattern && is_string($pattern)) {
                $cleared = $this->clearMutexesByPattern($storeString, $pattern, $io);
            } else {
                $cleared = $this->clearAllMutexes($storeString, $io);
            }

            $io->success(sprintf('Cleared %d scheduler mutex lock(s) from lock configuration: %s', $cleared, $storeString));

            return static::CODE_SUCCESS;
        } catch (Throwable $throwable) {
            $io->error(sprintf('Failed to clear scheduler mutex locks: %s', $throwable->getMessage()));

            return static::CODE_ERROR;
        }
    }

    /**
     * Force release the mutex locks of every scheduled event.
     *
     * @param string $store The lock configuration
     * @param \Cake\Console\ConsoleIo $io The console io
     * @return int Number of events cleared
     */
    protected function clearAllMutexes(string $store, ConsoleIo $io): int
    {
        $cleared = $this->forceReleaseForEvents($this->getSchedule()->events(), $store);
        $io->info(sprintf('Cleared scheduler mutex locks for %d event(s) from lock configuration: %s', $cleared, $store));

        return $cleared;
    }

    /**
     * Force release mutex locks of events whose mutex name matches a pattern.
     *
     * @param string $store The lock configuration
     * @param string $pattern The pattern to match
     * @param \Cake\Console\ConsoleIo $io The console io
     * @return int Number of events cleared
     */
    protected function clearMutexesByPattern(string $store, string $pattern, ConsoleIo $io): int
    {
        $io->info(sprintf('Clearing mutex locks matching pattern: %s', $pattern));

        $events = array_values(array_filter(
            $this->getSchedule()->events(),
            static fn($event): bool => str_contains($event->mutexName(), $pattern),
        ));
        $cleared = $this->forceReleaseForEvents($events, $store);
        $io->info(sprintf('Cleared scheduler mutex locks for %d event(s) matching pattern: %s', $cleared, $pattern));

        return $cleared;
    }

    /**
     * Force release event mutex and current-minute scheduling mutex keys.
     *
     * @param array<int, \Crustum\Scheduling\Event> $events Events to clear
     * @param string $store The lock configuration
     * @return int Number of events cleared
     */
    protected function forceReleaseForEvents(array $events, string $store): int
    {
        $now = Chronos::now()->format('Hi');

        foreach ($events as $event) {
            Lock::forceRelease($event->mutexName(), $store);
            Lock::forceRelease($event->mutexName() . $now, $store);
        }

        return count($events);
    }
}

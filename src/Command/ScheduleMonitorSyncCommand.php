<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Command;

use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Crustum\Scheduling\Service\ScheduleMonitorService;
use Exception;
use Override;

/**
 * Schedule Monitor Sync Command
 *
 * Syncs the schedule with the monitoring database.
 */
class ScheduleMonitorSyncCommand extends BaseSchedulerCommand
{
    /**
     * @inheritDoc
     */
    public static function defaultName(): string
    {
        return 'schedule monitor sync';
    }

    /**
     * @inheritDoc
     */
    #[Override]
    public static function getDescription(): string
    {
        return 'Sync the schedule with the monitoring database';
    }

    /**
     * Hook method for defining this command's option parser.
     *
     * @param \Cake\Console\ConsoleOptionParser $parser The parser to be defined
     * @return \Cake\Console\ConsoleOptionParser The built parser.
     */
    protected function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        $parser->addOption('keep-old', [
            'help' => 'Keep existing monitored tasks not in current schedule',
            'boolean' => true,
        ])
            ->addOption('dry-run', [
                'help' => 'Show what would be synced without making changes',
                'boolean' => true,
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
        $io->info('Starting schedule sync...');

        $dryRun = $args->getOption('dry-run');
        $keepOld = (bool)$args->getOption('keep-old');

        if ($dryRun) {
            $io->warning('DRY RUN MODE - No changes will be made');
        }

        try {
            $schedule = $this->getSchedule();
            $service = new ScheduleMonitorService($schedule);

            if ($dryRun) {
                $preview = $service->previewSync($keepOld);

                $io->info(sprintf(
                    'Would create %d task(s): %s',
                    count($preview['created']),
                    $preview['created'] === [] ? 'none' : implode(', ', $preview['created']),
                ));
                $io->info(sprintf(
                    'Would update %d task(s): %s',
                    count($preview['updated']),
                    $preview['updated'] === [] ? 'none' : implode(', ', $preview['updated']),
                ));
                $io->info(sprintf(
                    'Would remove %d task(s): %s',
                    count($preview['removed']),
                    $preview['removed'] === [] ? 'none' : implode(', ', $preview['removed']),
                ));
                if ($preview['duplicates'] > 0) {
                    $io->warning(sprintf('Skipped %d duplicate task(s) with names already in the schedule', $preview['duplicates']));
                }
                $io->success('DRY RUN completed');
            } else {
                $result = $service->syncMonitoredTasks($keepOld);

                $io->success(sprintf(
                    'Successfully synced %d tasks (%d created, %d updated, %d removed)',
                    $result['synced'],
                    $result['created'],
                    $result['updated'],
                    $result['removed'],
                ));

                if ($result['duplicates'] > 0) {
                    $io->warning(sprintf('Skipped %d duplicate task(s) with names already in the schedule', $result['duplicates']));
                }
            }

            return static::CODE_SUCCESS;
        } catch (Exception $exception) {
            $io->error(sprintf('Error syncing schedule: %s', $exception->getMessage()));

            return static::CODE_ERROR;
        }
    }
}

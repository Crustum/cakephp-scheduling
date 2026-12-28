<?php
declare(strict_types=1);

namespace Crustum\Scheduling;

use Cake\Cache\Cache;
use Cake\Console\CommandCollection;
use Cake\Console\CommandFactoryInterface;
use Cake\Container\ContainerInterface;
use Cake\Core\BasePlugin;
use Cake\Core\Configure;
use Cake\Core\PluginApplicationInterface;
use Cake\Event\EventManager;
use Cake\Lock\Engine\FileLockEngine;
use Cake\Lock\Lock;
use Crustum\Prompts\PromptsPlugin;
use Crustum\Scheduling\Command\ScheduleClearCacheCommand;
use Crustum\Scheduling\Command\ScheduleFinishCommand;
use Crustum\Scheduling\Command\ScheduleInterruptCommand;
use Crustum\Scheduling\Command\ScheduleListCommand;
use Crustum\Scheduling\Command\ScheduleMonitorListCommand;
use Crustum\Scheduling\Command\ScheduleMonitorPruneCommand;
use Crustum\Scheduling\Command\ScheduleMonitorSyncCommand;
use Crustum\Scheduling\Command\SchedulePauseCommand;
use Crustum\Scheduling\Command\ScheduleResumeCommand;
use Crustum\Scheduling\Command\ScheduleRunCommand;
use Crustum\Scheduling\Command\ScheduleTestCommand;
use Crustum\Scheduling\Command\ScheduleWorkCommand;
use Crustum\Scheduling\Listener\ScheduleMonitorListener;

/**
 * Scheduling Plugin
 *
 * CakePHP Scheduler plugin.
 * Provides simplified cron management with second-based scheduling capabilities.
 */
class SchedulingPlugin extends BasePlugin
{
    /**
     * Load all plugin components and bootstrap
     *
     * @param \Cake\Core\PluginApplicationInterface $app The host application
     * @return void
     */
    public function bootstrap(PluginApplicationInterface $app): void
    {
        parent::bootstrap($app);

        if (!Configure::check('Scheduling')) {
            if (file_exists(CONFIG . 'scheduling.php')) {
                Configure::load('scheduling', 'default');
            } elseif (file_exists($this->getConfigPath() . 'scheduling.php')) {
                Configure::load('Crustum/Scheduling.scheduling', 'default', false);
            }
        }

        if (Cache::getConfig('scheduler') === null) {
            Cache::setConfig('scheduler', [
                'className' => 'File',
                'path' => CACHE . 'scheduler' . DS,
                'prefix' => 'scheduler_',
                'serialize' => true,
            ]);
        }

        if (Lock::getConfig('scheduler_mutex') === null) {
            Lock::setConfig('scheduler_mutex', [
                'className' => FileLockEngine::class,
                'path' => CACHE . 'scheduler_mutex_locks' . DS,
                'prefix' => 'scheduler_',
            ]);
        }

        EventManager::instance()->on(new ScheduleMonitorListener());

        if (class_exists(PromptsPlugin::class)) {
            (new PromptsPlugin())->bootstrap($app);
        }
    }

    /**
     * Add commands for the plugin.
     *
     * @param \Cake\Console\CommandCollection $commands The command collection to update.
     * @return \Cake\Console\CommandCollection
     */
    public function console(CommandCollection $commands): CommandCollection
    {
        $commands = parent::console($commands);

        $commands->add(ScheduleRunCommand::defaultName(), ScheduleRunCommand::class);
        $commands->add(ScheduleWorkCommand::defaultName(), ScheduleWorkCommand::class);
        $commands->add(ScheduleClearCacheCommand::defaultName(), ScheduleClearCacheCommand::class);
        $commands->add(ScheduleFinishCommand::defaultName(), ScheduleFinishCommand::class);
        $commands->add(ScheduleTestCommand::defaultName(), ScheduleTestCommand::class);
        $commands->add(ScheduleListCommand::defaultName(), ScheduleListCommand::class);
        $commands->add(SchedulePauseCommand::defaultName(), SchedulePauseCommand::class);
        $commands->add(ScheduleResumeCommand::defaultName(), ScheduleResumeCommand::class);
        $commands->add('schedule continue', ScheduleResumeCommand::class);
        $commands->add(ScheduleInterruptCommand::defaultName(), ScheduleInterruptCommand::class);

        $commands->add(ScheduleMonitorSyncCommand::defaultName(), ScheduleMonitorSyncCommand::class);
        $commands->add(ScheduleMonitorListCommand::defaultName(), ScheduleMonitorListCommand::class);
        $commands->add(ScheduleMonitorPruneCommand::defaultName(), ScheduleMonitorPruneCommand::class);

        return $commands;
    }

    /**
     * Register application container services.
     *
     * @param \Cake\Container\ContainerInterface $container The Container to update.
     * @return void
     * @link https://book.cakephp.org/5/en/development/dependency-injection.html#dependency-injection
     */
    public function services(ContainerInterface $container): void
    {
        $container->addShared(Schedule::class);

        $container->add(ScheduleListCommand::class)
            ->addArgument(Schedule::class)
            ->addArgument(CommandFactoryInterface::class);

        $container->add(ScheduleRunCommand::class)
            ->addArgument(Schedule::class)
            ->addArgument(CommandFactoryInterface::class);

        $container->add(ScheduleWorkCommand::class)
            ->addArgument(Schedule::class)
            ->addArgument(CommandFactoryInterface::class);

        $container->add(ScheduleTestCommand::class)
            ->addArgument(Schedule::class)
            ->addArgument(CommandFactoryInterface::class);

        $container->add(ScheduleClearCacheCommand::class)
            ->addArgument(Schedule::class)
            ->addArgument(CommandFactoryInterface::class);

        $container->add(ScheduleFinishCommand::class)
            ->addArgument(Schedule::class)
            ->addArgument(CommandFactoryInterface::class);

        $container->add(SchedulePauseCommand::class)
            ->addArgument(Schedule::class)
            ->addArgument(CommandFactoryInterface::class);

        $container->add(ScheduleResumeCommand::class)
            ->addArgument(Schedule::class)
            ->addArgument(CommandFactoryInterface::class);

        $container->add(ScheduleInterruptCommand::class)
            ->addArgument(Schedule::class)
            ->addArgument(CommandFactoryInterface::class);

        $container->add(ScheduleMonitorSyncCommand::class)
            ->addArgument(Schedule::class)
            ->addArgument(CommandFactoryInterface::class);

        $container->add(ScheduleMonitorListCommand::class)
            ->addArgument(Schedule::class)
            ->addArgument(CommandFactoryInterface::class);
    }
}

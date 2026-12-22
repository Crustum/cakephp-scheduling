<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Test\TestCase;

use Cake\Cache\Cache;
use Cake\Console\CommandCollection;
use Cake\Core\Configure;
use Cake\Core\PluginApplicationInterface;
use Cake\Lock\Engine\FileLockEngine;
use Cake\Lock\Lock;
use Cake\TestSuite\TestCase;
use Crustum\Scheduling\Command\ScheduleRunCommand;
use Crustum\Scheduling\Command\ScheduleWorkCommand;
use Crustum\Scheduling\SchedulingPlugin;

class SchedulingPluginTest extends TestCase
{
    /**
     * @var mixed
     */
    protected mixed $schedulingConfig;

    /**
     * @var array<string, mixed>|null
     */
    protected ?array $cacheConfig;

    /**
     * @var array<string, mixed>|null
     */
    protected ?array $lockConfig;

    protected function setUp(): void
    {
        parent::setUp();

        $this->schedulingConfig = Configure::read('Scheduling');
        $this->cacheConfig = Cache::getConfig('scheduler_mutex');
        $this->lockConfig = Lock::getConfig('scheduler_mutex');
    }

    protected function tearDown(): void
    {
        if ($this->schedulingConfig === null) {
            Configure::delete('Scheduling');
        } else {
            Configure::write('Scheduling', $this->schedulingConfig);
        }

        Cache::drop('scheduler_mutex');
        if ($this->cacheConfig !== null) {
            Cache::setConfig('scheduler_mutex', $this->cacheConfig);
        }

        Lock::drop('scheduler_mutex');
        if ($this->lockConfig !== null) {
            Lock::setConfig('scheduler_mutex', $this->lockConfig);
        }

        parent::tearDown();
    }

    public function testBootstrapLoadsPluginConfigAndRegistersDefaultFileStores(): void
    {
        Configure::delete('Scheduling');
        Cache::drop('scheduler_mutex');
        Lock::drop('scheduler_mutex');

        $app = $this->createStub(PluginApplicationInterface::class);
        (new SchedulingPlugin())->bootstrap($app);

        $this->assertSame('Y-m-d H:i:s', Configure::read('Scheduling.date_format'));
        $this->assertNotNull(Cache::getConfig('scheduler_mutex'));
        $this->assertSame('File', Cache::getConfig('scheduler_mutex')['className']);
        $this->assertNotNull(Lock::getConfig('scheduler_mutex'));
        $this->assertSame(FileLockEngine::class, Lock::getConfig('scheduler_mutex')['className']);
    }

    public function testConsoleRegistersCommandsByDefaultName(): void
    {
        $commands = (new SchedulingPlugin())->console(new CommandCollection());

        $this->assertTrue($commands->has(ScheduleRunCommand::defaultName()));
        $this->assertSame(ScheduleRunCommand::class, $commands->get(ScheduleRunCommand::defaultName()));
        $this->assertTrue($commands->has(ScheduleWorkCommand::defaultName()));
        $this->assertSame(ScheduleWorkCommand::class, $commands->get(ScheduleWorkCommand::defaultName()));
        $this->assertTrue($commands->has('schedule monitor prune'));
    }
}

<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Test\TestCase\Command;

use Cake\Console\TestSuite\ConsoleIntegrationTestTrait;
use Cake\Core\Configure;
use Cake\TestSuite\TestCase;
use Crustum\Prompts\Testing\PromptState;
use Crustum\Scheduling\Schedule;
use Laravel\Prompts\Prompt;
use TestApp\Application;

class ScheduleTestCommandTest extends TestCase
{
    use ConsoleIntegrationTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        PromptState::clearFallbackFlag();
        Prompt::fallbackWhen(true);
        $this->setAppNamespace();
        $this->configApplication(
            Application::class,
            [PLUGIN_TESTS . 'TestApp' . DS . 'config'],
        );

        Configure::write('Scheduling.definitions', []);
    }

    protected function tearDown(): void
    {
        PromptState::reset();
        parent::tearDown();
    }

    public function testEmptyScheduleIsSuccessful(): void
    {
        $this->mockService(Schedule::class, fn(): Schedule => new Schedule());

        $this->exec('schedule test');

        $this->assertExitSuccess();
        $this->assertOutputContains('No scheduled commands have been defined.');
    }

    public function testNameOptionRunsMatchingCommand(): void
    {
        $ran = false;
        $schedule = new Schedule();
        $schedule->call(function () use (&$ran): void {
            $ran = true;
        })->name('greet-task')->everyMinute();

        $this->mockService(Schedule::class, fn(): Schedule => $schedule);

        $this->exec('schedule test --name=greet-task');

        $this->assertExitSuccess();
        $this->assertTrue($ran);
        $this->assertOutputContains('successfully');
    }

    public function testNameOptionRunsNotDueCommand(): void
    {
        $ran = false;
        $schedule = new Schedule();
        $schedule->call(function () use (&$ran): void {
            $ran = true;
        })->name('future-task')->dailyAt('03:00');

        $this->mockService(Schedule::class, fn(): Schedule => $schedule);

        $this->exec('schedule test --name=future-task');

        $this->assertExitSuccess();
        $this->assertTrue($ran);
    }

    public function testNameOptionWithoutMatchIsSuccessfulNoOp(): void
    {
        $ran = false;
        $schedule = new Schedule();
        $schedule->call(function () use (&$ran): void {
            $ran = true;
        })->name('existing-task')->everyMinute();

        $this->mockService(Schedule::class, fn(): Schedule => $schedule);

        $this->exec('schedule test --name=missing-task');

        $this->assertExitSuccess();
        $this->assertFalse($ran);
        $this->assertOutputContains('No matching scheduled command found.');
    }

    public function testNameOptionWithAmbiguousMatchIsSuccessfulNoOp(): void
    {
        $ran = 0;
        $schedule = new Schedule();
        $schedule->call(function () use (&$ran): void {
            $ran++;
        })->name('same-task')->everyMinute();
        $schedule->call(function () use (&$ran): void {
            $ran++;
        })->name('same-task')->everyMinute();

        $this->mockService(Schedule::class, fn(): Schedule => $schedule);

        $this->exec('schedule test --name=same-task');

        $this->assertExitSuccess();
        $this->assertSame(0, $ran);
    }

    public function testIndexArgumentStillSelectsCommand(): void
    {
        $ran = [];
        $schedule = new Schedule();
        $schedule->call(function () use (&$ran): void {
            $ran[] = 'first';
        })->name('first-task')->everyMinute();
        $schedule->call(function () use (&$ran): void {
            $ran[] = 'second';
        })->name('second-task')->everyMinute();

        $this->mockService(Schedule::class, fn(): Schedule => $schedule);

        $this->exec('schedule test 2');

        $this->assertExitSuccess();
        $this->assertSame(['second'], $ran);
    }

    public function testInvalidIndexIsAnError(): void
    {
        $schedule = new Schedule();
        $schedule->call(fn(): null => null)->name('only-task')->everyMinute();

        $this->mockService(Schedule::class, fn(): Schedule => $schedule);

        $this->exec('schedule test 5');

        $this->assertExitError();
    }

    public function testPromptSelectsCommand(): void
    {
        $ran = [];
        $schedule = new Schedule();
        $schedule->call(function () use (&$ran): void {
            $ran[] = 'first';
        })->name('first-task')->everyMinute();
        $schedule->call(function () use (&$ran): void {
            $ran[] = 'second';
        })->name('second-task')->everyMinute();

        $this->mockService(Schedule::class, fn(): Schedule => $schedule);

        $this->exec('schedule test', ['2']);

        $this->assertExitSuccess();
        $this->assertSame(['second'], $ran);
    }

    public function testPromptAcceptsNumberedSelection(): void
    {
        $ran = [];
        $schedule = new Schedule();
        $schedule->call(function () use (&$ran): void {
            $ran[] = 'first';
        })->name('first-task')->everyMinute();
        $schedule->call(function () use (&$ran): void {
            $ran[] = 'second';
        })->name('second-task')->everyMinute();

        $this->mockService(Schedule::class, fn(): Schedule => $schedule);

        $this->exec('schedule test', ['2']);

        $this->assertExitSuccess();
        $this->assertSame(['second'], $ran);
        $this->assertOutputContains('1. first-task');
        $this->assertOutputContains('2. second-task');
    }

    public function testPromptDisambiguatesDuplicateNames(): void
    {
        $ran = [];
        $schedule = new Schedule();
        $schedule->call(function () use (&$ran): void {
            $ran[] = 'first';
        })->everyMinute();
        $schedule->call(function () use (&$ran): void {
            $ran[] = 'second';
        })->everyMinute();

        $this->mockService(Schedule::class, fn(): Schedule => $schedule);

        $this->exec('schedule test', ['2']);

        $this->assertExitSuccess();
        $this->assertSame(['second'], $ran);
    }

    public function testPromptShowsNormalizedCommandNames(): void
    {
        $schedule = new Schedule();
        $schedule->exec(PHP_BINARY . ' -v')->everyMinute();

        $this->mockService(Schedule::class, fn(): Schedule => $schedule);

        $this->exec('schedule test', ['1']);

        $this->assertExitSuccess();
        $this->assertOutputContains('Running [php -v]');
        $this->assertOutputNotContains(PHP_BINARY);
    }

    public function testNameOptionMatchesShortCommandOfDescribedEvent(): void
    {
        $schedule = new Schedule();
        $schedule->exec(PHP_BINARY . ' -v')->name('Version')->everyMinute();

        $this->mockService(Schedule::class, fn(): Schedule => $schedule);

        $this->exec('schedule test --name="php -v"');

        $this->assertExitSuccess();
        $this->assertOutputContains('Running [Version]');
    }

    public function testInteractiveTtyPromptSelection(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Interactive TTY prompts require a real terminal; the numbered fallback is covered instead.');
        }

        $this->markTestSkipped('Interactive TTY prompt selection requires a real terminal.');
    }

    public function testBackgroundCommandRunsInForeground(): void
    {
        $schedule = new Schedule();
        $schedule->exec(PHP_BINARY . ' -v')->runInBackground()->everyMinute();

        $this->mockService(Schedule::class, fn(): Schedule => $schedule);

        $this->exec('schedule test --name="' . PHP_BINARY . ' -v"');

        $this->assertExitSuccess();
        $this->assertOutputContains('normally in background');
        $this->assertOutputContains('successfully');
    }

    public function testFailingCallbackIsReportedAsFailure(): void
    {
        $schedule = new Schedule();
        $schedule->call(fn(): bool => false)->name('failing-task')->everyMinute();

        $this->mockService(Schedule::class, fn(): Schedule => $schedule);

        $this->exec('schedule test --name=failing-task');

        $this->assertExitError();
        $this->assertOutputNotContains('executed successfully');
    }

    public function testOverlappingCommandIsReportedAsSkippedFailure(): void
    {
        $schedule = new Schedule();
        $event = $schedule->call(fn(): null => null)
            ->name('overlap-task')
            ->withoutOverlapping()
            ->everyMinute();
        $event->mutex->create($event);

        try {
            $this->mockService(Schedule::class, fn(): Schedule => $schedule);

            $this->exec('schedule test --name=overlap-task');

            $this->assertExitError();
            $this->assertErrorContains('skipped');
        } finally {
            $event->mutex->forget($event);
        }
    }
}

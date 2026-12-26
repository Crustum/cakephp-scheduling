<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Test\TestCase;

use Cake\Chronos\Chronos;
use Cake\Core\Configure;
use Cake\Event\EventManager;
use Cake\Mailer\Mailer;
use Cake\TestSuite\TestCase;
use Crustum\Scheduling\CacheEventMutex;
use Crustum\Scheduling\Event;
use Crustum\Scheduling\EventMutexInterface;
use Crustum\Scheduling\Schedule;
use RuntimeException;
use Stringable;

class EventTest extends TestCase
{
    private function createEvent(string $command): Event
    {
        $mutex = new CacheEventMutex();

        return new Event($mutex, $command);
    }

    public function testBuildCommandWithOutputRedirectionUnix(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Unix-specific test');
        }

        $event = $this->createEvent('php -v');
        $event->sendOutputTo('/tmp/test.log');

        $command = $event->buildCommand();

        $this->assertStringContainsString('php -v', $command);
        $this->assertStringContainsString('/tmp/test.log', $command);
    }

    public function testBuildCommandWithOutputRedirectionWindows(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            $this->markTestSkipped('Windows-specific test');
        }

        $event = $this->createEvent('php -v');
        $event->sendOutputTo('C:\\temp\\test.log');

        $command = $event->buildCommand();

        $this->assertStringContainsString('php -v', $command);
        $this->assertStringContainsString('C:\\temp\\test.log', $command);
    }

    public function testStoreOutputInDbEnsuresOutputCapture(): void
    {
        $event = $this->createEvent('php -v');
        $event->storeOutputInDb();

        $this->assertNotSame($event->getDefaultOutput(), $event->output);
        $this->assertStringContainsString('schedule-', $event->output);
        $this->assertStringEndsWith('.log', $event->output);
    }

    public function testBuildCommandWithAppendOutputUnix(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Unix-specific test');
        }

        $event = $this->createEvent('php -v');
        $event->appendOutputTo('/var/log/app.log');

        $command = $event->buildCommand();

        $this->assertStringContainsString('php -v', $command);
        $this->assertStringContainsString(">> '/var/log/app.log'", $command);
    }

    public function testBuildCommandWithAppendOutputWindows(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            $this->markTestSkipped('Windows-specific test');
        }

        $event = $this->createEvent('php -v');
        $event->appendOutputTo('C:\\logs\\app.log');

        $command = $event->buildCommand();

        $this->assertStringContainsString('php -v', $command);
        $this->assertStringContainsString('>> "C:\\logs\\app.log"', $command);
    }

    public function testPreventOverlapsUsingSwapsEventMutex(): void
    {
        $event = $this->createEvent('php -v');
        $customMutex = $this->createStub(EventMutexInterface::class);

        $event->preventOverlapsUsing($customMutex);

        $this->assertSame($customMutex, $event->mutex);
    }

    public function testCreateMutexNameUsingOverridesMutexName(): void
    {
        $event = $this->createEvent('php -v');
        $event->createMutexNameUsing(static fn(): string => 'custom-mutex-name');

        $this->assertSame('custom-mutex-name', $event->mutexName());
    }

    public function testDescriptionIsPubliclyReadable(): void
    {
        $event = $this->createEvent('php -v');
        $event->name('public-description');

        $this->assertSame('public-description', $event->description);
    }

    public function testTimezoneAcceptsBackedEnum(): void
    {
        $event = $this->createEvent('php -v');
        $event->timezone(TimezoneEnum::EuropeLondon);

        $this->assertSame('Europe/London', $event->timezone);
    }

    public function testBuildCommandPreservesUrlSlashesOnWindows(): void
    {
        $event = $this->createEvent('php bin/cake.php foo --url=https://example.com/a/b');

        $command = $event->buildCommand();

        $this->assertStringContainsString('https://example.com/a/b', $command);
    }

    public function testCronExpressionGeneration(): void
    {
        $event = $this->createEvent('php -v');
        $event->daily()->at('10:30');

        $this->assertSame('30 10 * * *', $event->getExpression());
    }

    public function testCronExpressionWithMultipleFrequencies(): void
    {
        $event = $this->createEvent('php -v');
        $event->hourly()->at('15');

        $this->assertSame('0 15 * * *', $event->getExpression());
    }

    public function testEventRunsAtCorrectTime(): void
    {
        $event = $this->createEvent('php -v');
        $event->daily()->at('10:30');

        // Test at 10:30 - should be due
        Chronos::setTestNow('2024-01-01 10:30:00');
        $this->assertTrue($event->isDue());

        // Test at 10:29 - should not be due
        Chronos::setTestNow('2024-01-01 10:29:00');
        $this->assertFalse($event->isDue());

        // Reset test time
        Chronos::setTestNow();
    }

    public function testMutexPreventsOverlappingExecution(): void
    {
        $mutex = $this->createMock(EventMutexInterface::class);
        $mutex->expects($this->once())->method('create')->willReturn(false);

        $event = new Event($mutex, 'php -v');
        $event->withoutOverlapping();

        $this->assertTrue($event->shouldSkipDueToOverlapping());
    }

    public function testEventFiltersPreventExecution(): void
    {
        $event = $this->createEvent('php -v');
        $event->when(function (): false {
            return false; // Never run
        });

        $this->assertFalse($event->filtersPass());
    }

    public function testEventFiltersAllowExecution(): void
    {
        $event = $this->createEvent('php -v');
        $event->when(fn(): true => true);

        $this->assertTrue($event->filtersPass());
    }

    public function testRepeatableEventBehavior(): void
    {
        $event = $this->createEvent('php -v');
        $event->repeatSeconds = 30;

        $this->assertTrue($event->isRepeatable());
        $this->assertFalse($event->shouldRepeatNow());
    }

    public function testFiltersPassStampsLastCheckedForRepeatNow(): void
    {
        $event = $this->createEvent('php -v');
        $event->repeatSeconds = 30;

        Chronos::setTestNow('2024-01-01 10:00:00');
        try {
            $this->assertTrue($event->filtersPass());
            $this->assertFalse($event->shouldRepeatNow());

            Chronos::setTestNow('2024-01-01 10:00:31');
            $this->assertTrue($event->shouldRepeatNow());
        } finally {
            Chronos::setTestNow();
        }
    }

    public function testIsDueIgnoresRepeatGateAfterCheck(): void
    {
        $event = $this->createEvent('php -v');
        $event->repeatSeconds = 30;

        Chronos::setTestNow('2024-01-01 10:00:00');
        try {
            $this->assertTrue($event->filtersPass());
            $this->assertTrue($event->isDue());
        } finally {
            Chronos::setTestNow();
        }
    }

    public function testWhenWithCallable(): void
    {
        $event = $this->createEvent('php -v');
        $result = $event->when(fn(): true => true);

        $this->assertSame($event, $result);
        $this->assertTrue($event->filtersPass());
    }

    public function testWhenWithBooleanTrue(): void
    {
        $event = $this->createEvent('php -v');
        $event->when(true);

        $this->assertTrue($event->filtersPass());
    }

    public function testWhenWithBooleanFalse(): void
    {
        $event = $this->createEvent('php -v');
        $event->when(false);

        $this->assertFalse($event->filtersPass());
    }

    public function testWhenWithMultipleFilters(): void
    {
        $event = $this->createEvent('php -v');
        $event->when(fn(): true => true);
        $event->when(fn(): true => true);

        $this->assertTrue($event->filtersPass());
    }

    public function testWhenWithMultipleFiltersOneFails(): void
    {
        $event = $this->createEvent('php -v');
        $event->when(fn(): true => true);
        $event->when(fn(): false => false);

        $this->assertFalse($event->filtersPass());
    }

    public function testSkipWithCallable(): void
    {
        $event = $this->createEvent('php -v');
        $result = $event->skip(fn(): false => false);

        $this->assertSame($event, $result);
        $this->assertTrue($event->filtersPass());
    }

    public function testSkipWithCallableReturningTrue(): void
    {
        $event = $this->createEvent('php -v');
        $event->skip(fn(): true => true);

        $this->assertFalse($event->filtersPass());
    }

    public function testSkipWithBooleanTrue(): void
    {
        $event = $this->createEvent('php -v');
        $event->skip(true);

        $this->assertFalse($event->filtersPass());
    }

    public function testSkipWithBooleanFalse(): void
    {
        $event = $this->createEvent('php -v');
        $event->skip(false);

        $this->assertTrue($event->filtersPass());
    }

    public function testBetweenTimeFilter(): void
    {
        Chronos::setTestNow('2024-01-01 09:00:00');

        $event = $this->createEvent('php -v');
        $event->between('08:00', '10:00');

        $this->assertTrue($event->filtersPass());

        Chronos::setTestNow();
    }

    public function testBetweenTimeFilterOutsideRange(): void
    {
        Chronos::setTestNow('2024-01-01 11:00:00');

        $event = $this->createEvent('php -v');
        $event->between('08:00', '10:00');

        $this->assertFalse($event->filtersPass());

        Chronos::setTestNow();
    }

    public function testBetweenTimeFilterWithOvernightRange(): void
    {
        Chronos::setTestNow('2024-01-01 23:00:00');

        $event = $this->createEvent('php -v');
        $event->between('22:00', '02:00');

        $this->assertTrue($event->filtersPass());

        Chronos::setTestNow();
    }

    public function testUnlessBetweenTimeFilter(): void
    {
        Chronos::setTestNow('2024-01-01 11:00:00');

        $event = $this->createEvent('php -v');
        $event->unlessBetween('08:00', '10:00');

        $this->assertTrue($event->filtersPass());

        Chronos::setTestNow();
    }

    public function testUnlessBetweenTimeFilterInsideRange(): void
    {
        Chronos::setTestNow('2024-01-01 09:00:00');

        $event = $this->createEvent('php -v');
        $event->unlessBetween('08:00', '10:00');

        $this->assertFalse($event->filtersPass());

        Chronos::setTestNow();
    }

    public function testEvenInMaintenanceMode(): void
    {
        $event = $this->createEvent('php -v');
        $event->evenInMaintenanceMode();

        $this->assertTrue($event->runsInMaintenanceMode());
    }

    public function testFiltersPassWithNoFilters(): void
    {
        $event = $this->createEvent('php -v');

        $this->assertTrue($event->filtersPass());
    }

    public function testFiltersPassWithWhenAndSkip(): void
    {
        $event = $this->createEvent('php -v');
        $event->when(fn(): true => true);
        $event->skip(fn(): false => false);

        $this->assertTrue($event->filtersPass());
    }

    public function testFiltersPassWithWhenAndSkipRejecting(): void
    {
        $event = $this->createEvent('php -v');
        $event->when(fn(): true => true);
        $event->skip(fn(): true => true);

        $this->assertFalse($event->filtersPass());
    }

    public function testRunInBackground(): void
    {
        $event = $this->createEvent('php -v');
        $result = $event->runInBackground();

        $this->assertSame($event, $result);
        $this->assertTrue($event->runInBackground);
    }

    public function testOnOneServer(): void
    {
        $event = $this->createEvent('php -v');
        $result = $event->onOneServer();

        $this->assertSame($event, $result);
        $this->assertTrue($event->onOneServer);
    }

    public function testUserAttribute(): void
    {
        $event = $this->createEvent('php -v');
        $event->user('testuser');

        $this->assertEquals('testuser', $event->user);
    }

    public function testBetweenResolvesTimezoneAtFilterTime(): void
    {
        Chronos::setTestNow('2024-01-01 14:00:00 UTC');

        $event = $this->createEvent('php -v');
        $event->between('08:00', '10:00')->timezone('America/New_York');

        $this->assertTrue($event->filtersPass());

        Chronos::setTestNow();
    }

    public function testBuildCommandAsUserEscapesInnerCommand(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Unix-specific quoting');
        }

        $event = $this->createEvent("echo 'hello'");
        $event->user = 'deploy';

        $command = $event->buildCommand();

        $this->assertStringContainsString("sudo -u deploy -- sh -c '", $command);
        $this->assertStringNotContainsString("sh -c 'echo 'hello''", $command);
    }

    public function testSkippedBecauseOverlappingFlag(): void
    {
        $event = $this->createEvent('php -v');
        $event->name('overlap-test')->withoutOverlapping();

        $event->mutex->create($event);
        $event->run();

        $this->assertTrue($event->skippedBecauseOverlapping);
    }

    public function testOverlappingRunDoesNotDispatchSkippedEvent(): void
    {
        $captured = [];
        $listener = function ($skippedEvent) use (&$captured): void {
            $captured[] = $skippedEvent;
        };
        EventManager::instance()->on('Scheduling.ScheduledTaskSkipped', $listener);

        $event = $this->createEvent('php -v');
        $event->name('overlap-dispatch-test')->withoutOverlapping();
        $event->mutex->create($event);

        try {
            $event->run();

            $this->assertTrue($event->skippedBecauseOverlapping);
            $this->assertSame([], $captured);
        } finally {
            $event->mutex->forget($event);
            EventManager::instance()->off('Scheduling.ScheduledTaskSkipped', $listener);
        }
    }

    public function testBeforeCallbackReceivesTypedEvent(): void
    {
        $received = null;
        $event = $this->createEvent('php -v');
        $event->before(function (Event $scheduled) use (&$received): void {
            $received = $scheduled;
        });

        $event->callBeforeCallbacks();

        $this->assertSame($event, $received);
    }

    public function testThenWithOutputReceivesCapturedOutput(): void
    {
        $event = $this->createEvent(PHP_BINARY . ' -v');
        $received = null;
        $event->thenWithOutput(function (Stringable $output) use (&$received): void {
            $received = (string)$output;
        });

        try {
            $event->run();

            $this->assertNotNull($received);
            $this->assertStringContainsString('PHP', $received);
            $this->assertNotSame($event->getDefaultOutput(), $event->output);
        } finally {
            if (is_file($event->output)) {
                unlink($event->output);
            }
        }
    }

    public function testOnFailureWithOutputNotCalledOnSuccess(): void
    {
        $event = $this->createEvent(PHP_BINARY . ' -v');
        $called = false;
        $event->onFailureWithOutput(function (Stringable $output) use (&$called): void {
            $called = true;
        });

        try {
            $event->run();

            $this->assertFalse($called);
        } finally {
            if (is_file($event->output)) {
                unlink($event->output);
            }
        }
    }

    public function testStoreOutputEnsuresCapture(): void
    {
        $event = $this->createEvent(PHP_BINARY . ' -v');
        $event->storeOutput();

        $this->assertNotSame($event->getDefaultOutput(), $event->output);
        $this->assertStringEndsWith('.log', $event->output);
    }

    public function testEmailOutputToWiresCapturedOutput(): void
    {
        $mutex = new CacheEventMutex();
        $event = new class ($mutex, PHP_BINARY . ' -v') extends Event {
            /**
             * @var array<int, mixed>|null
             */
            public ?array $sent = null;

            /**
             * @param \Cake\Mailer\Mailer $mailer The mailer
             * @param array<int, string> $addresses The recipients
             * @param bool $onlyIfOutputExists Whether to skip empty output
             * @return void
             */
            protected function emailOutput(Mailer $mailer, array $addresses, bool $onlyIfOutputExists = true): void
            {
                $this->sent = [$addresses, $onlyIfOutputExists];
            }
        };
        $event->emailOutputTo(['ops@example.com']);

        try {
            $event->run();

            $this->assertSame([['ops@example.com'], true], $event->sent);
        } finally {
            if (is_file($event->output)) {
                unlink($event->output);
            }
        }
    }

    public function testGlobalStoreOutputConfigEnablesCapture(): void
    {
        $previous = Configure::read('Scheduling.store_output_in_db');
        Configure::write('Scheduling.store_output_in_db', true);

        try {
            $event = $this->createEvent(PHP_BINARY . ' -v');

            $this->assertTrue($event->shouldStoreOutputInDb());
            $this->assertNotSame($event->getDefaultOutput(), $event->output);
        } finally {
            Configure::write('Scheduling.store_output_in_db', $previous);
        }
    }

    public function testMaintenanceCallbackGatesDueEvents(): void
    {
        $event = $this->createEvent('php -v');
        $event->everyMinute();

        try {
            $this->assertTrue($event->isDue());

            Schedule::setMaintenanceCallback(static fn(): bool => true);
            $this->assertFalse($event->isDue());

            $event->evenInMaintenanceMode();
            $this->assertTrue($event->isDue());

            Schedule::setMaintenanceCallback(static fn(): bool => false);
            $plain = $this->createEvent('php -v');
            $plain->everyMinute();
            $this->assertTrue($plain->isDue());

            Schedule::setMaintenanceCallback(null);
            $this->assertTrue($plain->isDue());
        } finally {
            Schedule::setMaintenanceCallback(null);
        }
    }

    public function testThrowingMaintenanceCallbackDoesNotBreakDueChecks(): void
    {
        $event = $this->createEvent('php -v');
        $event->everyMinute();

        try {
            Schedule::setMaintenanceCallback(static function (): bool {
                throw new RuntimeException('maintenance store unavailable');
            });

            $this->assertFalse(Schedule::isInMaintenanceMode());
            $this->assertTrue($event->isDue());
        } finally {
            Schedule::setMaintenanceCallback(null);
        }
    }

    public function testOnSuccessCallbackRuns(): void
    {
        $called = false;
        $event = $this->createEvent('php -v');
        $event->exitCode = 0;
        $event->onSuccess(function () use (&$called): void {
            $called = true;
        });
        $event->callAfterCallbacks();

        $this->assertTrue($called);
    }

    public function testPingBeforePingsBeforeCallbacks(): void
    {
        $event = new PingRecordingEvent();
        $event->pingBefore('https://example.com/before');

        $event->callBeforeCallbacks();

        $this->assertSame(['https://example.com/before'], $event->pinged);
    }

    public function testThenPingPingsAfterCallbacksRegardlessOfExitCode(): void
    {
        $event = new PingRecordingEvent();
        $event->exitCode = 1;
        $event->thenPing('https://example.com/then');

        $event->callAfterCallbacks();

        $this->assertSame(['https://example.com/then'], $event->pinged);
    }

    public function testPingOnSuccessPingsOnlyOnSuccess(): void
    {
        $event = new PingRecordingEvent();
        $event->exitCode = 0;
        $event->pingOnSuccess('https://example.com/success');
        $event->callAfterCallbacks();

        $failed = new PingRecordingEvent();
        $failed->exitCode = 1;
        $failed->pingOnSuccess('https://example.com/success');
        $failed->callAfterCallbacks();

        $this->assertSame(['https://example.com/success'], $event->pinged);
        $this->assertSame([], $failed->pinged);
    }

    public function testPingOnFailurePingsOnlyOnFailure(): void
    {
        $event = new PingRecordingEvent();
        $event->exitCode = 1;
        $event->pingOnFailure('https://example.com/failure');
        $event->callAfterCallbacks();

        $succeeded = new PingRecordingEvent();
        $succeeded->exitCode = 0;
        $succeeded->pingOnFailure('https://example.com/failure');
        $succeeded->callAfterCallbacks();

        $this->assertSame(['https://example.com/failure'], $event->pinged);
        $this->assertSame([], $succeeded->pinged);
    }

    public function testPingConditionalVariantsRespectTheCondition(): void
    {
        $event = new PingRecordingEvent();
        $event->exitCode = 0;
        $event->pingBeforeIf(false, 'https://example.com/before-if');
        $event->pingOnSuccessIf(false, 'https://example.com/success-if');
        $event->pingOnFailureIf(false, 'https://example.com/failure-if');
        $event->thenPingIf(true, 'https://example.com/then-if');

        $event->callBeforeCallbacks();
        $event->callAfterCallbacks();

        $this->assertSame(['https://example.com/then-if'], $event->pinged);
    }

    public function testPingFailureDoesNotPropagate(): void
    {
        $event = new PingRecordingEvent();
        $event->failPings = true;
        $event->pingBefore('https://example.com/before');

        $event->callBeforeCallbacks();

        $this->assertSame(['https://example.com/before'], $event->pinged);
    }

    public function testPingHttpErrorDoesNotPreventThenCallbacks(): void
    {
        $adapter = new PingStubAdapter(500);
        $event = new PingAdapterEvent($adapter);
        $thenCalled = false;
        $event->pingBefore('https://example.com/before')
            ->then(function () use (&$thenCalled): void {
                $thenCalled = true;
            });

        $event->callBeforeCallbacks();
        $event->callAfterCallbacks();

        $this->assertTrue($thenCalled);
        $this->assertSame('GET', $adapter->request?->getMethod());
        $this->assertSame('https://example.com/before', (string)$adapter->request?->getUri());
        $this->assertSame(30, $adapter->options['timeout'] ?? null);
    }

    public function testPingTransportFailureDoesNotPropagate(): void
    {
        $adapter = new PingStubAdapter(200, true);
        $event = new PingAdapterEvent($adapter);
        $event->pingBefore('https://example.com/before');

        $event->callBeforeCallbacks();

        $this->assertSame('https://example.com/before', (string)$adapter->request?->getUri());
    }
}

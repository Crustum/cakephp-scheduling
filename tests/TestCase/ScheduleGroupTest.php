<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Test\TestCase;

use Cake\Chronos\Chronos;
use Cake\TestSuite\TestCase;
use Crustum\Scheduling\Event;
use Crustum\Scheduling\Schedule;
use PHPUnit\Framework\Attributes\DataProvider;
use Stringable;

class ScheduleGroupTest extends TestCase
{
    protected function tearDown(): void
    {
        Chronos::setTestNow();
        parent::tearDown();
    }

    public function testGroupCanSetScheduleCronExpression(): void
    {
        $schedule = new Schedule();
        $schedule->daily()->group(function (Schedule $schedule): void {
            $schedule->command('inspire');
        });

        $events = $schedule->events();
        $this->assertSame('0 0 * * *', $events[0]->expression);
    }

    public function testGroupedScheduleCanOverrideGroupCronExpression(): void
    {
        $schedule = new Schedule();
        $schedule->daily()->group(function (Schedule $schedule): void {
            $schedule->command('inspire');
            $schedule->command('inspire')->twiceDaily();
        });

        $events = $schedule->events();
        $this->assertSame('0 0 * * *', $events[0]->expression);
        $this->assertSame('0 1,13 * * *', $events[1]->expression);
    }

    public function testGroupCanSetScheduleRepeatSeconds(): void
    {
        $schedule = new Schedule();
        $schedule->everyMinute()->everyThirtySeconds()->group(function (Schedule $schedule): void {
            $schedule->command('inspire');
        });

        $events = $schedule->events();
        $this->assertSame(30, $events[0]->repeatSeconds);
        $this->assertSame('* * * * *', $events[0]->expression);
    }

    public function testGroupedScheduleCanOverrideGroupRepeatSeconds(): void
    {
        $schedule = new Schedule();
        $schedule->everyMinute()->everyThirtySeconds()->group(function (Schedule $schedule): void {
            $schedule->command('inspire');
            $schedule->command('inspire')->everyTwentySeconds();
        });

        $events = $schedule->events();
        $this->assertSame(30, $events[0]->repeatSeconds);
        $this->assertSame('* * * * *', $events[0]->expression);
        $this->assertSame(20, $events[1]->repeatSeconds);
        $this->assertSame('* * * * *', $events[1]->expression);
    }

    public function testGroupedScheduleCanBeNested(): void
    {
        $schedule = new Schedule();
        $schedule->daily()->timezone('UTC')->group(function (Schedule $schedule): void {
            $schedule->command('inspire');
            $schedule->timezone('Asia/Dhaka')->group(function (Schedule $schedule): void {
                $schedule->command('inspire');
            });
        });

        $events = $schedule->events();
        $this->assertSame('UTC', $events[0]->timezone);
        $this->assertSame('Asia/Dhaka', $events[1]->timezone);
    }

    public function testGroupCanApplyAttributesToSchedules(): void
    {
        $schedule = new Schedule();
        $schedule->withAttributes(['team' => 'platform'])->group(function (Schedule $schedule): void {
            $schedule->command('inspire');
        });

        $events = $schedule->events();

        $this->assertSame(['team' => 'platform'], $events[0]->attributes);
    }

    public function testGroupAttributesAreNotDuplicatedOnPendingSchedules(): void
    {
        $schedule = new Schedule();
        $schedule->withAttributes(['team' => 'platform'])->group(function (Schedule $schedule): void {
            $schedule->dailyAt('09:00')->command('inspire');
        });

        $events = $schedule->events();

        $this->assertSame(['team' => 'platform'], $events[0]->attributes);
        $this->assertSame('0 9 * * *', $events[0]->expression);
    }

    public function testGroupAttributesAreMergedWithPendingAttributes(): void
    {
        $schedule = new Schedule();
        $schedule->withAttributes(['team' => 'platform'])->group(function (Schedule $schedule): void {
            $schedule->withAttributes(['tagName' => 'import-premium-podcasts'])
                ->command('audio:import-podcasts --only-premium');
        });

        $events = $schedule->events();

        $this->assertSame([
            'team' => 'platform',
            'tagName' => 'import-premium-podcasts',
        ], $events[0]->attributes);
    }

    /**
     * @dataProvider groupAttributes
     */
    #[DataProvider('groupAttributes')]
    public function testGroupCanApplyAttributeToSchedules(string $property, mixed $value): void
    {
        $schedule = new Schedule();
        $schedule->{$property}($value)->group(function (Schedule $schedule): void {
            $schedule->command('inspire');
        });

        $events = $schedule->events();

        if ($property !== 'withoutOverlapping') {
            $this->assertSame($value, $events[0]->{$property});
        } else {
            $this->assertSame($value, $events[0]->expiresAt);
            $this->assertTrue($events[0]->withoutOverlapping);
            $this->assertTrue($events[0]->releaseOnTerminationSignals);
        }
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function groupAttributes(): array
    {
        return [
            'user' => ['user', 'taylor'],
            'timezone' => ['timezone', 'Asia/Tokyo'],
            'onOneServer' => ['onOneServer', true],
            'runInBackground' => ['runInBackground', true],
            'evenInMaintenanceMode' => ['evenInMaintenanceMode', true],
            'evenWhenPaused' => ['evenWhenPaused', true],
            'withoutOverlapping' => ['withoutOverlapping', 1200],
        ];
    }

    /**
     * @dataProvider scheduleTestCases
     * @param array<string, bool> $expected Expected run map
     */
    #[DataProvider('scheduleTestCases')]
    public function testGroupedScheduleExecution(string $time, array $expected, string $description): void
    {
        Chronos::setTestNow($time);

        $schedule = new Schedule();
        $schedule->days([1, 2, 3, 4, 5, 6])->group(function (Schedule $schedule): void {
            $schedule->between('07:00', '08:00')->group(function (Schedule $schedule): void {
                $schedule->call(fn(): string => 'Task 1')->everyMinute();
                $schedule->call(fn(): string => 'Task 2')->everyFiveMinutes();
            });

            $schedule->call(fn(): string => 'Task 3')->at('08:05');
        });

        $events = $schedule->events();

        foreach (array_keys($expected) as $index => $task) {
            $this->assertSame(
                $expected[$task],
                $events[$index]->filtersPass() && $events[$index]->isDue(),
                sprintf('[%s] %s should %s', $description, $task, $expected[$task] ? 'run' : 'not run'),
            );
        }
    }

    /**
     * @return array<string, array{string, array<string, bool>, string}>
     */
    public static function scheduleTestCases(): array
    {
        return [
            '07:30' => [
                '2024-01-01 07:30:00',
                ['Task 1' => true, 'Task 2' => true, 'Task 3' => false],
                'Tasks at 07:30',
            ],
            '08:05' => [
                '2024-01-01 08:05:00',
                ['Task 1' => false, 'Task 2' => false, 'Task 3' => true],
                'Tasks at 08:05',
            ],
        ];
    }

    public function testGroupedPendingEventAttribute(): void
    {
        $schedule = new Schedule();
        $schedule->weekdays()->group(function (Schedule $schedule): void {
            $schedule->command('inspire')->at('00:00');
            $schedule->at('01:00')->command('inspire');
            $schedule->command('inspire');
        });

        $events = $schedule->events();
        $this->assertSame('0 0 * * 1-5', $events[0]->expression);
        $this->assertSame('0 1 * * 1-5', $events[1]->expression);
        $this->assertSame('* * * * 1-5', $events[2]->expression);
    }

    public function testGroupedPendingEventAttributesWithoutOverlapping(): void
    {
        $schedule = new Schedule();
        $schedule->weekdays()->withoutOverlapping()->group(function (Schedule $schedule): void {
            $schedule->command('inspire')->at('14:00');
            $schedule->at('03:00')->command('inspire');
            $schedule->command('inspire');
            $schedule->at('04:00')->command('inspire');
        });

        $events = $schedule->events();
        $this->assertSame('0 14 * * 1-5', $events[0]->expression);
        $this->assertSame('0 3 * * 1-5', $events[1]->expression);
        $this->assertSame('* * * * 1-5', $events[2]->expression);
        $this->assertSame('0 4 * * 1-5', $events[3]->expression);
    }

    public function testGroupCanOptOutOfReleaseOnTerminationSignals(): void
    {
        $schedule = new Schedule();
        $schedule->daily()
            ->withoutOverlapping(1440, false)
            ->group(function (Schedule $schedule): void {
                $schedule->command('inspire');
            });

        $events = $schedule->events();
        $this->assertTrue($events[0]->withoutOverlapping);
        $this->assertFalse($events[0]->releaseOnTerminationSignals);
    }

    public function testGroupAppliesEventMacrosToAllEvents(): void
    {
        Event::macro('sentryMonitor', function () {
            $this->withAttributes(['sentryMonitored' => true]);

            return $this;
        });

        try {
            $schedule = new Schedule();
            $schedule->daily()->sentryMonitor()->group(function (Schedule $schedule): void {
                $schedule->command('inspire');
                $schedule->command('inspire');
            });

            $events = $schedule->events();
            $this->assertTrue($events[0]->attributes['sentryMonitored']);
            $this->assertTrue($events[1]->attributes['sentryMonitored']);
            $this->assertSame('0 0 * * *', $events[0]->expression);
            $this->assertSame('0 0 * * *', $events[1]->expression);
        } finally {
            Event::flushMacros();
        }
    }

    public function testGroupAppliesEventMacroCalledBeforeBuiltInAttributes(): void
    {
        Event::macro('sentryMonitor', function () {
            $this->withAttributes(['sentryMonitored' => true]);

            return $this;
        });

        try {
            $schedule = new Schedule();
            $schedule->sentryMonitor()->daily()->onOneServer()->group(function (Schedule $schedule): void {
                $schedule->command('inspire');
            });

            $events = $schedule->events();
            $this->assertTrue($events[0]->attributes['sentryMonitored']);
            $this->assertTrue($events[0]->onOneServer);
            $this->assertSame('0 0 * * *', $events[0]->expression);
        } finally {
            Event::flushMacros();
        }
    }

    public function testGroupAppliesMultipleEventMacros(): void
    {
        Event::macro('sentryMonitor', function () {
            $this->withAttributes(['sentryMonitored' => true]);

            return $this;
        });
        Event::macro('customTag', function (string $tag) {
            $this->withAttributes(['customTag' => $tag]);

            return $this;
        });

        try {
            $schedule = new Schedule();
            $schedule->daily()->sentryMonitor()->customTag('billing')->group(function (Schedule $schedule): void {
                $schedule->command('inspire');
                $schedule->command('inspire');
            });

            $events = $schedule->events();
            $this->assertTrue($events[0]->attributes['sentryMonitored']);
            $this->assertSame('billing', $events[0]->attributes['customTag']);
            $this->assertTrue($events[1]->attributes['sentryMonitored']);
            $this->assertSame('billing', $events[1]->attributes['customTag']);
        } finally {
            Event::flushMacros();
        }
    }

    public function testNestedGroupInheritsEventMacros(): void
    {
        Event::macro('sentryMonitor', function () {
            $this->withAttributes(['sentryMonitored' => true]);

            return $this;
        });

        try {
            $schedule = new Schedule();
            $schedule->daily()->sentryMonitor()->group(function (Schedule $schedule): void {
                $schedule->command('inspire');
                $schedule->weekly()->group(function (Schedule $schedule): void {
                    $schedule->command('inspire');
                });
            });

            $events = $schedule->events();
            $this->assertTrue($events[0]->attributes['sentryMonitored']);
            $this->assertSame('0 0 * * *', $events[0]->expression);
            $this->assertTrue($events[1]->attributes['sentryMonitored']);
            $this->assertSame('0 0 * * 0', $events[1]->expression);
        } finally {
            Event::flushMacros();
        }
    }

    public function testGroupAppliesEventMacrosOnceToPendingSchedules(): void
    {
        Event::macro('sentryMonitor', function () {
            $this->withAttributes(['sentryMonitored' => ($this->attributes['sentryMonitored'] ?? 0) + 1]);

            return $this;
        });

        try {
            $schedule = new Schedule();
            $schedule->daily()->sentryMonitor()->group(function (Schedule $schedule): void {
                $schedule->at('09:00')->command('inspire');
            });

            $events = $schedule->events();
            $this->assertSame(1, $events[0]->attributes['sentryMonitored']);
            $this->assertSame('0 9 * * *', $events[0]->expression);
        } finally {
            Event::flushMacros();
        }
    }

    public function testGroupAppliesOnFailureCallbackToAllEvents(): void
    {
        $calls = [];

        $schedule = new Schedule();
        $schedule->daily()
            ->onFailure(function () use (&$calls): void {
                $calls[] = 'group-failure';
            })
            ->group(function (Schedule $schedule): void {
                $schedule->command('inspire');
                $schedule->command('inspire');
            });

        $events = $schedule->events();
        $this->assertCount(2, $events);

        $events[0]->finish(1);
        $events[1]->finish(1);

        $this->assertSame(['group-failure', 'group-failure'], $calls);
    }

    public function testGroupOnFailureCallbackDoesNotRunOnSuccess(): void
    {
        $calls = [];

        $schedule = new Schedule();
        $schedule->daily()
            ->onFailure(function () use (&$calls): void {
                $calls[] = 'group-failure';
            })
            ->group(function (Schedule $schedule): void {
                $schedule->command('inspire');
            });

        $events = $schedule->events();
        $events[0]->finish(0);

        $this->assertSame([], $calls);
    }

    public function testGroupAppliesOnSuccessCallbackToAllEvents(): void
    {
        $calls = [];

        $schedule = new Schedule();
        $schedule->daily()
            ->onSuccess(function () use (&$calls): void {
                $calls[] = 'group-success';
            })
            ->group(function (Schedule $schedule): void {
                $schedule->command('inspire');
                $schedule->command('inspire');
            });

        $events = $schedule->events();
        $events[0]->finish(0);
        $events[1]->finish(0);

        $this->assertSame(['group-success', 'group-success'], $calls);
    }

    public function testGroupAppliesBeforeAndAfterCallbacksToAllEvents(): void
    {
        $calls = [];

        $schedule = new Schedule();
        $schedule->daily()
            ->before(function () use (&$calls): void {
                $calls[] = 'before';
            })
            ->after(function () use (&$calls): void {
                $calls[] = 'after';
            })
            ->then(function () use (&$calls): void {
                $calls[] = 'then';
            })
            ->group(function (Schedule $schedule): void {
                $schedule->command('inspire');
            });

        $events = $schedule->events();
        $events[0]->callBeforeCallbacks();
        $events[0]->finish(0);

        $this->assertSame(['before', 'after', 'then'], $calls);
    }

    public function testGroupAppliesAfterCallbackOnceToPendingSchedules(): void
    {
        $calls = [];

        $schedule = new Schedule();
        $schedule
            ->after(function () use (&$calls): void {
                $calls[] = 'after';
            })
            ->group(function (Schedule $schedule): void {
                $schedule->at('09:00')->command('inspire');
            });

        $events = $schedule->events();
        $events[0]->finish(0);

        $this->assertSame(['after'], $calls);
        $this->assertSame('0 9 * * *', $events[0]->expression);
    }

    public function testGroupCallbacksCombineWithEventLevelCallbacks(): void
    {
        $calls = [];

        $schedule = new Schedule();
        $schedule->daily()
            ->onFailure(function () use (&$calls): void {
                $calls[] = 'group';
            })
            ->group(function (Schedule $schedule) use (&$calls): void {
                $schedule->command('inspire')->onFailure(function () use (&$calls): void {
                    $calls[] = 'event';
                });
            });

        $events = $schedule->events();
        $events[0]->finish(1);

        $this->assertSame(['group', 'event'], $calls);
    }

    public function testNestedGroupInheritsLifecycleCallbacks(): void
    {
        $calls = [];

        $schedule = new Schedule();
        $schedule->daily()
            ->onFailure(function () use (&$calls): void {
                $calls[] = 'outer';
            })
            ->group(function (Schedule $schedule) use (&$calls): void {
                $schedule->command('inspire');
                $schedule->weekly()
                    ->onFailure(function () use (&$calls): void {
                        $calls[] = 'inner';
                    })
                    ->group(function (Schedule $schedule): void {
                        $schedule->command('inspire');
                    });
            });

        $events = $schedule->events();
        $this->assertCount(2, $events);

        $events[0]->finish(1);
        $this->assertSame(['outer'], $calls);

        $events[1]->finish(1);
        $this->assertSame(['outer', 'outer', 'inner'], $calls);
    }

    public function testNestedGroupInheritsLifecycleCallbacksOnce(): void
    {
        $calls = [];

        $schedule = new Schedule();
        $schedule
            ->after(function () use (&$calls): void {
                $calls[] = 'outer';
            })
            ->group(function (Schedule $schedule) use (&$calls): void {
                $schedule
                    ->after(function () use (&$calls): void {
                        $calls[] = 'inner';
                    })
                    ->group(function (Schedule $schedule): void {
                        $schedule->command('inspire');
                    });
            });

        $events = $schedule->events();
        $events[0]->finish(0);

        $this->assertSame(['outer', 'inner'], $calls);
    }

    public function testGroupCanStartWithLifecycleCallbackWithoutFrequency(): void
    {
        $calls = [];

        $schedule = new Schedule();
        $schedule
            ->before(function () use (&$calls): void {
                $calls[] = 'before';
            })
            ->onSuccess(function () use (&$calls): void {
                $calls[] = 'success';
            })
            ->onFailure(function () use (&$calls): void {
                $calls[] = 'failure';
            })
            ->group(function (Schedule $schedule): void {
                $schedule->command('inspire')->daily();
                $schedule->command('inspire')->weekly();
            });

        $events = $schedule->events();
        $this->assertCount(2, $events);
        $this->assertSame('0 0 * * *', $events[0]->expression);
        $this->assertSame('0 0 * * 0', $events[1]->expression);

        $events[0]->callBeforeCallbacks();
        $events[0]->finish(0);
        $events[1]->callBeforeCallbacks();
        $events[1]->finish(1);

        $this->assertSame(['before', 'success', 'before', 'failure'], $calls);
    }

    public function testGroupCanStartWithOutputCallbackWithoutFrequency(): void
    {
        $calls = [];

        $schedule = new Schedule();
        $schedule
            ->onFailureWithOutput(function (Event $event, Stringable $output) use (&$calls): void {
                $calls[] = 'failure:' . $output;
            })
            ->group(function (Schedule $schedule): void {
                $schedule->command('inspire')->daily();
            });

        $events = $schedule->events();
        $this->assertCount(1, $events);
        $this->assertSame('0 0 * * *', $events[0]->expression);

        $events[0]->finish(1);

        $this->assertCount(1, $calls);
    }
}

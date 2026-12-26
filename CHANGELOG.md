# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.6.0]

### Added
- `schedule list --next` sorts scheduled tasks by their next run
- Prompt-based command selection in `schedule test`: tested commands can be selected by name or with the multi-select prompt, prompt fallbacks are registered from the plugin bootstrap, and `crustum/prompts` is now required directly
- Output-aware event hooks: `thenWithOutput()` / `onSuccessWithOutput()` / `onFailureWithOutput()` receive the captured output (then the event), and captured output can be stored with the task output or e-mailed via `emailOutputTo()` / `emailWrittenOutputTo()` / `emailOutputOnFailure()`
- Custom mutex resolvers and enum timezones on scheduled events, with safer Windows command escaping that no longer corrupts the remainder of the command line
- Event attributes via `withAttributes()` / `getAttributes()`, plus deferred pending output methods (`sendOutputTo()`, `appendOutputTo()`, `emailOutputTo()`, `emailWrittenOutputTo()`, `emailOutputOnFailure()`) that replay through schedule groups like other pending attributes
- Background task completions are recorded with their runtime and failure exit codes
- `Schedule::setMaintenanceCallback()` gates scheduled tasks behind a host-configured maintenance callback (default off)
- `schedule continue` alias for resuming a paused schedule

### Changed
- Repeatable tasks run in the main loop anchored to the run start instead of per-minute respawning, and scheduler runs spawned from `schedule work` propagate repeat failures
- Duplicated `cake` command prefixes are stripped both when normalizing commands and when building scheduled commands
- Command output is captured when task output is stored in the database, including via the global store-output configuration applied when an event is created
- Monitor list diagnostics and statistics are aligned: the list shows the next run time, supports an `unknown` status filter, and surfaces duplicate monitored names
- Scheduled callbacks receive only the event (output-aware callbacks receive the output, then the event); positional `call()` parameters are no longer forwarded to closures
- Monitored task, mutex and exec task identities are stable and machine-independent
- `schedule run` always exits successfully despite task failures; failures remain visible via events, error output and the monitor
- Dead monitored-task table helpers were removed and static analysis findings in the event execution paths were cleaned up

### Fixed
- Non-zero task exits are reported as failures instead of successes in `schedule run` / `schedule work` and in the monitor listener
- Monitor sync honors keep-old in sync and in preview dry runs
- The monitored tasks list command emits valid JSON
- Monitored task status finders and the overdue definition are fixed, using array conditions for the status queries
- `schedule clear` only clears event mutexes that already exist, through each event's own mutex
- Group attributes are applied once and monitor settings are carried through groups; one-shot pending semantics in groups are restored
- Prune retention days are validated and the effective value is reported
- Cron expressions are converted with the timezone offset at the next run date, keeping list output correct across DST transitions
- Pause and resume events are dispatched from the static `Schedule::pause()` / `Schedule::resume()` helpers as well as from the commands
- The long-running task handler ignores finished failure events with a non-zero exit code, and the maintenance callback is guarded so a throwing callback does not abort due-event collection

## [1.5.0]

### Added
- Ping hooks on scheduled events: `pingBefore()` / `thenPing()` / `pingOnSuccess()` / `pingOnFailure()` and their `*If` variants ping a monitoring URL (HTTP GET, 30 second timeout, failures logged instead of propagated) at the matching lifecycle point; hooks also replay through schedule groups via pending attributes
- Plugin bootstrap now loads `Scheduling` configuration from the application `config/scheduling.php` when present, otherwise the shipped defaults (replacing the removed `config/bootstrap.php`), and registers File defaults when missing: cache `scheduler` for pause/interrupt control flags and lock `scheduler_mutex` for event mutexes
- `defaultName()` on all scheduler commands; the plugin registers commands by their default names

### Changed
- Event and scheduling mutexes now use Cake Lock (`Cake\Lock\Lock`) instead of cache entries with manually computed TTLs; the mutex store names a Lock configuration (`scheduler_mutex` by default, auto-registered as File) instead of a cache store — define a shared Redis/Memcached lock configuration for multi-server deployments
- `schedule clear` now force-releases scheduler mutex locks (its `--store` option names a lock configuration, default `scheduler_mutex`) instead of clearing a cache store; `--pattern` filters events by mutex name
- The pause/interrupt control flags default to the `scheduler` cache configuration (previously `scheduler_mutex`); applications that defined a cache configuration named `scheduler_mutex` can keep using it via the `Scheduling.mutex_store` setting

## [1.4.0]

### Added
- `schedule list --json` mode: one row per converted expression (`expression`, `command`, `description`, `next_due_date`, `next_due_date_human`, `timezone`, `has_mutex`, `repeat_seconds`, `on_one_server`); without `--timezone` each event renders in its own timezone
- `Schedule::whenTaskRunsLongerThan()` to invoke a callback when a task's runtime (milliseconds) exceeds a threshold
- `ScheduledTaskSkipReason` (`condition_not_met`, `paused`, `ran_on_another_server`) carried as `reason` on the `Scheduling.ScheduledTaskSkipped` event data
- `Scheduling.ScheduledTaskSkipped` is now dispatched when a task is skipped because it already ran on another server, when filters do not pass (including repeatable events), and when the scheduler is paused

### Fixed
- `schedule interrupt` now errors when schedule interrupting is disabled instead of broadcasting a signal

## [1.3.0] 2026-10-22

### Added
- `runtime` (milliseconds) on the `Scheduling.ScheduledTaskFailed` event data

### Changed
- Soften `crustum/plugin-manifest` dependency: manifest moved to standalone `SchedulingManifest` provider, package is now `require-dev` + `suggest`

### Fixed
- Scheduled callbacks no longer rethrow a previous run's exception on later runs
- Scheduled CakePHP commands now invoke the PHP interpreter explicitly (`PHP_BINARY bin/cake.php`) instead of executing `bin/cake.php` directly

## [1.2.0] - 2026-10-09

### Added
- `Schedule::alwaysOnOneServer()` to run every named scheduled event on only one server
- `Schedule::hasBeenInterruptedSince()` to check for interrupt signals anchored to a run start time

### Changed
- `schedule interrupt` now stores a millisecond timestamp instead of an end-of-minute flag, so long-running scheduled commands observe the signal; `schedule run` and `schedule work` no longer clear the signal when repeatable events are due, and stale signals no longer interrupt newer runs

## [1.1.0] - 2026-09-15

### Added
- `schedule pause`, `schedule resume`, and `schedule interrupt` commands with shared cache control flags
- `SchedulePaused` / `ScheduleResumed` events when pausing or resuming the scheduler
- `evenWhenPaused()` so individual tasks can still run while the scheduler is paused
- `Schedule::withoutInterruptionPolling()` to disable pause/interrupt cache checks for a process
- `withoutOverlapping()` second argument (`releaseOnTerminationSignals`) with SignalHandler-based mutex release on SIGTERM/SIGINT/SIGQUIT
- Group deferred lifecycle callbacks (`before` / `after` / `then` / `onSuccess` / `onFailure`) via pending attributes
- Typed scheduled `Event` injection into lifecycle and filter callbacks
- `skippedBecauseOverlapping` flag on events skipped due to overlap
- `daysOfMonth()` frequency helper for scheduling on specific days of the month
- `schedule list --timezone` option to display cron expressions and next-run times in a chosen timezone
- Cron expression timezone conversion for list output, including split rows when an expression crosses a day boundary
- Scheduled Tasks widget for Rhythm dashboard integration
- Scheduled Tasks recorder for collecting scheduled task metrics and statistics
- Rhythm widget configuration support for displaying monitored scheduled tasks
- Monitored task names are truncated to 255 characters to fit the database column

### Fixed
- Cron expression timezone conversion now expands ranges, steps, and wildcards before shifting, so converted expressions stay equivalent to the original schedule
- Timezone offsets are resolved at the event's next run date, keeping `schedule list --timezone` correct across daylight saving transitions; events straddling a transition are shown unconverted
- Day-of-month shifts respect month lengths and February is left unconverted when the result would depend on the year
- `between()` / `unlessBetween()` resolve timezone at filter evaluation time so `->between(...)->timezone(...)` order is correct
- Sub-minute repeat loops use a stable end-of-minute boundary and stop early when interrupted or past the minute
- Shell commands run as another user escape the inner command with `escapeArgument()` instead of broken single quotes
- `onSuccess()` / `onFailure()` callbacks invoke directly (no broken `$app->call()` assumption)
- Schedule groups no longer mutate shared pending attributes; group attributes are cloned and applied in the correct order
- `repeatEvery()` rejects non-positive second intervals to avoid division-by-zero errors

### Changed
- Mixed day-boundary carries merge into a single list row when all day fields are wildcards
- Skip messages for single-server overlaps use clearer wording
- `schedule work` honors pause/interrupt flags alongside SignalHandler graceful termination

## [1.0.0] - Initial Release

Initial release of the Scheduling plugin for CakePHP, providing comprehensive task scheduling capabilities with monitoring, mutex support, and integration with CakePHP's event system.

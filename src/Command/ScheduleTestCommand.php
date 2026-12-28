<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Command;

use Cake\Console\ConsoleIoInterface;
use Cake\Console\ConsoleOptionParser;
use Crustum\Scheduling\CallbackEvent;
use Crustum\Scheduling\CommandBuilder;
use Crustum\Scheduling\Event;
use Throwable;

/**
 * Schedule Test Command
 *
 * Runs a single scheduled command interactively for testing purposes.
 */
class ScheduleTestCommand extends BaseSchedulerCommand
{
    /**
     * @inheritDoc
     */
    public static function defaultName(): string
    {
        return 'schedule test';
    }

    /**
     * Get the description.
     *
     * @return string
     */
    public static function getDescription(): string
    {
        return 'Run a single scheduled command interactively';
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
            ->addArgument('index', [
                'help' => 'The index number of the command to run (from schedule list)',
                'required' => false,
            ])
            ->addOption('name', [
                'help' => 'The name of the scheduled command to run',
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
        $verbose = (bool)$this->args->getOption('verbose');
        $schedule = $this->getSchedule();
        $events = $schedule->events();
        if ($events === []) {
            $this->io->info('No scheduled commands have been defined.');

            return static::CODE_SUCCESS;
        }

        $commandNames = array_map(
            $this->commandDisplayName(...),
            $events,
        );

        $name = $this->args->getOption('name');
        $indexArgument = $this->args->getArgument('index');

        if (is_string($name) && $name !== '') {
            $index = $this->indexByName($events, $commandNames, $name);

            if ($index === null) {
                $this->io->info('No matching scheduled command found.');

                return static::CODE_SUCCESS;
            }
        } elseif ($indexArgument !== null && $indexArgument !== '') {
            $index = (int)$indexArgument;

            if ($index < 1 || $index > count($events)) {
                $this->io->error(sprintf('Invalid index. Please choose between 1 and %d.', count($events)));

                return static::CODE_ERROR;
            }

            $index--;
        } else {
            $index = $this->selectCommandIndex($commandNames, $this->io);

            if ($index === null) {
                $this->io->info('No command selected.');

                return static::CODE_SUCCESS;
            }
        }

        $event = $events[$index];
        $wasBackground = $event->runInBackground;

        $this->io->info(sprintf(
            'Running [%s]%s',
            $commandNames[$index],
            $wasBackground ? ' normally in background' : '',
        ));
        $this->io->out('');

        $event->runInBackground = false;
        $startedAt = microtime(true);
        try {
            $event->run();
            $runtime = round((microtime(true) - $startedAt) * 1000.0, 2);

            if ($event->skippedBecauseOverlapping) {
                $this->io->error('Command was skipped because a previous execution is still running.');

                return static::CODE_ERROR;
            }

            if (($event->exitCode ?? 0) !== 0) {
                $this->io->error(sprintf('Command failed with exit code [%d].', $event->exitCode));

                return static::CODE_ERROR;
            }

            $this->io->success(sprintf('Command executed successfully in %sms.', $runtime));

            return static::CODE_SUCCESS;
        } catch (Throwable $throwable) {
            $this->io->error(sprintf('Command failed: %s', $throwable->getMessage()));

            if ($verbose) {
                $this->io->out('');
                $this->io->out('Stack trace:');
                $this->io->out($throwable->getTraceAsString());
            }

            return static::CODE_ERROR;
        }
    }

    /**
     * Get the display name used to offer an event for selection.
     *
     * The description wins when set; command events fall back to the
     * normalized command so prompts never show machine-local paths.
     *
     * @param \Crustum\Scheduling\Event $event The event
     * @return string The display name
     */
    protected function commandDisplayName(Event $event): string
    {
        if ($event instanceof CallbackEvent) {
            return $event->getSummaryForDisplay();
        }

        $description = $event->getDescription();
        if ($description !== null && $description !== '') {
            return $description;
        }

        return CommandBuilder::normalizeCommandForComparison(
            $event->command ?? $event->getSummaryForDisplay(),
        );
    }

    /**
     * Resolve the event index for a `--name` selection.
     *
     * Both the display name and the underlying command are matched, so a
     * described event can be selected by its description or by its short
     * command form alike.
     *
     * @param array<int, \Crustum\Scheduling\Event> $events The scheduled events
     * @param array<int, string> $commandNames The selectable display names
     * @param string $name The supplied name
     * @return int|null The matching index, or null when there is not exactly one match
     */
    protected function indexByName(array $events, array $commandNames, string $name): ?int
    {
        $key = $this->nameKey($name);
        $matches = [];

        foreach ($events as $index => $event) {
            $candidates = [
                $commandNames[$index],
                $event instanceof CallbackEvent
                    ? $event->getSummaryForDisplay()
                    : ($event->command ?? $event->getSummaryForDisplay()),
            ];

            foreach ($candidates as $candidate) {
                if ($this->nameKey($candidate) === $key) {
                    $matches[] = $index;

                    break;
                }
            }
        }

        return count($matches) === 1 ? $matches[0] : null;
    }

    /**
     * Reduce a command name to its comparison key.
     *
     * The name is first normalized to the stable command form, then the
     * invocation prefix (`php bin/cake.php` or a leading `php`) is dropped.
     *
     * @param string $name The command name
     * @return string The comparison key
     */
    protected function nameKey(string $name): string
    {
        $normalized = CommandBuilder::normalizeCommandForComparison(trim($name));
        $cakePrefix = 'php ' . CommandBuilder::getCakeScriptPath();

        if (str_starts_with($normalized, $cakePrefix)) {
            return trim(substr($normalized, strlen($cakePrefix)));
        }

        if (str_starts_with($normalized, 'php ')) {
            return trim(substr($normalized, strlen('php ')));
        }

        return trim($normalized);
    }

    /**
     * Ask the user to select a command.
     *
     * Duplicate names are disambiguated with an `[index]` suffix on every
     * choice so each option stays unique.
     *
     * @param array<int, string> $commandNames The selectable command names
     * @param \Cake\Console\ConsoleIoInterface $io The console io
     * @return int|null The selected index, or null when nothing was selected
     */
    protected function selectCommandIndex(array $commandNames, ConsoleIoInterface $io): ?int
    {
        $hasDuplicates = count($commandNames) !== count(array_unique($commandNames));

        $options = [];
        foreach ($commandNames as $index => $commandName) {
            $options[$index] = $hasDuplicates ? sprintf('%s [%d]', $commandName, $index) : $commandName;
        }

        $selected = $this->askSelect($io, 'Which command would you like to run?', $options);

        if (is_int($selected) && isset($options[$selected])) {
            return $selected;
        }

        if (is_string($selected)) {
            if (isset($options[$selected])) {
                return (int)$selected;
            }

            $position = array_search($selected, $options, true);
            if ($position !== false) {
                return (int)$position;
            }

            if (preg_match('/\[(\d+)\]\s*$/', $selected, $choice) === 1) {
                return (int)$choice[1];
            }
        }

        return null;
    }

    /**
     * Run a selection prompt for choosing a command.
     *
     * Uses the prompts MultiSelect helper directly, like other Crustum
     * commands do: its console fallback prints a numbered list and reads
     * numbers, so Windows and non-interactive input need no special
     * casing here. When several options end up selected, the first one
     * in option order wins.
     *
     * @param \Cake\Console\ConsoleIoInterface $io The console io
     * @param string $label The prompt label
     * @param array<int, string> $options Selectable options keyed by event index
     * @return mixed The selected option key, or null when nothing was selected
     */
    protected function askSelect(ConsoleIoInterface $io, string $label, array $options): mixed
    {
        try {
            $helper = $io->helper('Crustum/Prompts.MultiSelect');

            if (method_exists($helper, 'run')) {
                /** @var \Crustum\Prompts\Console\Helper\MultiSelectHelper $helper */
                $selected = $helper->run([
                    'label' => $label,
                    'options' => $options,
                    'default' => [array_key_first($options)],
                    'scroll' => 15,
                    'hint' => 'Space to toggle, Enter to confirm.',
                ]);

                if (is_array($selected)) {
                    foreach ($options as $key => $optionLabel) {
                        if (in_array($key, $selected, true) || in_array($optionLabel, $selected, true)) {
                            return $key;
                        }
                    }

                    return null;
                }

                return $selected;
            }
        } catch (Throwable) {
            // Fall through to the numbered choice below.
        }

        return $this->askSelectNumbered($io, $label, $options);
    }

    /**
     * Ask for a selection by number from a printed list.
     *
     * A full option label is accepted as well as its number.
     *
     * @param \Cake\Console\ConsoleIoInterface $io The console io
     * @param string $label The prompt label
     * @param array<int, string> $options Selectable options keyed by event index
     * @return mixed The selected option key
     */
    protected function askSelectNumbered(ConsoleIoInterface $io, string $label, array $options): mixed
    {
        $keys = array_keys($options);
        $firstKeyPosition = array_key_first($keys);
        $defaultKey = $firstKeyPosition !== null ? $keys[$firstKeyPosition] : null;

        $io->out($label);
        $position = 0;
        foreach ($options as $optionLabel) {
            $position++;
            $io->out(sprintf('  %d. %s', $position, $optionLabel));
        }

        $answer = trim($io->ask('Enter number', '1'));

        if ($answer === '') {
            return $defaultKey;
        }

        if (ctype_digit($answer)) {
            $number = (int)$answer;
            if ($number >= 1 && isset($keys[$number - 1])) {
                return $keys[$number - 1];
            }

            return $defaultKey;
        }

        foreach ($options as $key => $optionLabel) {
            if (strtolower($answer) === strtolower($optionLabel)) {
                return $key;
            }
        }

        return $defaultKey;
    }
}

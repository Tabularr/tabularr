<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Cli\FinishedOutput;
use App\Core\Utils\CountFormatter;
use App\Tasks\Execution\Models\TaskDefinition;

/**
 * The value each task runs with for one of the run options a setting gives every task, such as
 * Skip Files in Use on Settings → Tasks and Finished Output in the Safety section of Settings →
 * General.
 *
 * A task that declares the option in its `#[Task(defaults: …)]` keeps that value whatever the
 * switch says, and every other task that has the option follows the switch. The list beside
 * the switch shows both kinds, because a list of the declared values alone reads as if the
 * tasks left out of it did not use the option at all. A task whose Run Options panel does not
 * offer the option, such as one that takes a plan, is not listed, because the switch does not
 * reach it.
 */
final readonly class TaskOptionValues
{
    /**
     * @param list<TaskOptionValue> $tasks Every task that has the option, by label.
     * @param list<string> $dark The values of a picked option whose dot is not lit.
     */
    private function __construct(
        public array $tasks,
        public bool $switchOn,
        private string $chosenLabel = '',
        private array $dark = [],
    ) {}

    /**
     * @param string $key A master run option key, such as `check_file_use`.
     * @param array<string, TaskDefinition> $definitions Every task, as the registry lists them.
     * @param bool $switchOn What the switch on Settings → Tasks is set to now.
     */
    public static function of(string $key, array $definitions, bool $switchOn): self
    {
        $tasks = [];
        foreach ($definitions as $definition) {
            if (!self::offers($definition, $key)) {
                continue;
            }
            $defaults = $definition->getDefaultOptions();
            $own = array_key_exists($key, $defaults);
            $tasks[] = new TaskOptionValue(
                $definition->getKey(),
                $definition->getLabel(),
                $own ? (bool) $defaults[$key] : $switchOn,
                !$own,
            );
        }
        usort($tasks, static fn(TaskOptionValue $a, TaskOptionValue $b): int => strcasecmp($a->label, $b->label));

        return new self($tasks, $switchOn);
    }

    /**
     * What each task does with a new version, for the Finished Output row of Settings → General.
     * A task with a value of its own takes the stricter of that value and the setting, so it
     * follows the setting too once that is the stricter one. The dot of a task whose new version
     * waits is not lit.
     *
     * @param array<string, TaskDefinition> $definitions
     * @param string $chosen The setting's stored value.
     */
    public static function ofFinishedOutput(array $definitions, string $chosen): self
    {
        $labels = array_column(SafetyChoices::finishedOutput(), 'label', 'value');
        $dark = [FinishedOutput::AlwaysWait->value];
        $tasks = [];
        foreach ($definitions as $definition) {
            if (!self::offers($definition, FinishedOutput::OPTION)) {
                continue;
            }
            $declared = $definition->getDefaultOptions();
            $own = FinishedOutput::fromStored($declared[FinishedOutput::OPTION] ?? null)->value ?? '';
            $value = FinishedOutput::defaultOf($declared, $chosen)->value;
            $tasks[] = new TaskOptionValue(
                $definition->getKey(),
                $definition->getLabel(),
                !in_array($value, $dark, true),
                $value !== $own,
                $labels[$value] ?? $value,
                $own,
            );
        }
        usort($tasks, static fn(TaskOptionValue $a, TaskOptionValue $b): int => strcasecmp($a->label, $b->label));

        return new self($tasks, !in_array($chosen, $dark, true), $labels[$chosen] ?? $chosen, $dark);
    }

    /**
     * The list's `data-dark-values` attribute, which names for the page's script the values whose
     * dot is not lit, or an empty string for a switch.
     */
    public function darkValues(): string
    {
        return implode(' ', $this->dark);
    }

    /** What the list calls the control that sets the value of the tasks that follow it. */
    public function control(): string
    {
        return $this->chosenLabel !== '' ? 'setting' : 'switch';
    }

    /** How many of the tasks follow the switch. */
    public function followCount(): int
    {
        return count(array_filter($this->tasks, static fn(TaskOptionValue $task): bool => $task->followsSwitch));
    }

    /** How many of the tasks keep a value of their own. */
    public function ownCount(): int
    {
        return count($this->tasks) - $this->followCount();
    }

    /**
     * The sentence under the switch that says how many tasks follow it and what it is set to
     * now, such as "61 of the 78 tasks that have this option follow this switch, which is On
     * now, and 17 keep a value of their own." The word On or Off carries
     * `data-task-option-switch`, so the page changes it as the switch changes.
     *
     * The Finished Output list shows no such sentence, because which tasks follow that setting
     * changes with the setting itself, as the list's own column says.
     */
    public function countsHtml(): string
    {
        $total = count($this->tasks);
        $follow = $this->followCount();
        $own = $this->ownCount();
        $state = '<span data-task-option-switch>' . ($this->switchOn ? 'On' : 'Off') . '</span>';
        $control = $this->control();
        if ($follow === 0) {
            return 'Each of the ' . self::number($total) . ' tasks that have this option keeps a value of its own, so this ' . $control . ' changes none of them.';
        }
        $sentence = self::number($follow) . ' of the ' . self::number($total)
            . ' tasks that have this option ' . ($follow === 1 ? 'follows' : 'follow') . ' this ' . $control . ', which is ' . $state . ' now';
        if ($own > 0) {
            $sentence .= ', and ' . self::number($own) . ($own === 1 ? ' keeps a value of its own' : ' keep a value of their own');
        }

        return $sentence . '.';
    }

    private static function number(int $n): string
    {
        return ViewEscape::escape(CountFormatter::format($n));
    }

    /** Whether the task's Run Options panel offers the option, so the switch can reach it. */
    private static function offers(TaskDefinition $definition, string $key): bool
    {
        foreach ($definition->getMasterOptionsSchema() as $field) {
            if (($field['key'] ?? null) === $key) {
                return true;
            }
        }

        return false;
    }
}

<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Core\RowReference;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskPresetOptionsCheck;

/**
 * Checks a preset's options against its task without coercing them. Every key is an option
 * the task declares, its own or a master option, and every value has its field's type and
 * range. A task's built-in presets and an imported preset both go through it.
 *
 * {@see LaunchOptionSanitizer} coerces a launch's options instead, because a launch takes
 * strings from HTTP and the command line. A preset is JSON, so a wrong type is a mistake to
 * report rather than a value to convert.
 */
final class TaskPresetOptionsValidator
{
    /** The key a field declares whose value names a run of this installation, which no preset holds. */
    public const string OF_ONE_RUN = 'of_one_run';

    /** @param array<mixed> $options */
    public function check(array $options, TaskDefinition $definition): TaskPresetOptionsCheck
    {
        $fields = LaunchOptionSanitizer::fieldsByKey($definition);
        $kept = [];
        $problems = [];
        foreach ($options as $key => $value) {
            $key = (string) $key;
            $field = $fields[$key] ?? null;
            if ($field === null) {
                $problems[] = sprintf('"%s" is not an option of %s.', $key, $definition->getLabel());
                continue;
            }
            if (($field[self::OF_ONE_RUN] ?? false) === true) {
                $problems[] = $this->fieldName($key, $field) . ' is of one run, which no preset names.';
                continue;
            }
            $problem = $this->valueProblem($field, $value);
            if ($problem !== null) {
                $problems[] = $this->fieldName($key, $field) . ' ' . $problem;
                continue;
            }
            $kept[$key] = $value;
        }

        return new TaskPresetOptionsCheck($kept, $problems);
    }

    /**
     * What is wrong with each declared option's value, keyed by option key, for a launch or a
     * preset sent as JSON. A key the task does not declare is left to the caller. A list of row
     * ids, such as `library_ids`, also takes whole numbers, as the launch reads them.
     *
     * @param array<mixed> $options
     * @return array<string, string>
     */
    public function valueProblems(array $options, TaskDefinition $definition): array
    {
        $fields = LaunchOptionSanitizer::fieldsByKey($definition);
        $problems = [];
        foreach ($options as $key => $value) {
            $key = (string) $key;
            $field = $fields[$key] ?? null;
            if ($field === null || self::isListOfRowIds($field, $value)) {
                continue;
            }
            $problem = $this->valueProblem($field, $value);
            if ($problem !== null) {
                $problems[$key] = $this->fieldName($key, $field) . ' ' . $problem;
            }
        }

        return $problems;
    }

    /**
     * @param array<mixed> $field
     */
    private static function isListOfRowIds(array $field, mixed $value): bool
    {
        return RowReference::ofField($field) !== null && is_array($value) && array_is_list($value)
            && array_filter($value, static fn(mixed $id): bool => is_int($id) || is_string($id)) === $value;
    }

    /**
     * What is wrong with a value for its field, or null when it fits. A field without a type
     * renders as a text box, so it takes text.
     *
     * @param array<mixed> $field
     */
    private function valueProblem(array $field, mixed $value): ?string
    {
        $type = is_string($field['type'] ?? null) ? $field['type'] : 'text';

        return match ($type) {
            'checkbox' => is_bool($value) ? null : 'takes on or off.',
            'number' => $this->numberProblem($field, $value),
            'tag-input', 'ordered-list' => is_array($value) && array_is_list($value) && array_filter($value, 'is_string') === $value
                ? null
                : 'takes a list of text values.',
            'select' => $this->selectProblem($field, $value),
            default => is_string($value) ? null : 'takes text.',
        };
    }

    /**
     * A whole number unless the field declares a fractional `step`, inside any declared range.
     *
     * @param array<mixed> $field
     */
    private function numberProblem(array $field, mixed $value): ?string
    {
        $step = $field['step'] ?? 1;
        $fractional = is_numeric($step) && fmod((float) $step, 1.0) !== 0.0;
        if (!is_int($value) && !($fractional && is_float($value))) {
            return $fractional ? 'takes a number.' : 'takes a whole number.';
        }
        $min = $field['min'] ?? null;
        if (is_numeric($min) && $value < $min) {
            return 'takes a number of at least ' . $min . '.';
        }
        $max = $field['max'] ?? null;
        if (is_numeric($max) && $value > $max) {
            return 'takes a number of at most ' . $max . '.';
        }

        return null;
    }

    /**
     * One of the declared choices. A field that declares none takes any text, and so does one of
     * row ids, whose choices are the rows here and which {@see TaskOptionReferences} has matched.
     *
     * @param array<mixed> $field
     */
    private function selectProblem(array $field, mixed $value): ?string
    {
        if (!is_string($value)) {
            return 'takes one of its choices.';
        }
        if (RowReference::ofField($field) !== null) {
            return null;
        }
        $choices = [];
        foreach (is_array($field['options'] ?? null) ? $field['options'] : [] as $choice) {
            $choice = is_array($choice) ? ($choice['value'] ?? null) : $choice;
            if (is_scalar($choice)) {
                $choices[] = (string) $choice;
            }
        }
        if ($choices === [] || in_array($value, $choices, true)) {
            return null;
        }

        return 'takes one of: ' . implode(', ', $choices) . '.';
    }

    /**
     * The field's label with its key, as in `Merge Lines (merge_lines)`.
     *
     * @param array<mixed> $field
     */
    private function fieldName(string $key, array $field): string
    {
        $label = is_string($field['label'] ?? null) ? trim($field['label']) : '';

        return $label === '' ? '"' . $key . '"' : $label . ' (' . $key . ')';
    }
}

<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Config\Cli\OptionSpec;
use App\Config\Cli\OptionSpecRegistry;
use App\Core\RowReference;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\TitleCase;
use App\Core\ValueCatalog;
use App\Tasks\Execution\Models\MasterOptions;
use App\Tasks\Execution\Models\TaskDefinition;

/**
 * The rules every task's option schema follows, answered as a list of problems.
 *
 * `TaskOptionSchemaContractTest` holds every built-in task to it, and the script task probe
 * refuses a script whose schema has a problem. An empty list is a schema the Run Task panel
 * renders and the run reads the way the panel shows it. See CODING_STANDARDS "Task options".
 */
final class TaskOptionSchemaCheck
{
    /**
     * The checkbox labels of more than four words, which a fifth word keeps from saying something
     * else. Convert Videos to MKV would say that Edit Tracks converts every video it edits, where
     * it converts only those whose container cannot hold the edit. Split Evenly would say that Split
     * Multi-Episode Files splits every file into equal parts, where it does so only for a file in
     * which it finds no break between the episodes.
     */
    private const array LONGER_LABELS = ['Convert Unsupported Videos to MKV', 'Split Evenly When No Break Is Found'];

    /**
     * The checkbox labels that name the feature they turn on rather than start with a verb, each
     * the owner's own name: Exact Cuts, which Split Multi-Episode Files and Join Video Parts share
     * and the timeline dialog's switch shows (owner, 10:38 UTC 2026-12-22, "Yes 'Exact Cuts' sounds
     * good").
     */
    private const array FEATURE_LABELS = ['Exact Cuts'];

    /** The verbs a checkbox label may start with. */
    public const array CHECKBOX_VERBS = [
        'Add', 'Allow', 'Ask', 'Auto-accept', 'Check', 'Clean', 'Close', 'Compare', 'Convert', 'Copy', 'Extend', 'Extract', 'Fetch',
        'Fix', 'Flag', 'Force', 'Hide', 'Ignore', 'Include', 'Join', 'Keep', 'Limit', 'Lock', 'Log', 'Lower', 'Merge', 'Normalize',
        'Move', 'Pad', 'Preview', 'Purge', 'Rebuild', 'Record', 'Refresh', 'Remove', 'Rename', 'Repair', 'Replace', 'Rescan', 'Restore', 'Restyle', 'Rewrite', 'Save', 'Scan', 'Score', 'Search', 'Separate', 'Shorten',
        'Skip', 'Split', 'Stamp', 'Strip', 'Title', 'Treat', 'Unlock', 'Unmonitor', 'Unwrap', 'Update', 'Use', 'Wrap',
        'Write',
    ];

    /** The catalogs a list of languages may suggest. */
    private const array LANGUAGE_CATALOGS = [ValueCatalog::Language, ValueCatalog::AudioLanguage, ValueCatalog::SubtitleLanguage];

    /** Lists whose key names a language and whose values name folders. */
    private const array FOLDER_LISTS = ['language_tag_folders', 'language_tag_exclusions'];

    /**
     * Each problem of a definition's schema, as `<option key>: <problem>`.
     *
     * @param list<string> $otherOptionKeys Keys beyond this task's and the master's that a
     *        label must not name, such as every other task's.
     * @return list<string>
     */
    public function problems(TaskDefinition $definition, array $otherOptionKeys = []): array
    {
        $schema = array_values(array_filter($definition->getOptionsSchema(), is_array(...)));
        $defaults = $definition->getDefaultOptions();
        $ownKeys = array_values(array_filter(array_map(
            static fn(array $field): string => is_string($field['key'] ?? null) ? $field['key'] : '',
            $schema,
        ), static fn(string $key): bool => $key !== ''));
        $masterKeys = $definition->hasMasterOptions() ? MasterOptions::keys() : [];
        $renderedMasterKeys = array_diff($masterKeys, $definition->getHiddenMasterOptions());
        $optionKeys = [...$ownKeys, ...MasterOptions::keys(), ...$otherOptionKeys];
        $targetKeys = self::targetOptionKeys();
        $switchKeys = array_values(array_unique(array_filter(array_map(
            static fn(array $field): string => Cast::toString($field['depends_on'] ?? ''),
            $schema,
        ), static fn(string $key): bool => $key !== '')));

        $problems = [];
        foreach ($definition->getHiddenMasterOptions() as $hidden) {
            if (!in_array($hidden, MasterOptions::keys(), true)) {
                $problems[] = $hidden . ': is hidden but is not a master option';
            }
        }

        foreach ($schema as $field) {
            $key = Cast::toString($field['key'] ?? '');
            if (in_array($key, $renderedMasterKeys, true)) {
                $problems[] = $key . ': restates a field the master section already renders, so the master copy wins';
            }
            if (in_array($key, $targetKeys, true)) {
                $problems[] = $key . ': is the key of the run\'s target paths, so the run reads its value as paths to process';
            }
            if (!in_array($key, $masterKeys, true) && !array_key_exists($key, $defaults)) {
                $problems[] = $key . ': has no entry in defaults, so the panel opens it empty while the task falls back to its own value';
            }
            $problems = [...$problems, ...$this->defaultProblems($field, $key, $defaults)];
            $problems = [...$problems, ...$this->fieldProblems($field, $optionKeys, $switchKeys)];
        }

        return $problems;
    }

    /**
     * Each problem of one field that needs no other part of the definition.
     *
     * @param array<mixed> $field
     * @param list<string> $optionKeys Keys a label or description must not name.
     * @param list<string> $switchKeys Keys other fields depend on, whose checkboxes are master
     *        switches that may be named after the feature they turn on.
     * @return list<string>
     */
    public function fieldProblems(array $field, array $optionKeys, array $switchKeys = []): array
    {
        $key = Cast::toString($field['key'] ?? '');
        $type = $field['type'] ?? null;
        $problems = [];

        if (array_key_exists('suggest', $field) && !$field['suggest'] instanceof ValueCatalog) {
            $problems[] = $key . ': suggests a catalog that is not a ValueCatalog case';
        }
        if (array_key_exists(RowReference::KEY, $field) && !$field[RowReference::KEY] instanceof RowReference) {
            $problems[] = $key . ': declares row IDs of a kind that is not a RowReference case';
        }
        if (TaskOptionReferences::mustDeclareKind($key) && RowReference::ofField($field) === null) {
            $problems[] = $key . ': holds row IDs of this installation and does not declare their kind, so a settings file could not carry them';
        }
        if ($type === 'number' && in_array(RowReference::ofField($field), [RowReference::Library, RowReference::Connection], true) && Cast::toInt($field['min'] ?? 0) > 0) {
            $problems[] = $key . ': holds a row ID and declares a lowest number, so an empty field would become that ID';
        }
        foreach (['min', 'max'] as $bound) {
            if ($type === 'date' && array_key_exists($bound, $field) && !LaunchOptionSanitizer::isCalendarDate(Cast::toString($field[$bound]))) {
                $problems[] = $key . ': is a date whose ' . $bound . ' is not written YYYY-MM-DD';
            }
        }
        if ($type === 'select' && !$this->listsItsChoices($field['options'] ?? null)) {
            $problems[] = $key . ': is a select that does not list its choices as strings or value and label pairs';
        }
        if ($type === 'tag-input' && $this->namesLanguages($key) && !in_array($field['suggest'] ?? null, self::LANGUAGE_CATALOGS, true)) {
            $problems[] = $key . ': is a list of languages that suggests no language catalog';
        }
        if ($type === 'tag-input' && $this->namesExtensions($key) && ($field['suggest'] ?? null) !== ValueCatalog::Extension) {
            $problems[] = $key . ': is a list of extensions that does not suggest the extension catalog';
        }
        if (array_key_exists('showInTaskPicker', $field) && $field['showInTaskPicker'] !== false) {
            $problems[] = $key . ': declares showInTaskPicker as something other than false';
        }
        if (($field['showInTaskPicker'] ?? true) === false && ($field['required'] ?? false) === true) {
            $problems[] = $key . NameMark::fromStars(': is required but the *Run Task* panel skips it');
        }
        foreach (['label', 'description', 'warning'] as $property) {
            foreach ($this->namedOptionKeys(Cast::toString($field[$property] ?? ''), $optionKeys) as $named) {
                $problems[] = $key . ': its ' . $property . ' names the option key ' . $named;
            }
        }
        if ($type === 'checkbox' && ($field['section'] ?? null) !== 'mode') {
            $label = Cast::toString($field['label'] ?? '');
            $problem = $this->checkboxLabelProblem($label, in_array($key, $switchKeys, true));
            if ($problem !== null) {
                $problems[] = $key . ': the checkbox label "' . $label . '" ' . $problem;
            }
        }

        return $problems;
    }

    /**
     * The problems a field has with the default the task declares for it.
     *
     * A number field is coerced to an int unless it declares a fractional step, so a
     * fractional default with a whole step runs as an int. A field the panel skips keeps a
     * default, because the panel cannot ask for it.
     *
     * @param array<mixed> $field
     * @param array<mixed> $defaults
     * @return list<string>
     */
    private function defaultProblems(array $field, string $key, array $defaults): array
    {
        $problems = [];
        $default = $defaults[$key] ?? null;
        if (($field['type'] ?? null) === 'number' && is_float($default) && fmod($default, 1.0) !== 0.0) {
            // TaskHandler::coerceNumber() reads the step this way.
            $step = isset($field['step']) ? Cast::toFloat($field['step']) : 1.0;
            if (fmod($step, 1.0) === 0.0) {
                $problems[] = $key . ': defaults to ' . $default . ' but declares the whole step ' . $step . ', so every value is rounded to an int';
            }
        }
        if (($field['type'] ?? null) === 'date' && $default !== '' && !LaunchOptionSanitizer::isCalendarDate(Cast::toString($default))) {
            $problems[] = $key . ': is a date whose default is neither blank nor written YYYY-MM-DD';
        }
        if (($field['showInTaskPicker'] ?? true) === false && !array_key_exists($key, $defaults)) {
            $problems[] = $key . NameMark::fromStars(': the *Run Task* panel skips it, so it needs a default');
        }

        return $problems;
    }

    private function listsItsChoices(mixed $options): bool
    {
        if (!is_array($options) || $options === [] || !array_is_list($options)) {
            return false;
        }
        foreach ($options as $option) {
            $valid = is_string($option) || (is_array($option) && is_string($option['value'] ?? null) && is_string($option['label'] ?? null));
            if (!$valid) {
                return false;
            }
        }

        return true;
    }

    private function namesLanguages(string $key): bool
    {
        return str_contains($key, 'language') && !in_array($key, self::FOLDER_LISTS, true);
    }

    private function namesExtensions(string $key): bool
    {
        return str_ends_with($key, '_exts') || str_contains($key, 'extensions');
    }

    /**
     * The snake-case option keys a person-facing text names.
     *
     * @param list<string> $optionKeys
     * @return list<string>
     */
    private function namedOptionKeys(string $text, array $optionKeys): array
    {
        preg_match_all('/\b[a-z0-9]+(?:_[a-z0-9]+)+\b/', $text, $words);

        return array_values(array_unique(array_intersect($words[0], $optionKeys)));
    }

    /**
     * The keys of the run's target paths, `directories` and `files`. Run Task sets them from
     * the chosen folders, and a task option under one of them is read as paths to process.
     *
     * @return list<string>
     */
    private static function targetOptionKeys(): array
    {
        $keys = [];
        foreach ((new OptionSpecRegistry())->all() as $spec) {
            if ($spec->overrideKey !== null && $spec->type === OptionSpec::TYPE_PATH_REPEATABLE) {
                $keys[] = $spec->overrideKey;
            }
        }

        return $keys;
    }

    /**
     * Why a checkbox label is not a short verb phrase in title case, or null when it is. A
     * master switch, which other options depend on, may instead name the feature it turns on,
     * such as Subtitle Cleaning, so it needs no verb.
     */
    private function checkboxLabelProblem(string $label, bool $isSwitch = false): ?string
    {
        $words = explode(' ', $label);

        return match (true) {
            count($words) > 4 && !in_array($label, self::LONGER_LABELS, true) => 'has more than four words',
            !$isSwitch && !in_array($label, self::FEATURE_LABELS, true) && !in_array($words[0], self::CHECKBOX_VERBS, true) => 'does not start with a verb',
            !TitleCase::holds($label) => 'is not in title case, which reads ' . TitleCase::apply($label),
            default => null,
        };
    }
}

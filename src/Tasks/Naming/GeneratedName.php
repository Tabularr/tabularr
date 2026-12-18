<?php

declare(strict_types=1);

namespace App\Tasks\Naming;

use App\Core\Database\Migration\Steps\V348GeneratedNamesAndOptionVersions;

/**
 * A name Tabularr built from a task's label: the text before the label and the text after it,
 * with what made it. The label itself is not stored, so a renamed task gives its new label to
 * every such name without a schema step: {@see GeneratedNameSync} writes {@see draw()} into the
 * stored name when Tabularr starts.
 *
 * A preset is `Default - <label>`, `Schedule - <label> - <stamp>`, or `Preset - <label> - <stamp>`,
 * a seeded schedule is `<label>`, and a trigger is `<source>: <label>`, or `<label>` with no
 * source, numbered from 2 when another trigger holds the name. A name a person gave is none of
 * these, and nothing ever changes it.
 */
final readonly class GeneratedName
{
    /** The time a preset name ends with, as `gmdate('Ymd-His')` writes it. */
    private const string STAMP = '\d{8}-\d{6}';

    /** The number a trigger name ends with when another trigger held the name, from 2. */
    private const string NUMBER = '(?: [2-9]| [1-9][0-9]+)?';

    public function __construct(
        public GeneratedNameKind $kind,
        public string $prefix,
        public string $suffix,
    ) {}

    /** The name with this label, as it is shown and stored. */
    public function draw(string $label): string
    {
        return $this->prefix . $label . $this->suffix;
    }

    /**
     * The labels a task had, the current one first: `$current`, the label it had at schema 348, and
     * each label it had at a released version or before an earlier rename step. A settings file
     * from an earlier version holds names Tabularr made under any of them.
     *
     * @return list<string>
     */
    public static function labelsOf(string $taskKey, string $current): array
    {
        $labels = [$current, V348GeneratedNamesAndOptionVersions::LABELS[$taskKey] ?? '', ...V348GeneratedNamesAndOptionVersions::EARLIER_LABELS[$taskKey] ?? []];

        return array_values(array_unique(array_filter($labels, static fn(string $label): bool => $label !== '')));
    }

    /** The name of a preset saved with no name at `$time`, a Unix time. */
    public static function newPreset(int $time): self
    {
        return new self(GeneratedNameKind::Preset, GeneratedNameKind::Preset->presetPrefix(), ' - ' . gmdate('Ymd-His', $time));
    }

    /** The name of a schedule the scheduler seeds for a system task, which is the task's label. */
    public static function seededSchedule(): self
    {
        return new self(GeneratedNameKind::Task, '', '');
    }

    /**
     * The generated name a stored row holds, from its `name_kind`, `name_prefix`, and
     * `name_suffix`, or null for a name a person gave or a kind this version does not know.
     */
    public static function fromStored(mixed $kind, mixed $prefix, mixed $suffix): ?self
    {
        $known = is_string($kind) ? GeneratedNameKind::tryFrom($kind) : null;

        return $known === null ? null : new self($known, is_string($prefix) ? $prefix : '', is_string($suffix) ? $suffix : '');
    }

    /**
     * The preset name Tabularr made from `$label` that `$name` is, or null when a person gave it.
     *
     * @param list<string> $labels the labels the task had, the current one first
     */
    public static function ofPreset(string $name, array $labels): ?self
    {
        foreach ($labels as $label) {
            if ($label === '') {
                continue;
            }
            $quoted = preg_quote($label, '/');
            if ($name === GeneratedNameKind::Default->presetPrefix() . $label) {
                return new self(GeneratedNameKind::Default, GeneratedNameKind::Default->presetPrefix(), '');
            }
            foreach ([GeneratedNameKind::Schedule, GeneratedNameKind::Preset] as $kind) {
                if (preg_match('/^' . preg_quote($kind->presetPrefix(), '/') . $quoted . '( - ' . self::STAMP . ')$/', $name, $match) === 1) {
                    return new self($kind, $kind->presetPrefix(), $match[1]);
                }
            }
        }

        return null;
    }

    /**
     * The trigger name the trigger wizard offers that `$name` is, or null when a person gave it.
     * The wizard names a trigger `<source>: <label>`, or `<label>` for a source it has no name
     * for, and numbers it from 2 when another trigger holds the name.
     *
     * @param list<string> $sourceLabels the names the wizard gives the trigger's source, empty
     *        when it gives none
     * @param list<string> $labels the labels the task had, the current one first
     */
    public static function ofTrigger(string $name, array $sourceLabels, array $labels): ?self
    {
        $name = trim($name);
        foreach ($labels as $label) {
            if ($label === '') {
                continue;
            }
            foreach ($sourceLabels === [] ? [''] : $sourceLabels as $source) {
                $prefix = $source === '' ? '' : $source . ': ';
                if (preg_match('/^' . preg_quote($prefix . $label, '/') . '(' . self::NUMBER . ')$/', $name, $match) === 1) {
                    return new self(GeneratedNameKind::Trigger, $prefix, $match[1]);
                }
            }
        }

        return null;
    }
}

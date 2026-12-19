<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Core\Utils\Cast;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\MasterOptions;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Jobs\TaskJob;
use WeakMap;

/**
 * Reads a saved set of task options as this version names them, through what each option
 * declares it was before ({@see TaskOptionHistory}). Every place that loads options a person or
 * a run saved reads them here: a preset, a schedule, a trigger's run, a run, the presets a run
 * kept, the defaults a run recorded, a settings file, and a preset string.
 *
 * {@see forRun()} reads a saved set that will run: a preset, a schedule, a trigger, or a run that
 * has not started. It applies the earlier names and values, and every default that changed after
 * the version the set was saved in. {@see asRan()} reads a run that started or finished, which
 * keeps the values it ran with, so only the earlier names and values apply.
 *
 * Every writer stores the options as this reading gives them, with {@see TaskOptionHistory::VERSION},
 * so an earlier name is only ever read, never written.
 */
final class SavedTaskOptions
{
    /** A stored value that a switch read as off, lowercased and trimmed, as schema step 343 read one. */
    private const array OFF = ['0', 'false', 'off', 'no', ''];

    /**
     * The master options that declare what they were before, which are code and never change
     * while the process runs.
     *
     * @var list<array<string, mixed>>|null
     */
    private static ?array $masterFields = null;

    /**
     * The fields of each task that declare what they were before, kept while its definition is.
     *
     * @var WeakMap<TaskDefinition, list<array<string, mixed>>>|null
     */
    private static ?WeakMap $taskFields = null;

    /**
     * A saved set of options that will run, saved in options version `$version`. A schedule or
     * trigger that runs presets passes `$alone` false, because its presets hold the options it
     * leaves out, so a default it kept is read from each preset rather than from it.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public static function forRun(?TaskDefinition $definition, array $options, int $version, bool $alone = true): array
    {
        return self::read($definition, $options, $version, $alone);
    }

    /**
     * A run that started or finished, with the values it ran with under the names they have now.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public static function asRan(?TaskDefinition $definition, array $options): array
    {
        return self::read($definition, $options, null, false);
    }

    /**
     * A run with its options read as {@see forRun()} reads them while it waits in the queue with
     * the version it was saved in, and as {@see asRan()} reads them once it started or when the
     * query did not read its version.
     */
    public static function job(TaskJob $job, TaskRegistry $registry): TaskJob
    {
        if ($job->options === []) {
            return $job;
        }
        $definition = $registry->get($job->taskKey);
        $options = $job->status === JobLifecycle::Queued->value && $job->optionsVersion !== null
            ? self::forRun($definition, $job->options, $job->optionsVersion)
            : self::asRan($definition, $job->options);

        return $options === $job->options ? $job : $job->withOptions($options);
    }

    /**
     * The defaults a run recorded, `{key: {value, source}}`, under the names they have now.
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    public static function recordedDefaults(?TaskDefinition $definition, array $settings): array
    {
        foreach (self::fields($definition) as $field) {
            $key = Cast::toString($field['key'] ?? '');
            foreach (self::earlierKeys($field) as $earlier => $reading) {
                if (!array_key_exists($earlier, $settings)) {
                    continue;
                }
                $recorded = $settings[$earlier];
                unset($settings[$earlier]);
                if (array_key_exists($key, $settings) || !is_array($recorded) || !array_key_exists('value', $recorded)) {
                    continue;
                }
                $value = self::earlierValue($recorded['value'], $reading);
                if ($value !== null) {
                    $recorded['value'] = $value;
                    $settings[$key] = $recorded;
                }
            }
            if (is_array($settings[$key] ?? null) && array_key_exists('value', $settings[$key])) {
                $settings[$key]['value'] = self::renamedValue($settings[$key]['value'], $field);
            }
        }

        return $settings;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private static function read(?TaskDefinition $definition, array $options, ?int $version, bool $alone): array
    {
        if ($options === [] && ($version === null || !$alone)) {
            return $options;
        }
        foreach (self::fields($definition) as $field) {
            $key = Cast::toString($field['key'] ?? '');
            if ($key === '') {
                continue;
            }
            foreach (self::earlierKeys($field) as $earlier => $reading) {
                if (!array_key_exists($earlier, $options)) {
                    continue;
                }
                $stored = $options[$earlier];
                unset($options[$earlier]);
                if (array_key_exists($key, $options)) {
                    continue;
                }
                $value = self::earlierValue($stored, $reading);
                if ($value !== null) {
                    $options[$key] = $value;
                }
            }
            if (array_key_exists($key, $options)) {
                $options[$key] = self::renamedValue($options[$key], $field);
            }
            if ($version !== null) {
                $options = self::withChangedDefaults($options, $key, $field, $version, $alone);
            }
        }

        return $options;
    }

    /**
     * The options with each default `$key` changed after `$version`, oldest first: a saved run
     * that follows the change drops the old default it holds, and one that keeps the old default
     * takes it where it leaves the option out.
     *
     * @param array<string, mixed> $options
     * @param array<string, mixed> $field
     * @return array<string, mixed>
     */
    private static function withChangedDefaults(array $options, string $key, array $field, int $version, bool $alone): array
    {
        $changes = is_array($field['earlier_defaults'] ?? null) ? $field['earlier_defaults'] : [];
        usort($changes, static fn(mixed $a, mixed $b): int => Cast::toInt(is_array($a) ? $a['version'] ?? 0 : 0) <=> Cast::toInt(is_array($b) ? $b['version'] ?? 0 : 0));
        foreach ($changes as $change) {
            if (!is_array($change) || $version >= Cast::toInt($change['version'] ?? 0)) {
                continue;
            }
            $old = $change['value'] ?? null;
            $saved = Cast::toString($change['saved'] ?? '');
            if ($saved === TaskOptionHistory::KEEP && $alone && !array_key_exists($key, $options)) {
                $options[$key] = $old;
            } elseif ($saved === TaskOptionHistory::FOLLOW && array_key_exists($key, $options) && self::same($options[$key], $old)) {
                unset($options[$key]);
            }
        }

        return $options;
    }

    /**
     * The fields of the task that declare what they were before: the task's own and the master
     * options, because a stored set may hold a master option the task hides now, each master
     * option with the defaults the task had for it. Most fields declare nothing, so the list is
     * short, and it is kept per definition.
     *
     * @return list<array<string, mixed>>
     */
    private static function fields(?TaskDefinition $definition): array
    {
        self::$masterFields ??= self::withHistory(MasterOptions::SCHEMA);
        if ($definition === null) {
            return self::$masterFields;
        }
        self::$taskFields ??= new WeakMap();

        return self::$taskFields[$definition] ??= [...self::withHistory($definition->getDeclaredOptionsSchema()), ...self::withHistory($definition->getDeclaredMasterOptionsSchema())];
    }

    /**
     * @param array<int|string, mixed> $schema
     * @return list<array<string, mixed>>
     */
    private static function withHistory(array $schema): array
    {
        $fields = [];
        foreach ($schema as $field) {
            if (is_array($field) && is_string($field['key'] ?? null)
                && (isset($field['earlier_keys']) || isset($field['earlier_values']) || isset($field['earlier_defaults']))) {
                $fields[] = Cast::toStringKeyedArray($field);
            }
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $field
     * @return array<string, mixed>
     */
    private static function earlierKeys(array $field): array
    {
        return is_array($field['earlier_keys'] ?? null) ? Cast::toStringKeyedArray($field['earlier_keys']) : [];
    }

    /** The value a value stored under an earlier name reads as, or null when none carries over. */
    private static function earlierValue(mixed $stored, mixed $reading): mixed
    {
        if ($reading === TaskOptionHistory::SAME) {
            return $stored;
        }
        if (!is_array($reading) || !(is_bool($stored) || is_int($stored) || is_float($stored) || is_string($stored))) {
            return null;
        }
        $off = is_bool($stored) ? !$stored : in_array(strtolower(trim(Cast::toString($stored))), self::OFF, true);

        return $reading[$off ? 'off' : 'on'] ?? null;
    }

    /**
     * The value under the name it has now, where the option declares an earlier value, and each
     * item of a list the same way.
     *
     * @param array<string, mixed> $field
     */
    private static function renamedValue(mixed $value, array $field): mixed
    {
        $renamed = is_array($field['earlier_values'] ?? null) ? $field['earlier_values'] : [];
        if ($renamed === []) {
            return $value;
        }
        if (is_array($value)) {
            return array_map(static fn(mixed $item): mixed => is_string($item) && array_key_exists($item, $renamed) ? $renamed[$item] : $item, $value);
        }

        return is_string($value) && array_key_exists($value, $renamed) ? $renamed[$value] : $value;
    }

    /**
     * Whether a saved value is an old default: a list with the same items in any order and in any
     * capitals, a switch read the same way, or the same number or text.
     */
    private static function same(mixed $saved, mixed $old): bool
    {
        if (is_array($old)) {
            if (!is_array($saved)) {
                return false;
            }
            $items = static function (array $list): array {
                $lowered = array_map(static fn(mixed $item): string => strtolower(trim(Cast::toString($item))), array_values($list));
                sort($lowered);

                return $lowered;
            };

            return $items($saved) === $items($old);
        }
        if (is_bool($old)) {
            return Cast::toBool($saved) === $old;
        }
        if (is_int($old) || is_float($old)) {
            return is_numeric($saved) && (float) $saved === (float) $old;
        }

        return is_scalar($saved) && strtolower(trim(Cast::toString($saved))) === strtolower(trim(Cast::toString($old)));
    }
}

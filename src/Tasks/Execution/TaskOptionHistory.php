<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

/**
 * The words an option's declaration uses for what it was before, and the version of the options
 * every saved set of them records.
 *
 * An option declares, beside its `key`:
 *
 * - `earlier_keys`, each name it was stored under before, with how a value stored there reads
 *   now: {@see SAME} when it is the same value, {@see NONE} when no value carries over, or
 *   `['on' => <value>, 'off' => <value>]` when a switch became a choice. An option that went
 *   away is declared with NONE on an option that stays, so a saved set is read without it.
 * - `earlier_values`, each value it no longer takes, with the value it reads as now.
 * - `earlier_defaults`, each default it had, as `['version' => <n>, 'value' => <old default>,
 *   'saved' => FOLLOW or KEEP]`, where `version` is the first {@see VERSION} with the new default.
 *   A task that changed its own default of a master option declares it on the task, in
 *   `sharedOptionEarlierDefaults`, because the master option kept its default.
 *
 * {@see SavedTaskOptions} reads every saved set of options through them when it is loaded, so a
 * rename or a changed default needs no schema step. An earlier name is never used for an option
 * again, which `TaskOptionHistoryTest` holds.
 */
final class TaskOptionHistory
{
    /**
     * The version of the options every writer records with a saved set of them in
     * `options_version`. A changed default takes the next number, declares it as its `version`,
     * and raises this constant to it, so every set saved before the change reads as older.
     */
    public const int VERSION = 5;

    /** An earlier name whose value is the option's value as it is. */
    public const string SAME = 'same';

    /** An earlier name whose value no longer means anything, so the option takes its default. */
    public const string NONE = 'none';

    /**
     * A changed default that saved runs follow: a saved set from before the change that holds the
     * old default holds it because the Run Task panel saves every value it shows, so nobody chose
     * it, and the option takes its default now.
     */
    public const string FOLLOW = 'follow';

    /**
     * A changed default that saved runs keep: a saved set from before the change that leaves the
     * option out ran with the old default, and goes on doing so.
     */
    public const string KEEP = 'keep';

    /** The keys of a field that say what it was before, which only {@see SavedTaskOptions} reads. */
    private const array KEYS = ['earlier_keys', 'earlier_values', 'earlier_defaults'];

    /**
     * The fields as the Run Task panel, the API, and every other reader of a schema take them,
     * without what each was before.
     *
     * @template TKey of array-key
     * @template TField
     * @param array<TKey, TField> $fields
     * @return array<TKey, TField>
     */
    public static function shown(array $fields): array
    {
        return array_map(static function (mixed $field): mixed {
            if (!is_array($field)) {
                return $field;
            }
            foreach (self::KEYS as $key) {
                unset($field[$key]);
            }

            return $field;
        }, $fields);
    }
}

<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * v323 to v324: seven tasks do only what their names say by default, so each saved run of them
 * keeps the extra work it did before.
 *
 * Check Actual Subtitle Language copies no flagged track to the trash, Convert Embedded ASS to
 * SRT and Convert Embedded VTT to SRT clean nothing, Fix Embedded Subtitles and Fix Subtitle
 * Files neither clean nor remove advertisements, Remove Words from Track Titles leaves the
 * file's own title, and Replace Special Characters in Filenames keeps accented letters, unless
 * a run turns that option on. A run reads an option it does not hold from the task's default,
 * so a preset, a schedule, or a trigger saved before took the old default, which was on.
 *
 * A preset of such a task that leaves one of those options out takes it on, and so does every
 * stored run and the preset it kept, because a run still waiting runs with them, and Retry and
 * Run for Real launch a new run from the options of one that finished. A preset saved in the Run
 * Task panel holds every option, so it keeps the value it holds. A trigger holds no options, and
 * saving a schedule clears its own, so a schedule or trigger of such a task with no preset gets a
 * preset of the task that holds the options on, as schema step 200 gave one.
 *
 * One transaction covers it all, so a failure changes nothing, and a second run finds every
 * option held and every schedule and trigger with a preset, and changes nothing.
 */
final class V324TaskDefaultsMatchTheirNames implements MigrationStep
{
    /**
     * Each task's key, with the options that were on by default before this version.
     *
     * @var array<string, array<string, true>>
     */
    public const array OLD_DEFAULTS = [
        // Check Actual Subtitle Language
        '1a61c5be' => ['backup_to_trash' => true],
        // Convert Embedded ASS to SRT
        '5ae46524' => ['clean_subtitle_text' => true],
        // Convert Embedded VTT to SRT
        '4f522198' => ['clean_subtitle_text' => true],
        // Fix Subtitle Files
        'dca621c0' => ['clean_first' => true, 'remove_advertisements' => true],
        // Fix Embedded Subtitles
        '2b024fe0' => ['clean_first' => true, 'remove_advertisements' => true],
        // Remove Words from Track Titles
        '247a092a' => ['clean_container_title' => true],
        // Replace Special Characters in Filenames
        'd40f1014' => ['transliterate_accents' => true],
    ];

    /** The name of the preset a schedule or trigger of each task gets when it has none, after the options it turns on. */
    public const array PRESET_NAMES = [
        '1a61c5be' => 'Copy Flagged to Trash',
        '5ae46524' => 'Clean Subtitles After Conversion',
        '4f522198' => 'Clean Subtitles After Conversion',
        'dca621c0' => 'Subtitle Cleaning and Advertisements',
        '2b024fe0' => 'Subtitle Cleaning and Advertisements',
        '247a092a' => 'Clean Container Title',
        'd40f1014' => 'Replace Accented Letters',
    ];

    /** What a preset the step makes says after the options it turns on, which its name names. */
    private const string PRESET_DESCRIPTION_END = 'by default in earlier versions of Tabularr. The schedules and triggers of this task that had no preset use this preset, so they keep doing what they did.';

    /** What names presets: its table, the table of its presets, that table's key, and its rows a person made. */
    private const array PRESET_HOLDERS = [
        ['triggers', 'trigger_task_presets', 'trigger_id', '1'],
        ['schedules', 'schedule_task_presets', 'schedule_id', "kind = 'user'"],
    ];

    /**
     * Each table that stores a task's options in `options_json`, which a later run reads: every
     * preset, every run, and the preset each run kept. A run that waits runs with them, a run the
     * queue claimed before its worker started is queued again after the restart, and Retry and
     * Run for Real launch a new run from the options of a run that started or finished. Such a
     * run ran with the old default, so holding it records what the run did.
     */
    private const array OPTION_TABLES = ['task_presets', 'jobs', 'job_preset_snapshots'];

    /**
     * A task's options from a file written before this version, with each old default the file
     * leaves out, as the step puts them into a stored preset. An import of a settings file or of
     * a preset JSON string calls it, so an older file runs as the presets it was made of do.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public static function options(string $taskKey, array $options): array
    {
        return $options + (self::OLD_DEFAULTS[$taskKey] ?? []);
    }

    /**
     * The description of the preset the step gives a task's schedules and triggers: the options it
     * turns on, by the name the preset starts from, and why it is there.
     */
    public static function presetDescription(string $taskKey): string
    {
        $several = count(self::OLD_DEFAULTS[$taskKey] ?? []) > 1;

        return (self::PRESET_NAMES[$taskKey] ?? '') . ($several ? ' are on, as they were ' : ' is on, as it was ') . self::PRESET_DESCRIPTION_END;
    }

    public function targetVersion(): int
    {
        return 324;
    }

    public function describe(): string
    {
        return 'Keeping the extra work of saved runs of the tasks that now do only what their names say';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $runner = new SqliteStatementRunner($db, $logger);
        foreach ([
            fn(): Result => $this->givePresets($runner, $ddl),
            fn(): Result => $this->holdTheOldDefaults($runner, $ddl),
        ] as $part) {
            $done = $part();
            if ($done->isFailure()) {
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not keep the old defaults of saved runs: ' . $done->getMessage())->withCategory($category);
            }
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory($category);
        }

        return Result::success('Saved runs of the tasks that now do only what their names say keep the extra work they did.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * Gives each schedule and trigger of the tasks with no preset a preset that holds the old
     * defaults, one preset per task shared by all of them.
     *
     * @return Result<mixed>
     */
    private function givePresets(SqliteStatementRunner $runner, SchemaDdlOperations $ddl): Result
    {
        if (!$ddl->columnExists('task_presets', 'uid')) {
            return self::nothingToDo();
        }
        $holders = array_filter(self::PRESET_HOLDERS, static fn(array $holder): bool => $ddl->columnExists($holder[0], 'task_key') && $ddl->columnExists($holder[1], 'preset_id'));
        foreach (self::PRESET_NAMES as $task => $name) {
            $without = [];
            foreach ($holders as [$table, $links, $key, $users]) {
                $found = $runner->exists(
                    /* sql-identifier: every interpolated value comes from PRESET_HOLDERS */
                    "SELECT 1 FROM {$table} WHERE task_key = :task AND {$users} AND id NOT IN (SELECT {$key} FROM {$links})",
                    [':task' => [$task, SQLITE3_TEXT]],
                    'Look for a schedule or trigger with no preset',
                    LogCategory::forClass(self::class),
                );
                if ($found->isFailure()) {
                    return $found;
                }
                if ($found->getValue() === true) {
                    $without[] = [$table, $links, $key, $users];
                }
            }
            if ($without === []) {
                continue;
            }
            $free = $this->freePresetName($runner, $task, $name);
            if ($free->isFailure()) {
                return $free;
            }
            $name = Cast::toString($free->getValue());
            $made = $this->write($runner, 'INSERT INTO task_presets (preset_name, task_key, description, options_json, uid)
                VALUES (:name, :task, :description, :options, lower(hex(randomblob(16))))', [
                ':name'        => [$name, SQLITE3_TEXT],
                ':task'        => [$task, SQLITE3_TEXT],
                ':description' => [self::presetDescription($task), SQLITE3_TEXT],
                ':options'     => [Json::encodeStored(self::OLD_DEFAULTS[$task]) ?? '{}', SQLITE3_TEXT],
            ]);
            if ($made->isFailure()) {
                return $made;
            }
            foreach ($without as [$table, $links, $key, $users]) {
                /* sql-identifier: every interpolated value comes from PRESET_HOLDERS */
                $linked = $this->write($runner, "INSERT INTO {$links} ({$key}, position, preset_id)
                    SELECT id, 0, (SELECT max(id) FROM task_presets WHERE task_key = :task AND preset_name = :name)
                      FROM {$table}
                     WHERE task_key = :task AND {$users} AND id NOT IN (SELECT {$key} FROM {$links})", [
                    ':name' => [$name, SQLITE3_TEXT],
                    ':task' => [$task, SQLITE3_TEXT],
                ]);
                if ($linked->isFailure()) {
                    return $linked;
                }
            }
        }

        return self::nothingToDo();
    }

    /**
     * Puts each old default into every stored preset and run of its task that leaves it out. A row
     * that is not a JSON object, apart from an empty list, is one the step cannot read, and it
     * stays as it is.
     *
     * @return Result<mixed>
     */
    private function holdTheOldDefaults(SqliteStatementRunner $runner, SchemaDdlOperations $ddl): Result
    {
        foreach (self::OPTION_TABLES as $table) {
            if (!$ddl->columnExists($table, 'options_json') || !$ddl->columnExists($table, 'task_key')) {
                continue;
            }
            $stored = "CASE WHEN options_json = '[]' THEN '{}' ELSE options_json END";
            foreach (self::OLD_DEFAULTS as $task => $defaults) {
                foreach (array_keys($defaults) as $option) {
                    /* sql-identifier: $table, $stored and $option come from this class's constants */
                    $held = $this->write($runner, "UPDATE {$table}
                          SET options_json = json_set({$stored}, '$.{$option}', json('true'))
                        WHERE task_key = :task
                          AND json_valid({$stored})
                          AND json_type({$stored}) = 'object'
                          AND json_type({$stored}, '$.{$option}') IS NULL", [':task' => [$task, SQLITE3_TEXT]]);
                    if ($held->isFailure()) {
                        return $held;
                    }
                }
            }
        }

        return self::nothingToDo();
    }

    /**
     * The name, or the name with the first number after it that no preset of the task holds.
     *
     * @return Result<string>
     */
    private function freePresetName(SqliteStatementRunner $runner, string $task, string $name): Result
    {
        for ($number = 1; ; $number++) {
            $candidate = $number === 1 ? $name : $name . ' (' . $number . ')';
            $taken = $runner->exists(
                'SELECT 1 FROM task_presets WHERE task_key = :task AND preset_name = :name COLLATE NOCASE',
                [':task' => [$task, SQLITE3_TEXT], ':name' => [$candidate, SQLITE3_TEXT]],
                'Look up a preset name',
                LogCategory::forClass(self::class),
            );
            if ($taken->isFailure()) {
                return $taken;
            }
            if ($taken->getValue() !== true) {
                return Result::successWithString($candidate)->withCategory(LogCategory::forClass(self::class));
            }
        }
    }

    /**
     * @param array<string, array{mixed, int}> $params
     * @return Result<mixed>
     */
    private function write(SqliteStatementRunner $runner, string $sql, array $params = []): Result
    {
        return $runner->execute($sql, $params, 'Keep the old default of a saved run', LogCategory::forClass(self::class));
    }

    /** @return Result<null> */
    private static function nothingToDo(): Result
    {
        return Result::success('Done.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}

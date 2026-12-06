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
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * v301 to v302: Shorten Long Filenames is Shorten Long Paths for Windows, keeps the fewest
 * characters of a title rather than the fewest words, can shorten the title folder, and keeps
 * what it shortened.
 *
 * What Tabularr named after the task's former label takes the new one, as V254TaskCatalogNames
 * did for the tasks renamed then: a system schedule named after the task, a preset named
 * `Default - <label>` or `Schedule - <label> - <stamp>`, and a trigger named `<source>: <label>`,
 * numbered from 2 when the name was taken. A preset whose new name its task already has keeps its
 * own, and a name someone gave is kept.
 *
 * The two options that counted words, `fewest_title_words` and `fewest_show_title_words`, are
 * removed from every preset, schedule, run, preset a run kept, and default a run recorded of the
 * task, so each takes the default of the options that count characters. A count of words is no
 * count of characters, so no value carries over.
 *
 * `media_title_folder_choices.reason` says why a folder name is kept on purpose, and is empty for
 * a name the user kept in Find Renamed Title Folders. `media_file_shortened_names` holds the path
 * of each file the task gave a shorter name, which Rename Files in Media Manager skips.
 *
 * One transaction covers it all, so a failure changes nothing, and a second run finds the column,
 * the table, and the names in place and changes nothing.
 */
final class V302ShortenLongPaths implements MigrationStep
{
    /** The task's key, which it keeps. */
    public const string TASK_KEY = '180674e4';

    /** @var array<string, array{0: string, 1: string}> The renamed task's key to its label before and after this version. */
    public const array LABELS = [
        self::TASK_KEY => ['Shorten Long Filenames', 'Shorten Long Paths for Windows'],
    ];

    /** The options that counted words, which no version reads any more. */
    public const array WORD_OPTIONS = ['fewest_title_words', 'fewest_show_title_words'];

    /** The reason column, copied from CurrentSchema::FOLDER_CHOICE_REASON when the step shipped. */
    private const string REASON_COLUMN = "TEXT NOT NULL DEFAULT ''";

    /** The table, copied from CurrentSchema::mediaFileShortenedNamesDdl() when the step shipped. */
    private const string SHORTENED_NAMES = 'CREATE TABLE IF NOT EXISTS media_file_shortened_names (
    file_path      TEXT PRIMARY KEY,
    shortened_from TEXT NOT NULL,
    shortened_at   TEXT NOT NULL
)';

    /** The tables that store a task key with its options in `options_json`. */
    private const array OPTION_TABLES = ['task_presets', 'schedules', 'jobs', 'job_preset_snapshots'];

    public function targetVersion(): int
    {
        return 302;
    }

    public function describe(): string
    {
        return 'Naming what Tabularr stored after Shorten Long Paths for Windows, and keeping the names it shortens';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $made = $ddl->addColumnIfMissing('media_title_folder_choices', 'reason', self::REASON_COLUMN)
            && $db->exec(self::SHORTENED_NAMES) !== false;
        if (!$made) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not add the record of shortened names: ' . $error)->withCategory($category);
        }
        foreach ([fn(): Result => $this->rename($db, $ddl, $logger),fn(): Result => $this->dropWordOptions($db, $ddl, $logger)] as $part) {
            $done = $part();
            if ($done->isFailure()) {
                $db->exec('ROLLBACK');

                return $done;
            }
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory($category);
        }

        return Result::success('The names Tabularr stored follow Shorten Long Paths for Windows.', LogLevel::Debug)->withCategory($category);
    }

    /** The name a preset the app named takes, or null when the app did not name it. */
    public static function presetName(string $taskKey, string $name): ?string
    {
        [$old, $new] = self::LABELS[$taskKey] ?? ['', ''];
        if ($old === '') {
            return null;
        }
        if ($name === 'Default - ' . $old) {
            return 'Default - ' . $new;
        }
        if (preg_match('/^Schedule - ' . preg_quote($old, '/') . '( - \d{8}-\d{6})$/', $name, $match) === 1) {
            return 'Schedule - ' . $new . $match[1];
        }

        return null;
    }

    /**
     * A run's options of the task without the options that counted words, which a settings file
     * or a preset file written before this version may still hold.
     *
     * @param array<array-key, mixed> $options
     * @return array<array-key, mixed>
     */
    public static function options(string $taskKey, array $options): array
    {
        if ($taskKey !== self::TASK_KEY) {
            return $options;
        }
        foreach (self::WORD_OPTIONS as $key) {
            unset($options[$key]);
        }

        return $options;
    }

    /** @return Result<null> */
    private function rename(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $runner = new SqliteStatementRunner($db, $logger);
        $category = LogCategory::forClass(self::class);
        foreach (self::LABELS as $key => [$old, $new]) {
            $bindings = [':key' => [$key, SQLITE3_TEXT], ':old' => [$old, SQLITE3_TEXT], ':new' => [$new, SQLITE3_TEXT]];
            if ($ddl->columnExists('schedules', 'system_key')) {
                $done = $runner->execute("UPDATE schedules SET schedule_name = :new WHERE kind = 'system' AND task_key = :key AND schedule_name = :old", $bindings, 'Name the system schedule', $category);
                if ($done->isFailure()) {
                    return $done;
                }
            }
            if ($ddl->columnExists('triggers', 'task_key')) {
                // A trigger the trigger wizard made is named `<source>: <label>`, numbered from 2 when the name is taken.
                $done = $runner->execute("UPDATE triggers SET name = substr(name, 1, instr(name, ': ' || :old) + 1) || :new || substr(name, instr(name, ': ' || :old) + 2 + length(:old))
                    WHERE task_key = :key AND instr(name, ': ' || :old) > 1
                      AND (substr(name, instr(name, ': ' || :old) + 2 + length(:old)) = '' OR substr(name, instr(name, ': ' || :old) + 2 + length(:old)) GLOB ' [2-9]' OR substr(name, instr(name, ': ' || :old) + 2 + length(:old)) GLOB ' [1-9][0-9]*' AND substr(name, instr(name, ': ' || :old) + 3 + length(:old)) NOT GLOB '*[^0-9]*')", $bindings, 'Name the triggers', $category);
                if ($done->isFailure()) {
                    return $done;
                }
            }
        }
        if (!$ddl->columnExists('task_presets', 'task_key')) {
            return Result::success('There are no task presets.', LogLevel::Debug)->withCategory($category);
        }
        $presets = $runner->fetchAll('SELECT id, task_key, preset_name FROM task_presets ORDER BY id', [], 'Read the task presets', $category);
        if ($presets->isFailure()) {
            return $presets;
        }
        $names = [];
        foreach ($presets->getValue() as $row) {
            $names[RowCast::string($row['task_key'] ?? null) . "\n" . mb_strtolower(RowCast::string($row['preset_name'] ?? null))] = true;
        }
        foreach ($presets->getValue() as $row) {
            $key = RowCast::string($row['task_key'] ?? null);
            $name = self::presetName($key, RowCast::string($row['preset_name'] ?? null));
            if ($name === null || isset($names[$key . "\n" . mb_strtolower($name)])) {
                continue;
            }
            $names[$key . "\n" . mb_strtolower($name)] = true;
            $done = $runner->execute('UPDATE task_presets SET preset_name = :name WHERE id = :id', [
                ':name' => [$name, SQLITE3_TEXT],
                ':id'   => [RowCast::int($row['id'] ?? null), SQLITE3_INTEGER],
            ], 'Name the preset', $category);
            if ($done->isFailure()) {
                return $done;
            }
        }

        return Result::success('The names Tabularr stored follow the label.', LogLevel::Debug)->withCategory($category);
    }

    /** @return Result<null> */
    private function dropWordOptions(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $runner = new SqliteStatementRunner($db, $logger);
        $category = LogCategory::forClass(self::class);
        $holds = "(options_json LIKE '%\"fewest_title_words\"%' OR options_json LIKE '%\"fewest_show_title_words\"%')";
        foreach (self::OPTION_TABLES as $table) {
            if (!$ddl->columnExists($table, 'options_json') || !$ddl->columnExists($table, 'task_key')) {
                continue;
            }
            /* sql-identifier: $table comes from OPTION_TABLES */
            $done = $this->rewrite($runner, "SELECT rowid AS row_id, options_json AS stored FROM {$table} WHERE task_key = :key AND {$holds}", "UPDATE {$table} SET options_json = :stored WHERE rowid = :id");
            if ($done->isFailure()) {
                return $done;
            }
        }
        if ($ddl->columnExists('job_settings', 'settings_json') && $ddl->columnExists('jobs', 'task_key')) {
            $done = $this->rewrite(
                $runner,
                "SELECT s.job_id AS row_id, s.settings_json AS stored FROM job_settings s JOIN jobs j ON j.id = s.job_id
                  WHERE j.task_key = :key AND (s.settings_json LIKE '%\"fewest_title_words\"%' OR s.settings_json LIKE '%\"fewest_show_title_words\"%')",
                'UPDATE job_settings SET settings_json = :stored WHERE job_id = :id',
            );
            if ($done->isFailure()) {
                return $done;
            }
        }

        return Result::success('Removed the options that counted words.', LogLevel::Debug)->withCategory($category);
    }

    /** @return Result<null> */
    private function rewrite(SqliteStatementRunner $runner, string $select, string $update): Result
    {
        $category = LogCategory::forClass(self::class);
        $rows = $runner->fetchAll($select, [':key' => [self::TASK_KEY, SQLITE3_TEXT]], 'Read the stored options of the task', $category);
        if ($rows->isFailure()) {
            return $rows;
        }
        foreach ($rows->getValue() as $row) {
            $stored = RowCast::string($row['stored'] ?? null);
            $decoded = Json::decodeStored($stored, $error);
            if ($error !== null || !is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
                continue;
            }
            $next = self::options(self::TASK_KEY, $decoded);
            // A row the step leaves as it was keeps its own bytes, as a person may have written them by hand.
            $encoded = $next === $decoded ? null : ($next === [] ? '{}' : Json::encodeStored($next));
            if ($encoded === null || $encoded === $stored) {
                continue;
            }
            $saved = $runner->execute($update, [':stored' => [$encoded, SQLITE3_TEXT], ':id' => [RowCast::int($row['row_id'] ?? null), SQLITE3_INTEGER]], 'Store the options without the word counts', $category);
            if ($saved->isFailure()) {
                return $saved;
            }
        }

        return Result::success('Rewrote the stored options.', LogLevel::Debug)->withCategory($category);
    }
}

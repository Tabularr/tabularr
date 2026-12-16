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

/**
 * v336 to v337: saved runs of fifteen tasks keep writing their log file.
 *
 * Write to Log File was off by default in these tasks and did nothing, because the program that
 * runs a task wrote the log file whatever the option said. The option decides from this version
 * on, and it starts on in these tasks too. The Run Task panel saves every option, so a preset of
 * one of them holds the old default, off, which nobody chose for what it does now.
 *
 * Each stored preset, schedule, and run of such a task that holds the option as off takes it on,
 * and so does the default a run recorded. The finished runs are included, because Retry and Run
 * for Real launch a new run with their options, and each of them did write its log file. Every
 * other task keeps its value, because off is what a person chose there.
 *
 * One transaction covers it all, and a second run finds nothing to change.
 */
final class V337SavedRunsWriteTheirLogFile implements MigrationStep
{
    private const string OPTION = 'write_log_file';

    /** The key of each task whose default was off before this version, with the task's name. */
    public const array TASKS = [
        'fb40e011' => 'Find Abnormal Episode Bitrate',
        'b7aeb8e3' => 'Find Abnormal Episode Duration',
        '3c52d11c' => 'Find Abnormal Episode Size',
        '3fbf06e9' => 'Find Audio Start Offsets',
        'e6079b05' => 'Find Mixed Audio Language',
        '7d7227cb' => 'Find Mixed Release Groups',
        '5b39c7e4' => 'Find Mixed Resolution',
        'c3c0d7e8' => 'Find Mixed Streaming Platforms',
        '4ae5171c' => 'Find Mixed Video Quality',
        'ced1521b' => 'Find Tracks Longer Than Video',
        '15b5854f' => 'Find Untracked Episode Files',
        '2e9d5a3e' => 'Find Video Start Offsets',
        'f87fd7d4' => 'Check Browser Stream Skips',
        'f85b4440' => 'Check Keyframe Gaps',
        'cdcdeb71' => 'Find Renamed Title Folders',
    ];

    /** The tables that store a task key with its options in `options_json`. */
    private const array OPTION_TABLES = ['task_presets', 'schedules', 'jobs', 'job_preset_snapshots'];

    /**
     * A task's options from a file written before this version, with the old default read as the
     * step reads a stored one. An import of a settings file or of a preset JSON string calls it.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public static function options(string $taskKey, array $options): array
    {
        if (isset(self::TASKS[$taskKey]) && array_key_exists(self::OPTION, $options) && !Cast::toBool($options[self::OPTION], true)) {
            $options[self::OPTION] = true;
        }

        return $options;
    }

    public function targetVersion(): int
    {
        return 337;
    }

    public function describe(): string
    {
        return 'Keeping the log files of saved runs of the tasks that report on files';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $runner = new SqliteStatementRunner($db, $logger);
        $statements = [];
        foreach (self::OPTION_TABLES as $table) {
            if ($ddl->columnExists($table, 'options_json') && $ddl->columnExists($table, 'task_key')) {
                $statements[] = self::turnOn($table, 'options_json', '$.' . self::OPTION, 'task_key = :task');
            }
        }
        if ($ddl->columnExists('job_settings', 'settings_json')) {
            $statements[] = self::turnOn('job_settings', 'settings_json', '$.' . self::OPTION . '.value', 'job_id IN (SELECT id FROM jobs WHERE task_key = :task)');
        }
        foreach ($statements as $sql) {
            foreach (array_keys(self::TASKS) as $task) {
                $done = $runner->execute($sql, [':task' => [(string) $task, SQLITE3_TEXT]], 'Keep the log file of a saved run', $category);
                if ($done->isFailure()) {
                    $db->exec('ROLLBACK');

                    return Result::databaseFailure('Could not keep the log files of saved runs: ' . $done->getMessage())->withCategory($category);
                }
            }
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory($category);
        }

        return Result::success('Saved runs of the tasks that report on files keep writing their log files.', LogLevel::Debug)->withCategory($category);
    }

    /** Sets the value at `$path` of the JSON in `$column` where it holds off, for the rows `$of` names. */
    private static function turnOn(string $table, string $column, string $path, string $of): string
    {
        return "UPDATE {$table} SET {$column} = json_set({$column}, '{$path}', json('true'))
                 WHERE {$of} AND json_valid({$column})
                   AND lower(json_extract({$column}, '{$path}')) IN ('0', 'false', 'off', 'no', '')";
    }
}

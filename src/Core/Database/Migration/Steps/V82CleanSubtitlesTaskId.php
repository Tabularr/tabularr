<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v81 -> v82: the subtitle cleaning task's id is `clean-subtitles`.
 *
 * The old id `subcleaner` is the name of a separate application. Every table that stores
 * a task id is rewritten, so history, processed-file markers, presets and schedules stay
 * attached to the task. A webhook or script outside the app that names the old id stops
 * matching, and its owner edits it.
 *
 * `task_file_processed` keys on the task id, so its update replaces a colliding row.
 */
final class V82CleanSubtitlesTaskId implements MigrationStep
{
    public const string OLD_ID = 'subcleaner';
    public const string NEW_ID = 'clean-subtitles';

    /** @var list<string> */
    private const array TABLES = [
        'jobs',
        'job_preset_snapshots',
        'task_presets',
        'media_file_events',
        'task_file_processed',
        'schedules',
    ];

    public function targetVersion(): int
    {
        return 82;
    }

    public function describe(): string
    {
        return 'Renaming the subcleaner task ID to clean-subtitles';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (self::TABLES as $table) {
            if (!$ddl->columnExists($table, 'task_id')) {
                continue;
            }

            $conflict = $table === 'task_file_processed' ? ' OR REPLACE' : '';
            $stmt = $db->prepare('UPDATE' . $conflict . ' "' . $table . '" SET task_id = :new WHERE task_id = :old');
            if ($stmt === false) {
                return Result::databaseFailure(
                    'Could not prepare the task ID rename for ' . $table . ': ' . $db->lastErrorMsg(),
                )->withCategory(LogCategory::forClass(self::class));
            }
            $stmt->bindValue(':new', self::NEW_ID, SQLITE3_TEXT);
            $stmt->bindValue(':old', self::OLD_ID, SQLITE3_TEXT);
            if ($stmt->execute() === false) {
                return Result::databaseFailure(
                    'Could not rename the task ID in ' . $table . ': ' . $db->lastErrorMsg(),
                )->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('Task ID renamed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}

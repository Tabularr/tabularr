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

/** Retires the Dopus task and the main database's regenerable Lidarr cache. */
final class V88RetiredRuntimeCaches implements MigrationStep
{
    public function targetVersion(): int
    {
        return 88;
    }

    public function describe(): string
    {
        return 'Retiring the Dopus task and relocating disposable caches';
    }

    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin Dopus retirement: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        $statements = [
            "UPDATE jobs SET schedule_id = NULL WHERE schedule_id IN
                (SELECT id FROM schedules WHERE task_id = 'create-mediainfo-files')",
            "DELETE FROM schedule_task_presets WHERE schedule_id IN
                (SELECT id FROM schedules WHERE task_id = 'create-mediainfo-files')
                OR preset_id IN (SELECT id FROM task_presets WHERE task_id = 'create-mediainfo-files')",
            "DELETE FROM schedules WHERE task_id = 'create-mediainfo-files'",
            "DELETE FROM task_presets WHERE task_id = 'create-mediainfo-files'",
            "UPDATE jobs SET task_id = 'retired-create-mediainfo-files'
                WHERE task_id = 'create-mediainfo-files'",
            "UPDATE job_preset_snapshots SET task_id = 'retired-create-mediainfo-files', source_preset_id = NULL
                WHERE task_id = 'create-mediainfo-files'",
            'DROP TABLE IF EXISTS lidarr_artist_folders',
        ];

        foreach ($statements as $sql) {
            if ($db->exec($sql) !== false) {
                continue;
            }
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not retire Dopus storage: ' . $error)
                ->withCategory(LogCategory::forClass(self::class));
        }

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit Dopus retirement: ' . $error)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Dopus task and old cache retired.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}

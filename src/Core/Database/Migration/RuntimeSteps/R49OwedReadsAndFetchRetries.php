<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Counts the failed answers of an owed metadata provider fetch, and records the titles a media
 * manager still owes a read.
 *
 * The owed reads replace the directory sweep over titles no media manager pass ever reached, so
 * each such title with a live file is owed from the start. A table that already has the columns
 * or the rows is left as it is.
 */
final class R49OwedReadsAndFetchRetries implements RuntimeMigrationStep
{
    /**
     * The titles with a live file and no probe row that hold no media manager row or one whose
     * last sync was incomplete, which is what the directory sweep read.
     */
    private const string SEED = 'INSERT OR IGNORE INTO "runtime"."mediamanager_owed_reads" (title_path, owed_at)
        SELECT mt.title_path, strftime(\'%Y-%m-%d %H:%M:%S\', \'now\')
          FROM "main"."media_titles" mt
         WHERE mt.title_path <> \'\'
           AND (NOT EXISTS (SELECT 1 FROM "main"."mediamanager_titles" s WHERE s.media_title_id = mt.id)
                OR EXISTS (SELECT 1 FROM "main"."mediamanager_titles" s WHERE s.media_title_id = mt.id AND s.remote_updated_at IS NULL))
           AND NOT EXISTS (SELECT 1 FROM "main"."mediamanager_title_absences" p WHERE p.media_title_id = mt.id)
           AND EXISTS (SELECT 1 FROM "main"."media_items" mi
                         JOIN "main"."media_files" mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL
                        WHERE mi.media_title_id = mt.id)';

    public function targetVersion(): int
    {
        return 49;
    }

    public function describe(): string
    {
        return 'Counting failed owed fetches and recording owed media manager reads';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (self::tableExists($main, 'runtime', 'metadataprovider_owed_fetches')) {
            foreach (['failures' => 'INTEGER NOT NULL DEFAULT 0', 'next_try_at' => 'TEXT'] as $column => $definition) {
                if (!$ddl->addColumnIfMissing($main, 'metadataprovider_owed_fetches', $column, $definition)) {
                    return Result::databaseFailure('Could not add runtime.metadataprovider_owed_fetches.' . $column . ': ' . $main->lastErrorMsg())
                        ->withCategory(LogCategory::forClass(self::class));
                }
            }
        }

        foreach (RuntimeSchema::mediaManagerOwedReadStatements() as $sql) {
            /* sql-identifier: mediaManagerOwedReadStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create runtime.mediamanager_owed_reads: ' . $main->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        foreach (['media_titles', 'mediamanager_titles', 'mediamanager_title_absences', 'media_items', 'media_files'] as $table) {
            if (!self::tableExists($main, 'main', $table)) {
                return Result::success('No library to owe media manager reads for.', LogLevel::Debug)
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }
        if (!$main->exec(self::SEED)) {
            return Result::databaseFailure('Could not owe the titles no media manager pass reached: ' . $main->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Owed fetches count their failures, and owed media manager reads are recorded.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    private static function tableExists(SqliteConnection $main, string $schema, string $table): bool
    {
        /* sql-identifier: the schema and table names are literals of this class */
        return (int) $main->querySingle('SELECT COUNT(*) FROM "' . $schema . '".sqlite_master WHERE type = \'table\' AND name = \'' . $table . '\'') > 0;
    }
}

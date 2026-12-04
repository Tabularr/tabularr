<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/** Retains compact subtitle analysis after extracted cache files are evicted. */
final class R20EmbeddedSubtitleAnalysisResults implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 20;
    }
    public function describe(): string
    {
        return 'Retaining embedded subtitle analysis results';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$main->exec('CREATE TABLE IF NOT EXISTS "runtime"."embedded_subtitle_analysis_results" (
                media_file_id INTEGER NOT NULL,
                track_key TEXT NOT NULL,
                cache_key TEXT NOT NULL,
                payload_json TEXT NOT NULL,
                PRIMARY KEY (media_file_id, track_key)
            ) WITHOUT ROWID')) {
            return Result::databaseFailure('Cannot create subtitle analysis results: ' . $main->lastErrorMsg());
        }
        return Result::success('Embedded subtitle analysis results prepared.', LogLevel::Debug);
    }
}

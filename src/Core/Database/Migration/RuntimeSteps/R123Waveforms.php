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
 * Creates `runtime.cache_waveforms`, which keeps the waveform of each video whose Edit step in
 * Edit Subtitles showed one. It starts empty, because no waveform has been read yet.
 */
final class R123Waveforms implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 123;
    }

    public function describe(): string
    {
        return 'Keeping the waveform of each video whose cues were edited with it';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (RuntimeSchema::waveformStatements() as $sql) {
            /* sql-identifier: waveformStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create runtime.cache_waveforms: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('runtime.cache_waveforms is ready.', LogLevel::Debug)->withCategory($category);
    }
}

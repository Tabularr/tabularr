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
 * Creates `runtime.cache_speech_checks`, which keeps what a check of each subtitle against the
 * speech of its video found. It starts empty, because nothing has checked a subtitle yet.
 */
final class R108SpeechChecks implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 108;
    }

    public function describe(): string
    {
        return 'Keeping what each check of a subtitle against the speech found';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (RuntimeSchema::speechCheckStatements() as $sql) {
            /* sql-identifier: speechCheckStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create runtime.cache_speech_checks: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('runtime.cache_speech_checks is ready.', LogLevel::Debug)->withCategory($category);
    }
}

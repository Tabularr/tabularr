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
 * Creates `runtime.mediaserver_library_fill_tries`, which counts the scans whose media server pass
 * read no server library over a library's folders while that server's first fill of the library
 * was open, so a fill that reads nothing stays open for a few more scans and then closes with a
 * warning. It starts empty, so every open fill starts its count at the next scan.
 */
final class R82MediaServerFillTries implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 82;
    }

    public function describe(): string
    {
        return 'Counting the scans that read nothing for a media server first fill';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (RuntimeSchema::mediaServerFillTryStatements() as $sql) {
            /* sql-identifier: mediaServerFillTryStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create runtime.mediaserver_library_fill_tries: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('runtime.mediaserver_library_fill_tries is ready.', LogLevel::Debug)->withCategory($category);
    }
}

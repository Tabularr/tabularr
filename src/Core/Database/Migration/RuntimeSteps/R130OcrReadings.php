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
 * Creates `runtime.cache_ocr_readings` and `runtime.cache_ocr_reading_starts`, which keep what Tesseract
 * read of each image-based subtitle track. Both start empty, because no earlier version kept it, so an SRT
 * file an earlier version made has no confidence for its words.
 */
final class R130OcrReadings implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 130;
    }

    public function describe(): string
    {
        return 'Keeping what Tesseract read of each image-based subtitle track';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (RuntimeSchema::ocrReadingStatements() as $sql) {
            /* sql-identifier: ocrReadingStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create runtime.cache_ocr_readings: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('runtime.cache_ocr_readings is ready.', LogLevel::Debug)->withCategory($category);
    }
}

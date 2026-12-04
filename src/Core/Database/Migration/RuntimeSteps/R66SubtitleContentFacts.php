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
 * Creates `runtime.cache_subtitle_content_facts`, where the New Subtitles page finds what
 * Tabularr read once from each subtitle's content, so the page never opens a subtitle file
 * while it draws. It starts empty, and each subtitle is read when it arrives on the page.
 */
final class R66SubtitleContentFacts implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 66;
    }

    public function describe(): string
    {
        return 'Keeping what Tabularr read from each new subtitle';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (RuntimeSchema::subtitleContentFactStatements() as $sql) {
            /* sql-identifier: subtitleContentFactStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create runtime.cache_subtitle_content_facts: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('runtime.cache_subtitle_content_facts is ready.', LogLevel::Debug)->withCategory($category);
    }
}

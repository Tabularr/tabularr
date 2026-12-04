<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Adds `findings_json` to `cache_subtitle_content_facts`, which keeps what each check of a
 * subtitle's content found, such as lines longer than the wrap length, with one example each, so
 * the New Subtitles page can show the finding as an alert without reading the file while it
 * draws. A row kept before it holds no finding and carries the reader's old rules key, so each
 * such subtitle is read again once, the next time its row is shown.
 */
final class R80SubtitleContentFindings implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 80;
    }

    public function describe(): string
    {
        return 'Keeping what each check of a subtitle found for the New Subtitles page';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$ddl->addColumnIfMissing($main, 'cache_subtitle_content_facts', 'findings_json', 'TEXT')) {
            return Result::databaseFailure('Could not add runtime.cache_subtitle_content_facts.findings_json: ' . $main->lastErrorMsg())->withCategory($category);
        }

        return Result::success('runtime.cache_subtitle_content_facts keeps the findings of each subtitle.', LogLevel::Debug)->withCategory($category);
    }
}

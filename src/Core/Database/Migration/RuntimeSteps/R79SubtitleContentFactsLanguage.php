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
 * Adds the `language` columns to `cache_subtitle_content_facts`, which keep the language a
 * subtitle's text reads as, so the New Subtitles page can say that a subtitle's text is not in
 * the language of its tag without reading the file while it draws. A row kept before it holds
 * no language and carries the reader's old rules key, so each such subtitle is read again once,
 * the next time its row is shown.
 */
final class R79SubtitleContentFactsLanguage implements RuntimeMigrationStep
{
    /** Each column the step adds, with its type. */
    private const array COLUMNS = [
        'language' => 'TEXT',
        'language_confidence' => 'REAL',
        'language_runner_up' => 'TEXT',
        'language_runner_up_ratio' => 'REAL',
        'language_evidence' => 'TEXT',
    ];

    public function targetVersion(): int
    {
        return 79;
    }

    public function describe(): string
    {
        return 'Keeping the language each subtitle\'s text reads as for the New Subtitles page';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (self::COLUMNS as $column => $type) {
            if (!$ddl->addColumnIfMissing($main, 'cache_subtitle_content_facts', $column, $type)) {
                return Result::databaseFailure('Could not add runtime.cache_subtitle_content_facts.' . $column . ': ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('runtime.cache_subtitle_content_facts keeps the language of each subtitle.', LogLevel::Debug)->withCategory($category);
    }
}

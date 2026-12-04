<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v254 to v255: a row of the New Subtitles page gains `ignored_at`, when a person chose to
 * ignore the subtitle, and `language`, the subtitle's language, which the page's settings
 * Languages to List and List Subtitles with No Language read.
 *
 * Every existing row keeps its state, because nobody could ignore a row before this step, and
 * names no language until {@see V258NewSubtitleLanguages} fills in the language a new row of its
 * kind would get.
 */
final class V255NewSubtitleStates implements MigrationStep
{
    public function targetVersion(): int
    {
        return 255;
    }

    public function describe(): string
    {
        return 'Recording which new subtitles a person ignored, and the language of each new subtitle';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (['ignored_at' => CurrentSchema::NEW_SUBTITLE_IGNORED_AT, 'language' => CurrentSchema::NEW_SUBTITLE_LANGUAGE] as $column => $definition) {
            if (!$ddl->addColumnIfMissing('media_new_subtitles', $column, $definition)) {
                return Result::databaseFailure('Could not add media_new_subtitles.' . $column . ': ' . $db->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('The columns of the New Subtitles states are ensured.', LogLevel::Debug)->withCategory($category);
    }
}

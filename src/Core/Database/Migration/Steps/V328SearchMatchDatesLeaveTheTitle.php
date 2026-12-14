<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * A match TMDB or TheTVDB found by searching a title's name gives the title no release date, as it
 * gives no year, so the step owes a merge to every title that holds a date and that such a match
 * holds a date for, which takes the guessed date off the title.
 *
 * The merge decides which source's date a title keeps, so the step changes no date itself: it writes
 * each such title into `media_title_owed_merges` as a plain merge, the one that keeps a title, a year,
 * and the IDs no source names any more. The next scan of any kind, Clear Connection Data, and Prune
 * History and Logs, which runs every day, repay it with no request to any provider, and a title
 * whose date an app, a media server, an NFO file, or a confirmed match gives keeps that date. A
 * title already owed keeps what it owes, and a second run owes nothing new. See
 * docs/METADATA_PROVIDERS.md "What a search match may give".
 *
 * The step also gives every title that has no `media_title_details` row an empty one, as a new
 * title gets from the start, so a filter on the release date a person sees reads that table alone
 * and still finds a title whose date only a provider gives. An empty row holds no value, so no page
 * shows anything new.
 */
final class V328SearchMatchDatesLeaveTheTitle implements MigrationStep
{
    public function targetVersion(): int
    {
        return 328;
    }

    public function describe(): string
    {
        return 'Merging again the titles that hold a release date a search match gave';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        $owed = $db->exec(
            "INSERT INTO media_title_owed_merges (media_title_id, owed_at, generation, data_went)
             SELECT d.media_title_id, CURRENT_TIMESTAMP, 1, 0
               FROM media_title_details d
              WHERE d.release_date IS NOT NULL AND d.release_date <> ''
                AND EXISTS (SELECT 1 FROM metadataprovider_titles p
                             WHERE p.media_title_id = d.media_title_id AND p.match_kind = 'search' AND p.release_date IS NOT NULL)
                AND EXISTS (SELECT 1 FROM media_titles mt WHERE mt.id = d.media_title_id)
             ON CONFLICT(media_title_id) DO NOTHING",
        );
        if (!$owed) {
            return Result::databaseFailure('Could not owe the merges of the titles that hold a date a search match gave: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $count = $db->changes();
        $rows = $db->exec('INSERT INTO media_title_details (media_title_id) SELECT mt.id FROM media_titles mt WHERE NOT EXISTS (SELECT 1 FROM media_title_details d WHERE d.media_title_id = mt.id)');
        if (!$rows) {
            return Result::databaseFailure('Could not give every title a details row: ' . $db->lastErrorMsg())->withCategory($category);
        }
        if ($count > 0) {
            $logger->info(sprintf('%d titles that hold a release date a search match gave are merged again by the next scan or by Prune History and Logs.', $count), $category);
        }

        return Result::success('The titles that hold a date a search match gave are owed a merge.', LogLevel::Debug)->withCategory($category);
    }
}

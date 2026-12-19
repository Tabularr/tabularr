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
 * v363 to v364: takes out of the link history each link that a song of another release of an album
 * left when V360MusicEditions or a library scan gave it a track of its own release, as both keep no
 * such link from this version on, so the song's History no longer lists the other release's song as
 * a file of a track it was once on.
 *
 * Before V360 every release of an album shared the album's tracks, so the track such a song left was
 * a wrong merge rather than a place the file was. A row is such a link when the song's line now holds
 * a track of a release other than the album's own, the row names a track of another release of the
 * same album, and the row ended when the release's disc was made or later, because V360 and the scan
 * write the disc and the row at one time. A link the song left before its release had a disc, such as
 * a track an earlier rename moved it from, stays. The lines of its side files hold the same tracks as
 * the song, so their rows go by the same rule.
 *
 * Only an install built after V360 and before this version holds such rows, so the step reads the
 * link history once and deletes nothing elsewhere. One statement covers it, and a second run finds
 * nothing to delete.
 */
final class V364MovedSongsKeepNoMergedLinks implements MigrationStep
{
    public function targetVersion(): int
    {
        return 364;
    }

    public function describe(): string
    {
        return 'Taking out of the History of each song moved to its release\'s own track the track it shared with another release';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        $deleted = $db->exec(
            "DELETE FROM media_entry_item_spans WHERE id IN (
                SELECT s.id FROM media_entry_item_spans s
                  JOIN media_entries se ON se.id = s.media_entry_id
                  JOIN media_volumes sv ON sv.id = se.media_volume_id
                  JOIN media_entry_items l ON l.media_item_id = s.media_item_id
                  JOIN media_entries le ON le.id = l.media_entry_id
                  JOIN media_volumes lv ON lv.id = le.media_volume_id
                 WHERE lv.edition <> '' AND sv.edition <> lv.edition AND sv.media_title_id = lv.media_title_id
                   AND s.ended_at >= lv.created_at)",
        );
        if ($deleted === false) {
            return Result::databaseFailure('Could not take the merged tracks out of the moved songs\' History: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $count = $db->changes();
        if ($count > 0) {
            $logger->info(sprintf('%d links that songs of another release left on the album\'s own tracks are no longer listed in their History.', $count), $category);
        }

        return Result::success('The moved songs keep no merged track in their History.', LogLevel::Debug)->withCategory($category);
    }
}

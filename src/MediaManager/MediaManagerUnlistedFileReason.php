<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Config\Model\MediaKind;
use App\Core\Database\SqlFragment;
use App\Core\Utils\CountFormatter;

/**
 * Why a media manager cannot list a live media file of a title it holds.
 *
 * A rescan never lists such a file, so the owed reads retire its title on the first read and
 * the detail panel names the reason. A file with no reason is one a rescan can still list.
 * {@see self::sql()} is the one judgment, so the queue and the panel never disagree.
 */
enum MediaManagerUnlistedFileReason: string
{
    /** A year, a month, and a day in a file name, such as `2026-11-14` and `2026.11.14`. */
    private const string AIR_DATE_GLOB = '*[12][0-9][0-9][0-9][-._ ][01][0-9][-._ ][0-3][0-9]*';

    /** The service lists no episode or track at the file's entry. */
    case NoEntry = 'no_entry';

    /** Another file the service lists holds the file's entry, or for a movie the movie. */
    case SlotHeld = 'slot_held';

    /** Another title of this album is held at this title, so its track files sit in that folder. */
    case HeldHere = 'held_here';

    /**
     * The scan placed the file at no episode or track, so the service has nothing to list it at. A series' file
     * whose name holds an air date is not one of these, because Sonarr names the files of a daily series so and
     * finds their episodes by the date.
     */
    case Unplaced = 'unplaced';

    /**
     * The reason code of `mf`, a live media file of title `s.media_title_id` that connection
     * `s.connection_id` lists no file row for, or NULL when a rescan could still list it. The
     * caller's statement names the file `mf` and the media manager title row `s`.
     */
    public static function sql(): SqlFragment
    {
        return new SqlFragment(
            'CASE
               WHEN (SELECT ut.kind FROM media_titles ut WHERE ut.id = s.media_title_id) = :unlisted_reason_movie_kind
                 THEN CASE WHEN EXISTS (SELECT 1 FROM media_items ui
                                          JOIN media_files uf ON uf.media_item_id = ui.id AND uf.deleted_at IS NULL AND uf.id <> mf.id
                                          JOIN mediamanager_files ul ON ul.media_file_id = uf.id AND ul.connection_id = s.connection_id
                                         WHERE ui.media_title_id = s.media_title_id)
                           THEN :unlisted_reason_slot_held END
               WHEN EXISTS (SELECT 1 FROM media_entry_items ue WHERE ue.media_item_id = mf.media_item_id)
                    AND NOT EXISTS (SELECT 1 FROM media_entry_items ue
                                      JOIN mediamanager_entries um ON um.media_entry_id = ue.media_entry_id AND um.connection_id = s.connection_id
                                     WHERE ue.media_item_id = mf.media_item_id)
                 THEN :unlisted_reason_no_entry
               WHEN EXISTS (SELECT 1 FROM media_entry_items ue WHERE ue.media_item_id = mf.media_item_id)
                    AND NOT EXISTS (SELECT 1 FROM media_entry_items ue
                                      JOIN mediamanager_entries um ON um.media_entry_id = ue.media_entry_id AND um.connection_id = s.connection_id
                                     WHERE ue.media_item_id = mf.media_item_id
                                       AND NOT EXISTS (SELECT 1 FROM media_entry_items oe
                                                         JOIN media_files uf ON uf.media_item_id = oe.media_item_id AND uf.deleted_at IS NULL AND uf.id <> mf.id
                                                         JOIN mediamanager_files ul ON ul.media_file_id = uf.id AND ul.connection_id = s.connection_id
                                                        WHERE oe.media_entry_id = ue.media_entry_id))
                 THEN :unlisted_reason_slot_held
               WHEN EXISTS (SELECT 1 FROM mediamanager_title_absences up WHERE up.held_by_media_title_id = s.media_title_id)
                 THEN :unlisted_reason_held_here
               WHEN NOT EXISTS (SELECT 1 FROM media_entry_items ue WHERE ue.media_item_id = mf.media_item_id)
                    AND NOT (mf.filename GLOB :unlisted_reason_air_date
                             AND (SELECT ut.kind FROM media_titles ut WHERE ut.id = s.media_title_id) = :unlisted_reason_series_kind)
                 THEN :unlisted_reason_unplaced
             END',
            [
                ':unlisted_reason_movie_kind' => [MediaKind::Movie->titleKind(), SQLITE3_TEXT],
                ':unlisted_reason_no_entry'  => [self::NoEntry->value, SQLITE3_TEXT],
                ':unlisted_reason_slot_held' => [self::SlotHeld->value, SQLITE3_TEXT],
                ':unlisted_reason_held_here' => [self::HeldHere->value, SQLITE3_TEXT],
                ':unlisted_reason_unplaced'  => [self::Unplaced->value, SQLITE3_TEXT],
                ':unlisted_reason_air_date'  => [self::AIR_DATE_GLOB, SQLITE3_TEXT],
                ':unlisted_reason_series_kind' => [MediaKind::Series->titleKind(), SQLITE3_TEXT],
            ],
        );
    }

    /**
     * A count of unlisted files with this reason, such as "2 files match no track or episode
     * Sonarr lists". `$manager` names the media manager, or is "it" after one was named.
     */
    public function countPhrase(int $files, string $manager = 'it'): string
    {
        $one = $files === 1;

        return CountFormatter::format($files) . ($one ? ' file ' : ' files ') . match ($this) {
            self::NoEntry  => ($one ? 'matches' : 'match') . ' no track or episode ' . $manager . ' lists',
            self::SlotHeld => ($one ? 'repeats' : 'repeat') . ' a track, episode, or movie another listed file holds',
            self::HeldHere => ($one ? 'repeats' : 'repeat') . ' a track ' . $manager . ' lists in another folder of this album',
            self::Unplaced => ($one ? 'sits' : 'sit') . ' at no track or episode',
        };
    }

    /**
     * Counts of unlisted files by reason as one phrase, joined by "and".
     *
     * @param array<value-of<self>, int> $counts
     */
    public static function countsPhrase(array $counts, string $manager = 'it'): string
    {
        $parts = [];
        foreach ($counts as $reason => $files) {
            $parts[] = self::from($reason)->countPhrase($files, $manager);
        }

        return implode(' and ', $parts);
    }
}

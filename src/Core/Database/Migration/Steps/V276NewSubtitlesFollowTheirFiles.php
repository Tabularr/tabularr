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
use App\Core\Utils\CountFormatter;

/**
 * v275 to v276: every row of the New Subtitles page names the media item of its file, and a
 * trigger keeps it there from now on.
 *
 * An earlier version listed a subtitle that a subtitle manager reported before a scan had found
 * its video on the item of the series, and the row stayed there when the scan moved the subtitle
 * file to its episode, so the page said Episode not matched. The step moves each such row to the
 * item its file has now, once, with the check a person made on it, as
 * {@see CurrentSchema::newSubtitlesFollowFileTrigger()} moves a row from now on. It deletes
 * nothing, a row whose file has no item stays where it is, and a second run changes nothing.
 */
final class V276NewSubtitlesFollowTheirFiles implements MigrationStep
{
    /** A row whose file has another media item than the row names. */
    private const string STRAYED = 'mf.id = n.media_file_id AND mf.media_item_id IS NOT NULL AND mf.media_item_id <> n.media_item_id';

    /** The check of a strayed row made on the row's earlier item moves to the file's item, unless that item holds the same check. */
    private const string CHECKS = 'UPDATE OR IGNORE media_subtitle_checks
        SET media_item_id = (SELECT mf.media_item_id FROM media_new_subtitles n JOIN media_files mf ON ' . self::STRAYED . '
                              WHERE n.media_subtitle_check_id = media_subtitle_checks.id AND n.media_item_id = media_subtitle_checks.media_item_id
                              ORDER BY n.id LIMIT 1)
        WHERE EXISTS (SELECT 1 FROM media_new_subtitles n JOIN media_files mf ON ' . self::STRAYED . '
                       WHERE n.media_subtitle_check_id = media_subtitle_checks.id AND n.media_item_id = media_subtitle_checks.media_item_id)';

    /** The same check that the file's item already holds, for a strayed row whose own check could not move. */
    private const string HELD = 'SELECT held.id FROM media_subtitle_checks own
        JOIN media_files mf ON mf.id = media_new_subtitles.media_file_id AND mf.media_item_id IS NOT NULL AND mf.media_item_id <> media_new_subtitles.media_item_id
        JOIN media_subtitle_checks held
          ON held.subtitle_hash = own.subtitle_hash AND held.video_edge_hash = own.video_edge_hash
         AND held.video_size = own.video_size AND held.subtitle_kind = own.subtitle_kind
         AND held.media_item_id = mf.media_item_id
       WHERE own.id = media_new_subtitles.media_subtitle_check_id AND own.media_item_id = media_new_subtitles.media_item_id';

    private const string REPOINT = 'UPDATE media_new_subtitles SET media_subtitle_check_id = (' . self::HELD . ') WHERE EXISTS (' . self::HELD . ')';

    private const string ROWS = 'UPDATE media_new_subtitles AS n
        SET media_item_id = (SELECT mf.media_item_id FROM media_files mf WHERE mf.id = n.media_file_id)
        WHERE EXISTS (SELECT 1 FROM media_files mf WHERE ' . self::STRAYED . ')';

    public function targetVersion(): int
    {
        return 276;
    }

    public function describe(): string
    {
        return 'Giving each new subtitle the episode of its file';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$ddl->columnExists('media_new_subtitles', 'media_item_id') || !$ddl->columnExists('media_files', 'media_item_id')) {
            return Result::success('There are no new subtitles.', LogLevel::Debug)->withCategory($category);
        }
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $moved = 0;
        /* sql-identifier: every statement is a literal of this class or of CurrentSchema */
        foreach ([CurrentSchema::newSubtitlesFollowFileTrigger(), self::CHECKS, self::REPOINT, self::ROWS] as $statement) {
            if ($db->exec($statement) === false) {
                $error = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not give the new subtitles the media item of their file: ' . $error)->withCategory($category);
            }
            $moved = $db->changes();
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory($category);
        }
        if ($moved > 0) {
            $logger->info(sprintf('%s new subtitles follow their file to the episode it belongs to.', CountFormatter::format($moved)), $category);
        }

        return Result::success('Every new subtitle names the media item of its file.', LogLevel::Debug)->withCategory($category);
    }
}

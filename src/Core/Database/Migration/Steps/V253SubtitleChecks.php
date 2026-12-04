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
 * v252 to v253: creates `media_subtitle_checks`, the subtitles a person checked for sync with the
 * video each was checked on, and `media_new_subtitles`, the rows of the New Subtitles page.
 *
 * Both tables start empty, so an existing library lists only the subtitles that arrive after
 * the update, and a person lists the subtitles a library already holds with the page's button
 * for that library. See docs/SUBTITLE_MANAGER.md "Subtitle checks".
 */
final class V253SubtitleChecks implements MigrationStep
{
    /** The tables as this step made them. */
    private const string TABLES = <<<'SQL'
CREATE TABLE IF NOT EXISTS media_subtitle_checks (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    media_item_id   INTEGER NOT NULL,
    subtitle_kind   TEXT    NOT NULL CHECK (subtitle_kind IN ('file', 'track')),
    subtitle_hash   TEXT    NOT NULL,
    video_edge_hash BLOB    NOT NULL,
    video_size      INTEGER NOT NULL,
    check_kind      TEXT    NOT NULL,
    checked_at      TEXT    NOT NULL,
    UNIQUE (subtitle_hash, video_edge_hash, video_size, subtitle_kind, media_item_id),
    FOREIGN KEY (media_item_id) REFERENCES media_items(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_media_subtitle_checks_item ON media_subtitle_checks(media_item_id);
CREATE TABLE IF NOT EXISTS media_new_subtitles (
    id                      INTEGER PRIMARY KEY AUTOINCREMENT,
    media_item_id           INTEGER NOT NULL,
    media_file_id           INTEGER NOT NULL,
    track_number            INTEGER,
    subtitle_hash           TEXT    NOT NULL,
    source_kind             TEXT    NOT NULL,
    reason_kind             TEXT    NOT NULL,
    listed_at               TEXT    NOT NULL,
    checked_at              TEXT,
    media_subtitle_check_id INTEGER,
    FOREIGN KEY (media_item_id) REFERENCES media_items(id) ON DELETE CASCADE,
    FOREIGN KEY (media_file_id) REFERENCES media_files(id) ON DELETE CASCADE,
    FOREIGN KEY (media_subtitle_check_id) REFERENCES media_subtitle_checks(id) ON DELETE SET NULL
);
CREATE UNIQUE INDEX IF NOT EXISTS idx_media_new_subtitles_file ON media_new_subtitles(media_file_id, ifnull(track_number, -1));
CREATE INDEX IF NOT EXISTS idx_media_new_subtitles_item ON media_new_subtitles(media_item_id);
CREATE INDEX IF NOT EXISTS idx_media_new_subtitles_waiting ON media_new_subtitles(listed_at) WHERE checked_at IS NULL;
CREATE INDEX IF NOT EXISTS idx_media_new_subtitles_check ON media_new_subtitles(media_subtitle_check_id) WHERE media_subtitle_check_id IS NOT NULL;
SQL;

    public function targetVersion(): int
    {
        return 253;
    }

    public function describe(): string
    {
        return 'Holding the subtitles a person checked for sync, and the new subtitles that wait for a check';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$db->exec(self::TABLES)) {
            return Result::databaseFailure('Could not create the subtitle check tables: ' . $db->lastErrorMsg())->withCategory($category);
        }

        return Result::success('The subtitle check tables are ensured.', LogLevel::Debug)->withCategory($category);
    }
}

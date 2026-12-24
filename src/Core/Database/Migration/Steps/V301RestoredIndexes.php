<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v300 to v301: makes again the three indexes that steps since 2026-11-01 dropped and that SQLite
 * picks for a statement today on the statistics of a library of more than 500,000 files.
 *
 * An index is removed only when it is sure to be unused, so an index dropped since 2026-11-01 that a
 * statement uses today comes back, as docs/DATABASE.md "Query plans" states. Each of these was
 * dropped because another index answers the same statements, and SQLite picks it again over that
 * index when both are there:
 *
 * - `idx_ui_presets_kind_hidden`, for the presets of one kind, beside `idx_ui_presets_kind_system`.
 * - `idx_mediainfo_audio_tracks_media_file_id`, for the audio tracks of one file, beside
 *   `idx_mediainfo_audio_tracks_media_file_stream_order`.
 * - `idx_media_files_fast_live`, for a scan's question of whether a live file of that path, size,
 *   and time is known, beside `idx_media_files_path_range`.
 *
 * Two more that steps dropped do not come back. SQLite picks `idx_media_files_size_mtime_live` only
 * while `idx_media_files_fast_live` is missing, so no statement reads it once that is made. SQLite
 * also picks `idx_media_files_live_deleted_at`, but on the same statistics it makes six statements
 * slower and three faster, so it is not made again until someone decides whether that trade is
 * worth it.
 *
 * The step analyzes each index, which reads only that index, so the next statement plans with its
 * true size. It changes no row. One transaction covers it, so a failure changes nothing, and a
 * second run finds each index and makes none again.
 */
final class V301RestoredIndexes implements MigrationStep
{
    /**
     * The indexes by name, copied from {@see \App\Core\Database\Schema\CurrentSchema} when the step
     * shipped, so a later change there is made by a step of its own and never changes this one.
     */
    private const array INDEXES = [
        'idx_ui_presets_kind_hidden' => 'CREATE INDEX IF NOT EXISTS idx_ui_presets_kind_hidden ON ui_presets(kind, is_hidden)',
        'idx_mediainfo_audio_tracks_media_file_id' => 'CREATE INDEX IF NOT EXISTS idx_mediainfo_audio_tracks_media_file_id ON mediainfo_audio_tracks(media_file_id)',
        'idx_media_files_fast_live' => 'CREATE INDEX IF NOT EXISTS idx_media_files_fast_live ON media_files(file_path, file_size, file_mtime) WHERE deleted_at IS NULL',
    ];

    public function targetVersion(): int
    {
        return 301;
    }

    public function describe(): string
    {
        return 'Adding again three indexes that a statement uses';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        foreach (self::INDEXES as $name => $create) {
            foreach ([$create, 'ANALYZE ' . $name] as $sql) {
                /* sql-identifier: the index DDL and its ANALYZE are literal constants of this step */
                if ($db->exec($sql) === false) {
                    $message = $db->lastErrorMsg();
                    $db->exec('ROLLBACK');

                    return Result::databaseFailure('Could not make ' . LogText::name($name) . ': ' . $message)->withCategory($category);
                }
            }
        }
        if ($db->exec('COMMIT') === false) {
            $message = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit the restored indexes: ' . $message)->withCategory($category);
        }

        return Result::success('The three restored indexes are made.', LogLevel::Debug)->withCategory($category);
    }
}

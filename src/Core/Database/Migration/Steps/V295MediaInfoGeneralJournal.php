<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\MediaChangeJournal;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v294 to v295: adds the triggers that write to `media_changes` the id of each file whose general
 * MediaInfo row is added, changed, or removed, so a Folder view whose filter reads that row, such as
 * one of the files with no subtitles, is kept across a scan's writes rather than counted again
 * after each one, see {@see MediaChangeJournal}.
 *
 * The step adds three triggers and changes no row, so it takes a moment on any library. Each
 * statement can run again and then changes nothing, and one transaction covers them.
 */
final class V295MediaInfoGeneralJournal implements MigrationStep
{
    /**
     * The tables this step writes triggers on, copied from the list {@see MediaChangeJournal} keeps when
     * the step shipped, so a later change to that list is made by a step of its own and never
     * changes this one.
     *
     * @var array<string, array{kind: int, key: string, columns: list<string>, inserts: bool}>
     */
    private const array TABLES = [
        'mediainfo_general_tracks' => [
            'kind' => 0,
            'key' => 'media_file_id',
            'columns' => ['media_file_id', 'source_mtime', 'source_size', 'mediainfo_version', 'unique_id', 'video_count', 'audio_count', 'text_count', 'image_count', 'menu_count', 'other_count', 'file_extension', 'format', 'format_version', 'format_profile', 'codec_id', 'codec_id_compatible', 'file_size', 'duration', 'overall_bit_rate_mode', 'overall_bit_rate', 'frame_rate', 'frame_count', 'stream_size', 'header_size', 'data_size', 'footer_size', 'is_streamable', 'title', 'encoded_date', 'tagged_date', 'encoded_application', 'encoded_application_name', 'encoded_application_version', 'encoded_library', 'encoded_library_name', 'extra_json', 'misc_json'],
            'inserts' => true,
        ],
    ];

    public function targetVersion(): int
    {
        return 295;
    }

    public function describe(): string
    {
        return 'Writing down the files whose general MediaInfo changes, so a Folder view that reads it counts only what changed';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        foreach (MediaChangeJournal::statements(self::TABLES) as $sql) {
            /* sql-identifier: MediaChangeJournal::statements() builds its DDL from the constants it is given */
            if ($db->exec($sql) === false) {
                $error = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not add the journal of changed general MediaInfo: ' . $error)->withCategory($category);
            }
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory($category);
        }

        return Result::success('The journal of changed general MediaInfo is ready.', LogLevel::Debug)->withCategory($category);
    }
}

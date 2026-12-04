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
 * v289 to v290: adds `media_change_journal`, where triggers write the id of each file, media item,
 * and title whose row changes in a way a Folder view's filter can read, so a Folder view opened
 * while a scan runs brings the counts it keeps up to date from the files that changed rather than
 * counting the whole view again, see {@see MediaChangeJournal}.
 *
 * The step adds two tables and the triggers and changes no row, so it takes a moment on any
 * library. Each statement can run again and then changes nothing, and one transaction covers them.
 */
final class V290MediaChangeJournal implements MigrationStep
{
    /**
     * The tables this step writes triggers on, copied from the list {@see MediaChangeJournal} keeps when
     * the step shipped, so a later change to that list is made by a step of its own and never
     * changes this one.
     *
     * @var array<string, array{kind: int, key: string, columns: list<string>, inserts: bool}>
     */
    private const array TABLES = [
        'media_files' => [
            'kind' => 0,
            'key' => 'id',
            'columns' => ['id', 'media_item_id', 'library_id', 'file_path', 'filename', 'file_extension', 'file_size', 'file_mtime', 'edge_hash', 'deleted_at', 'deleted_reason', 'created_at'],
            'inserts' => false,
        ],
        'media_items' => [
            'kind' => 1,
            'key' => 'id',
            'columns' => ['id', 'media_title_id', 'part_number', 'kind', 'created_at', 'extra_key'],
            'inserts' => false,
        ],
        'media_titles' => [
            'kind' => 2,
            'key' => 'id',
            'columns' => ['id', 'title', 'title_normalized', 'title_path', 'release_year', 'tvdb_id', 'tmdb_id', 'imdb_id', 'tvmaze_id', 'kind', 'created_at', 'artist', 'musicbrainz_artist_id', 'musicbrainz_release_group_id', 'musicbrainz_release_id', 'added_at'],
            'inserts' => false,
        ],
        'media_entry_items' => [
            'kind' => 1,
            'key' => 'media_item_id',
            'columns' => ['media_entry_id', 'media_item_id', 'media_title_id', 'position', 'created_at'],
            'inserts' => true,
        ],
    ];

    public function targetVersion(): int
    {
        return 290;
    }

    public function describe(): string
    {
        return 'Writing down the files that change, so a Folder view counts only what changed';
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

                return Result::databaseFailure('Could not add the journal of changed files: ' . $error)->withCategory($category);
            }
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory($category);
        }

        return Result::success('The journal of changed files is ready.', LogLevel::Debug)->withCategory($category);
    }
}

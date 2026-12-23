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
 * v293 to v294: an index of the live files by their media item, which the statement that builds the
 * Posters view's set reads, so the first visit after an idle spell reads 13 MB rather than every row
 * of `media_files`.
 *
 * The set counts the live files of each title, and the statement reads four narrow columns of each
 * file. No index held them all, so SQLite read the whole table, 320 MB on a library of more than
 * 500,000 files, which took 9.4 seconds with the database not in memory and 4.9 seconds on a live server.
 * The index holds the media item and the column that makes a file live, for the live files alone,
 * and SQLite reads it in the order of the media items, so each item's title is read in order too.
 *
 * The step analyzes the new index, which reads only the index, so the next statement plans with
 * its true size rather than with the guess SQLite makes for an index it has no statistics of.
 *
 * The step changes no row. One transaction covers it, so a failure changes nothing, and a second
 * run finds the index and makes it no second time.
 */
final class V294PostersMatchIndex implements MigrationStep
{
    /**
     * The index, copied from {@see \App\Core\Database\Schema\CurrentSchema::POSTERS_MATCH_INDEX} when
     * the step shipped, so a later change to that is made by a step of its own and never changes this one.
     */
    private const string INDEX = 'CREATE INDEX IF NOT EXISTS idx_media_files_item_live
        ON media_files(media_item_id, deleted_at) WHERE deleted_at IS NULL';

    public function targetVersion(): int
    {
        return 294;
    }

    public function describe(): string
    {
        return 'Adding the index the Posters view reads';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        foreach ([self::INDEX, 'ANALYZE idx_media_files_item_live'] as $sql) {
            /* sql-identifier: the index DDL and its ANALYZE are literal constants of this step */
            if ($db->exec($sql) === false) {
                $message = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not make idx_media_files_item_live: ' . $message)->withCategory($category);
            }
        }
        if ($db->exec('COMMIT') === false) {
            $message = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit the Posters view index: ' . $message)->withCategory($category);
        }

        return Result::success('The Posters view index is made.', LogLevel::Debug)->withCategory($category);
    }
}

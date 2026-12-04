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
 * v291 to v292: an index of the fetched rows of `metadataprovider_titles`, which the counts of
 * Metadata Matches read in place of the rows themselves.
 *
 * Title Matching counts the titles each provider holds a fetched row for, and Compare Providers
 * compares the ids of the two providers' rows of a title. A row of the table holds a provider's
 * facts, its overview, and its names, so reading whether it was fetched read a page of the table
 * for each title, about 46,000 a provider on a large library, which took 40 to 130 ms a count. The
 * index holds, for each fetched row, its connection, its title, and the ids the counts compare, so
 * a count reads the index alone.
 *
 * It is partial, so only a statement that asks for `fetched = 1` reads it, and it leads with the
 * connection, so a statement that names a title and a connection keeps the table's unique index
 * on those two, which SQLite takes without statistics too.
 *
 * A database whose statistics cover the table has it analyzed again, about 20 ms on a large
 * library, because SQLite without a statistics row of the new index reads Compare Providers'
 * second record of each title from the table's unique index and so from the table, and the
 * statistics are made again only when the table grows. A database without them stays without,
 * as V98 keeps it, because statistics of one table among many unanalyzed ones skew the plans of
 * the rest.
 *
 * The step changes no row. One transaction covers it, so a failure changes nothing, and a second
 * run finds the index and does not make it again.
 */
final class V292MatchesFetchedIndex implements MigrationStep
{
    /**
     * The index this step makes, copied from
     * {@see \App\Core\Database\Schema\CurrentSchema::MATCHES_FETCHED_INDEX} when the step shipped,
     * so a later change to that is made by a step of its own and never changes this one.
     */
    private const string INDEX = 'CREATE INDEX IF NOT EXISTS idx_metadataprovider_titles_fetched
        ON metadataprovider_titles(connection_id, media_title_id, provider_id, tvdb_id, tmdb_id) WHERE fetched = 1';

    public function targetVersion(): int
    {
        return 292;
    }

    public function describe(): string
    {
        return 'Adding the index of the fetched provider records that the counts of Metadata Matches read';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        if ($db->exec(self::INDEX) === false) {
            $message = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not make idx_metadataprovider_titles_fetched: ' . $message)->withCategory($category);
        }
        if (self::analyzed($db) && $db->exec('ANALYZE metadataprovider_titles') === false) {
            $message = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not analyze metadataprovider_titles: ' . $message)->withCategory($category);
        }
        if ($db->exec('COMMIT') === false) {
            $message = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit the index of fetched provider records: ' . $message)->withCategory($category);
        }

        return Result::success('Index of fetched provider records made.', LogLevel::Debug)->withCategory($category);
    }

    /** Whether the statistics of the database hold a row of `metadataprovider_titles`. */
    private static function analyzed(SqliteConnection $db): bool
    {
        if ($db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'sqlite_stat1'") !== 1) {
            return false;
        }

        return $db->querySingle("SELECT COUNT(*) FROM sqlite_stat1 WHERE tbl = 'metadataprovider_titles'") > 0;
    }
}

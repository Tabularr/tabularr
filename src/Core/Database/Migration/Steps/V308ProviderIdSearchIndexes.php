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
 * v307 to v308: indexes of `metadataprovider_titles` by the TMDB, TheTVDB, and IMDb ID each
 * provider record names, which a search of Metadata Matches by an ID reads.
 *
 * A search such as `tmdb-1399` or `tt0944947` keeps the titles whose provider records name the ID,
 * through `TitleSearch`'s subquery of the table by its ID columns. No index held those columns, so
 * the subquery read every record of the table, about 90,000 on a large library, and an ID search
 * took about 90 ms where a search by name took 34 ms. Each index holds one ID column with the
 * record's title, so the subquery finds the titles in the indexes alone, and a word of digits,
 * which may be a TMDB or a TheTVDB ID, reads both indexes. Each index is partial, because most
 * records name only some of the three IDs, and a search compares an ID with `=`, which SQLite
 * knows holds only where the ID is set.
 *
 * A database whose statistics cover the table has it analyzed again, about 20 ms on a large
 * library, so SQLite has a statistics row of each new index, as V293 does it. A database without
 * them stays without, because statistics of one table among many unanalyzed ones skew the plans of
 * the rest.
 *
 * The step changes no row. One transaction covers it, so a failure changes nothing, and a second
 * run finds the indexes and does not make them again.
 */
final class V308ProviderIdSearchIndexes implements MigrationStep
{
    /**
     * The indexes this step makes, copied from
     * {@see \App\Core\Database\Schema\CurrentSchema::PROVIDER_ID_SEARCH_INDEXES} when the step
     * shipped, so a later change to those is made by a step of its own and never changes this one.
     */
    private const array INDEXES = [
        'CREATE INDEX IF NOT EXISTS idx_metadataprovider_titles_tmdb_id
        ON metadataprovider_titles(tmdb_id, media_title_id) WHERE tmdb_id IS NOT NULL',
        'CREATE INDEX IF NOT EXISTS idx_metadataprovider_titles_tvdb_id
        ON metadataprovider_titles(tvdb_id, media_title_id) WHERE tvdb_id IS NOT NULL',
        'CREATE INDEX IF NOT EXISTS idx_metadataprovider_titles_imdb_id
        ON metadataprovider_titles(imdb_id, media_title_id) WHERE imdb_id IS NOT NULL',
    ];

    public function targetVersion(): int
    {
        return 308;
    }

    public function describe(): string
    {
        return 'Adding the indexes of the provider records by the IDs they name, which a search of Metadata Matches by an ID reads';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        foreach (self::INDEXES as $sql) {
            /* sql-identifier: INDEXES holds only literal DDL */
            if ($db->exec($sql) === false) {
                $message = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not make an index of the provider records by their IDs: ' . $message)->withCategory($category);
            }
        }
        if (self::analyzed($db) && $db->exec('ANALYZE metadataprovider_titles') === false) {
            $message = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not analyze metadataprovider_titles: ' . $message)->withCategory($category);
        }
        if ($db->exec('COMMIT') === false) {
            $message = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit the indexes of the provider records by their IDs: ' . $message)->withCategory($category);
        }

        return Result::success('Indexes of the provider records by their IDs made.', LogLevel::Debug)->withCategory($category);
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

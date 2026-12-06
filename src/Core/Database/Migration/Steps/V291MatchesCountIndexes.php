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
 * v290 to v291: two indexes that the counts of Metadata Matches read, so the counts take a
 * fraction of the time when the database is not in memory.
 *
 * The episodes each media server shows add up `leaf_count` over the series rows of
 * `mediaserver_titles`, and without an index that holds the library type and the count, the sum
 * reads every title row of each server, about 50,000 a server on a large library, which took 1.4
 * seconds on the live server. Different Seasons reads each season's episode count, which the
 * unique index of `metadataprovider_volumes` lacks, so it read a row of the table for each season.
 *
 * It makes no index on `media_titles.kind`. Without statistics, SQLite would take such an index
 * over a far more selective condition, such as a list of title ids, and read every movie and
 * series where it reads a few rows by their key.
 *
 * The step changes no row. One transaction covers it, so a failure changes nothing, and a second
 * run finds every index and makes none of them again.
 */
final class V291MatchesCountIndexes implements MigrationStep
{
    /**
     * Each index this step makes, by name, copied from
     * {@see \App\Core\Database\Schema\CurrentSchema::MATCHES_COUNT_INDEXES} when the step shipped,
     * so a later change to those is made by a step of its own and never changes this one.
     *
     * @var array<string, string>
     */
    private const array INDEXES = [
        'idx_mediaserver_titles_series_leaves' => 'CREATE INDEX IF NOT EXISTS idx_mediaserver_titles_series_leaves
        ON mediaserver_titles(connection_id, library_type, leaf_count)',
        'idx_metadataprovider_volumes_seasons' => 'CREATE INDEX IF NOT EXISTS idx_metadataprovider_volumes_seasons
        ON metadataprovider_volumes(media_title_id, connection_id, season_number, episode_count)',
    ];

    public function targetVersion(): int
    {
        return 291;
    }

    public function describe(): string
    {
        return 'Adding the indexes the counts of Metadata Matches read';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        foreach (self::INDEXES as $name => $sql) {
            /* sql-identifier: the index DDL is a literal constant of this class */
            if ($db->exec($sql) === false) {
                $message = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not make ' . LogText::name($name) . ': ' . $message)->withCategory($category);
            }
        }
        if ($db->exec('COMMIT') === false) {
            $message = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit the Metadata Matches count indexes: ' . $message)->withCategory($category);
        }

        return Result::success('Metadata Matches count indexes made.', LogLevel::Debug)->withCategory($category);
    }
}

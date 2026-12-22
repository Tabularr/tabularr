<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\Schema\TableChangeCounts;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v374 to v375: moves two of Tabularr's judgments of what its sources gave off the sources' own
 * tables, so each table of a source keeps only what the source gave. A media server row's
 * `echoes_nfo`, that the row repeats an NFO file Tabularr wrote, moves from `mediaserver_titles`,
 * `mediaserver_volumes`, and `mediaserver_entries` into {@see CurrentSchema::NFO_ECHO_TABLES}, one
 * table for each, keyed by the server row. The `id_conflict` of `metadataprovider_titles` and of
 * `nfo_titles`, that a provider's row or the NFO file names other IDs than the title's other sources,
 * which are the same judgment, move into one table, {@see CurrentSchema::TITLE_ID_CONFLICTS}, keyed by
 * the title and the source's connection, which is 0 for the NFO file.
 *
 * The step copies every row that holds 1 as it is, and a row that holds 0 gets no row, which reads as
 * 0. A provider row or an NFO file of a title that no longer exists has nothing a page reads, so it
 * gets no row either, because the new table hangs off the title. Then the step drops the five
 * columns. A column that a trigger names cannot be dropped, so the step first drops the change count
 * of `metadataprovider_titles`, which names `id_conflict`, and counts the table again without it,
 * beside the four new tables. No index names a moved column, so none is dropped.
 *
 * One transaction covers the step, so a failure changes nothing, and a second run finds the columns
 * gone and only makes the tables, the counts, and the trigger that exist already.
 */
final class V375SourceJudgmentTables implements MigrationStep
{
    /**
     * The tables this step counts, copied from {@see TableChangeCounts} when the step shipped, so a
     * later change to that list is made by a step of its own and never changes this one.
     *
     * @var array<string, array{columns: list<string>|null, inserts: bool, changed?: bool}>
     */
    private const array TABLES = [
        'metadataprovider_titles' => ['columns' => ['id', 'media_title_id', 'connection_id', 'service', 'provider_id', 'match_kind', 'match_source', 'match_scheme', 'match_external_id', 'match_score', 'title', 'original_title', 'year', 'release_date', 'original_language', 'original_language_code', 'origin_countries_json', 'spoken_languages_json', 'status', 'duration', 'certification', 'genres_json', 'studio', 'rating_tmdb', 'tvdb_id', 'tmdb_id', 'imdb_id', 'failed_at', 'failure', 'created_at', 'episode_order', 'episode_order_name', 'episode_order_request', 'episode_order_source', 'episode_order_fell_back', 'episode_orders_json', 'episodes_failure', 'poster_path', 'backdrop_path', 'artwork_flags', 'banner_path', 'summary_id', 'tagline', 'asked_language', 'asked_country', 'own_key', 'episodes_asked_language', 'episodes_own_key', 'collection', 'networks_json', 'vote_count', 'wikidata_id', 'eidr_id', 'season_count', 'series_kind', 'in_production', 'last_air_date', 'next_air_date', 'next_season_number', 'next_episode_number', 'production_countries_json', 'homepage', 'adult', 'softcore', 'collection_id', 'budget', 'box_office', 'box_office_us', 'video', 'default_order_kind', 'order_randomized', 'slug', 'airs_days_json', 'airs_time', 'fetched', 'episodes_fetched'], 'inserts' => false, 'changed' => true],
        'media_title_id_conflicts' => ['columns' => null, 'inserts' => true],
        'mediaserver_title_nfo_echoes' => ['columns' => null, 'inserts' => true],
        'mediaserver_volume_nfo_echoes' => ['columns' => null, 'inserts' => true],
        'mediaserver_entry_nfo_echoes' => ['columns' => null, 'inserts' => true],
    ];

    /** The trigger that names a moved column, which the step drops and creates again. */
    private const string COUNT_TRIGGER = 'app_table_changes_metadataprovider_titles_updated';

    public function targetVersion(): int
    {
        return 375;
    }

    public function describe(): string
    {
        return 'Moving the ID conflicts and the NFO echoes Tabularr finds into tables of their own';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return self::failure('Could not begin transaction: ' . $db->lastErrorMsg());
        }
        $failed = self::move($db, $ddl);
        if ($failed === null && $db->exec('COMMIT') === false) {
            $failed = self::failure('Could not commit: ' . $db->lastErrorMsg());
        }
        if ($failed !== null) {
            $db->exec('ROLLBACK');

            return $failed;
        }

        /** @var Result<null> */
        return Result::success('The ID conflicts and the NFO echoes Tabularr finds are in tables of their own.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Makes the tables, moves the rows, and drops the columns, or says what failed.
     *
     * @return Result<never>|null
     */
    private static function move(SqliteConnection $db, SchemaDdlOperations $ddl): ?Result
    {
        foreach (CurrentSchema::sourceJudgmentStatements() as $sql) {
            /* sql-identifier: CurrentSchema builds the DDL from its own literals */
            if ($db->exec($sql) === false) {
                return self::failure('Could not create the tables: ' . $db->lastErrorMsg());
            }
        }
        $moves = [];
        foreach (CurrentSchema::NFO_ECHO_TABLES as $rows => $echoes) {
            $moves[] = [$rows, 'echoes_nfo', 'INSERT OR IGNORE INTO ' . $echoes . ' (' . CurrentSchema::NFO_ECHO_ROW . ') SELECT id FROM ' . $rows . ' WHERE echoes_nfo = 1'];
        }
        $moves[] = ['metadataprovider_titles', 'id_conflict', 'INSERT OR IGNORE INTO media_title_id_conflicts (media_title_id, connection_id)
            SELECT media_title_id, connection_id FROM metadataprovider_titles WHERE id_conflict = 1 AND media_title_id IN (SELECT id FROM media_titles)'];
        $moves[] = ['nfo_titles', 'id_conflict', 'INSERT OR IGNORE INTO media_title_id_conflicts (media_title_id, connection_id)
            SELECT DISTINCT media_title_id, 0 FROM nfo_titles WHERE id_conflict = 1 AND media_title_id IN (SELECT id FROM media_titles)'];
        $present = array_values(array_filter($moves, static fn(array $move): bool => $ddl->columnExists($move[0], $move[1])));
        foreach ($present as [$table, $column, $sql]) {
            /* sql-identifier: the tables and columns are this step's own literals and CurrentSchema's */
            if ($db->exec($sql) === false) {
                return self::failure('Could not copy ' . $table . '.' . $column . ': ' . $db->lastErrorMsg());
            }
        }
        /* sql-identifier: the trigger name is this step's own literal */
        if ($db->exec('DROP TRIGGER IF EXISTS ' . self::COUNT_TRIGGER) === false) {
            return self::failure('Could not drop the trigger ' . self::COUNT_TRIGGER . ': ' . $db->lastErrorMsg());
        }
        foreach ($present as [$table, $column]) {
            /* sql-identifier: the tables and columns are this step's own literals and CurrentSchema's */
            if ($db->exec('ALTER TABLE ' . $table . ' DROP COLUMN ' . $column) === false) {
                return self::failure('Could not drop ' . $table . '.' . $column . ': ' . $db->lastErrorMsg());
            }
        }
        $counted = $db->prepare('UPDATE app_table_changes SET columns = :columns, changes = changes + 1 WHERE name = :name AND columns IS NOT :columns');
        if ($counted === false) {
            return Result::databaseFailure('Could not move the ID conflicts and the NFO echoes Tabularr finds into tables of their own: Could not prepare the counted columns: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $counted->bindValue(':columns', implode(',', self::TABLES['metadataprovider_titles']['columns']), SQLITE3_TEXT);
        $counted->bindValue(':name', 'metadataprovider_titles', SQLITE3_TEXT);
        if ($counted->execute() === false) {
            return self::failure('Could not name the counted columns: ' . $db->lastErrorMsg());
        }
        foreach (TableChangeCounts::statements(self::TABLES) as $sql) {
            /* sql-identifier: TableChangeCounts::statements() builds its DDL from constants */
            if ($db->exec($sql) === false) {
                return self::failure('Could not create the counts: ' . $db->lastErrorMsg());
            }
        }

        return null;
    }

    /** @return Result<never> */
    private static function failure(string $message): Result
    {
        return Result::databaseFailure('Could not move the ID conflicts and the NFO echoes Tabularr finds into tables of their own: ' . $message)->withCategory(LogCategory::forClass(self::class));
    }
}

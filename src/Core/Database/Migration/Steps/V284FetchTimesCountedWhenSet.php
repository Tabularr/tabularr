<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\Schema\TableChangeCounts;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v283 to v284: a provider fetch that writes its fetch times again moves no change count, so the
 * kept counts of Metadata Matches stay kept while Get Latest from TMDB or Get Latest from TVDB runs.
 *
 * A fetch writes `fetched_at`, `updated_at`, and the episode fetch times on every provider title,
 * season, and episode order it reads, and every other column with the value it already holds, and
 * V279 counted every update of those three tables. This step adds `fetched` and `episodes_fetched`
 * to `metadataprovider_titles`, generated columns that say whether a fetch time is set, and counts
 * an update of the three tables only when it gives a counted column a new value. The fetch times
 * themselves are no longer counted, so a read of one is never kept, while a read of `fetched` is.
 *
 * It replaces each table's update trigger, and it names the counted columns in the table's row of
 * `app_table_changes` and moves its count once, so no worker keeps a value it read under the old
 * columns. One transaction covers it, so a failure changes nothing, and a second run changes
 * nothing either.
 */
final class V284FetchTimesCountedWhenSet implements MigrationStep
{
    /**
     * The generated columns this step adds to `metadataprovider_titles`, copied from
     * {@see \App\Core\Database\Schema\CurrentSchema::PROVIDER_FETCHED_COLUMNS} when the step
     * shipped.
     *
     * @var array<string, string>
     */
    private const array FETCHED_COLUMNS = [
        'fetched'          => 'INTEGER GENERATED ALWAYS AS (fetched_at IS NOT NULL) VIRTUAL',
        'episodes_fetched' => 'INTEGER GENERATED ALWAYS AS (episodes_fetched_at IS NOT NULL) VIRTUAL',
    ];

    /**
     * The tables this step counts anew, copied from {@see TableChangeCounts} when the step
     * shipped, so a later change to that list is made by a step of its own and never changes
     * this one.
     *
     * @var array<string, array{columns: list<string>|null, inserts: bool, changed?: bool}>
     */
    private const array TABLES = [
        'metadataprovider_titles' => ['columns' => ['id', 'media_title_id', 'connection_id', 'service', 'provider_id', 'match_kind', 'match_source', 'match_scheme', 'match_external_id', 'match_score', 'id_conflict', 'title', 'original_title', 'year', 'release_date', 'original_language', 'original_language_code', 'origin_countries_json', 'spoken_languages_json', 'status', 'duration', 'certification', 'genres_json', 'studio', 'rating_tmdb', 'tvdb_id', 'tmdb_id', 'imdb_id', 'failed_at', 'failure', 'created_at', 'episode_order', 'episode_order_name', 'episode_order_request', 'episode_order_source', 'episode_order_fell_back', 'episode_orders_json', 'episodes_failure', 'episodes_fit', 'poster_path', 'backdrop_path', 'artwork_flags', 'banner_path', 'episodes_at_number', 'episodes_at_another', 'episodes_without_match', 'episode_map_key', 'summary_id', 'tagline', 'asked_language', 'asked_country', 'own_key', 'episodes_asked_language', 'episodes_own_key', 'newest_episode_fits', 'collection', 'episodes_to_review', 'networks_json', 'vote_count', 'wikidata_id', 'eidr_id', 'season_count', 'series_kind', 'in_production', 'last_air_date', 'next_air_date', 'next_season_number', 'next_episode_number', 'production_countries_json', 'homepage', 'adult', 'softcore', 'collection_id', 'budget', 'box_office', 'box_office_us', 'video', 'default_order_kind', 'order_randomized', 'slug', 'airs_days_json', 'airs_time', 'fetched', 'episodes_fetched'], 'inserts' => false, 'changed' => true],
        'metadataprovider_episode_orders' => ['columns' => ['id', 'media_title_id', 'connection_id', 'service', 'episode_order', 'order_id', 'name', 'seasons_json', 'at_number', 'at_another', 'needs_review', 'without_match', 'newest_fits', 'score_key', 'failure', 'failures', 'next_try_at', 'created_at', 'members_json'], 'inserts' => false, 'changed' => true],
        'metadataprovider_volumes' => ['columns' => ['id', 'media_title_id', 'connection_id', 'service', 'season_number', 'name', 'air_date', 'episode_count', 'created_at', 'poster_path', 'joined', 'summary_id', 'rating_tmdb'], 'inserts' => false, 'changed' => true],
    ];

    public function targetVersion(): int
    {
        return 284;
    }

    public function describe(): string
    {
        return 'Counting a provider fetch only when it changes what Tabularr holds';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        foreach (self::FETCHED_COLUMNS as $column => $definition) {
            $ddl->addGeneratedColumnIfMissing('metadataprovider_titles', $column, $definition);
        }
        $counted = $db->prepare('UPDATE app_table_changes SET columns = :columns, changes = changes + 1 WHERE name = :name AND columns IS NOT :columns');
        if ($counted === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not prepare the counted columns: ' . $error)->withCategory($category);
        }
        foreach (self::TABLES as $table => $watch) {
            /* sql-identifier: a table name from this step's own list */
            if ($db->exec('DROP TRIGGER IF EXISTS app_table_changes_' . $table . '_updated') === false) {
                $error = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not drop the update trigger of ' . $table . ': ' . $error)->withCategory($category);
            }
            $counted->bindValue(':columns', implode(',', $watch['columns']), SQLITE3_TEXT);
            $counted->bindValue(':name', $table, SQLITE3_TEXT);
            if ($counted->execute() === false) {
                $error = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not name the counted columns of ' . $table . ': ' . $error)->withCategory($category);
            }
            $counted->reset();
        }
        foreach (TableChangeCounts::statements(self::TABLES) as $sql) {
            /* sql-identifier: TableChangeCounts::statements() builds its DDL from its own constants */
            if ($db->exec($sql) === false) {
                $error = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not create the table change counts: ' . $error)->withCategory($category);
            }
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory($category);
        }

        return Result::success('Provider fetch times counted only by whether they are set.', LogLevel::Debug)->withCategory($category);
    }
}

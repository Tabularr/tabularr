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
 * v371 to v372: moves what the episode map works out for each provider row of a series, how its files
 * fit the order its episodes were fetched in and the key of what the map was last built from, from
 * `metadataprovider_titles` into `metadataprovider_episode_map_titles`, keyed by the provider row, so
 * the provider row keeps only what the provider answered and how it was asked. See
 * {@see CurrentSchema::EPISODE_MAP_TITLES}.
 *
 * The step copies every provider row that holds one of the eight values, as it is, and then drops the
 * eight columns. A column that a trigger names cannot be dropped, so the step drops the two triggers
 * that name one first: the change count of `metadataprovider_titles`, which it counts again without
 * the eight columns and counts the new table beside it, and the trigger that marks a series owed a new
 * Episode Matching group, which it creates again without `episodes_fit` and gives the new table its
 * own. No index names a moved column, so none is dropped. The year a title without one of its own
 * shows follows the Year field's own order in Metadata Priority, so the step counts the writes to that
 * setting beside the main order, which the change count of `app_settings` counted alone.
 *
 * One transaction covers the step, so a failure changes nothing, and a second run finds the columns
 * gone and only makes the table, the counts, and the triggers that exist already.
 */
final class V372EpisodeMapTitles implements MigrationStep
{
    /**
     * The columns that move, in the order the new table holds them.
     *
     * @var list<string>
     */
    private const array MOVED = [
        'episodes_fit',
        'episodes_at_number',
        'episodes_at_another',
        'episodes_at_special',
        'episodes_without_match',
        'episodes_to_review',
        'newest_episode_fits',
        'episode_map_key',
    ];

    /**
     * The tables this step counts, copied from {@see TableChangeCounts} when the step shipped, so a
     * later change to that list is made by a step of its own and never changes this one.
     *
     * @var array<string, array{columns: list<string>, inserts: bool, changed: bool, only?: non-empty-list<string>}>
     */
    private const array TABLES = [
        'app_settings' => ['columns' => ['setting_key', 'setting_value', 'deleted_at'], 'inserts' => true, 'changed' => true, 'only' => ['setting_key', 'metadata.source_precedence', 'metadata.field_precedence']],
        'metadataprovider_titles' => ['columns' => ['id', 'media_title_id', 'connection_id', 'service', 'provider_id', 'match_kind', 'match_source', 'match_scheme', 'match_external_id', 'match_score', 'id_conflict', 'title', 'original_title', 'year', 'release_date', 'original_language', 'original_language_code', 'origin_countries_json', 'spoken_languages_json', 'status', 'duration', 'certification', 'genres_json', 'studio', 'rating_tmdb', 'tvdb_id', 'tmdb_id', 'imdb_id', 'failed_at', 'failure', 'created_at', 'episode_order', 'episode_order_name', 'episode_order_request', 'episode_order_source', 'episode_order_fell_back', 'episode_orders_json', 'episodes_failure', 'poster_path', 'backdrop_path', 'artwork_flags', 'banner_path', 'summary_id', 'tagline', 'asked_language', 'asked_country', 'own_key', 'episodes_asked_language', 'episodes_own_key', 'collection', 'networks_json', 'vote_count', 'wikidata_id', 'eidr_id', 'season_count', 'series_kind', 'in_production', 'last_air_date', 'next_air_date', 'next_season_number', 'next_episode_number', 'production_countries_json', 'homepage', 'adult', 'softcore', 'collection_id', 'budget', 'box_office', 'box_office_us', 'video', 'default_order_kind', 'order_randomized', 'slug', 'airs_days_json', 'airs_time', 'fetched', 'episodes_fetched'], 'inserts' => false, 'changed' => true],
        'metadataprovider_episode_map_titles' => ['columns' => ['provider_title_id', 'episodes_fit', 'episodes_at_number', 'episodes_at_another', 'episodes_at_special', 'episodes_without_match', 'episodes_to_review', 'newest_episode_fits', 'episode_map_key'], 'inserts' => true, 'changed' => true],
    ];

    /**
     * The triggers that name a moved column, and the count triggers of `app_settings`, which count the
     * Year field's own order as well, which the step drops and creates again.
     */
    private const array TRIGGERS = [
        'app_table_changes_metadataprovider_titles_updated', 'cache_episode_order_groups_provider_changed',
        'app_table_changes_app_settings_updated', 'app_table_changes_app_settings_deleted', 'app_table_changes_app_settings_inserted',
    ];

    public function targetVersion(): int
    {
        return 372;
    }

    public function describe(): string
    {
        return 'Moving the counts Episode Matching keeps for each series into a table of their own';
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
        return Result::success('The counts Episode Matching keeps for each series are in a table of their own.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Makes the table, moves the rows, and drops the columns, or says what failed.
     *
     * @return Result<never>|null
     */
    private static function move(SqliteConnection $db, SchemaDdlOperations $ddl): ?Result
    {
        if ($db->exec(CurrentSchema::EPISODE_MAP_TITLES) === false) {
            return self::failure('Could not create the table: ' . $db->lastErrorMsg());
        }
        $present = array_values(array_filter(self::MOVED, static fn(string $column): bool => $ddl->columnExists('metadataprovider_titles', $column)));
        if ($present !== []) {
            $columns = implode(', ', $present);
            $held = implode(' OR ', array_map(static fn(string $column): string => $column . ' IS NOT NULL', $present));
            /* sql-identifier: the column names are this step's own literals */
            if ($db->exec('INSERT OR IGNORE INTO metadataprovider_episode_map_titles (provider_title_id, ' . $columns . ')
                           SELECT id, ' . $columns . ' FROM metadataprovider_titles WHERE ' . $held) === false) {
                return self::failure('Could not copy the rows: ' . $db->lastErrorMsg());
            }
        }
        foreach (self::TRIGGERS as $trigger) {
            /* sql-identifier: a trigger name of this step's own list */
            if ($db->exec('DROP TRIGGER IF EXISTS ' . $trigger) === false) {
                return self::failure('Could not drop the trigger ' . $trigger . ': ' . $db->lastErrorMsg());
            }
        }
        foreach ($present as $column) {
            /* sql-identifier: a column name of this step's own list */
            if ($db->exec('ALTER TABLE metadataprovider_titles DROP COLUMN ' . $column) === false) {
                return self::failure('Could not drop the column ' . $column . ': ' . $db->lastErrorMsg());
            }
        }
        $counted = $db->prepare('UPDATE app_table_changes SET columns = :columns, changes = changes + 1 WHERE name = :name AND columns IS NOT :columns');
        if ($counted === false) {
            return Result::databaseFailure("Could not move the counts Episode Matching keeps for each series into a table of their own: Could not prepare the counted columns: " . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $counted->bindValue(':columns', implode(',', self::TABLES['metadataprovider_titles']['columns']), SQLITE3_TEXT);
        $counted->bindValue(':name', 'metadataprovider_titles', SQLITE3_TEXT);
        if ($counted->execute() === false) {
            return self::failure('Could not name the counted columns: ' . $db->lastErrorMsg());
        }
        $groups = array_filter(
            CurrentSchema::episodeOrderGroupStatements(),
            static fn(string $sql): bool => str_starts_with($sql, 'CREATE TRIGGER IF NOT EXISTS cache_episode_order_groups_provider_changed'),
        );
        foreach ([...TableChangeCounts::statements(self::TABLES), ...$groups, ...CurrentSchema::episodeMapGroupStatements()] as $sql) {
            /* sql-identifier: TableChangeCounts::statements() and CurrentSchema build their DDL from constants */
            if ($db->exec($sql) === false) {
                return self::failure('Could not create the counts and the triggers: ' . $db->lastErrorMsg());
            }
        }

        return null;
    }

    /** @return Result<never> */
    private static function failure(string $message): Result
    {
        return Result::databaseFailure('Could not move the counts Episode Matching keeps for each series into a table of their own: ' . $message)->withCategory(LogCategory::forClass(self::class));
    }
}

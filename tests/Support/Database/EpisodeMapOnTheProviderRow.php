<?php

declare(strict_types=1);

namespace Tests\Support\Database;

use App\Core\Database\Migration\Steps\V373EpisodeMapTitles;
use App\Core\Database\Schema\TableChangeCounts;
use App\Core\Database\SqliteConnection;
use PHPUnit\Framework\Assert;

/**
 * Puts the episode map's columns back on `metadataprovider_titles` of a freshly built database, so a
 * test of a step older than {@see V373EpisodeMapTitles} meets the provider row as that step was
 * written against, with the counts and the key on the row. The new table stays, because nothing
 * older reads it.
 */
final class EpisodeMapOnTheProviderRow
{
    /**
     * The columns V373 moved, as the steps that added them defined them.
     *
     * @var array<string, string>
     */
    public const array COLUMNS = [
        'episodes_fit'           => 'INTEGER CHECK (episodes_fit IN (0, 1))',
        'episodes_at_number'     => 'INTEGER',
        'episodes_at_another'    => 'INTEGER',
        'episodes_without_match' => 'INTEGER',
        'episode_map_key'        => 'TEXT',
        'newest_episode_fits'    => 'INTEGER CHECK (newest_episode_fits IN (0, 1))',
        'episodes_to_review'     => 'INTEGER',
        'episodes_at_special'    => 'INTEGER',
    ];

    /** The columns `metadataprovider_titles` counted before V373, which named seven of the eight. */
    public const array COUNTED = ['id', 'media_title_id', 'connection_id', 'service', 'provider_id', 'match_kind', 'match_source', 'match_scheme', 'match_external_id', 'match_score', 'id_conflict', 'title', 'original_title', 'year', 'release_date', 'original_language', 'original_language_code', 'origin_countries_json', 'spoken_languages_json', 'status', 'duration', 'certification', 'genres_json', 'studio', 'rating_tmdb', 'tvdb_id', 'tmdb_id', 'imdb_id', 'failed_at', 'failure', 'created_at', 'episode_order', 'episode_order_name', 'episode_order_request', 'episode_order_source', 'episode_order_fell_back', 'episode_orders_json', 'episodes_failure', 'episodes_fit', 'poster_path', 'backdrop_path', 'artwork_flags', 'banner_path', 'episodes_at_number', 'episodes_at_another', 'episodes_without_match', 'episode_map_key', 'summary_id', 'tagline', 'asked_language', 'asked_country', 'own_key', 'episodes_asked_language', 'episodes_own_key', 'newest_episode_fits', 'collection', 'episodes_to_review', 'networks_json', 'vote_count', 'wikidata_id', 'eidr_id', 'season_count', 'series_kind', 'in_production', 'last_air_date', 'next_air_date', 'next_season_number', 'next_episode_number', 'production_countries_json', 'homepage', 'adult', 'softcore', 'collection_id', 'budget', 'box_office', 'box_office_us', 'video', 'default_order_kind', 'order_randomized', 'slug', 'airs_days_json', 'airs_time', 'fetched', 'episodes_fetched'];

    public static function main(SqliteConnection $db): void
    {
        foreach (self::COLUMNS as $column => $definition) {
            Assert::assertTrue($db->exec('ALTER TABLE metadataprovider_titles ADD COLUMN ' . $column . ' ' . $definition), $db->lastErrorMsg());
        }
    }

    /**
     * Gives `app_settings` the count triggers it had before V373, which counted the rows of the main
     * order of Metadata Priority alone.
     */
    public static function settingsCounts(SqliteConnection $db): void
    {
        foreach (['inserted', 'updated', 'deleted'] as $event) {
            Assert::assertTrue($db->exec('DROP TRIGGER app_table_changes_app_settings_' . $event), $db->lastErrorMsg());
        }
        $statements = TableChangeCounts::statements(['app_settings' => ['columns' => ['setting_key', 'setting_value', 'deleted_at'], 'inserts' => true, 'changed' => true, 'only' => ['setting_key', 'metadata.source_precedence']]]);
        foreach (array_slice($statements, 1) as $sql) {
            Assert::assertTrue($db->exec($sql), $db->lastErrorMsg() . ': ' . $sql);
        }
    }

    /**
     * Makes a freshly built database what V373 meets: no table of the map's rows, the columns on the
     * provider row, its change count naming them, and the grouping trigger that reads `episodes_fit`.
     */
    public static function whole(SqliteConnection $db): void
    {
        $statements = [];
        foreach (['inserted', 'changed', 'deleted'] as $event) {
            $statements[] = 'DROP TRIGGER cache_episode_order_groups_map_' . $event;
        }
        foreach (['inserted', 'updated', 'deleted'] as $event) {
            $statements[] = 'DROP TRIGGER app_table_changes_metadataprovider_episode_map_titles_' . $event;
        }
        $statements[] = 'DROP TRIGGER app_table_changes_metadataprovider_titles_updated';
        $statements[] = 'DROP TRIGGER cache_episode_order_groups_provider_changed';
        $statements[] = "DELETE FROM app_table_changes WHERE name = 'metadataprovider_episode_map_titles'";
        $statements[] = 'DROP TABLE metadataprovider_episode_map_titles';
        foreach ($statements as $sql) {
            Assert::assertTrue($db->exec($sql), $db->lastErrorMsg() . ': ' . $sql);
        }
        self::main($db);
        self::settingsCounts($db);
        $statements = [
            "UPDATE app_table_changes SET columns = '" . implode(',', self::COUNTED) . "' WHERE name = 'metadataprovider_titles'",
            ...array_slice(TableChangeCounts::statements(['metadataprovider_titles' => ['columns' => self::COUNTED, 'inserts' => false, 'changed' => true]]), 1),
            "CREATE TRIGGER cache_episode_order_groups_provider_changed
    AFTER UPDATE OF media_title_id, connection_id, service, episodes_fetched_at, episode_order, episode_order_source, episodes_fit ON metadataprovider_titles
    WHEN OLD.media_title_id IS NOT NEW.media_title_id OR OLD.connection_id IS NOT NEW.connection_id OR OLD.service IS NOT NEW.service OR OLD.episode_order IS NOT NEW.episode_order OR OLD.episode_order_source IS NOT NEW.episode_order_source OR OLD.episodes_fit IS NOT NEW.episodes_fit OR (OLD.episodes_fetched_at IS NULL) IS NOT (NEW.episodes_fetched_at IS NULL)
    BEGIN
        INSERT INTO cache_episode_order_groups (media_title_id, review_group, sort_title, owed)
        SELECT id, NULL, COALESCE(title, ''), 1 FROM media_titles WHERE id = OLD.media_title_id AND kind = 'series'
        ON CONFLICT(media_title_id) DO UPDATE SET owed = 1 WHERE owed = 0;
        INSERT INTO cache_episode_order_groups (media_title_id, review_group, sort_title, owed)
        SELECT id, NULL, COALESCE(title, ''), 1 FROM media_titles WHERE id = NEW.media_title_id AND kind = 'series'
        ON CONFLICT(media_title_id) DO UPDATE SET owed = 1 WHERE owed = 0;
    END",
        ];
        foreach ($statements as $sql) {
            Assert::assertTrue($db->exec($sql), $db->lastErrorMsg() . ': ' . $sql);
        }
    }
}

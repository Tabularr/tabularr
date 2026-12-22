<?php

declare(strict_types=1);

namespace Tests\Support\Database;

use App\Core\Database\Migration\Steps\V375SourceJudgmentTables;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\NfoSchema;
use App\Core\Database\Schema\TableChangeCounts;
use App\Core\Database\SqliteConnection;
use PHPUnit\Framework\Assert;

/**
 * Puts `echoes_nfo` back on the media server rows and `id_conflict` back on the provider rows and the
 * NFO files' rows of a freshly built database, so a test of a step older than
 * {@see V375SourceJudgmentTables} meets the rows as that step was written against, with the provider
 * rows' change count naming `id_conflict`.
 */
final class SourceJudgmentsOnTheSourceRows
{
    /** The type V174MetadataProviderTitles gave the provider row's `id_conflict`. */
    public const string PROVIDER_ID_CONFLICT = 'INTEGER NOT NULL DEFAULT 0 CHECK (id_conflict IN (0, 1))';

    /** The tables V375 made, each of which counts its writes. */
    private const array TABLES = ['media_title_id_conflicts', 'mediaserver_title_nfo_echoes', 'mediaserver_volume_nfo_echoes', 'mediaserver_entry_nfo_echoes'];

    /** The columns `metadataprovider_titles` counted before V375, as V373 named them. */
    public const array COUNTED = ['id', 'media_title_id', 'connection_id', 'service', 'provider_id', 'match_kind', 'match_source', 'match_scheme', 'match_external_id', 'match_score', 'id_conflict', 'title', 'original_title', 'year', 'release_date', 'original_language', 'original_language_code', 'origin_countries_json', 'spoken_languages_json', 'status', 'duration', 'certification', 'genres_json', 'studio', 'rating_tmdb', 'tvdb_id', 'tmdb_id', 'imdb_id', 'failed_at', 'failure', 'created_at', 'episode_order', 'episode_order_name', 'episode_order_request', 'episode_order_source', 'episode_order_fell_back', 'episode_orders_json', 'episodes_failure', 'poster_path', 'backdrop_path', 'artwork_flags', 'banner_path', 'summary_id', 'tagline', 'asked_language', 'asked_country', 'own_key', 'episodes_asked_language', 'episodes_own_key', 'collection', 'networks_json', 'vote_count', 'wikidata_id', 'eidr_id', 'season_count', 'series_kind', 'in_production', 'last_air_date', 'next_air_date', 'next_season_number', 'next_episode_number', 'production_countries_json', 'homepage', 'adult', 'softcore', 'collection_id', 'budget', 'box_office', 'box_office_us', 'video', 'default_order_kind', 'order_randomized', 'slug', 'airs_days_json', 'airs_time', 'fetched', 'episodes_fetched'];

    /** Adds the five columns as the steps that added them defined them. */
    public static function columns(SqliteConnection $db): void
    {
        $statements = ['ALTER TABLE metadataprovider_titles ADD COLUMN id_conflict ' . self::PROVIDER_ID_CONFLICT, 'ALTER TABLE nfo_titles ADD COLUMN id_conflict ' . NfoSchema::ID_CONFLICT];
        foreach (CurrentSchema::MEDIASERVER_ECHO_TABLES as $table) {
            $statements[] = 'ALTER TABLE ' . $table . ' ADD COLUMN echoes_nfo ' . CurrentSchema::MEDIASERVER_ECHOES_NFO;
        }
        foreach ($statements as $sql) {
            Assert::assertTrue($db->exec($sql), $db->lastErrorMsg() . ': ' . $sql);
        }
    }

    /**
     * Makes a freshly built database what V375 meets: none of its tables, the five columns on the
     * rows, and the provider rows' change count naming `id_conflict`.
     */
    public static function whole(SqliteConnection $db): void
    {
        $statements = ['DROP TRIGGER media_title_id_conflicts_provider_deleted', 'DROP TRIGGER app_table_changes_metadataprovider_titles_updated'];
        foreach (self::TABLES as $table) {
            foreach (['inserted', 'updated', 'deleted'] as $event) {
                $statements[] = 'DROP TRIGGER app_table_changes_' . $table . '_' . $event;
            }
            $statements[] = "DELETE FROM app_table_changes WHERE name = '" . $table . "'";
            $statements[] = 'DROP TABLE ' . $table;
        }
        foreach ($statements as $sql) {
            Assert::assertTrue($db->exec($sql), $db->lastErrorMsg() . ': ' . $sql);
        }
        self::columns($db);
        $statements = [
            "UPDATE app_table_changes SET columns = '" . implode(',', self::COUNTED) . "' WHERE name = 'metadataprovider_titles'",
            ...array_slice(TableChangeCounts::statements(['metadataprovider_titles' => ['columns' => self::COUNTED, 'inserts' => false, 'changed' => true]]), 1),
        ];
        foreach ($statements as $sql) {
            Assert::assertTrue($db->exec($sql), $db->lastErrorMsg() . ': ' . $sql);
        }
    }
}

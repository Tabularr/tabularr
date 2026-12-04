<?php

declare(strict_types=1);

namespace App\MediaTable\Fields;

use App\Core\Utils\Cast;
use App\MediaServer\Support\MediaServerColumnGroups;
use App\MediaServer\Support\MediaServerWinningRow;
use App\MetadataProvider\Support\MetadataProviderColumnGroups;
use App\MetadataProvider\Support\MetadataProviderWinningRow;
use App\Nfo\Source\NfoColumnGroups;
use App\Nfo\Source\NfoWinningRow;

/**
 * Defines the scalar fields available as operands in media table comparisons.
 * A domain identifies values with the same meaning and canonical unit.
 * Expressions use only identifiers resolved from the server catalog.
 */
final class FieldComparisonCatalog
{
    /** @var array<string, list<string>> */
    private const array SCALAR_FIELDS = [
        'title' => [
            'title', 'original_title', 'title_path', 'kind', 'artist', 'sub_type', 'release_date', 'release_year',
            'original_language', 'status', 'duration', 'certification', 'studio', 'collection', 'tagline', 'summary',
            'rating_imdb', 'rating_tmdb', 'rating_rt_critic', 'rating_rt_audience', 'rating_metacritic', 'tag_count',
            'musicbrainz_artist_id', 'musicbrainz_release_group_id', 'musicbrainz_release_id',
        ],
        'mediamanager_title' => [
            'title', 'slug', 'title_sort', 'original_title', 'status', 'year', 'release_date',
            'home_release_date', 'duration', 'certification', 'studio', 'collection', 'original_language', 'metadata_language',
            'episode_order', 'episode_order_name', 'summary', 'monitored',
            'quality_profile', 'rating_imdb', 'rating_tmdb', 'rating_metacritic', 'rating_rt_critic',
            'rating_community', 'remote_added_at', 'sub_type', 'artist_title', 'musicbrainz_artist_id',
            'musicbrainz_release_group_id',
        ],
        'general' => [
            'video_count', 'audio_count', 'text_count', 'image_count', 'menu_count', 'other_count',
            'file_extension', 'format', 'format_version', 'format_profile', 'codec_id_compatible',
            'file_size', 'duration', 'overall_bit_rate_mode', 'overall_bit_rate', 'frame_count',
            'stream_size', 'header_size', 'data_size', 'footer_size', 'is_streamable', 'title',
            'encoded_date', 'tagged_date', 'encoded_application', 'encoded_application_name',
            'encoded_application_version', 'encoded_library', 'encoded_library_name',
        ],
        'music' => [
            'album', 'album_performer', 'track_title', 'track_position_total', 'part_position_total',
            'original_year', 'cover', 'musicbrainz_artist_id', 'musicbrainz_album_artist_id',
            'musicbrainz_release_id', 'musicbrainz_release_group_id',
        ],
        'release' => ['resolution', 'quality_name', 'release_group', 'edition', 'proper', 'repack'],
        'mediamanager_file' => [
            'remote_added_at', 'release_group', 'quality_name', 'quality_resolution',
            'quality_cutoff_not_met', 'edition',
        ],
    ];

    /** @var list<string> */
    private const array MEDIA_SERVER_TITLE_SCALARS = [
        'title', 'title_sort', 'original_title', 'artist_title', 'studio', 'content_rating', 'year',
        'originally_available_at', 'summary', 'tagline', 'rating_critic', 'rating_audience',
        'rating_imdb', 'rating_tmdb', 'rating_rt_critic', 'rating_rt_audience', 'leaf_count',
        'child_count', 'has_trailer', 'remote_added_at',
    ];

    /**
     * The metadata provider title fields a comparison may read. `episode_order` is left out,
     * because the provider's `aired` and Sonarr's `official` are different vocabularies.
     *
     * @var list<string>
     */
    private const array METADATA_PROVIDER_TITLE_SCALARS = [
        'title', 'original_title', 'year', 'release_date', 'original_language', 'status', 'duration',
        'certification', 'studio', 'rating_tmdb', 'tvdb_id', 'tmdb_id', 'imdb_id', 'summary', 'tagline',
        'collection',
    ];

    /** The NFO title fields a comparison may read. The status is left out, because a file writes its tool's word. */
    private const array NFO_TITLE_SCALARS = [
        'title', 'original_title', 'title_sort', 'year', 'release_date', 'duration', 'studio', 'collection', 'tagline', 'summary',
        'rating_imdb', 'rating_tmdb', 'rating_rt_critic', 'rating_rt_audience', 'rating_metacritic', 'tvdb_id', 'tmdb_id', 'imdb_id',
        'artist', 'musicbrainz_artist_id', 'musicbrainz_release_group_id', 'musicbrainz_release_id',
    ];

    /**
     * Assigns one domain to columns that hold the same value under different names.
     * The key is the source and field. A media-server title field is keyed under
     * `media_server_title`, which covers every service, and a metadata provider title field
     * under `metadata_provider_title`, which covers every provider. An entry here takes
     * precedence over the type-derived domain and admits a calculated field the type rules
     * exclude.
     *
     * @var array<string, string>
     */
    private const array SHARED_DOMAINS = [
        // Servarr lowercases a sort title and drops its article, where a media server keeps
        // both, so the two `title_sort` columns share a name and not a meaning.
        'mediamanager_title.title_sort' => 'media-manager-sort-title',
        'file.file_extension' => 'extension',
        'general.file_extension' => 'extension',
        'title.certification' => 'certification',
        'mediamanager_title.certification' => 'certification',
        'media_server_title.content_rating' => 'certification',
        'metadata_provider_title.certification' => 'certification',
        // A provider answers its date as `YYYY-MM-DD` text, compared as an instant.
        'metadata_provider_title.release_date' => 'timestamp',
        'title.tvdb_id' => 'tvdb-id',
        'metadata_provider_title.tvdb_id' => 'tvdb-id',
        'title.tmdb_id' => 'tmdb-id',
        'metadata_provider_title.tmdb_id' => 'tmdb-id',
        'title.imdb_id' => 'imdb-id',
        'metadata_provider_title.imdb_id' => 'imdb-id',
        'title.artist' => 'artist-name',
        'mediamanager_title.artist_title' => 'artist-name',
        'media_server_title.artist_title' => 'artist-name',
        'music.album_performer' => 'artist-name',
        'metadata_provider_title.artist' => 'artist-name',
        'metadata_provider_title.musicbrainz_artist_id' => 'musicbrainz-artist',
        'metadata_provider_title.musicbrainz_release_group_id' => 'musicbrainz-release-group',
        'metadata_provider_title.musicbrainz_release_id' => 'musicbrainz-release',
        'music.album' => 'title-text',
        'music.track_title' => 'title-text',
        'music.original_year' => 'year',
        'music.track_position_total' => 'count',
        'music.part_position_total' => 'count',
        'media_server_title.originally_available_at' => 'timestamp',
        'title.musicbrainz_artist_id' => 'musicbrainz-artist',
        'mediamanager_title.musicbrainz_artist_id' => 'musicbrainz-artist',
        'music.musicbrainz_artist_id' => 'musicbrainz-artist',
        'music.musicbrainz_album_artist_id' => 'musicbrainz-artist',
        'title.musicbrainz_release_group_id' => 'musicbrainz-release-group',
        'mediamanager_title.musicbrainz_release_group_id' => 'musicbrainz-release-group',
        'music.musicbrainz_release_group_id' => 'musicbrainz-release-group',
        'title.musicbrainz_release_id' => 'musicbrainz-release',
        'music.musicbrainz_release_id' => 'musicbrainz-release',
        'release.resolution' => 'resolution',
        'mediamanager_file.quality_resolution' => 'resolution',
        'release.quality_name' => 'quality-name',
        'mediamanager_file.quality_name' => 'quality-name',
        'release.release_group' => 'release-group',
        'mediamanager_file.release_group' => 'release-group',
        'release.edition' => 'edition',
        'mediamanager_file.edition' => 'edition',
        'calc_file.duplicate_group_size' => 'count',
        'calc_general.track_count_total' => 'count',
        'calc_general.language_count_all' => 'count',
        'calc_audio.max_channels' => 'channels',
        'calc_audio.min_channels' => 'channels',
        'calc_title.completion_percent' => 'completion-percent',
        'calc_volume.completion_percent' => 'completion-percent',
        'calc_title.file_size_deviation_pct' => 'size-deviation-percent',
        'calc_volume.file_size_deviation_pct' => 'size-deviation-percent',
    ];

    /**
     * The value kind and percentage capability of each non-text domain.
     * A domain absent here is text unless it names a rating scale.
     *
     * @var array<string, array{0: string, 1: bool}>
     */
    private const array DOMAINS = [
        'bytes' => ['number', true],
        'seconds' => ['number', true],
        'bitrate' => ['number', true],
        'count' => ['number', true],
        'channels' => ['number', true],
        'timestamp' => ['number', false],
        'year' => ['number', false],
        'tvdb-id' => ['number', false],
        'tmdb-id' => ['number', false],
        'resolution' => ['number', false],
        'completion-percent' => ['number', false],
        'size-deviation-percent' => ['number', false],
        'boolean' => ['boolean', false],
    ];

    /** @var array<string, string> */
    private const array ALIASES = [
        'file' => 'mf',
        'general' => 'mg',
        'title' => 'mt',
        'mediamanager_title' => 'mmt',
        'music' => 'mm',
        'release' => 'mfr',
        'mediamanager_file' => 'mmf',
    ];

    /** @return array{domain: string, kind: string, percent: bool}|null */
    public static function field(string $source, string $field): ?array
    {
        $meta = MediaTableMetadata::filterFields()[$source . '.' . $field] ?? null;
        if (!is_array($meta)) {
            return null;
        }

        $server = MediaServerColumnGroups::parse($source);
        if ($server !== null && $server['grain'] !== 'title') {
            return null;
        }
        $isNfoTitle = $source === NfoColumnGroups::TITLE;
        $provider = MetadataProviderColumnGroups::parse($source);
        if ($isNfoTitle && !in_array($field, self::NFO_TITLE_SCALARS, true)) {
            return null;
        }
        if ($provider !== null && ($provider['grain'] !== 'title' || !in_array($field, self::METADATA_PROVIDER_TITLE_SCALARS, true))) {
            return null;
        }
        $sharedSource = match (true) {
            $server !== null => 'media_server_title',
            $provider !== null, $isNfoTitle => 'metadata_provider_title',
            default => $source,
        };
        $shared = self::SHARED_DOMAINS[$sharedSource . '.' . $field] ?? null;
        if ($shared !== null) {
            return self::describe($shared);
        }

        if (CalculatedFieldCatalog::isCalculatedSource($source)) {
            if (str_contains($field, 'deviation') || str_contains($field, 'percent')) {
                return null;
            }
            return self::typedField(Cast::toString($meta['type'] ?? ''), $field);
        }

        if ($source === 'file') {
            return match ($field) {
                'filename' => self::describe('filename'),
                'file_path' => self::describe('path'),
                'file_size' => self::describe('bytes'),
                'file_mtime', 'created_at' => self::describe('timestamp'),
                default => null,
            };
        }

        $isSourceTitle = $server !== null || $provider !== null || $isNfoTitle;
        if (!isset(self::SCALAR_FIELDS[$source]) && !$isSourceTitle) {
            return null;
        }
        if (($meta['json_blob'] ?? false) === true
            || in_array(Cast::toString($meta['value_type'] ?? ''), ['id_map', 'name_map'], true)
            || (!$isSourceTitle && !in_array($field, self::SCALAR_FIELDS[$source], true))
            || ($server !== null && !in_array($field, self::MEDIA_SERVER_TITLE_SCALARS, true))) {
            return null;
        }
        if (in_array($field, ['release_year', 'year'], true)) {
            return self::describe('year');
        }
        if (str_starts_with($field, 'rating_')) {
            return self::describe($field);
        }

        return self::typedField(Cast::toString($meta['type'] ?? ''), $field, Cast::toString($meta['value_type'] ?? ''));
    }

    /** @return array{domain: string, kind: string, percent: bool}|null */
    private static function typedField(string $type, string $field, string $valueType = ''): ?array
    {
        if (in_array($type, ['bytes', 'seconds', 'bitrate'], true)) {
            return self::describe($type);
        }
        if ($type === 'integer' && (str_ends_with($field, '_count') || str_starts_with($field, 'count_'))) {
            return self::describe('count');
        }
        if ($type === 'unix_timestamp') {
            return self::describe('timestamp');
        }
        if ($type === 'boolean') {
            return self::describe('boolean');
        }
        if (in_array($type, ['text', 'filename'], true)) {
            return self::describe($field === 'title'
                ? 'title-text'
                : ($valueType === 'enum' ? 'enum:' . $field : 'text:' . $field));
        }

        return null;
    }

    /** @return array{domain: string, kind: string, percent: bool} */
    private static function describe(string $domain): array
    {
        [$kind, $percent] = self::DOMAINS[$domain] ?? [str_starts_with($domain, 'rating_') ? 'number' : 'text', false];

        return ['domain' => $domain, 'kind' => $kind, 'percent' => $percent];
    }

    /** Returns a catalog expression for one scalar operand. */
    public static function expression(string $source, string $field): ?string
    {
        $meta = self::field($source, $field);
        if ($meta === null) {
            return null;
        }
        if (CalculatedFieldCatalog::isCalculatedSource($source)) {
            return CalculatedFieldCatalog::expression($source, $field);
        }
        if ($source === 'title' && $field === 'tag_count') {
            return '(SELECT COUNT(DISTINCT _fct.tag_id) FROM media_title_tags _fct'
                . ' WHERE _fct.media_title_id = mt.id)';
        }
        $physical = MediaColumnReferenceCatalog::physicalColumn($source, $field);
        $server = MediaServerColumnGroups::parse($source);
        $provider = MetadataProviderColumnGroups::parse($source);
        if ($server !== null) {
            $column = MediaServerWinningRow::titleWinningColumnSubquery($physical, 'mt.id', $server['service']);
        } elseif ($provider !== null) {
            $column = MetadataProviderWinningRow::titleColumnSubquery($physical, 'mt.id', $provider['type']);
        } elseif ($source === NfoColumnGroups::TITLE) {
            $column = NfoWinningRow::titleColumnSubquery($physical, 'mt.id');
        } else {
            $alias = self::ALIASES[$source] ?? null;
            if ($alias === null) {
                return null;
            }
            $column = TitleDetailFields::alias($source, $field, $alias) . '."' . $physical . '"';
        }
        $column = MediaColumnReferenceCatalog::fieldValueSql($source, $field, $column);

        $epochStored = (MediaTableMetadata::filterFields()[$source . '.' . $field]['epoch_stored'] ?? false) === true;
        if ($meta['domain'] === 'timestamp' && !$epochStored) {
            return 'CAST(' . FilterDate::instantSql($column) . ' AS INTEGER)';
        }
        return $column;
    }
}

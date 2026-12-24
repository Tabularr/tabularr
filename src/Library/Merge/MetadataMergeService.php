<?php

declare(strict_types=1);

namespace App\Library\Merge;

use App\Config\Model\MediaKind;
use App\Config\Model\MetadataSource;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatement;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\StoredJsonProblem;
use App\Core\Utils\TitleNormalizer;
use App\Library\EpisodeGuard\EpisodeGuard;
use App\Library\Identity\ChangedRows;
use App\Library\Identity\StackedFilmName;
use App\Library\MetadataChoices\MetadataChoiceResolver;
use App\Library\MetadataChoices\MetadataChoiceSet;
use App\Library\MetadataChoices\ResolvedMetadataChoices;
use App\Library\Scanner\FolderIdParser;
use App\Library\Scanner\TitleMetadataParser;
use App\Library\TitleNames\AlbumTagName;
use App\Library\ValueObjects\TitleMetadata;
use App\MediaInfo\Parsing\MultiValueSplitter;
use App\MediaInfo\Parsing\ReleaseKindVocabulary;
use App\MediaManager\MediaManagerWinningRow;
use App\MediaServer\MediaServerService;
use App\MediaServer\Repositories\MediaServerAnotherWorkRepository;
use App\MediaServer\Repositories\MediaServerNfoEchoRepository;
use App\MediaServer\Support\MediaServerNfoEcho;
use App\MediaServer\Support\MediaServerProviderEcho;
use App\MediaServer\Support\MediaServerWinningRow;
use App\MetadataProvider\EpisodeMap\EpisodeMapBuilder;
use App\MetadataProvider\EpisodeMap\EpisodeProof;
use App\MetadataProvider\MetadataProviderAnchors;
use App\MetadataProvider\MetadataProviderIdChanges;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderAnchor;
use App\MetadataProvider\Models\MetadataProviderMatchKind;
use App\MetadataProvider\NextEpisode\NextEpisodeUpkeep;
use App\MetadataProvider\NfoIds\NfoAlbumIdConflicts;
use App\MetadataProvider\NfoIds\NfoIdConflictFlags;
use App\MetadataProvider\NfoIds\NfoUnheldIds;
use App\MetadataProvider\Support\MetadataProviderWinningRow;
use App\Nfo\Source\NfoFilledMask;
use App\Nfo\Source\NfoOwnRow;
use App\Nfo\Source\NfoSource;
use App\Nfo\Source\NfoTitleValues;
use App\Nfo\Source\NfoWinningRow;

/**
 * Materializes the canonical title values from the per-source satellites,
 * `mediamanager_titles` and `mediaserver_titles`, using a deterministic precedence merge. The
 * name, year, artist and external ids land on `media_titles`, and the descriptive values on
 * `media_title_details`. See docs/METADATA_SOURCES.md "The merge rule".
 *
 * Per canonical field, the first non-NULL value in `metadata.source_precedence` order wins,
 * and a list is never additively merged. The merge is local and makes no API call, is
 * idempotent, and writes a row only when a value changes, so `updated_at` stays honest. It
 * runs at the end of every sync and re-runs when the precedence setting changes, so changing
 * precedence never requires a re-sync.
 *
 * The sources are Servarr, through `mediamanager_titles` and `mediamanager_entries`, NFO files, through
 * `nfo_*`, mediainfo, and one entry per media server, through `mediaserver_*` scoped by `service`.
 * Each contributes through its own winning satellite row, from the lowest `connection_id` that is on
 * and not deleted, so a Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby connection that is turned off
 * gives nothing while its rows stay. An NFO file's
 * row is the one `is_winner` marks, and is joined only while a library path reads its NFO files.
 *
 * A media server row that repeats an NFO file Tabularr wrote gives nothing, as
 * {@see MediaServerNfoEcho} says. The file itself comes last, under every source that answers, as
 * {@see NfoOwnRow} says, so a value whose last source it is stays, and no other does.
 *
 * Each media server is its own precedence entry, because Plex, Jellyfin and Emby can hold the
 * same title at once: they are three views of one library rather than three disjoint
 * catalogs. Collapsing them into a single `mediaserver` source would make an ordering such as
 * Plex dominant with Jellyfin filling the gaps inexpressible, so each ranks separately in
 * `metadata.source_precedence` and gets its own service-scoped join. Every service is joined
 * on every merge. See {@see mediaServerSources()}.
 *
 * Each metadata provider is a source of its own too, through `metadataprovider_titles` scoped
 * by `service`, read from the provider's lowest connection that is on and not deleted, so a
 * provider none of whose connections is on gives nothing. A provider row matched by search gives no title, year or id until a person
 * confirms it, so a wrong match cannot reach a file name. A field may carry its own order in
 * `metadata.field_precedence`, which overrides the main order for that field alone.
 *
 * A title a person made choices for ranks its sources by them, as {@see ChosenSourceOrders} does. A
 * movie or a series that uses its original title takes the first original title in that order.
 *
 * A provider's episodes join a title's entries through the episode map, which the merge brings up
 * to date first, so a provider that numbers a series differently still names the right episodes.
 * A season joins where its files are that season's episodes. See docs/METADATA_PROVIDERS.md
 * "The episode map".
 */
class MetadataMergeService
{
    /**
     * Each canonical title column and the per-source satellite column it comes from,
     * for the sources whose columns are source-specific.
     *
     * The media-server half is not written here. {@see titleFieldMap()} folds it in per
     * service from {@see MEDIA_SERVER_TITLE_COLUMNS}, because all three services read the same
     * `mediaserver_titles` columns and only the alias differs. Three near-identical entries
     * per field would let a new media server join the catalog and contribute nothing.
     *
     * A source that does not contribute a field is absent from its map, and the merge then
     * leaves that field to the other sources, or NULL when none provide it. An external ID
     * uses the current canonical value as a non-destructive fallback when every participating
     * source omits it.
     *
     * @var array<string, array<string, string>>
     */
    private const array TITLE_FIELD_MAP_BASE = [
        'title'              => [MetadataSource::SERVARR => 's_title', MetadataSource::MEDIAINFO => 'm_album'],
        'release_date'       => [MetadataSource::SERVARR => 's_release_date'],
        'release_year'       => [MetadataSource::SERVARR => 's_year'],
        'original_language'  => [MetadataSource::SERVARR => 's_lang'],
        'status'             => [MetadataSource::SERVARR => 's_status'],
        'duration'           => [MetadataSource::SERVARR => 's_duration'],
        'certification'      => [MetadataSource::SERVARR => 's_cert'],
        'genres_json'        => [MetadataSource::SERVARR => 's_genres'],
        'studio'             => [MetadataSource::SERVARR => 's_studio'],
        'rating_imdb'        => [MetadataSource::SERVARR => 's_rating_imdb'],
        'rating_tmdb'        => [MetadataSource::SERVARR => 's_rating_tmdb'],
        'rating_rt_critic'   => [MetadataSource::SERVARR => 's_rating_rt_critic'],
        'rating_rt_audience' => [],
        'rating_metacritic'  => [MetadataSource::SERVARR => 's_rating_metacritic'],
        'tvdb_id'            => [MetadataSource::SERVARR => 's_tvdb_id'],
        'tmdb_id'            => [MetadataSource::SERVARR => 's_tmdb_id'],
        'imdb_id'            => [MetadataSource::SERVARR => 's_imdb_id'],
        'tvmaze_id'          => [MetadataSource::SERVARR => 's_tvmaze_id'],
        // The music canonical fields, with mediainfo as a third source.
        // The media manager's release-group id is Lidarr's album id, and the specific release
        // id comes only from tags. The artist comes from the media manager's artist_title, a
        // media server's artist_title, or mediainfo's album_performer.
        'artist'                       => [MetadataSource::SERVARR => 's_artist_title',                MetadataSource::MEDIAINFO => 'm_album_performer'],
        'release_kind'                 => [MetadataSource::SERVARR => 's_sub_type',                    MetadataSource::MEDIAINFO => 'm_release_type'],
        'musicbrainz_artist_id'        => [MetadataSource::SERVARR => 's_musicbrainz_artist_id',        MetadataSource::MEDIAINFO => 'm_mb_artist_id'],
        'musicbrainz_release_group_id' => [MetadataSource::SERVARR => 's_musicbrainz_release_group_id', MetadataSource::MEDIAINFO => 'm_mb_release_group_id'],
        'musicbrainz_release_id'       => [MetadataSource::MEDIAINFO => 'm_mb_release_id'],
        'summary_id'         => [MetadataSource::SERVARR => 's_summary_id'],
        'tagline'            => [],
        'original_title'     => [MetadataSource::SERVARR => 's_original_title'],
        'countries_json'     => [],
        'collection'         => [MetadataSource::SERVARR => 's_collection'],
    ];

    /**
     * Each canonical title field and the `mediaserver_titles` column every media
     * server fills it from.
     *
     * One map serves three services, because the divergences between them were measured as
     * fill rate and id format rather than a different column, so a per-service map would
     * encode a difference that does not exist.
     *
     * `rating_imdb`, `rating_tmdb` and the `rating_rt_*` pair stay listed even though only
     * Plex fills them. An always-NULL column falls through the precedence walk, and a uniform
     * map is what makes the fold safe.
     *
     * @var array<string, string>
     */
    private const array MEDIA_SERVER_TITLE_COLUMNS = [
        'title'              => 'title',
        'release_date'       => 'originally_available_at',
        'release_year'       => 'year',
        'certification'      => 'content_rating',
        'genres_json'        => 'genres_json',
        'studio'             => 'studio',
        'rating_imdb'        => 'rating_imdb',
        'rating_tmdb'        => 'rating_tmdb',
        'rating_rt_critic'   => 'rating_rt_critic',
        'rating_rt_audience' => 'rating_rt_audience',
        'tvdb_id'            => 'tvdb_id',
        'tmdb_id'            => 'tmdb_id',
        'imdb_id'            => 'imdb_id',
        'tvmaze_id'          => 'tvmaze_id',
        'artist'             => 'artist_title',
        'summary_id'         => 'summary_id',
        'tagline'            => 'tagline',
        'original_title'     => 'original_title',
        'collection'         => 'collection',
    ];

    /**
     * The media server columns above that are read from another column, as an expression over the
     * row's alias. A server lists collections, and a title's collection is the first one.
     *
     * @var array<string, string>
     */
    private const array MEDIA_SERVER_TITLE_EXPRESSIONS = [
        'collection' => "CASE WHEN json_valid(%1\$s.collections_json) THEN json_extract(%1\$s.collections_json, '$[0]') END",
    ];

    /**
     * Each canonical media_entries column and the per-source satellite column it comes from.
     * {@see memberFieldMap()} folds in the media-server half.
     *
     * @var array<string, array<string, string>>
     */
    private const array MEMBER_FIELD_MAP_BASE = [
        'name'         => [MetadataSource::SERVARR => 's_name'],
        'release_date' => [MetadataSource::SERVARR => 's_release_date'],
        'duration'     => [MetadataSource::SERVARR => 's_duration'],
        'summary_id'   => [MetadataSource::SERVARR => 's_summary_id'],
    ];

    /** @var array<string, string> canonical media_entries field ← `mediaserver_entries` column */
    private const array MEDIA_SERVER_MEMBER_COLUMNS = [
        'name'         => 'title',
        'release_date' => 'originally_available_at',
        'summary_id'   => 'summary_id',
    ];

    /**
     * Each canonical media_volumes column and the per-source satellite column it comes from.
     * Servarr has nothing at the volume level, so the base map is empty.
     *
     * @var array<string, array<string, string>>
     */
    private const array GROUP_FIELD_MAP_BASE = [
        'name'       => [],
        'summary_id' => [],
    ];

    /** @var array<string, string> canonical media_volumes field ← `mediaserver_volumes` column */
    private const array MEDIA_SERVER_VOLUME_COLUMNS = [
        'name'       => 'title',
        'summary_id' => 'summary_id',
    ];

    /**
     * Each canonical title field and the `metadataprovider_titles` column every metadata
     * provider fills it from.
     *
     * @var array<string, string>
     */
    private const array METADATA_PROVIDER_TITLE_COLUMNS = [
        'title'             => 'title',
        'release_date'      => 'release_date',
        'release_year'      => 'year',
        'original_language' => 'original_language',
        'status'            => 'status',
        'duration'          => 'duration',
        'certification'     => 'certification',
        'genres_json'       => 'genres_json',
        'studio'            => 'studio',
        'rating_tmdb'       => 'rating_tmdb',
        'tvdb_id'           => 'tvdb_id',
        'tmdb_id'           => 'tmdb_id',
        'imdb_id'           => 'imdb_id',
        'original_title'    => 'original_title',
        'countries_json'    => 'origin_countries_json',
        'summary_id'        => 'summary_id',
        'tagline'           => 'tagline',
        'collection'        => 'collection',
    ];

    /** @var array<string, string> canonical media_entries field ← `metadataprovider_entries` column */
    private const array METADATA_PROVIDER_MEMBER_COLUMNS = [
        'name'         => 'name',
        'release_date' => 'air_date',
        'duration'     => 'duration',
        'summary_id'   => 'summary_id',
    ];

    /** @var array<string, string> canonical media_volumes field ← `metadataprovider_volumes` column */
    private const array METADATA_PROVIDER_VOLUME_COLUMNS = [
        'name'       => 'name',
        'summary_id' => 'summary_id',
    ];

    /** @var array<string, string> canonical title field ← the column of the title's NFO file, {@see nfoTitleSql()} */
    private const array NFO_TITLE_COLUMNS = [
        'title'              => 'title',
        'release_date'       => 'release_date',
        'release_year'       => 'year',
        'status'             => 'status',
        'duration'           => 'duration',
        'certification'      => 'certification',
        'genres_json'        => 'genres_json',
        'studio'             => 'studio',
        'rating_imdb'        => 'rating_imdb',
        'rating_tmdb'        => 'rating_tmdb',
        'rating_rt_critic'   => 'rating_rt_critic',
        'rating_rt_audience' => 'rating_rt_audience',
        'rating_metacritic'  => 'rating_metacritic',
        'tvdb_id'            => 'tvdb_id',
        'tmdb_id'            => 'tmdb_id',
        'imdb_id'            => 'imdb_id',
        'tvmaze_id'          => 'tvmaze_id',
        'summary_id'         => 'summary_id',
        'tagline'            => 'tagline',
        'original_title'     => 'original_title',
        'countries_json'     => 'countries_json',
        'collection'         => 'collection_title',
        'artist'                       => 'artist',
        'release_kind'                 => 'album_type',
        'musicbrainz_artist_id'        => 'musicbrainz_artist_id',
        'musicbrainz_release_group_id' => 'musicbrainz_release_group_id',
        'musicbrainz_release_id'       => 'musicbrainz_release_id',
    ];

    /** The NFO title columns the row holds under another name until {@see withNfoValues()} reads them. */
    private const array NFO_PREPARED_COLUMNS = ['certification' => 'certifications_json'];

    /** @var array<string, string> canonical media_entries field ← `nfo_entries` column */
    private const array NFO_MEMBER_COLUMNS = [
        'name'         => 'title',
        'release_date' => 'release_date',
        'duration'     => 'duration',
        'summary_id'   => 'summary_id',
    ];

    /** @var array<string, string> canonical media_volumes field ← the column of the season's NFO files */
    private const array NFO_VOLUME_COLUMNS = [
        'name'       => 'title',
        'summary_id' => 'summary_id',
    ];

    /** The ids an NFO file loses together where the others give another id of one kind. */
    private const array NFO_ID_FIELDS = ['tvdb_id', 'tmdb_id', 'imdb_id', 'tvmaze_id', 'musicbrainz_artist_id', 'musicbrainz_release_group_id', 'musicbrainz_release_id'];

    /** The ids of an album's NFO file, which a file that names another album's release loses. */
    private const array NFO_MUSIC_ID_COLUMNS = ['musicbrainz_artist_id', 'musicbrainz_release_group_id', 'musicbrainz_release_id'];

    /** The row key {@see withNfoValues()} keeps the ids a title may not take from its file under. */
    private const string REFUSED_NFO_IDS = 'refused_nfo_ids';

    /** The ids a title takes from its folder's name. */
    private const array FOLDER_ID_FIELDS = ['tvdb_id', 'tmdb_id'];

    /**
     * The `metadataprovider_titles` columns that identify a title, and its release date, which a
     * row matched by search leaves out until a person confirms it. The date goes with the year,
     * because Bulk Rename, an NFO file, and the other work paths read the title's own date, and a
     * guess must never reach them. {@see \App\MetadataProvider\Support\ShownTitleIdentity} shows
     * the provider's year and date to a person instead.
     *
     * @var list<string>
     */
    private const array METADATA_PROVIDER_IDENTITY_COLUMNS = ['title', 'original_title', 'year', 'release_date', 'tvdb_id', 'tmdb_id', 'imdb_id'];

    /**
     * The id columns, which a row on an NFO file's id leaves out too. A title is found again and
     * paired by its ids, and an NFO file changes neither.
     *
     * @var list<string>
     */
    private const array METADATA_PROVIDER_ID_COLUMNS = ['tvdb_id', 'tmdb_id', 'imdb_id'];

    /**
     * The fields a title falls back to its path for, rather than to its stored value, when it is
     * merged after a source's data was removed. The path names only the title, year, artist, TVDB
     * id, and TMDB id, so the rest fall back to nothing.
     */
    private const array PATH_FALLBACK_FIELDS = [
        'title', 'release_year', 'artist', 'tvdb_id', 'tmdb_id', 'imdb_id', 'tvmaze_id', 'release_kind',
        'musicbrainz_artist_id', 'musicbrainz_release_group_id', 'musicbrainz_release_id',
    ];

    /** The canonical title fields `media_titles` holds, and the type each binds as. */
    private const array TITLE_COLUMN_TYPES = [
        'title'                        => SQLITE3_TEXT,
        'release_year'                 => SQLITE3_INTEGER,
        'tvdb_id'                      => SQLITE3_INTEGER,
        'tmdb_id'                      => SQLITE3_INTEGER,
        'imdb_id'                      => SQLITE3_TEXT,
        'tvmaze_id'                    => SQLITE3_INTEGER,
        'artist'                       => SQLITE3_TEXT,
        'musicbrainz_artist_id'        => SQLITE3_TEXT,
        'musicbrainz_release_group_id' => SQLITE3_TEXT,
        'musicbrainz_release_id'       => SQLITE3_TEXT,
    ];

    /** The canonical title fields `media_title_details` holds, and the type each binds as. */
    private const array DETAIL_COLUMN_TYPES = [
        'release_date'       => SQLITE3_TEXT,
        'original_language'  => SQLITE3_TEXT,
        'status'             => SQLITE3_TEXT,
        'duration'           => SQLITE3_FLOAT,
        'certification'      => SQLITE3_TEXT,
        'genres_json'        => SQLITE3_TEXT,
        'studio'             => SQLITE3_TEXT,
        'rating_imdb'        => SQLITE3_FLOAT,
        'rating_tmdb'        => SQLITE3_FLOAT,
        'rating_rt_critic'   => SQLITE3_INTEGER,
        'rating_rt_audience' => SQLITE3_INTEGER,
        'rating_metacritic'  => SQLITE3_INTEGER,
        'release_kind'       => SQLITE3_TEXT,
        'summary_id'         => SQLITE3_INTEGER,
        'tagline'            => SQLITE3_TEXT,
        'original_title'     => SQLITE3_TEXT,
        'countries_json'     => SQLITE3_TEXT,
        'collection'         => SQLITE3_TEXT,
        'first_source'          => SQLITE3_TEXT,
        'metadata_choices_json' => SQLITE3_TEXT,
        'metadata_sources_json' => SQLITE3_TEXT,
    ];

    /** The fields that keep their stored value where no source gives one. */
    private const array KEPT_FIELDS = [
        'tvdb_id', 'tmdb_id', 'imdb_id', 'tvmaze_id',
        'title', 'release_year',
        'artist', 'release_kind',
        'musicbrainz_artist_id', 'musicbrainz_release_group_id', 'musicbrainz_release_id',
    ];

    /** The canonical title fields that are JSON lists, which a source gives only when not empty. */
    private const array JSON_LIST_FIELDS = ['genres_json', 'countries_json'];

    /**
     * The summary a statement writes. The merge reads the id before its transaction, and the
     * sweep may have removed a string no row held any longer, so a removed id writes NULL.
     */
    private const string SUMMARY_ID_SQL = '(SELECT id FROM shared_strings WHERE id = :summary_id)';

    /** The canonical title fields whose change owes a metadata provider fetch, and their schemes. */
    private const array PROVIDER_ANCHOR_FIELDS = ['tvdb_id' => ExternalIdScheme::Tvdb, 'tmdb_id' => ExternalIdScheme::Tmdb, 'imdb_id' => ExternalIdScheme::Imdb];

    /** @var array<string, array<string, string>>|null pure fold of the const maps above and the media server types */
    private static ?array $titleFieldMapMemo = null;

    /** @var array<string, array<string, string>>|null */
    private static ?array $memberFieldMapMemo = null;

    /** @var array<string, array<string, string>>|null */
    private static ?array $groupFieldMapMemo = null;

    // The field maps, which fold over the constants above.
    //
    // Each is computed from const arrays and the media server types alone, whose descriptors
    // come from code and are identical on every boot, so memoizing it on a static is safe
    // under FrankenPHP worker mode. No config, request, clock or database input can go stale.
    //
    // A media server's alias stem and result-column prefix is its descriptor's table alias,
    // the one the media table uses. It never collides with the non-media-server prefixes `s_`
    // for servarr and `m_` for mediainfo, which is why Emby is `eb` rather than `e`.

    /**
     * The sources that can give a canonical title field, as {@see MetadataSource} values.
     *
     * @return list<string>
     */
    public static function sourcesOf(string $field): array
    {
        return array_keys(self::titleFieldMap()[$field] ?? []);
    }

    /**
     * The ratings whose 0 is none. Radarr sends 0 for a film nobody rated, and neither IMDb nor TMDB lets
     * anybody rate below 1, so the next source's rating fills the field. A Rotten Tomatoes or Metacritic
     * score of 0 is a score.
     */
    private const array UNRATED_AT_ZERO = ['rating_imdb', 'rating_tmdb'];

    /**
     * The names whose value no source gives when it holds an ID token such as `{tmdb-413576}`. A
     * Jellyfin that cannot reach TMDB, as on a sealed machine, names the new item of a replaced
     * file after its raw folder, `1 1 (2018) {tmdb-413576}`, and a title shown and searched for
     * under that name is found by no other server and reads wrong to a person.
     */
    private const array NAMES_WITHOUT_ID_TOKENS = ['title', 'original_title'];

    /** @return array<string, array<string, string>> */
    private static function titleFieldMap(): array
    {
        return self::$titleFieldMapMemo ??= self::withNfoSource(
            self::withMetadataProviderSources(self::withMediaServerSources(self::TITLE_FIELD_MAP_BASE, self::MEDIA_SERVER_TITLE_COLUMNS)),
            self::NFO_TITLE_COLUMNS,
        );
    }

    /**
     * Folds the NFO files' column into each field they fill.
     *
     * @param array<string, array<string, string>> $base
     * @param array<string, string> $columns canonical field → column
     * @return array<string, array<string, string>>
     */
    private static function withNfoSource(array $base, array $columns): array
    {
        foreach ($columns as $canonicalField => $column) {
            $base[$canonicalField][MetadataSource::NFO] = 'nfo_' . $column;
        }

        return $base;
    }

    /**
     * The select columns and join of the NFO file that speaks for a title. An id only an address names,
     * or that another title's file names too, reads as NULL, because it is no title's.
     *
     * @return array{select: list<string>, join: string}
     */
    private static function nfoTitleSql(): array
    {
        $select = [
            'nfot.id AS nfo_row_id',
            'nfot.nfo_file_id AS nfo_file_id',
            // Several folders may hold editions of one album, so a release group repeats by itself.
            '(nfot.musicbrainz_release_id IS NOT NULL AND EXISTS (SELECT 1 FROM nfo_titles nfor WHERE nfor.is_winner = 1'
                . ' AND nfor.musicbrainz_release_id = nfot.musicbrainz_release_id AND nfor.media_title_id <> mt.id)) AS nfo_release_repeats',
        ];
        foreach (self::NFO_TITLE_COLUMNS as $column) {
            $column = self::NFO_PREPARED_COLUMNS[$column] ?? $column;
            $value = 'nfot.' . $column;
            if (in_array($column, self::METADATA_PROVIDER_ID_COLUMNS, true)) {
                $value = 'CASE WHEN EXISTS (SELECT 1 FROM json_each(' . self::jsonList('nfot.address_ids_json') . ") WHERE value = '" . substr($column, 0, -strlen('_id')) . "')"
                    . ' OR ' . self::nfoIdRepeats($column) . ' THEN NULL ELSE ' . $value . ' END';
            } elseif ($column === 'tvmaze_id') {
                // No index finds TVmaze's id, and a file copied to another title repeats the others.
                $value = 'CASE WHEN ' . $value . ' IS NULL OR ' . implode(' OR ', array_map(self::nfoIdRepeats(...), self::METADATA_PROVIDER_ID_COLUMNS))
                    . ' THEN NULL ELSE ' . $value . ' END';
            } elseif ($column === 'studio') {
                // An album's label stands where Plex and Jellyfin name it.
                $value = 'COALESCE(nfot.record_label, nfot.studio)';
            }
            $select[] = $value . ' AS nfo_' . $column;
        }

        return [
            'select' => $select,
            'join'   => "\n                LEFT JOIN nfo_titles nfot ON nfot.media_title_id = mt.id AND nfot.is_winner = 1",
        ];
    }

    /**
     * Whether another title's file names the id of the title's own file, as SQL. TMDB and TheTVDB
     * number movies and shows apart, and an IMDb id names one work of either kind.
     */
    private static function nfoIdRepeats(string $column): string
    {
        $scheme = substr($column, 0, -strlen('_id'));

        return 'EXISTS (SELECT 1 FROM nfo_titles nfor JOIN media_titles nform ON nform.id = nfor.media_title_id WHERE nfor.is_winner = 1'
            . ' AND nfor.' . $column . ' = nfot.' . $column . ' AND nfor.media_title_id <> mt.id'
            . ' AND NOT EXISTS (SELECT 1 FROM json_each(' . self::jsonList('nfor.address_ids_json') . ") WHERE value = '" . $scheme . "')"
            . ($column === 'imdb_id' ? '' : ' AND nform.kind = mt.kind') . ')';
    }

    /**
     * A title row with what its NFO file says in the merge's words. A file that gives another id than
     * the media manager, than every media server where the manager gives none, than the metadata
     * provider's record where no server gives one either, or than the folder's name after them, may be
     * of another work, so none of its ids counts. An id its provider answered it holds nothing under
     * counts no more. They are kept under {@see REFUSED_NFO_IDS}.
     *
     * @param array<string, mixed> $row
     * @param list<string> $unheld The fields of the second kind.
     * @param bool|null $releaseRefused Whether another album's file names the file's release and that
     *        album differs, or null where any such album refuses it.
     * @return array<string, mixed>
     */
    private static function withNfoValues(array $row, string $certificationCountry, array $unheld = [], ?bool $releaseRefused = null): array
    {
        if (($row['nfo_row_id'] ?? null) === null) {
            return $row;
        }
        $row['nfo_status'] = NfoTitleValues::status(RowCast::nullableString($row['nfo_status'] ?? null), RowCast::string($row['title_kind'] ?? null));
        $row['nfo_countries_json'] = NfoTitleValues::countries(RowCast::nullableString($row['nfo_countries_json'] ?? null));
        $row['nfo_certification'] = NfoTitleValues::certification(RowCast::nullableString($row['nfo_certifications_json'] ?? null), $certificationCountry);
        $row['nfo_album_type'] = NfoTitleValues::albumType(RowCast::nullableString($row['nfo_album_type'] ?? null));
        $ids = [];
        foreach (self::NFO_ID_FIELDS as $field) {
            $ids[$field] = strtolower(RowCast::string($row['nfo_' . $field] ?? null));
        }
        if (RowCast::int($row['nfo_release_repeats'] ?? null) === 1 && ($releaseRefused ?? true)) {
            foreach (self::NFO_MUSIC_ID_COLUMNS as $refused) {
                $row['nfo_' . $refused] = null;
            }

            return [...$row, self::REFUSED_NFO_IDS => $ids];
        }
        foreach ($ids as $field => $id) {
            $others = self::otherIds($row, $field);
            if ($id !== '' && $others !== [] && !in_array($id, $others, true)) {
                // Another release of the same album is no other work, and its group holds.
                if ($field === 'musicbrainz_release_id') {
                    $row['nfo_' . $field] = null;

                    return [...$row, self::REFUSED_NFO_IDS => [$field => $id]];
                }
                foreach (array_keys($ids) as $refused) {
                    $row['nfo_' . $refused] = null;
                }

                return [...$row, self::REFUSED_NFO_IDS => $ids];
            }
        }
        foreach ($unheld as $field) {
            $row['nfo_' . $field] = null;
        }

        return $unheld === [] ? $row : [...$row, self::REFUSED_NFO_IDS => array_intersect_key($ids, array_flip($unheld))];
    }

    /**
     * The id fields of each title's file that their provider answered it holds nothing under, by title id.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<int, list<string>>
     */
    private function unheldNfoIds(array $rows): array
    {
        $ids = [];
        $named = [];
        foreach ($rows as $row) {
            $kind = MediaKind::fromTitleKind(RowCast::nullableString($row['title_kind'] ?? null));
            foreach (self::PROVIDER_ANCHOR_FIELDS as $field => $scheme) {
                $id = RowCast::string($row['nfo_' . $field] ?? null);
                if ($kind !== null && $id !== '') {
                    $ids[] = ['kind' => $kind, 'scheme' => $scheme, 'id' => $id];
                    $named[MetadataProviderAnchors::conversionKey($kind, $scheme, $id)][] = [RowCast::int($row['title_id'] ?? null), $field];
                }
            }
        }
        $read = $this->nfoUnheldIds?->among($ids)->log($this->resultHandler, __METHOD__);
        $unheld = [];
        foreach ($read !== null && $read->isSuccess() ? array_intersect_key($named, $read->getValue()) : [] as $titles) {
            foreach ($titles as [$titleId, $field]) {
                $unheld[$titleId][] = $field;
            }
        }

        return $unheld;
    }

    /**
     * The id the title's media manager gives, or each media server's where it gives none, or each
     * metadata provider's of its own kind, or the folder's where none of them does.
     *
     * @param array<string, mixed> $row
     * @return list<string>
     */
    private static function otherIds(array $row, string $field): array
    {
        $columns = self::titleFieldMap()[$field] ?? [];
        $idOf = static fn(string $source): string => strtolower(RowCast::string($row[$columns[$source] ?? ''] ?? null));
        $manager = $idOf(MetadataSource::SERVARR);
        if ($manager !== '') {
            return [$manager];
        }
        $servers = array_values(array_filter(array_map(static fn(MediaServerService $service): string => $idOf($service->value), self::mediaServerSources()), static fn(string $id): bool => $id !== ''));
        if ($servers !== []) {
            return $servers;
        }

        // The tags of an album's own tracks name its release group and its release. Their artist may be
        // a track's alone.
        if ($field === 'musicbrainz_release_group_id' || $field === 'musicbrainz_release_id') {
            return MultiValueSplitter::split($idOf(MetadataSource::MEDIAINFO));
        }

        // A row of a provider's own kind gives its id unless it stands on a file's, or on a search
        // nobody confirmed. One on the file's id followed a folder's id that led nowhere.
        $providers = [];
        $followsTheFile = false;
        foreach (ConnectionRole::MetadataProvider->types() as $type) {
            if (($row[$type . '_own_id_field'] ?? null) === $field) {
                $providers[] = $idOf($type);
                $followsTheFile = $followsTheFile || ($row[$type . '_match_source'] ?? null) === MetadataProviderAnchor::NFO_SOURCE;
            }
        }
        $providers = array_values(array_filter($providers, static fn(string $id): bool => $id !== ''));
        $folder = $providers === [] && !$followsTheFile ? self::folderIds($row)[$field] ?? '' : '';

        return $folder === '' ? $providers : [$folder];
    }

    /**
     * The ids in the title folder's name, by field.
     *
     * @param array<string, mixed> $row
     * @return array<string, string>
     */
    private static function folderIds(array $row): array
    {
        $ids = [];
        foreach (FolderIdParser::parse(RowCast::string($row['title_path'] ?? null)) as $scheme => $id) {
            $ids[$scheme . '_id'] = (string) $id;
        }

        return $ids;
    }

    /**
     * What a field no source gives keeps: its stored value, or the folder's id in place of one that the
     * title's NFO file gave and gives no longer, because it is another work's.
     *
     * @param array<string, mixed> $row
     */
    private static function keptValue(array $row, string $field): mixed
    {
        $stored = $row[$field] ?? null;
        $refused = $row[self::REFUSED_NFO_IDS] ?? null;
        $refusedId = is_array($refused) ? RowCast::string($refused[$field] ?? null) : '';
        if ($refusedId === '' || strtolower(RowCast::string($stored)) !== $refusedId) {
            return $stored;
        }
        $folder = self::folderIds($row)[$field] ?? '';

        return in_array($field, self::FOLDER_ID_FIELDS, true) || $folder === $refusedId ? ($folder === '' ? null : $folder) : null;
    }

    /**
     * Folds one `{type} => {type}_{column}` entry per metadata provider into a field map.
     *
     * @param array<string, array<string, string>> $base
     * @param array<string, string> $columns canonical field → provider satellite column
     * @return array<string, array<string, string>>
     */
    private static function withMetadataProviderSources(array $base, array $columns = self::METADATA_PROVIDER_TITLE_COLUMNS): array
    {
        $out = $base;
        foreach ($columns as $canonicalField => $column) {
            foreach (ConnectionRole::MetadataProvider->types() as $type) {
                if (MetadataSource::from($type)->mayGive($canonicalField)) {
                    $out[$canonicalField][$type] = $type . '_' . $column;
                }
            }
        }

        return $out;
    }

    /**
     * The select columns and join of one metadata provider. The winning row is the lowest
     * connection that is on, as {@see MetadataProviderWinningRow} decides. An identity column of a search match, its release date included, reads as NULL, and so does an id column of
     * a match on an NFO file's id.
     *
     * @return array{select: list<string>, join: string}
     */
    private static function metadataProviderSql(string $type, string $serviceParameter): array
    {
        $alias = $type . 't';
        $select = [
            $alias . '.id AS ' . $type . '_row_id',
            $alias . '.match_source AS ' . $type . '_match_source',
            'CASE ' . $alias . '.provider_id WHEN CAST(' . $alias . ".tmdb_id AS TEXT) THEN 'tmdb_id' WHEN CAST(" . $alias . ".tvdb_id AS TEXT) THEN 'tvdb_id' END AS " . $type . '_own_id_field',
        ];
        foreach (array_unique(self::METADATA_PROVIDER_TITLE_COLUMNS) as $column) {
            $value = $alias . '.' . $column;
            if (in_array($column, self::METADATA_PROVIDER_IDENTITY_COLUMNS, true)) {
                $fromFile = in_array($column, self::METADATA_PROVIDER_ID_COLUMNS, true) ? ' OR ' . $alias . ".match_source = '" . MetadataProviderAnchor::NFO_SOURCE . "'" : '';
                $value = 'CASE WHEN ' . $alias . ".match_kind = '" . MetadataProviderMatchKind::Search->value . "'" . $fromFile . ' THEN NULL ELSE ' . $value . ' END';
            }
            $select[] = $value . ' AS ' . $type . '_' . $column;
        }

        return [
            'select' => $select,
            'join'   => "\n                LEFT JOIN metadataprovider_titles " . $alias . ' ON ' . $alias
                . '.id = ' . MetadataProviderWinningRow::rowIdSql('mt.id', $serviceParameter),
        ];
    }

    /** @return array<string, array<string, string>> */
    private static function memberFieldMap(): array
    {
        return self::$memberFieldMapMemo ??= self::withNfoSource(self::withMetadataProviderSources(
            self::withMediaServerSources(self::MEMBER_FIELD_MAP_BASE, self::MEDIA_SERVER_MEMBER_COLUMNS),
            self::METADATA_PROVIDER_MEMBER_COLUMNS,
        ), self::NFO_MEMBER_COLUMNS);
    }

    /** @return array<string, array<string, string>> */
    private static function groupFieldMap(): array
    {
        return self::$groupFieldMapMemo ??= self::withNfoSource(self::withMetadataProviderSources(
            self::withMediaServerSources(self::GROUP_FIELD_MAP_BASE, self::MEDIA_SERVER_VOLUME_COLUMNS),
            self::METADATA_PROVIDER_VOLUME_COLUMNS,
        ), self::NFO_VOLUME_COLUMNS);
    }

    /**
     * Folds one `{service} => {prefix}_{column}` entry per media server into a base field map,
     * so `pickValue()`'s precedence walk finds every service by its own name.
     *
     * @param array<string, array<string, string>> $base            canonical field → source → result column
     * @param array<string, string>                $satelliteColumns canonical field → satellite column
     * @return array<string, array<string, string>>
     */
    private static function withMediaServerSources(array $base, array $satelliteColumns): array
    {
        $out = $base;
        foreach ($satelliteColumns as $canonicalField => $column) {
            foreach (self::mediaServerSources() as $service) {
                if (MetadataSource::from($service->value)->mayGive($canonicalField)) {
                    $out[$canonicalField][$service->value] = $service->tableAlias() . '_' . $column;
                }
            }
        }

        return $out;
    }

    /**
     * The media servers the merge joins, which is all of them on every merge.
     *
     * Joining only the services that had synced, derived from `mediaserver_libraries`, is
     * wrong twice over. A database can hold satellite rows whose library registry row was
     * pruned or never written, and the service then stops contributing to the merge with no
     * error. The saving is also imaginary, because `idx_mediaserver_titles_media_title` makes
     * each per-service winning-row subquery an index seek that finds nothing for an unsynced
     * service, so an unused join costs one empty seek per title.
     *
     * @return list<MediaServerService>
     */
    private static function mediaServerSources(): array
    {
        return MediaServerService::cases();
    }

    /**
     * The select columns of a media server's row. Where `$echoAlias` names the join of
     * {@see MediaServerProviderEcho::join()}, the columns of the fields in `$echoFields` read NULL in a
     * library whose agent holds Tabularr's metadata provider, because they repeat what it sent.
     *
     * @param array<string, string> $satelliteColumns
     * @param array<string, string> $expressions
     * @param list<string> $echoFields
     * @return list<string> the distinct result columns a media-server alias contributes
     */
    private static function mediaServerSelectColumns(string $prefix, string $alias, array $satelliteColumns, array $expressions = [], ?string $echoAlias = null, array $echoFields = []): array
    {
        $seen = [];
        $echoes = $echoAlias === null ? [] : array_flip(array_values(array_intersect_key($satelliteColumns, array_flip($echoFields))));
        $out = [$alias . '.id AS ' . $prefix . '_row_id'];
        foreach ($satelliteColumns as $column) {
            if (isset($seen[$column])) {
                continue;
            }
            $seen[$column] = true;
            $value = isset($expressions[$column]) ? sprintf($expressions[$column], $alias) : $alias . '.' . $column;
            $out[] = ($echoAlias !== null && isset($echoes[$column]) ? MediaServerProviderEcho::column($value, $echoAlias) : $value) . ' AS ' . $prefix . '_' . $column;
        }

        return $out;
    }

    /** The alias of the join that says whether a media server's row repeats Tabularr's metadata provider, or null for a server it never does. */
    private static function providerEchoAlias(MediaServerService $service, string $alias): ?string
    {
        return MediaServerProviderEcho::applies($service) ? $alias . 'pe' : null;
    }

    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;
    private readonly SqliteTransactionRunner $transactionRunner;
    private readonly UntranslatedText $untranslated;

    public function __construct(
        MainDatabase                          $mainDatabase,
        SqliteRunnerFactory                      $sqliteRunnerFactory,
        private readonly MetadataSourcePrecedence $precedence,
        private readonly ResultHandler           $resultHandler,
        private readonly LoggerInterface         $logger,
        private readonly ?MetadataProviderIdChanges $metadataProviderIdChanges = null,
        private readonly ?TitleMetadataParser $titleParser = null,
        private readonly LanguageUtils $languages = new LanguageUtils(),
        private readonly ?MediaServerAnotherWorkRepository $serverItems = null,
        private readonly ?EpisodeMapBuilder $episodeMap = null,
        private readonly ?EpisodeGuard $episodeGuard = null,
        private readonly ?NextEpisodeUpkeep $nextEpisodes = null,
        private readonly ?MetadataChoiceResolver $choices = null,
        private readonly ?NfoSource $nfoSource = null,
        private readonly ?MediaServerNfoEchoRepository $nfoEchoes = null,
        private readonly ?NfoIdConflictFlags $nfoIdConflicts = null,
        private readonly ?NfoUnheldIds $nfoUnheldIds = null,
        private readonly ?NfoAlbumIdConflicts $nfoReleaseCopies = null,
        private readonly ?MediaTitleOwedMergeRepository $owedMerges = null,
        private readonly ?StackedFilmName $stackedFilmName = null,
    ) {
        $this->untranslated = new UntranslatedText($this->languages);
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
        $this->transactionRunner = $sqliteRunnerFactory->createTransactionRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Recomputes the canonical columns for every title.
     *
     * Resolves the id list and hands it to {@see mergeTitles()}, so the work is chunked like
     * every scoped merge and never holds the whole library in memory. It runs inside a web
     * worker from the Settings precedence save, under the Caddyfile memory limit.
     *
     * @param (callable(int, int, int, int): void)|null $onChunk Called after each chunk with
     *        (chunks done, chunks total, titles done, titles total), so a caller with a
     *        progress line can report it.
     * @param ChangedRows|null $changes Takes every row the merge changed.
     * @return Result<int> number of titles whose canonical row changed
     */
    public function mergeAll(?callable $onChunk = null, ?ChangedRows $changes = null): Result
    {
        // `/* plan-audit-allow */`: reading every title id is this method's contract, so
        // QueryPlanAuditor's SCAN advisory names the one thing that cannot change. The scan
        // is also the optimal walk, because `id` is an INTEGER PRIMARY KEY, so `ORDER BY id`
        // is the rowid order the table is stored in and costs no sort. It took about 6 ms for
        // 13,800 ids on a large library, which is why this collects ids rather than
        // rows.
        $idsResult = $this->sqliteStatementRunner->fetchColumnList(
            'SELECT /* plan-audit-allow */ id FROM media_titles ORDER BY id',
            [],
            'mergeAll ids',
            LogCategory::forClass(self::class),
        );
        $this->resultHandler->log($idsResult, __METHOD__);
        if ($idsResult->isFailure()) {
            return Result::databaseFailure($idsResult->getMessage());
        }

        return $this->mergeTitles(
            array_values(array_filter($idsResult->getValue(), static fn(int $id): bool => $id > 0)),
            $onChunk,
            $changes,
        );
    }

    /**
     * Recomputes the canonical columns for the given title ids, chunked so a large id list
     * does not overflow the prepared-statement variable limit. An empty list does nothing.
     *
     * @param list<int> $titleIds
     * @param (callable(int, int, int, int): void)|null $onChunk Called after each chunk with
     *        (chunks done, chunks total, titles done, titles total).
     * @param ChangedRows|null $changes Takes every row the merge changed.
     * @param bool $judgeServers False while renamed files wait to be recorded as awaited on the media
     *        servers, because no server has read them since, so what it showed before says nothing of them
     *        and each series keeps its wrong episode marks. The read the rename owes each server, or the
     *        final merge of the scan that found it, judges them.
     * @return Result<int> number of titles whose canonical row changed
     */
    public function mergeTitles(array $titleIds, ?callable $onChunk = null, ?ChangedRows $changes = null, bool $judgeServers = true): Result
    {
        if ($titleIds === []) {
            return Result::successWithInt(0, 'No titles to merge.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $titleIds = $this->withReleaseSharers($titleIds);

        // A merge reports its position, because it is otherwise indistinguishable from a
        // hang. One chunk costs about 111 s on a large library, and a whole-library
        // merge held one scan on a single unchanging line for 5.3 hours. The counter is the
        // only evidence the pass is alive.
        $written = 0;
        $chunks = array_chunk($titleIds, SettingsRegistry::METADATA_MERGE_CHUNK);
        $chunkTotal = count($chunks);
        foreach ($chunks as $index => $chunk) {
            $result = $this->merge(array_values($chunk), false, $changes, $judgeServers);
            if ($result->isFailure()) {
                return $result;
            }
            $written += $result->getValue();
            if ($onChunk !== null) {
                $onChunk($index + 1, $chunkTotal, min(count($titleIds), ($index + 1) * SettingsRegistry::METADATA_MERGE_CHUNK), count($titleIds));
            }
        }

        return Result::successWithInt($written, sprintf('Merge updated %s.', CountFormatter::withNoun($written, 'canonical row', 'canonical rows')), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Merges titles a source's data was just removed from, so no canonical column keeps a value
     * only the removed data supplied.
     *
     * A title with no source row left is merged too, where {@see mergeTitles()} leaves it as it
     * is. Its title, year and ids that no source names fall back to what its path gives, as a scan
     * would write them, rather than to the stored value.
     *
     * @param list<int> $titleIds
     * @param ChangedRows|null $changes Takes every row the merge changed.
     * @return Result<int> number of titles whose canonical row changed
     */
    public function mergeTitlesAfterSourceRemoval(array $titleIds, ?ChangedRows $changes = null): Result
    {
        if ($this->titleParser === null) {
            return Result::invalidArgumentFailure('The merge has no title path parser to fall back to.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }
        $written = 0;
        foreach (array_chunk($this->withReleaseSharers($titleIds), SettingsRegistry::METADATA_MERGE_CHUNK) as $chunk) {
            $result = $this->merge(array_values($chunk), true, $changes);
            if ($result->isFailure()) {
                return $result;
            }
            $written += $result->getValue();
        }

        return Result::successWithInt($written, sprintf('Merge after source removal updated %s.', CountFormatter::withNoun($written, 'canonical row', 'canonical rows')), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The titles with the other albums whose NFO files name a release theirs do, because whether a file
     * gives its IDs hangs on the other albums' files and tags.
     *
     * @param list<int> $titleIds
     * @return list<int>
     */
    private function withReleaseSharers(array $titleIds): array
    {
        if ($this->nfoReleaseCopies === null || !($this->nfoSource?->isRead() ?? false)) {
            return $titleIds;
        }
        $sharers = $this->nfoReleaseCopies->releaseSharers($titleIds)->log($this->resultHandler, __METHOD__);

        return $sharers->isSuccess() ? [...$titleIds, ...$sharers->getValue()] : $titleIds;
    }

    /**
     * The titles whose NFO file names a release another album's file names, of an album that differs, by
     * title id, or null where nothing tells copies apart and every such file is refused.
     *
     * @param list<int> $titleIds
     * @return array<int, true>|null
     */
    private function refusedReleases(array $titleIds, bool $readsNfo): ?array
    {
        if (!$readsNfo || $this->nfoReleaseCopies === null || $titleIds === []) {
            return $readsNfo && $this->nfoReleaseCopies !== null ? [] : null;
        }
        $copies = $this->nfoReleaseCopies->releaseCopies($titleIds)->log($this->resultHandler, __METHOD__);

        return $copies->isSuccess() ? array_fill_keys(array_keys($copies->getValue()), true) : null;
    }

    /**
     * Merges one chunk of titles. It is always scoped, because {@see mergeTitles()}
     * short-circuits an empty list and `array_chunk` never yields an empty chunk, so the
     * IN-list below always has at least one placeholder.
     *
     * @param non-empty-list<int> $titleIds
     * @return Result<int>
     */
    private function merge(array $titleIds, bool $pathFallback, ?ChangedRows $changes, bool $judgeServers = true): Result
    {
        // A media server item that matched another work feeds nothing, and the references
        // that decide it may have changed since the item was written.
        $this->serverItems?->judgeTitles($titleIds, $changes)->log($this->resultHandler, __METHOD__);
        // A server may have read a file back that Tabularr wrote from these very values.
        $judged = $this->nfoEchoes?->judgeTitles($titleIds, $changes)->log($this->resultHandler, __METHOD__);
        if ($judged !== null && $judged->isFailure()) {
            return Result::databaseFailure($judged->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        // A title whose source's data went, or whose server item the judge just set aside, merges as
        // the repayment of that debt would, so no value only that data gave outlives it.
        $wentWritten = 0;
        if (!$pathFallback && $this->owedMerges !== null && $this->titleParser !== null) {
            $went = $this->owedMerges->dataWentAmong($titleIds)->log($this->resultHandler, __METHOD__);
            if ($went->isFailure()) {
                return Result::databaseFailure($went->getMessage())->withCategory(LogCategory::forClass(self::class));
            }
            if ($went->getValue() !== []) {
                $afterRemoval = $this->merge($went->getValue(), true, $changes, $judgeServers);
                $rest = array_values(array_diff($titleIds, $went->getValue()));
                if ($afterRemoval->isFailure() || $rest === []) {
                    return $afterRemoval;
                }
                $wentWritten = $afterRemoval->getValue();
                $titleIds = $rest;
            }
        }
        // A provider's episodes join through the map, so the titles' map is brought up to date first.
        $mapped = $this->episodeMap?->rebuild($titleIds)->log($this->resultHandler, __METHOD__);
        if ($mapped !== null && $mapped->isFailure()) {
            return Result::databaseFailure($mapped->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        // A media server's episode is held against the map just built.
        if ($judgeServers) {
            $this->episodeGuard?->check($titleIds, $changes)->log($this->resultHandler, __METHOD__);
        }
        // A series' next episode is held against the map too.
        $this->nextEpisodes?->refresh($titleIds, changes: $changes)->log($this->resultHandler, __METHOD__);
        $precedence = $this->resolvePrecedence();
        $fieldPrecedence = $this->precedence->resolveFieldValues();
        $chosen = $this->choices?->withParts(array_values($titleIds))->log($this->resultHandler, __METHOD__);
        if ($chosen !== null && $chosen->isFailure()) {
            return Result::databaseFailure($chosen->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $choices = $chosen?->getValue();

        // An install that reads no NFO file joins nothing of them.
        $readsNfo = $this->nfoSource?->isRead() ?? false;
        if ($readsNfo) {
            $this->nfoIdConflicts?->refresh($titleIds)->log($this->resultHandler, __METHOD__);
        }
        $bindings = self::titleBindings($titleIds);
        $wroteNfo = $this->nfoSource?->isWritten() ?? false;
        $fetchResult = $this->titleRows($bindings, $readsNfo, $wroteNfo);
        if ($fetchResult->isFailure()) {
            return Result::databaseFailure($fetchResult->getMessage());
        }
        $rows = $fetchResult->getValue();
        $unheld = $readsNfo ? $this->unheldNfoIds($rows) : [];
        $refusedReleases = $this->refusedReleases($titleIds, $readsNfo);

        /** @var list<array{title_id: int, fields: array<string, mixed>, normalized: string, changed: list<string>}> $updates */
        $updates = [];
        $anchorsMoved = [];
        $anchorsWritten = [];
        foreach ($rows as $row) {
            $titleId = RowCast::int($row['title_id'] ?? null);
            if ($titleId < 1) {
                continue;
            }
            // A title with no participating source row has nothing to materialize, so its
            // canonical values are left untouched rather than blanked, unless a source's data
            // was just removed, which may have been its only source. A choice is a person's and
            // needs no source, so it is written alone.
            if (!$pathFallback && !$this->hasAnySourceRow($row)) {
                $unsourced = $this->choicesOfUnsourced($row, $precedence, $choices);
                if ($unsourced !== null) {
                    $updates[] = $unsourced;
                }
                continue;
            }
            $orders = isset($choices?->byTitle[$titleId]) ? self::chosenOrders($choices, $titleId, array_keys(self::titleFieldMap()), $precedence, $fieldPrecedence) : null;
            if ($orders !== null) {
                $orders['title'] = $this->titleOrder($orders['title'], $row, $choices?->for($titleId));
            }
            $firstSource = $choices?->for($titleId)->firstSource?->value;
            $chosenParts = $choices?->partsOf($titleId) ?? [];
            $row = $this->withOwnTitle(self::maskedTitle(self::withNfoValues($row, $choices?->for($titleId)->certificationCountry ?? '', $unheld[$titleId] ?? [], $refusedReleases === null ? null : isset($refusedReleases[$titleId]))), $precedence);
            $originalTitle = $choices?->for($titleId)->useOriginalTitle ?? false;
            $merged = $this->computeMergedTitleFields($row, $precedence, $orders ?? $fieldPrecedence, $pathFallback ? $this->pathFallback($row) : null, $firstSource, $chosenParts, $originalTitle);
            if ($merged === null) {
                continue; // nothing differs from canonical
            }
            $updates[] = $merged;
            $this->noteAnchorChanges($titleId, $row, $merged['fields'], $anchorsMoved, $anchorsWritten);
        }

        $memberUpdates = $this->gatherMemberUpdates($bindings, $precedence, $choices, $pathFallback, $readsNfo, $wroteNfo);
        $groupUpdates = $this->gatherGroupUpdates($bindings, $precedence, $choices, $pathFallback, $readsNfo, $wroteNfo);
        if ($memberUpdates === null || $groupUpdates === null) {
            return Result::databaseFailure('The merge could not read the titles\' seasons or episodes.')->withCategory(LogCategory::forClass(self::class));
        }

        if ($updates === [] && $memberUpdates === [] && $groupUpdates === []) {
            return Result::successWithInt($wentWritten, 'Merge: no canonical changes.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $written = $this->transactionRunner->runImmediate(
            function () use ($updates, $memberUpdates, $groupUpdates): int|false {
                $titleRows = $this->applyTitleUpdates($updates);
                if ($titleRows === false) {
                    return false;
                }
                $memberRows = $this->applyMemberUpdates($memberUpdates);
                if ($memberRows === false) {
                    return false;
                }
                $groupRows = $this->applyGroupUpdates($groupUpdates);
                if ($groupRows === false) {
                    return false;
                }
                return $titleRows + $memberRows + $groupRows;
            },
            'applyMergeUpdates',
        );

        if ($written === false) {
            return Result::databaseFailure('merge transaction failed.')->withCategory(LogCategory::forClass(self::class));
        }

        if ($changes !== null) {
            $changes->titles(array_column($updates, 'title_id'));
            foreach ($memberUpdates as $update) {
                $changes->entry($update['member_id']);
            }
            foreach ($groupUpdates as $update) {
                $changes->volume($update['group_id']);
            }
        }

        $writtenCount = (is_int($written) ? $written : 0) + $wentWritten;
        $this->metadataProviderIdChanges?->idsChanged($anchorsMoved, $anchorsWritten);

        return Result::successWithInt($writtenCount, sprintf('Merge updated %s.', CountFormatter::withNoun($writtenCount, 'canonical row', 'canonical rows')), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What a merge of one title picks, and from which source, under the given choices or else its
     * own. It reads and writes nothing, and the episode map it reads is the one the last merge built.
     *
     * A field every source leaves empty keeps its stored value under {@see MergeExplanation::STORED}.
     *
     * @param list<string> $untranslated The providers that turned out to know the title's original name alone.
     * @return Result<MergeExplanation|null> Null for a title that does not exist.
     */
    public function explain(int $titleId, ?ResolvedMetadataChoices $chosen = null, array $untranslated = []): Result
    {
        $readsNfo = $this->nfoSource?->isRead() ?? false;
        $wroteNfo = $this->nfoSource?->isWritten() ?? false;
        $bindings = self::titleBindings([$titleId]);
        $read = $this->titleRows($bindings, $readsNfo, $wroteNfo);
        if ($read->isFailure()) {
            return Result::databaseFailure($read->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $row = $read->getValue()[0] ?? null;
        if ($row === null) {
            return Result::successWithNullableObject(null, MergeExplanation::class, 'No such title.', LogLevel::Debug);
        }
        if ($chosen === null && $this->choices !== null) {
            $own = $this->choices->forTitles([$titleId]);
            if ($own->isFailure()) {
                return Result::databaseFailure($own->getMessage())->withCategory(LogCategory::forClass(self::class));
            }
            $chosen = $own->getValue()->for($titleId);
        }
        $refusedReleases = $this->refusedReleases([$titleId], $readsNfo);
        $precedence = $this->resolvePrecedence();
        $row = $this->withOwnTitle(self::maskedTitle(self::withNfoValues($row, $chosen->certificationCountry ?? '', $readsNfo ? $this->unheldNfoIds([$row])[$titleId] ?? [] : [], $refusedReleases === null ? null : isset($refusedReleases[$titleId]))), $precedence);
        $own = $this->precedence->resolveFieldValues();
        $orders = $chosen === null ? $own : ChosenSourceOrders::of($chosen, array_keys(self::titleFieldMap()), $precedence, $own);
        $orders['title'] = UntranslatedText::last($this->titleOrder($orders['title'] ?? $precedence, $row, $chosen), $untranslated);
        $fields = [];
        foreach (self::titleFieldMap() as $field => $sourceColumns) {
            $picked = $this->pickFrom($row, $sourceColumns, $orders[$field] ?? $precedence, in_array($field, self::JSON_LIST_FIELDS, true));
            $stored = self::keptValue($row, $field);
            $picked ??= $this->ownPick($row, $field, $stored);
            $fields[$field] = $picked ?? ['value' => $stored, 'source' => $stored === null || $stored === '' ? '' : MergeExplanation::STORED];
        }
        $original = $fields['original_title'] ?? ['value' => null, 'source' => ''];
        $originalTitle = $chosen?->useOriginalTitle === true && $original['source'] !== MergeExplanation::STORED && self::usesOriginalTitle($row, $original['value']);
        if ($originalTitle) {
            $fields['title'] = $original;
        }
        $memberOrders = $chosen === null ? [] : ChosenSourceOrders::of($chosen, array_keys(self::memberFieldMap()), $precedence);
        $languageChosen = $chosen?->languageChosen === true;
        $first = $chosen->firstSource->value ?? $precedence[0] ?? '';
        $names = ['total' => 0, 'changed' => 0, 'missing' => 0];
        $from = [];
        [$sql, $memberBindings] = self::memberSelect($bindings, $readsNfo, $wroteNfo, $this->filled());
        $map = self::memberFieldMap()['name'];
        /* sql-identifier: the joins and the WHERE are literal fragments built above, with every value bound */
        $entries = $this->sqliteStatementRunner->fetchUntil($sql, $memberBindings, 'member merge explain', function (array $entry) use (&$names, &$from, $map, $memberOrders, $precedence, $first, $languageChosen): bool {
            $entry = NfoOwnRow::prepared(self::maskedEntry($entry), NfoOwnRow::ENTRY, $this->sourcesHolding($entry, $precedence));
            $picked = $this->pickFrom($entry, $map, self::episodeNameOrder(self::nameOrder($memberOrders['name'] ?? $precedence, $entry, $languageChosen), $entry), false)
                ?? $this->ownPick($entry, 'name', $entry['name'] ?? null);
            if ($picked === null) {
                return true;
            }
            $names['total']++;
            if ($picked['source'] !== $first) {
                $names['missing']++;
            }
            if (RowCast::string($picked['value']) !== RowCast::string($entry['name'] ?? null)) {
                $names['changed']++;
                $from[$picked['source']] = ($from[$picked['source']] ?? 0) + 1;
            }

            return true;
        }, LogCategory::forClass(self::class));
        $this->resultHandler->log($entries, __METHOD__);
        if ($entries->isFailure()) {
            return Result::databaseFailure($entries->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithNullableObject(
            new MergeExplanation(
                $first,
                $this->sourcesHolding($row, $precedence),
                $fields,
                array_intersect_key($row, self::titleFieldMap()),
                $names['total'],
                $names['changed'],
                $names['missing'],
                $from,
                $originalTitle,
            ),
            MergeExplanation::class,
            'Merge explained.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What of a title comes from files Tabularr wrote, because no source gives it: the tags of the title and
     * its seasons, and of each episode.
     *
     * @return Result<array{title: list<string>, entries: array<int, list<string>>}>
     */
    public function fromOwnFiles(int $titleId): Result
    {
        $none = ['title' => [], 'entries' => []];
        if ($this->nfoSource === null || !$this->nfoSource->isWritten()) {
            return Result::successWithArray($none, 'No NFO file was written.', LogLevel::Debug);
        }
        $explained = $this->explain($titleId);
        if ($explained->isFailure()) {
            return $explained;
        }
        if ($explained->getValue() === null) {
            return Result::successWithArray($none, 'No such title.', LogLevel::Debug);
        }
        $tags = $none;
        $kind = $this->sqliteStatementRunner->fetchOne('SELECT kind FROM media_titles WHERE id = :id', [':id' => [$titleId, SQLITE3_INTEGER]], 'own files kind', LogCategory::forClass(self::class));
        foreach (NfoOwnRow::titleFields($kind->isSuccess() ? RowCast::nullableString($kind->getValue()['kind'] ?? null) : null) as $field => [, $tag]) {
            if ($explained->getValue()->source($field) === NfoOwnRow::SOURCE) {
                $tags['title'][] = $tag;
            }
        }
        $readsNfo = $this->nfoSource->isRead();
        $bindings = self::titleBindings([$titleId]);
        $precedence = $this->resolvePrecedence();
        [$sql, $groupBindings] = self::groupSelect($bindings, $readsNfo, true);
        /* sql-identifier: the joins and the WHERE are literal fragments groupSelect() builds, with every value bound */
        $volumes = $this->sqliteStatementRunner->fetchAll($sql, $groupBindings, 'group merge own', LogCategory::forClass(self::class));
        if ($volumes->isFailure()) {
            return $volumes;
        }
        foreach ($volumes->getValue() as $row) {
            foreach ($this->ownTags($row, self::groupFieldMap(), NfoOwnRow::VOLUME, $precedence) as $tag) {
                $tags['title'][] = $tag . RowCast::int($row['group_number'] ?? null);
            }
        }
        [$sql, $memberBindings] = self::memberSelect($bindings, $readsNfo, true);
        /* sql-identifier: the joins and the WHERE are literal fragments memberSelect() builds, with every value bound */
        $entries = $this->sqliteStatementRunner->fetchUntil($sql, $memberBindings, 'member merge own', function (array $row) use (&$tags, $precedence): bool {
            $own = $this->ownTags($row, self::memberFieldMap(), NfoOwnRow::ENTRY, $precedence);
            if ($own !== []) {
                $tags['entries'][RowCast::int($row['member_id'] ?? null)] = $own;
            }

            return true;
        }, LogCategory::forClass(self::class));

        return $entries->isFailure() ? $entries : Result::successWithArray($tags, 'Values of written NFO files found.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The tags of a season or an episode that come from a file Tabularr wrote.
     *
     * @param array<string, mixed> $row
     * @param array<string, array<string, string>> $map
     * @param array<string, array{0: string, 1: string}> $fields
     * @param list<string> $precedence
     * @return list<string>
     */
    private function ownTags(array $row, array $map, array $fields, array $precedence): array
    {
        $row = NfoOwnRow::prepared($row, $fields, $this->sourcesHolding($row, $precedence));
        $tags = [];
        foreach ($fields as $field => [, $tag]) {
            if ($this->pickFrom($row, $map[$field] ?? [], $precedence, false) === null && $this->ownPick($row, $field, $row[$field] ?? null) !== null) {
                $tags[] = $tag;
            }
        }

        return $tags;
    }

    /**
     * What a merge of one title picks for it, its seasons, and its episodes, with each value's source
     * and without the sources `$without` names. It writes nothing, and the episode map it reads is the
     * one the last merge built.
     *
     * A name, a year, and an id no source gives is the stored one, under {@see MergeExplanation::STORED},
     * and so are an episode's name, date, and length. Where sources are left out the title's are what its
     * path gives, and an episode's are none, because the stored one may be theirs.
     *
     * @param list<string> $without
     * @return Result<PickedTitle|null> Null for a title that does not exist.
     */
    public function pick(int $titleId, array $without = []): Result
    {
        $picked = $this->pickMany([$titleId], $without);

        return $picked->isFailure() ? $picked : Result::successWithNullableObject($picked->getValue()[$titleId] ?? null, PickedTitle::class, 'Title picked.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What {@see pick()} gives for several titles at once, in the same few reads whatever their
     * number, so a page of a table costs what one title does. `$scope` narrows the seasons and the
     * episodes read, because a caller that asks for one season of a long series needs no other.
     *
     * @param list<int> $titleIds
     * @param list<string> $without
     * @return Result<array<int, PickedTitle>> By title id. A title that does not exist is missing.
     */
    public function pickMany(array $titleIds, array $without = [], ?PickScope $scope = null): Result
    {
        $titleIds = array_values(array_unique(array_filter($titleIds, static fn(int $id): bool => $id > 0)));
        if ($titleIds === []) {
            return Result::successWithArray([], 'No title to pick.', LogLevel::Debug);
        }
        $scope ??= PickScope::all();
        $readsNfo = $this->nfoSource?->isRead() ?? false;
        $bindings = self::titleBindings($titleIds);
        $read = $this->titleRows($bindings, $readsNfo);
        if ($read->isFailure()) {
            return Result::databaseFailure($read->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $rows = $read->getValue();
        if ($rows === []) {
            return Result::successWithArray([], 'No such title.', LogLevel::Debug);
        }
        $own = $this->choices?->withParts($titleIds)->log($this->resultHandler, __METHOD__);
        if ($own !== null && $own->isFailure()) {
            return Result::databaseFailure($own->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $sourceOrder = $this->resolvePrecedence();
        $precedence = self::leftOf($sourceOrder, $without);
        $fieldOrders = $this->precedence->resolveFieldValues();
        $refusedReleases = $this->refusedReleases($titleIds, $readsNfo);
        $unheld = $readsNfo ? $this->unheldNfoIds($rows) : [];

        $titles = [];
        $chosenOf = [];
        foreach ($rows as $row) {
            $titleId = RowCast::int($row['title_id'] ?? null);
            $chosen = $own?->getValue()->for($titleId);
            $chosenOf[$titleId] = $chosen;
            $row = self::maskedTitle(self::withNfoValues($row, $chosen->certificationCountry ?? '', $unheld[$titleId] ?? [], $refusedReleases === null ? null : isset($refusedReleases[$titleId])));
            $orders = self::pickOrders($chosen, array_keys(self::titleFieldMap()), $precedence, $without, $fieldOrders);
            $orders['title'] = $this->titleOrder($orders['title'] ?? $precedence, $row, $chosen);
            $fields = [];
            $holders = [];
            $stored = $without === [] ? $row : $this->pathFallback($row) ?? [];
            foreach (self::titleFieldMap() as $field => $sourceColumns) {
                $isList = in_array($field, self::JSON_LIST_FIELDS, true);
                $order = $orders[$field] ?? $precedence;
                $picked = $this->pickFrom($row, $sourceColumns, $order, $isList);
                $fallback = in_array($field, self::PATH_FALLBACK_FIELDS, true) ? $stored[$field] ?? null : null;
                $picked ??= $fallback === null || $fallback === '' ? null : ['value' => $fallback, 'source' => MergeExplanation::STORED];
                if ($picked !== null && self::withoutZeroDuration($field, $picked['value']) !== null) {
                    $fields[$field] = $picked;
                    $holders[$field] = $this->holdersOf($row, $sourceColumns, $order, $isList);
                }
            }
            if ($chosen?->useOriginalTitle === true && self::usesOriginalTitle($row, $fields['original_title']['value'] ?? null)) {
                $fields['title'] = $fields['original_title'];
                $holders['title'] = $holders['original_title'] ?? [];
            }
            $titles[$titleId] = [
                'kind'    => RowCast::string($row['title_kind'] ?? null),
                'manager' => RowCast::string($row['s_service'] ?? null),
                'order'   => $chosen?->ranksSources() === true ? ChosenSourceOrders::firstOf($chosen, $precedence) : $precedence,
                'title'   => new PickedRow($fields, $this->sourcesHolding($row, $sourceOrder), $holders),
            ];
        }

        $entryOrders = [];
        $volumeOrders = [];
        $languageChosen = [];
        foreach ($chosenOf as $titleId => $chosen) {
            $entryOrders[$titleId] = self::pickOrders($chosen, array_keys(self::memberFieldMap()), $precedence, $without);
            $volumeOrders[$titleId] = self::pickOrders($chosen, array_keys(self::groupFieldMap()), $precedence, $without);
            $languageChosen[$titleId] = $chosen?->languageChosen === true;
        }
        $entries = $scope->entries ? $this->pickEntries($bindings, $readsNfo, $sourceOrder, $precedence, $entryOrders, $languageChosen, $without === [], $scope) : Result::successWithArray([], '', LogLevel::Debug);
        if ($entries->isFailure()) {
            return $entries;
        }
        $volumes = $scope->volumes ? $this->pickVolumes($bindings, $readsNfo, $sourceOrder, $precedence, $volumeOrders, $languageChosen, $scope) : Result::successWithArray([], '', LogLevel::Debug);
        if ($volumes->isFailure()) {
            return $volumes;
        }
        $picked = [];
        foreach ($titles as $titleId => $title) {
            $picked[$titleId] = new PickedTitle(
                $titleId,
                $title['kind'],
                $title['manager'],
                $title['order'],
                $title['title'],
                $volumes->getValue()[$titleId] ?? [],
                $entries->getValue()[$titleId] ?? [],
            );
        }

        return Result::successWithArray($picked, 'Titles picked.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param list<string> $order
     * @param list<string> $without
     * @return list<string>
     */
    private static function leftOf(array $order, array $without): array
    {
        return array_values(array_diff($order, $without));
    }

    /**
     * The fields that have an order of their own, as a title with these choices ranks them and
     * without the sources left out.
     *
     * @param list<string> $fields
     * @param list<string> $precedence
     * @param list<string> $without
     * @param array<string, list<string>> $own The install's own field orders.
     * @return array<string, list<string>>
     */
    private static function pickOrders(?ResolvedMetadataChoices $chosen, array $fields, array $precedence, array $without, array $own = []): array
    {
        $orders = $chosen?->ranksSources() === true ? ChosenSourceOrders::of($chosen, $fields, $precedence, $own) : $own;

        return array_map(static fn(array $order): array => self::leftOf($order, $without), $orders);
    }

    /**
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @param list<string> $sourceOrder the whole source order, which names the sources that hold a row
     * @param list<string> $precedence
     * @param array<int, array<string, list<string>>> $orders By title id.
     * @param array<int, bool> $languageChosen By title id.
     * @return Result<array<int, array<int, PickedRow>>> By title id, then by media entry id.
     */
    private function pickEntries(array $bindings, bool $readsNfo, array $sourceOrder, array $precedence, array $orders, array $languageChosen, bool $keepsStored, PickScope $scope): Result
    {
        [$sql, $memberBindings] = self::memberSelect($bindings, $readsNfo, filled: $this->filled());
        [$narrowed, $scopeBindings] = $scope->entryWhere('me');
        $entries = [];
        /* sql-identifier: the joins and the WHERE are literal fragments memberSelect() and PickScope build, with every value bound */
        $read = $this->sqliteStatementRunner->fetchUntil($sql . $narrowed, $memberBindings + $scopeBindings, 'member pick', function (array $row) use (&$entries, $sourceOrder, $precedence, $orders, $languageChosen, $keepsStored): bool {
            $row = self::maskedEntry($row);
            $titleId = RowCast::int($row['title_id'] ?? null);
            $fields = [];
            $holders = [];
            foreach (self::memberFieldMap() as $field => $sourceColumns) {
                $order = $orders[$titleId][$field] ?? $precedence;
                $order = $field === 'name' ? self::episodeNameOrder(self::nameOrder($order, $row, $languageChosen[$titleId] ?? false), $row) : $order;
                $picked = $this->pickFrom($row, $sourceColumns, $order, false);
                $stored = $keepsStored && $field !== 'summary_id' ? $row[$field] ?? null : null;
                $picked ??= $stored === null || $stored === '' ? null : ['value' => $stored, 'source' => MergeExplanation::STORED];
                if ($picked !== null && self::withoutZeroDuration($field, $picked['value']) !== null) {
                    $fields[$field] = $picked;
                    $holders[$field] = $this->holdersOf($row, $sourceColumns, $order, false);
                }
            }
            $entries[$titleId][RowCast::int($row['member_id'] ?? null)] = new PickedRow(
                $fields,
                $this->sourcesHolding($row, $sourceOrder),
                $holders,
                RowCast::nullableInt($row['volume_number'] ?? null),
                RowCast::nullableInt($row['entry_number'] ?? null),
            );

            return true;
        }, LogCategory::forClass(self::class));
        $this->resultHandler->log($read, __METHOD__);

        return $read->isFailure()
            ? Result::databaseFailure($read->getMessage())->withCategory(LogCategory::forClass(self::class))
            : Result::successWithArray($entries, '', LogLevel::Debug);
    }

    /**
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @param list<string> $sourceOrder the whole source order, which names the sources that hold a row
     * @param list<string> $precedence
     * @param array<int, array<string, list<string>>> $orders By title id.
     * @param array<int, bool> $languageChosen By title id.
     * @return Result<array<int, array<int, PickedRow>>> By title id, then by season number.
     */
    private function pickVolumes(array $bindings, bool $readsNfo, array $sourceOrder, array $precedence, array $orders, array $languageChosen, PickScope $scope): Result
    {
        [$sql, $groupBindings] = self::groupSelect($bindings, $readsNfo);
        [$narrowed, $scopeBindings] = $scope->volumeWhere('mv');
        /* sql-identifier: the joins and the WHERE are literal fragments groupSelect() and PickScope build, with every value bound */
        $read = $this->sqliteStatementRunner->fetchAll($sql . $narrowed, $groupBindings + $scopeBindings, 'group pick', LogCategory::forClass(self::class));
        $this->resultHandler->log($read, __METHOD__);
        if ($read->isFailure()) {
            return Result::databaseFailure($read->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $volumes = [];
        foreach ($read->getValue() as $row) {
            $number = RowCast::nullableInt($row['group_number'] ?? null);
            if ($number === null) {
                continue;
            }
            $titleId = RowCast::int($row['title_id'] ?? null);
            $fields = [];
            $holders = [];
            foreach (self::groupFieldMap() as $field => $sourceColumns) {
                $order = $orders[$titleId][$field] ?? $precedence;
                $order = $field === 'name' ? self::nameOrder($order, $row, $languageChosen[$titleId] ?? false) : $order;
                $picked = $this->pickFrom($row, $sourceColumns, $order, false);
                if ($picked !== null) {
                    $fields[$field] = $picked;
                    $holders[$field] = $this->holdersOf($row, $sourceColumns, $order, false);
                }
            }
            $volumes[$titleId][$number] = new PickedRow($fields, $this->sourcesHolding($row, $sourceOrder), $holders, $number);
        }

        return Result::successWithArray($volumes, '', LogLevel::Debug);
    }

    /**
     * The sources that hold a row of the title, highest first in `$sourceOrder`, which the caller
     * read once at the start of its merge, because a read for each row made one settings line most
     * of a debug log.
     *
     * @param array<string, mixed> $row
     * @param list<string> $sourceOrder
     * @return list<string>
     */
    private function sourcesHolding(array $row, array $sourceOrder): array
    {
        $held = array_filter([
            MetadataSource::SERVARR   => $row['s_row_id'] ?? null,
            MetadataSource::NFO       => $row['nfo_row_id'] ?? null,
            MetadataSource::MEDIAINFO => $row['m_row_id'] ?? null,
        ], static fn(mixed $id): bool => $id !== null);
        // A server that reads a file Tabularr filled tags into only repeats them, so it answers nothing of them.
        $filled = NfoFilledMask::tags($row) !== [];
        foreach (self::mediaServerSources() as $service) {
            if (($row[$service->tableAlias() . '_row_id'] ?? null) !== null
                && !($filled && RowCast::int($row[$service->tableAlias() . NfoFilledMask::READS] ?? null) === 1)) {
                $held[$service->value] = true;
            }
        }
        foreach (ConnectionRole::MetadataProvider->types() as $type) {
            if (($row[$type . '_row_id'] ?? null) !== null) {
                $held[$type] = true;
            }
        }

        return array_values(array_filter($sourceOrder, static fn(string $source): bool => isset($held[$source])));
    }

    /**
     * The placeholders of a chunk's title ids, and what each binds.
     *
     * @param list<int> $titleIds
     * @return array<string, array{0: int, 1: int}>
     */
    private static function titleBindings(array $titleIds): array
    {
        $bindings = [];
        foreach ($titleIds as $i => $id) {
            $bindings[':t' . $i] = [$id, SQLITE3_INTEGER];
        }

        return $bindings;
    }

    /**
     * Each bound title with its stored canonical values and each source's winning row.
     *
     * @param array<string, array{0: int, 1: int}> $bindings
     * @return Result<list<array<string, mixed>>>
     */
    private function titleRows(array $bindings, bool $readsNfo, bool $wroteNfo = false): Result
    {
        $where = ' WHERE mt.id IN (' . implode(',', array_keys($bindings)) . ')';
        $filled = $this->filled();

        $services = self::mediaServerSources();
        $mediaServerSelect = [];
        $mediaServerJoins = [];
        foreach ($services as $service) {
            $prefix = $service->tableAlias();
            $alias = $prefix . 't';
            $echo = self::providerEchoAlias($service, $alias);
            foreach (self::mediaServerSelectColumns($prefix, $alias, self::MEDIA_SERVER_TITLE_COLUMNS, self::MEDIA_SERVER_TITLE_EXPRESSIONS, $echo, MediaServerProviderEcho::TITLE_FIELDS) as $column) {
                $mediaServerSelect[] = $column;
            }
            $mediaServerJoins[] = "\n                LEFT JOIN mediaserver_titles " . $alias
                . ' ON ' . $alias . '.id = ' . MediaServerWinningRow::titleWinningIdSubquery('mt.id', $service, withEchoes: false);
            if ($echo !== null) {
                $mediaServerJoins[] = MediaServerProviderEcho::join($echo, $alias);
            }
            if ($filled) {
                $mediaServerSelect[] = NfoFilledMask::readsColumn($alias, $prefix, title: true);
            }
        }
        $titleBindings = $bindings;
        foreach (ConnectionRole::MetadataProvider->types() as $index => $type) {
            $parameter = ':metadata_provider_' . $index;
            $titleBindings[$parameter] = [$type, SQLITE3_TEXT];
            $provider = self::metadataProviderSql($type, $parameter);
            array_push($mediaServerSelect, ...$provider['select']);
            $mediaServerJoins[] = $provider['join'];
        }
        if ($readsNfo) {
            $nfo = self::nfoTitleSql();
            array_push($mediaServerSelect, ...$nfo['select']);
            $mediaServerJoins[] = $nfo['join'];
        }
        if ($wroteNfo) {
            $own = NfoOwnRow::sql('nfo_titles', NfoOwnRow::TITLE, 'o.media_title_id = mt.id');
            array_push($mediaServerSelect, ...$own['select']);
            $mediaServerJoins[] = $own['join'];
        }
        if ($filled) {
            $mask = NfoFilledMask::titleSql();
            array_push($mediaServerSelect, ...$mask['select']);
            $mediaServerJoins[] = $mask['join'];
        }

        $canonical = [
            ...array_map(static fn(string $column): string => 'mt.' . $column, array_keys(self::TITLE_COLUMN_TYPES)),
            ...array_map(static fn(string $column): string => 'mtd.' . $column, array_keys(self::DETAIL_COLUMN_TYPES)),
        ];
        $sql = 'SELECT mt.id AS title_id, mt.title_path, mt.kind AS title_kind,
                       ' . implode(', ', $canonical) . ',
                       st.id AS s_row_id, st.service AS s_service,
                       st.title AS s_title, st.release_date AS s_release_date, st.year AS s_year,
                       st.original_language AS s_lang, st.status AS s_status, st.duration AS s_duration,
                       st.tvdb_id AS s_tvdb_id, st.tmdb_id AS s_tmdb_id, st.imdb_id AS s_imdb_id,
                       st.tvmaze_id AS s_tvmaze_id,
                       st.certification AS s_cert, st.genres_json AS s_genres, st.studio AS s_studio,
                       st.rating_imdb AS s_rating_imdb, st.rating_tmdb AS s_rating_tmdb,
                       st.rating_rt_critic AS s_rating_rt_critic, st.rating_metacritic AS s_rating_metacritic,
                       st.artist_title AS s_artist_title, st.album_type AS s_sub_type,
                       st.summary_id AS s_summary_id, st.original_title AS s_original_title, st.collection AS s_collection,
                       st.musicbrainz_artist_id AS s_musicbrainz_artist_id,
                       st.musicbrainz_release_group_id AS s_musicbrainz_release_group_id'
            . ',
                       ' . implode(', ', $mediaServerSelect) . ',
                       mm.media_file_id AS m_row_id, mm.album AS m_album, mm.album_performer AS m_album_performer,
                       mm.release_type AS m_release_type, mm.musicbrainz_artist_id AS m_mb_artist_id,
                       mm.musicbrainz_release_group_id AS m_mb_release_group_id, mm.musicbrainz_release_id AS m_mb_release_id
                FROM media_titles mt
                LEFT JOIN media_title_details mtd ON mtd.media_title_id = mt.id
                LEFT JOIN mediamanager_titles st
                       ON st.id = ' . MediaManagerWinningRow::titleWinningIdSubquery('mt.id')
            . implode('', $mediaServerJoins) . '
                -- mediainfo title-level values come from the title\'s LOWEST live media_file
                -- carrying a mediainfo_music_tags row.
                --
                -- CROSS JOIN pins the join order. With plain JOINs and no statistics, the
                -- planner drives from media_files through an index that holds every live row.
                -- For a title with no music file, 9,200 of a large library\'s 13,800
                -- titles, MIN() then walks all 138,000 live files to conclude NULL. Measured on
                -- that library, 400 movie titles took about 17s, and 0.002s with the order pinned, for
                -- identical results.
                --
                -- Driving from media_items keeps it proportional to the TITLE: its items
                -- (idx_media_items_lookup), their files (idx_media_files_media_item_id),
                -- then a covering probe of mediainfo_music_tags. A title with no music file stops
                -- at the third step instead of scanning the library.
                --
                -- Reordering plain JOINs does not achieve this, because the planner re-derives
                -- the same order, and a database with an empty sqlite_stat1 has no statistics to
                -- correct the estimate.
                LEFT JOIN mediainfo_music_tags mm
                       ON mm.media_file_id = (
                           SELECT MIN(mf.id) FROM media_items mi
                             CROSS JOIN media_files mf
                                     ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL
                             CROSS JOIN mediainfo_music_tags mmx ON mmx.media_file_id = mf.id
                            WHERE mi.media_title_id = mt.id
                       )'
            . $where;

        /* sql-identifier: the joins and the WHERE are literal fragments built above, with every value bound */
        $fetchResult = $this->sqliteStatementRunner->fetchAll($sql, $titleBindings, 'merge fetch', LogCategory::forClass(self::class));
        $this->resultHandler->log($fetchResult, __METHOD__);
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        // The first track's album tag may name its disc, and the album is the whole set.
        return Result::successWithArray(array_map(static function (array $row): array {
            if (is_string($row['m_album'] ?? null)) {
                $row['m_album'] = AlbumTagName::withoutDisc($row['m_album']);
            }

            return $row;
        }, $fetchResult->getValue()), 'Titles read for the merge.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Sorts a title's anchor id changes. An id that moved or went away owes every provider a
     * fetch. An id written where there was none is owed only where a provider has not already
     * answered for it, which {@see MetadataProviderIdChanges} decides, because a scan's final
     * merge writes a new title's ids after the provider passes have read them.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $fields
     * @param list<int> $moved
     * @param array<int, array{kind: MediaKind, ids: array<value-of<ExternalIdScheme>, string>}> $written
     */
    private function noteAnchorChanges(int $titleId, array $row, array $fields, array &$moved, array &$written): void
    {
        $ids = [];
        foreach (self::PROVIDER_ANCHOR_FIELDS as $field => $scheme) {
            $current = $row[$field] ?? null;
            $merged = $fields[$field] ?? null;
            if (!$this->valuesDiffer($field, $current, $merged, $titleId)) {
                continue;
            }
            if ($current === null || $current === '') {
                $ids[$scheme->value] = Cast::toString($merged);
                continue;
            }
            $moved[] = $titleId;

            return;
        }
        $kind = MediaKind::tryFrom(RowCast::string($row['title_kind'] ?? null));
        if ($ids !== [] && $kind !== null) {
            $written[$titleId] = ['kind' => $kind, 'ids' => $ids];
        }
    }

    /**
     * What a title's path gives for {@see PATH_FALLBACK_FIELDS}, as a scan writes a new title.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function pathFallback(array $row): ?array
    {
        $path = RowCast::string($row['title_path'] ?? null);
        if ($this->titleParser === null || $path === '') {
            return null;
        }
        // A loose file is its own title, so its name is read as a file name, and a film kept loose
        // in parts is named after the name its parts share, as the scan names it.
        $isFile = $this->sqliteStatementRunner->exists('SELECT 1 FROM media_files WHERE file_path = :path', [':path' => [$path, SQLITE3_TEXT]], 'title path is a file');
        $this->resultHandler->log($isFile, __METHOD__);
        $loose = $isFile->isSuccess() && $isFile->getValue();
        $parsed = ($loose ? $this->stackedName($path, RowCast::int($row['title_id'] ?? null)) : null)
            ?? $this->titleParser->parse($path, $loose ? $path : '');
        $values = [
            ...array_fill_keys(self::PATH_FALLBACK_FIELDS, null),
            'title'        => $parsed->getTitle(),
            'release_year' => $parsed->getReleaseYear(),
            'artist'       => $parsed->getArtist(),
            'tvdb_id'      => $parsed->getTvdbId(),
            'tmdb_id'      => $parsed->getTmdbId(),
        ];
        if (RowCast::string($row['title_kind'] ?? null) !== MediaKind::Music->titleKind() || $this->hasLiveFile(RowCast::int($row['title_id'] ?? null))) {
            return $values;
        }

        // A missing album's tags are gone with its files, so what they named is no longer told
        // apart from what the source named, and stays.
        return array_diff_key($values, array_filter(self::titleFieldMap(), static fn(array $sources): bool => isset($sources[MetadataSource::MEDIAINFO])));
    }

    /**
     * The name of the film kept loose in parts at `$titlePath`, read from the name it shares with
     * the title's other live videos in its folder, or null when it stacks with none of them or the
     * read fails, which is logged, so the name its path gives stands.
     */
    private function stackedName(string $titlePath, int $titleId): ?TitleMetadata
    {
        if ($this->stackedFilmName === null || $titleId < 1) {
            return null;
        }
        $files = $this->sqliteStatementRunner->fetchAll(
            "SELECT f.file_path FROM media_files f JOIN media_items i ON i.id = f.media_item_id
              WHERE i.media_title_id = :title_id AND i.media_title_extra_id IS NULL AND f.deleted_at IS NULL",
            [':title_id' => [$titleId, SQLITE3_INTEGER]],
            'stackedName',
            LogCategory::forClass(self::class),
        );
        $this->resultHandler->log($files, __METHOD__);
        if ($files->isFailure()) {
            return null;
        }
        $siblings = [];
        foreach ($files->getValue() as $file) {
            $filePath = RowCast::string($file['file_path'] ?? null);
            if ($filePath !== $titlePath && dirname($filePath) === dirname($titlePath)) {
                $siblings[] = basename($filePath);
            }
        }

        return $siblings === [] ? null : $this->stackedFilmName->joined($titlePath, $siblings);
    }

    /** Whether the title has a file that is not deleted. A read that fails answers false, which keeps more. */
    private function hasLiveFile(int $titleId): bool
    {
        $live = $this->sqliteStatementRunner->exists(
            'SELECT 1 FROM media_items mi CROSS JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL WHERE mi.media_title_id = :title_id',
            [':title_id' => [$titleId, SQLITE3_INTEGER]],
            'title has a live file',
        );
        $this->resultHandler->log($live, __METHOD__);

        return $live->isSuccess() && $live->getValue();
    }

    /**
     * Whether at least one participating source contributed a satellite row for this title,
     * so the merge has data to materialize.
     *
     * The media-server half is checked per service rather than through one `p_row_id`, because
     * a title Jellyfin knows and Plex does not still merges.
     *
     * @param array<string, mixed> $row
     */
    private function hasAnySourceRow(array $row): bool
    {
        if (($row['s_row_id'] ?? null) !== null || ($row['nfo_row_id'] ?? null) !== null || ($row['m_row_id'] ?? null) !== null) {
            return true;
        }
        foreach (self::mediaServerSources() as $service) {
            if (($row[$service->tableAlias() . '_row_id'] ?? null) !== null) {
                return true;
            }
        }
        foreach (ConnectionRole::MetadataProvider->types() as $type) {
            if (($row[$type . '_row_id'] ?? null) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Computes the merged canonical field values for one row, or null when the merge produces
     * no change against the current canonical values.
     *
     * @param array<string, mixed> $row
     * @param list<string> $precedence
     * @param array<string, list<string>> $fieldPrecedence A field's own order, which wins over `$precedence` for it.
     * @param array<string, mixed>|null $fallback Values a non-destructive field takes in place of its stored one.
     * @param string|null $firstSource The source a person put first for the title.
     * @param list<string> $chosenParts The metadata choices the title has.
     * @param bool $originalTitle Whether the title is the one it was released under.
     * @return array{title_id: int, fields: array<string, mixed>, normalized: string, changed: list<string>}|null
     */
    private function computeMergedTitleFields(array $row, array $precedence, array $fieldPrecedence = [], ?array $fallback = null, ?string $firstSource = null, array $chosenParts = [], bool $originalTitle = false): ?array
    {
        $fields = [];
        // The source that won each field, which the stored counts read. It rides on the picks the
        // merge makes anyway, so counting adds no read and no statement.
        $winners = [];
        foreach (self::titleFieldMap() as $canonicalField => $sourceColumns) {
            $picked = $this->pickFrom($row, $sourceColumns, $fieldPrecedence[$canonicalField] ?? $precedence, in_array($canonicalField, self::JSON_LIST_FIELDS, true));
            $fields[$canonicalField] = self::withoutZeroDuration($canonicalField, $picked['value'] ?? null);
            if ($picked !== null && $fields[$canonicalField] !== null) {
                $winners[$canonicalField] = $picked['source'];
            }
        }
        // A value whose last source is a file Tabularr wrote stays, under every source that answers.
        foreach (array_diff(array_keys(NfoOwnRow::TITLE), self::KEPT_FIELDS) as $ownField) {
            if (($fields[$ownField] ?? null) === null || $fields[$ownField] === '') {
                $fields[$ownField] = $this->ownPick($row, $ownField)['value'] ?? null;
            }
        }
        if ($originalTitle && self::usesOriginalTitle($row, $fields['original_title'] ?? null)) {
            $fields['title'] = $fields['original_title'];
            $winners['title'] = $winners['original_title'] ?? null;
        }
        // A non-destructive field keeps its current canonical value when no participating
        // source provides one. That protects the external ids and, for a music title whose
        // only source is mediainfo, the scanner-derived title and year and the folder artist,
        // which mediainfo may not override.
        foreach (self::KEPT_FIELDS as $nonDestructiveField) {
            if (($fields[$nonDestructiveField] ?? null) === null || $fields[$nonDestructiveField] === '') {
                $own = $this->ownPick($row, $nonDestructiveField)['value'] ?? null;
                $kept = $fallback !== null && array_key_exists($nonDestructiveField, $fallback)
                    ? $own ?? $fallback[$nonDestructiveField]
                    : self::keptValue($row, $nonDestructiveField);
                $fields[$nonDestructiveField] = $kept === null || $kept === '' ? $own ?? $kept : $kept;
                // A stored value, the path's, or a file Tabularr wrote is no source's.
                unset($winners[$nonDestructiveField]);
            }
        }
        $picked = $fields['title'] ?? null;
        $fields['title'] = self::keptName($row, $picked);
        if ($fields['title'] !== $picked) {
            unset($winners['title']);
        }

        // A language the person's first source answers stands as that source answers it.
        $firstLanguage = self::titleFieldMap()['original_language'][$firstSource ?? ''] ?? null;
        if ($firstLanguage === null || ($row[$firstLanguage] ?? '') === '') {
            $merged = $fields['original_language'] ?? null;
            $fields['original_language'] = $this->originalLanguage($merged, $row['s_lang'] ?? null);
            if ($fields['original_language'] !== $merged) {
                $winners['original_language'] = MetadataSource::SERVARR;
            }
        }

        // Lidarr and the tags both feed release_kind, so the merged value is closed to one
        // vocabulary whichever source won.
        $fields['release_kind'] = ReleaseKindVocabulary::canonical(is_string($fields['release_kind'] ?? null) ? $fields['release_kind'] : null);
        if ($fields['release_kind'] === null) {
            unset($winners['release_kind']);
        }

        $fields['first_source'] = $firstSource ?? $precedence[0] ?? null;
        $fields['metadata_choices_json'] = $chosenParts === [] ? null : Json::encodeValue($chosenParts);
        $fields['metadata_sources_json'] = MetadataSourceCounts::json(
            array_filter($winners, static fn(?string $source): bool => $source !== null && $source !== NfoOwnRow::SOURCE),
            array_values(array_filter([$firstSource, ...$precedence], is_string(...))),
            RowCast::string($row['s_service'] ?? null),
        );

        $mergedTitle = is_string($fields['title'] ?? null) ? (string) $fields['title'] : '';
        $normalized = $mergedTitle !== '' ? TitleNormalizer::normalize($mergedTitle) : '';

        // Change detection runs against the current canonical values.
        $changed = $this->changedFields($row, $fields, RowCast::int($row['title_id'] ?? null));
        if ($changed === []) {
            return null;
        }

        return [
            'title_id'   => RowCast::int($row['title_id']),
            'fields'     => $fields,
            'normalized' => $normalized,
            'changed'    => $changed,
        ];
    }

    /**
     * Whether a title that uses its original title has one. An album has none, because a source's
     * original title there is a track's artist.
     *
     * @param array<string, mixed> $row
     */
    private static function usesOriginalTitle(array $row, mixed $original): bool
    {
        return is_string($original) && trim($original) !== '' && self::isProviderKind($row['title_kind'] ?? null);
    }

    /**
     * The update of a title no source has a row for: the choices a person made for it and the source
     * that goes first, with every other value as it is stored. Null when neither changed, and for a
     * title that never had a choice.
     *
     * @param array<string, mixed> $row
     * @param list<string> $precedence
     * @return array{title_id: int, fields: array<string, mixed>, normalized: string, changed: list<string>}|null
     */
    private function choicesOfUnsourced(array $row, array $precedence, ?MetadataChoiceSet $choices): ?array
    {
        $titleId = RowCast::int($row['title_id'] ?? null);
        $parts = $choices?->partsOf($titleId) ?? [];
        if ($parts === [] && ($row['metadata_choices_json'] ?? null) === null) {
            return null;
        }
        $fields = array_intersect_key($row, self::TITLE_COLUMN_TYPES + self::DETAIL_COLUMN_TYPES);
        $fields['first_source'] = $choices?->for($titleId)->firstSource->value ?? $precedence[0] ?? null;
        $fields['metadata_choices_json'] = $parts === [] ? null : Json::encodeValue($parts);
        $changed = $this->changedFields($row, $fields, $titleId);

        return $changed === [] ? null : ['title_id' => $titleId, 'fields' => $fields, 'normalized' => '', 'changed' => $changed];
    }

    /**
     * Each field's order for a title that has choices, or null for one whose sources rank as the
     * install ranks them.
     *
     * @param list<string> $fields
     * @param list<string> $precedence
     * @param array<string, list<string>> $fieldPrecedence
     * @return array<string, list<string>>|null
     */
    private static function chosenOrders(MetadataChoiceSet $choices, int $titleId, array $fields, array $precedence, array $fieldPrecedence = []): ?array
    {
        $resolved = $choices->for($titleId);

        return !$resolved->ranksSources() ? null : ChosenSourceOrders::of($resolved, $fields, $precedence, $fieldPrecedence);
    }

    /**
     * The order of a title that chose a language, with the providers that only know its original name last.
     *
     * @param list<string> $order
     * @param array<string, mixed> $row
     * @return list<string>
     */
    private function titleOrder(array $order, array $row, ?ResolvedMetadataChoices $chosen): array
    {
        if ($chosen?->languageChosen !== true) {
            return $order;
        }

        return UntranslatedText::last($order, array_values(array_filter(ConnectionRole::MetadataProvider->types(), fn(string $type): bool => $this->untranslated->isTitle(
            RowCast::string($row[$type . '_title'] ?? null),
            RowCast::string($row[$type . '_original_title'] ?? null),
            RowCast::string($row[$type . '_original_language'] ?? null),
            $chosen->providerLanguage,
        ))));
    }

    /**
     * The order of an episode's or a season's name under a chosen language, with the providers that only
     * number it last.
     *
     * @param list<string> $order
     * @param array<string, mixed> $row
     * @return list<string>
     */
    private static function nameOrder(array $order, array $row, bool $languageChosen): array
    {
        return !$languageChosen ? $order : UntranslatedText::last($order, array_values(array_filter(
            ConnectionRole::MetadataProvider->types(),
            static fn(string $type): bool => UntranslatedText::isName(RowCast::string($row[$type . '_name'] ?? null), ($row[$type . '_summary_id'] ?? null) !== null),
        )));
    }

    /**
     * An order with the sources that know an episode by its number alone behind the rest, so such a name
     * stands only where no source has a real one. A track's name is taken as it is.
     *
     * @param list<string> $order
     * @param array<string, mixed> $row
     * @return list<string>
     */
    private static function episodeNameOrder(array $order, array $row): array
    {
        if (RowCast::string($row['title_kind'] ?? null) !== MediaKind::Series->titleKind()) {
            return $order;
        }
        $columns = self::memberFieldMap()['name'] ?? [];
        $series = RowCast::string($row['series_title'] ?? null);
        [$season, $episode] = [RowCast::nullableInt($row['volume_number'] ?? null), RowCast::nullableInt($row['entry_number'] ?? null)];
        $numbers = static fn(string $name): bool => PlaceholderEpisodeName::is($name, $series, $season, $episode);
        $names = [];
        foreach ($order as $source) {
            $names[$source] = RowCast::string($row[$columns[$source] ?? ''] ?? null);
        }
        // Almost every episode's first name is a real one, so the others are read only where it is not.
        $first = array_find($names, static fn(string $name): bool => $name !== '');

        // The series' title alone is often a pilot's real name, so it gives way only where the first name numbers the episode.
        $saysNothing = static fn(string $name): bool => $numbers($name) || PlaceholderEpisodeName::isSeriesTitle($name, $series);

        return $first === null || !$numbers($first) ? $order : UntranslatedText::last($order, array_keys(array_filter($names, $saysNothing)));
    }

    /**
     * Every source in the order that holds a value of the field, first in rank first, as
     * {@see pickFrom()} would take each one if those before it held none. The value the merge
     * picks is the first of them.
     *
     * @param array<string, mixed> $row
     * @param array<string, string> $sourceColumns
     * @param list<string> $order
     * @return list<array{value: mixed, source: string}>
     */
    private function holdersOf(array $row, array $sourceColumns, array $order, bool $isJsonList): array
    {
        $holders = [];
        foreach ($order as $source) {
            $held = $this->pickFrom($row, $sourceColumns, [$source], $isJsonList);
            if ($held !== null) {
                $holders[] = $held;
            }
        }

        return $holders;
    }

    /**
     * The first non-null source value in precedence order. For a JSON list, a source
     * contributes only when its list is non-empty, because the winner takes the field.
     *
     * @param array<string, mixed> $row
     * @param array{servarr?: string, plex?: string, mediainfo?: string} $sourceColumns
     * @param list<string> $precedence
     */
    private function pickValue(array $row, array $sourceColumns, array $precedence, bool $isJsonList): mixed
    {
        return $this->pickFrom($row, $sourceColumns, $precedence, $isJsonList)['value'] ?? null;
    }

    /**
     * A title row without what a tag Tabularr filled gives as the NFO source and through the servers that read it,
     * without an IMDb or TMDB rating of 0, which {@see self::UNRATED_AT_ZERO} says is none, and without a name
     * that holds an ID token, which {@see self::NAMES_WITHOUT_ID_TOKENS} says no source gives.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function maskedTitle(array $row): array
    {
        $row = NfoFilledMask::masked($row, NfoOwnRow::TITLE, self::titleFieldMap());
        foreach (self::UNRATED_AT_ZERO as $field) {
            foreach (self::titleFieldMap()[$field] ?? [] as $column) {
                if (is_numeric($row[$column] ?? null) && (float) $row[$column] <= 0.0) {
                    $row[$column] = null;
                }
            }
        }
        foreach (self::NAMES_WITHOUT_ID_TOKENS as $field) {
            foreach (self::titleFieldMap()[$field] ?? [] as $source => $column) {
                $name = $row[$column] ?? null;
                $server = MediaServerService::tryFrom($source);
                if (is_string($name) && (FolderIdParser::holdsToken($name)
                    || ($server !== null && self::repeatsTitleFolder($row, $name) && !self::serverMatchedTitle($row, $server)))) {
                    $row[$column] = null;
                }
            }
        }

        return $row;
    }

    /**
     * Whether a name only repeats the raw name of the title's folder, such as `Fargo (1996)` for the
     * folder `Fargo (1996) {tmdb-275}`, and so is not the title the scan reads from that folder. A
     * Jellyfin that has no metadata for a film or a show names it that way, and the name would then
     * win the merge and give Rename Files the year twice. The folder's ID tags, the case, and the
     * spacing are left out of the comparison. A name equal to the folder's own title, or a loose
     * film's file, whose path names no folder of its own, never repeats it. A server's name that
     * repeats it still counts when {@see serverMatchedTitle()} says the server matched the title.
     *
     * @param array<string, mixed> $row
     */
    private static function repeatsTitleFolder(array $row, string $name): bool
    {
        $folder = basename(PathNormalizer::normalize(RowCast::string($row['title_path'] ?? null)));
        $candidate = self::comparableName($name);
        if ($folder === '' || $candidate === '') {
            return false;
        }

        return $candidate === self::comparableName($folder)
            && $candidate !== self::comparableName(TitleMetadataParser::folderTitleAndYear($folder)['title']);
    }

    /**
     * Whether a media server's row of the title carries a TheTVDB, TMDB, or IMDb ID that the title
     * folder's own ID tags do not give, so the server took its name from metadata and not from the
     * folder. A series whose real name ends in a year, as "Doctor Who (2005)" does, then keeps that
     * name although it repeats its folder. A server with no metadata still reads the ID tag of the
     * folder, so an ID the folder names proves nothing.
     *
     * @param array<string, mixed> $row
     */
    private static function serverMatchedTitle(array $row, MediaServerService $server): bool
    {
        $folderIds = FolderIdParser::parse(RowCast::string($row['title_path'] ?? null));
        $prefix = $server->tableAlias() . '_';
        foreach (['tvdb' => 'tvdb_id', 'tmdb' => 'tmdb_id', 'imdb' => 'imdb_id'] as $scheme => $column) {
            $id = $row[$prefix . $column] ?? null;
            if ($id === null || $id === '' || $id === 0) {
                continue;
            }
            if (RowCast::string($id) !== RowCast::string($folderIds[$scheme] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a media server that matched the title, as {@see serverMatchedTitle()} says, gives
     * `$name` as the title's name, so a name that repeats the folder is that server's own.
     *
     * @param array<string, mixed> $row
     */
    private static function matchedServerGives(array $row, string $name): bool
    {
        foreach (self::titleFieldMap()['title'] ?? [] as $source => $column) {
            $server = MediaServerService::tryFrom($source);
            if ($server !== null && is_string($row[$column] ?? null) && self::comparableName($row[$column]) === self::comparableName($name)
                && self::serverMatchedTitle($row, $server)) {
                return true;
            }
        }

        return false;
    }

    /** A name without its ID tags, in lower case, with its spacing made single. */
    private static function comparableName(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', FolderIdParser::stripTokens($name)) ?? ''));
    }

    /**
     * The name a title keeps where no source gives one. A stored name that holds an ID token, or
     * that only repeats the folder's raw name as {@see repeatsTitleFolder()} says, which an earlier
     * merge took from a server's raw folder name, gives way to the name the scan reads from the
     * title's folder, so the title stops showing the token or the year once it merges again. A
     * name that a server which matched the title gives stays, as {@see matchedServerGives()} says.
     *
     * @param array<string, mixed> $row
     */
    private static function keptName(array $row, mixed $kept): mixed
    {
        if (!is_string($kept) || (!FolderIdParser::holdsToken($kept) && (!self::repeatsTitleFolder($row, $kept) || self::matchedServerGives($row, $kept)))) {
            return $kept;
        }
        $folder = basename(PathNormalizer::normalize(RowCast::string($row['title_path'] ?? null)));
        $name = $folder === '' ? '' : trim(TitleMetadataParser::folderTitleAndYear($folder)['title']);
        if ($name === '' || FolderIdParser::holdsToken($name)) {
            $name = trim(preg_replace('/\s+/u', ' ', FolderIdParser::stripTokens($kept)) ?? '');
        }

        return $name === '' ? $kept : $name;
    }

    /**
     * An episode row as {@see maskedTitle()} makes a title's.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function maskedEntry(array $row): array
    {
        return NfoFilledMask::masked($row, NfoOwnRow::ENTRY, self::memberFieldMap());
    }

    /** Whether Tabularr filled tags into a file somebody else wrote, which the rows then carry. */
    private function filled(): bool
    {
        return $this->nfoSource?->isFilled() ?? false;
    }

    /**
     * The title row with what a file Tabularr wrote may still give, see {@see NfoOwnRow}.
     *
     * @param array<string, mixed> $row
     * @param list<string> $sourceOrder
     * @return array<string, mixed>
     */
    private function withOwnTitle(array $row, array $sourceOrder): array
    {
        return NfoOwnRow::prepared($row, NfoOwnRow::TITLE, $this->sourcesHolding($row, $sourceOrder));
    }

    /**
     * What a file Tabularr wrote gives for a field, or null. A kept field that holds another value
     * keeps that one.
     *
     * @param array<string, mixed> $row
     * @return array{value: mixed, source: string}|null
     */
    private function ownPick(array $row, string $field, mixed $kept = null): ?array
    {
        $value = $row['own_' . $field] ?? null;
        if ($value === null || $value === '' || (in_array($field, self::JSON_LIST_FIELDS, true) && (!is_string($value) || !$this->jsonListIsNonEmpty($value, NfoOwnRow::SOURCE, 'own_' . $field, $row)))) {
            return null;
        }
        $differs = $kept !== null && $kept !== '' && in_array($field, [...self::KEPT_FIELDS, 'name'], true) && RowCast::string($kept) !== RowCast::string($value);

        return $differs ? null : ['value' => $value, 'source' => NfoOwnRow::SOURCE];
    }

    /**
     * {@see pickValue()} with the source that gives it, or null where none does.
     *
     * @param array<string, mixed> $row
     * @param array<string, string> $sourceColumns
     * @param list<string> $precedence
     * @return array{value: mixed, source: string}|null
     */
    private function pickFrom(array $row, array $sourceColumns, array $precedence, bool $isJsonList): ?array
    {
        foreach ($precedence as $source) {
            $column = $sourceColumns[$source] ?? null;
            if ($column === null || !array_key_exists($column, $row)) {
                continue;
            }
            $value = $row[$column];
            if ($isJsonList) {
                if (is_string($value) && $this->jsonListIsNonEmpty($value, $source, $column, $row)) {
                    return ['value' => $value, 'source' => $source];
                }
                continue;
            }
            if ($value !== null && $value !== '') {
                return ['value' => $value, 'source' => $source];
            }
        }

        return null;
    }

    /**
     * The merged Original Language, where a media manager's answer in a language other than
     * English outranks a provider's English. Sonarr answers English for a language it cannot
     * map, so only a manager's English cannot be told from a real answer. A manager value that
     * names no language, such as Unknown, never wins.
     */
    private function originalLanguage(mixed $merged, mixed $manager): mixed
    {
        if (!is_string($merged) || !is_string($manager)) {
            return $merged;
        }
        $managerCode = $this->languages->getIso2FromName($manager);

        return $this->languages->getIso2FromName($merged) === 'EN' && $managerCode !== null && $managerCode !== 'EN' ? $manager : $merged;
    }

    /**
     * A duration of zero is a missing value rather than a measurement. Lidarr reports 0 for
     * every track it has no length for, and 0 would otherwise win the merge, because it is
     * neither null nor the empty string, and overwrite the exact seconds mediainfo extracted
     * from the file. It applies to the duration field only, because 0 is real data for an
     * episode number and for a Rotten Tomatoes or Metacritic score. An IMDb or TMDB rating of 0
     * leaves the row before the pick, as {@see self::UNRATED_AT_ZERO} says.
     */
    private static function withoutZeroDuration(string $canonicalField, mixed $value): mixed
    {
        if ($canonicalField !== 'duration' || !is_numeric($value)) {
            return $value;
        }

        return (float) $value > 0.0 ? $value : null;
    }

    /**
     * Whether the list one source gives holds anything. One that does not decode is logged with
     * the satellite row it came from and holds nothing.
     *
     * @param array<string, mixed> $row
     */
    private function jsonListIsNonEmpty(string $json, string $source, string $column, array $row): bool
    {
        $decoded = Json::decodeValue($json, $jsonError);
        if ($jsonError !== null || !is_array($decoded)) {
            $server = MediaServerService::tryFrom($source);
            [$store, $prefix] = match (true) {
                $source === MetadataSource::SERVARR                                => ['mediamanager_titles', 's_'],
                $source === MetadataSource::NFO                                    => ['nfo_titles', 'nfo_'],
                $source === NfoOwnRow::SOURCE                                      => ['nfo_titles', 'own_'],
                in_array($source, ConnectionRole::MetadataProvider->types(), true) => ['metadataprovider_titles', $source . '_'],
                $server !== null                                                   => ['mediaserver_titles', $server->tableAlias() . '_'],
                default                                                            => [$source, $source . '_'],
            };
            $field = $column === 's_genres' ? 'genres_json' : substr($column, strlen($prefix));
            $this->logger->warning(
                StoredJsonProblem::row($store, $field, RowCast::int($row[$prefix . 'row_id'] ?? null), $jsonError ?? 'Expected an array or object.', 'an empty source list'),
                LogCategory::forClass(self::class),
            );
        }
        return is_array($decoded) && $decoded !== [];
    }

    /**
     * The fields whose merged value differs from the stored one.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $fields
     * @return list<string>
     */
    private function changedFields(array $row, array $fields, int $titleId): array
    {
        $changed = [];
        foreach ($fields as $canonicalField => $value) {
            if ($this->valuesDiffer($canonicalField, $row[$canonicalField] ?? null, $value, $titleId)) {
                $changed[] = $canonicalField;
            }
        }

        return $changed;
    }

    private function valuesDiffer(string $field, mixed $current, mixed $merged, int $titleId): bool
    {
        if ($field === 'genres_json') {
            return $this->normalizeGenresForCompare($current, $titleId) !== $this->normalizeGenresForCompare($merged, $titleId);
        }
        // An absent value and a zero are different, and an empty text is written as absent.
        $current = $current === '' ? null : $current;
        $merged = $merged === '' ? null : $merged;
        if ($current === null || $merged === null) {
            return $current !== $merged;
        }
        // Two texts compare as texts, because a loose compare reads "007" and "7" as one number.
        if (is_string($current) && is_string($merged)) {
            return $current !== $merged;
        }
        // A loose compare, because the database returns strings for numeric columns.
        // phpcs:ignore SlevomatCodingStandard.Operators.DisallowEqualOperators
        return $current != $merged;
    }

    /** @return list<string> */
    private function normalizeGenresForCompare(mixed $value, int $titleId): array
    {
        $jsonError = null;
        $decoded = is_string($value) ? Json::decodeValue($value, $jsonError) : (is_array($value) ? $value : null);
        if ($jsonError !== null) {
            $this->logger->warning(StoredJsonProblem::row('media_title_details', 'genres_json', $titleId, $jsonError, 'no genres for comparison'), LogCategory::forClass(self::class));
        }
        if (!is_array($decoded)) {
            return [];
        }
        $out = Cast::toUniqueTrimmedNonEmptyStringList(array_filter($decoded, is_scalar(...)));
        sort($out, SORT_NATURAL | SORT_FLAG_CASE);
        return $out;
    }

    /**
     * Writes each changed title to `media_titles` and `media_title_details`. The title row's
     * `updated_at` moves whenever either half changes. A half with no change is not written, so
     * a change of the details leaves the title's search index and lookup indexes alone.
     *
     * @param list<array{title_id: int, fields: array<string, mixed>, normalized: string, changed: list<string>}> $updates
     * @return int|false titles written, or false to abort the transaction
     */
    private function applyTitleUpdates(array $updates): int|false
    {
        if ($updates === []) {
            return 0;
        }
        $titleColumns = array_keys(self::TITLE_COLUMN_TYPES);
        $detailColumns = array_keys(self::DETAIL_COLUMN_TYPES);
        /* sql-identifier: every column is a key of TITLE_COLUMN_TYPES */
        $titleStmt = $this->db->prepare(
            'UPDATE media_titles SET title_normalized = :title_normalized, updated_at = :updated_at, '
            . implode(', ', array_map(static fn(string $column): string => $column . ' = :' . $column, $titleColumns))
            . ' WHERE id = :id',
        );
        $touchStmt = $this->db->prepare('UPDATE media_titles SET updated_at = :updated_at WHERE id = :id');
        /* sql-identifier: every column is a key of DETAIL_COLUMN_TYPES */
        $detailsStmt = $this->db->prepare(
            'INSERT INTO media_title_details (media_title_id, ' . implode(', ', $detailColumns) . ') VALUES (:id, '
            . implode(', ', array_map(static fn(string $column): string => $column === 'summary_id' ? self::SUMMARY_ID_SQL : ':' . $column, $detailColumns))
            . ') ON CONFLICT(media_title_id) DO UPDATE SET '
            . implode(', ', array_map(static fn(string $column): string => $column . ' = excluded.' . $column, $detailColumns)),
        );
        if ($titleStmt === false || $touchStmt === false || $detailsStmt === false) {
            $this->logger->error('applyTitleUpdates prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return false;
        }

        $now = DbClock::now();
        $written = 0;
        foreach ($updates as $update) {
            $bindings = [':id' => [$update['title_id'], SQLITE3_INTEGER], ':updated_at' => [$now, SQLITE3_TEXT]];
            $titleChanged = array_intersect($update['changed'], $titleColumns) !== [];
            if ($titleChanged) {
                $bindings[':title_normalized'] = [$update['normalized'], SQLITE3_TEXT];
                foreach (self::TITLE_COLUMN_TYPES as $column => $type) {
                    $bindings[':' . $column] = [$update['fields'][$column] ?? null, $type];
                }
            }
            if (!$this->executeBound($titleChanged ? $titleStmt : $touchStmt, $bindings, 'applyTitleUpdates')) {
                return false;
            }
            if (array_intersect($update['changed'], $detailColumns) !== []) {
                $bindings = [':id' => [$update['title_id'], SQLITE3_INTEGER]];
                foreach (self::DETAIL_COLUMN_TYPES as $column => $type) {
                    $bindings[':' . $column] = [$update['fields'][$column] ?? null, $type];
                }
                if (!$this->executeBound($detailsStmt, $bindings, 'applyTitleUpdates details')) {
                    return false;
                }
            }
            $written++;
        }

        return $written;
    }

    /**
     * Runs a prepared write with its values bound, an absent value as NULL. A title with no name
     * has an empty `title_normalized`, which {@see bindNullable()} would store as NULL.
     *
     * @param array<string, array{0: mixed, 1: int}> $bindings
     */
    private function executeBound(SqliteStatement $stmt, array $bindings, string $what): bool
    {
        $stmt->reset();
        $stmt->clear();
        foreach ($bindings as $key => [$value, $type]) {
            if ($key === ':title_normalized') {
                $stmt->bindValue($key, RowCast::string($value), SQLITE3_TEXT);
                continue;
            }
            $this->bindNullable($stmt, $key, $value, $type);
        }
        if ($stmt->execute() === false) {
            $this->logger->error($what . ' execute failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return false;
        }

        return true;
    }

    /**
     * Computes the canonical media_entries updates from the media manager, media server and
     * metadata provider satellites, scoped through the shared bindings to the same titles as the
     * title merge. An entry with no source row loses its summary and is otherwise left untouched,
     * unless its title's provider data was just removed, when an entry of a movie or series blanks
     * what no source names, as a scan writes it. A read that fails answers null.
     *
     * @param array<string, array{0: mixed, 1: int}> $bindings non-empty; the chunk's title ids
     * @param list<string> $precedence
     * @return list<array{member_id: int, fields: array<string, mixed>, summary_only: bool}>|null
     */
    private function gatherMemberUpdates(array $bindings, array $precedence, ?MetadataChoiceSet $choices, bool $pathFallback, bool $readsNfo, bool $wroteNfo): ?array
    {
        [$sql, $memberBindings] = self::memberSelect($bindings, $readsNfo, $wroteNfo, $this->filled());
        $updates = [];
        $orders = [];
        if ($choices !== null) {
            foreach (array_keys($choices->byTitle) as $titleId) {
                $orders[$titleId] = self::chosenOrders($choices, $titleId, array_keys(self::memberFieldMap()), $precedence) ?? [];
            }
        }
        // The rows are streamed, because 400 titles of long series hold tens of thousands of
        // episodes, and only the ones that changed are kept.
        /* sql-identifier: the joins and the WHERE are literal fragments built above, with every value bound */
        $fetch = $this->sqliteStatementRunner->fetchUntil($sql, $memberBindings, 'member merge fetch', function (array $row) use (&$updates, $orders, $precedence, $choices, $pathFallback): bool {
            $titleId = RowCast::int($row['title_id'] ?? null);
            $own = $orders[$titleId] ?? [];
            if (isset($own['name'])) {
                $own['name'] = self::nameOrder($own['name'], $row, $choices?->for($titleId)->languageChosen === true);
            }
            $update = $this->memberUpdate($row, $precedence, $own, $pathFallback);
            if ($update !== null) {
                $updates[] = $update;
            }

            return true;
        }, LogCategory::forClass(self::class));
        $this->resultHandler->log($fetch, __METHOD__);

        return $fetch->isSuccess() ? $updates : null;
    }

    /**
     * The read of the bound titles' entries with each source's winning row.
     *
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return array{0: string, 1: array<string, array{0: mixed, 1: int}>}
     */
    private static function memberSelect(array $bindings, bool $readsNfo, bool $wroteNfo = false, bool $filled = false): array
    {
        $where = ' WHERE me.media_title_id IN (' . implode(',', array_keys($bindings)) . ')';

        $select = [];
        $joins = [];
        foreach (self::mediaServerSources() as $service) {
            $prefix = $service->tableAlias();
            $alias = $prefix . 'e';
            $echo = self::providerEchoAlias($service, $alias);
            foreach (self::mediaServerSelectColumns($prefix, $alias, self::MEDIA_SERVER_MEMBER_COLUMNS, [], $echo, MediaServerProviderEcho::ENTRY_FIELDS) as $column) {
                $select[] = $column;
            }
            $joins[] = "\n                LEFT JOIN mediaserver_entries " . $alias
                . ' ON ' . $alias . '.id = ' . MediaServerWinningRow::subRowWinningIdSubquery(
                    'mediaserver_entries',
                    'p.media_entry_id = me.id' . MediaServerWinningRow::servicePredicate('p', $service) . MediaServerNfoEcho::usedPredicate('p', 'mediaserver_entries'),
                );
            if ($echo !== null) {
                $joins[] = MediaServerProviderEcho::join($echo, $alias);
            }
            if ($filled) {
                $select[] = NfoFilledMask::readsColumn($alias, $prefix);
            }
        }
        $memberBindings = $bindings;
        foreach (ConnectionRole::MetadataProvider->types() as $index => $type) {
            $parameter = ':metadata_provider_' . $index;
            $memberBindings[$parameter] = [$type, SQLITE3_TEXT];
            $titleAlias = $type . 'pt';
            $alias = $type . 'pe';
            $matchAlias = $type . 'pm';
            $select[] = $alias . '.id AS ' . $type . '_row_id';
            foreach (array_unique(self::METADATA_PROVIDER_MEMBER_COLUMNS) as $column) {
                $select[] = self::providerEpisodeValue($column, $alias, $matchAlias, $titleAlias) . ' AS ' . $type . '_' . $column;
            }
            $joins[] = self::metadataProviderEpisodeTitleJoin($titleAlias, 'me.media_title_id', $parameter);
            $joins[] = "\n                LEFT JOIN metadataprovider_entry_matches " . $matchAlias . ' ON ' . $matchAlias . '.media_entry_id = me.id'
                . ' AND ' . $matchAlias . '.service = ' . $parameter . ' AND ' . $matchAlias . '.joined = 1';
            $joins[] = "\n                LEFT JOIN metadataprovider_entries " . $alias . ' ON ' . $alias . '.id = (SELECT x.id FROM metadataprovider_entries x'
                . ' WHERE x.media_title_id = me.media_title_id AND x.connection_id = ' . $titleAlias . '.connection_id'
                . ' AND x.provider_id = ' . $matchAlias . '.provider_id ORDER BY x.season_number, x.episode_number, x.position LIMIT 1)';
        }
        if ($readsNfo) {
            $select[] = 'nfoe.id AS nfo_row_id';
            $select[] = 'nfoe.nfo_file_id AS nfo_file_id';
            foreach (self::NFO_MEMBER_COLUMNS as $column) {
                $select[] = 'nfoe.' . $column . ' AS nfo_' . $column;
            }
            // A block whose numbers are not its video's joins no episode.
            $joins[] = "\n                LEFT JOIN nfo_entries nfoe ON nfoe.media_entry_id = me.id AND nfoe.is_winner = 1";
        }
        if ($wroteNfo) {
            $own = NfoOwnRow::sql('nfo_entries', NfoOwnRow::ENTRY, 'o.media_entry_id = me.id');
            array_push($select, ...$own['select']);
            $joins[] = $own['join'];
        }
        if ($filled) {
            $mask = NfoFilledMask::entrySql();
            array_push($select, ...$mask['select']);
            $joins[] = $mask['join'];
        }

        $sql = 'SELECT me.id AS member_id, me.media_title_id AS title_id, mt.kind AS title_kind, mt.title AS series_title,
                       me.number AS entry_number, (SELECT nv.number FROM media_volumes nv WHERE nv.id = me.media_volume_id) AS volume_number,
                       me.name, me.release_date, me.duration, me.summary_id,
                       mme.id AS s_row_id, CASE WHEN sd.id IS NULL THEN mme.title END AS s_name, CASE WHEN sd.id IS NULL THEN mme.release_date END AS s_release_date,
                       mme.duration AS s_duration, CASE WHEN sd.id IS NULL THEN mme.summary_id END AS s_summary_id,
                       sd.id IS NOT NULL AS sonarr_differs'
            . ',
                       ' . implode(', ', $select) . '
                FROM media_entries me
                JOIN media_titles mt ON mt.id = me.media_title_id
                LEFT JOIN mediamanager_entries mme
                       ON mme.id = ' . MediaManagerWinningRow::entryWinningIdSubquery('me.id') . '
                LEFT JOIN metadataprovider_entry_matches sd ON sd.id = (SELECT x.id FROM metadataprovider_entry_matches x, json_each(' . self::jsonList('x.proofs_json') . ') j
                                                                        WHERE x.media_entry_id = me.id AND j.value = :sonarr_differs LIMIT 1)'
            . implode('', $joins)
            . $where;
        // Sonarr's name, date, and plot are of another episode where the file's own name names this one,
        // and so are a media server's when it follows Sonarr's number, so the providers come first then.
        $memberBindings[':sonarr_differs'] = [EpisodeProof::SonarrDiffers->label(), SQLITE3_TEXT];

        return [$sql, $memberBindings];
    }

    /**
     * One entry's canonical update, or null when nothing differs or nothing names it.
     *
     * @param array<string, mixed> $row
     * @param list<string> $precedence
     * @param array<string, list<string>> $orders The title's own field orders, for a title that has choices.
     * @return array{member_id: int, fields: array<string, mixed>, summary_only: bool}|null
     */
    private function memberUpdate(array $row, array $precedence, array $orders, bool $pathFallback): ?array
    {
        $memberId = RowCast::int($row['member_id'] ?? null);
        $titleId = RowCast::int($row['title_id'] ?? null);
        $blankUnsourced = $pathFallback && self::isProviderKind($row['title_kind'] ?? null);
        if ($memberId < 1 || (!$pathFallback && ($row['summary_id'] ?? null) === null && ($row['own_row_id'] ?? null) === null && !$this->hasAnySourceRow($row))) {
            return null;
        }
        $row = NfoOwnRow::prepared(self::maskedEntry($row), NfoOwnRow::ENTRY, $this->sourcesHolding($row, $precedence));
        $fields = [];
        $differs = RowCast::int($row['sonarr_differs'] ?? null) === 1;
        foreach (self::memberFieldMap() as $canonicalField => $sourceColumns) {
            $order = $orders[$canonicalField] ?? $precedence;
            if ($differs && $canonicalField !== 'duration') {
                $order = self::providersFirst($order);
            }
            $value = self::withoutZeroDuration(
                $canonicalField,
                $this->pickValue($row, $sourceColumns, $canonicalField === 'name' ? self::episodeNameOrder($order, $row) : $order, false),
            );
            // A field keeps its current canonical value when no participating source
            // provides one. The tag refiner writes the mediainfo-derived name and duration
            // straight into media_entries, because there is no per-entry mediainfo
            // satellite column to re-read, so blanking would destroy the only copy. An
            // album Plex matched and Lidarr did not has p_row_id set and s_duration
            // NULL. A movie or series entry whose provider data was removed blanks
            // instead, because no tag refiner writes one and the value may be the
            // provider's. No refiner writes a summary, so a summary never outlives its sources.
            $own = $this->ownPick($row, $canonicalField)['value'] ?? null;
            if (($value === null || $value === '') && !$blankUnsourced && $canonicalField !== 'summary_id') {
                $value = $row[$canonicalField] ?? null;
            }
            // A file Tabularr wrote comes after all of them.
            $value = $value === null || $value === '' ? $own : $value;
            $fields[$canonicalField] = $value;
        }
        $changed = $this->changedFields($row, $fields, $titleId);
        if ($changed === []) {
            return null;
        }

        return ['member_id' => $memberId, 'fields' => $fields, 'summary_only' => $changed === ['summary_id']];
    }

    /**
     * An order with the metadata providers ahead of every other source, each group in its own order.
     * An entry whose file's own name names another episode than Sonarr's takes its name, date, and
     * summary from the providers, which match the episode the name names, because Sonarr's are
     * masked and a media server that follows Sonarr's number shows the episode at that number,
     * such as Plex showing "In Deep" for a file named for "Panic at Malibu Pier". Its runtime is
     * the file's, so the duration keeps the order it has.
     *
     * @param list<string> $order
     * @return list<string>
     */
    private static function providersFirst(array $order): array
    {
        $providers = ConnectionRole::MetadataProvider->types();
        $first = array_values(array_filter($order, static fn(string $source): bool => in_array($source, $providers, true)));

        return [...$first, ...array_values(array_diff($order, $first))];
    }

    /**
     * The join to the winning `metadataprovider_titles` row of one provider type that holds
     * episodes, the lowest connection that is on, as {@see MetadataProviderWinningRow} decides.
     */
    private static function metadataProviderEpisodeTitleJoin(string $alias, string $titleColumn, string $serviceParameter): string
    {
        return "\n                LEFT JOIN metadataprovider_titles " . $alias . ' ON ' . $alias
            . '.id = ' . MetadataProviderWinningRow::episodesRowIdSql($titleColumn, $serviceParameter);
    }

    /**
     * The value a joined provider episode gives an entry. A file that holds several of the
     * provider's episodes takes their names together, the first one's date and summary, and the sum
     * of their lengths. A list of episodes whose JSON is malformed counts as no list, so the match
     * gives its one episode.
     */
    private static function providerEpisodeValue(string $column, string $alias, string $matchAlias, string $titleAlias): string
    {
        $several = match ($column) {
            'name'     => "group_concat(y.name, ' / ')",
            'duration' => 'SUM(y.duration)',
            default    => null,
        };
        if ($several === null) {
            return $alias . '.' . $column;
        }

        return 'CASE WHEN ' . $matchAlias . '.provider_ids_json IS NULL OR NOT json_valid(' . $matchAlias . '.provider_ids_json) THEN ' . $alias . '.' . $column . ' ELSE (SELECT ' . $several
            . ' FROM (SELECT x.name, x.duration FROM json_each(' . $matchAlias . '.provider_ids_json) j JOIN metadataprovider_entries x ON x.id = ('
            . 'SELECT z.id FROM metadataprovider_entries z WHERE z.media_title_id = me.media_title_id AND z.connection_id = ' . $titleAlias . '.connection_id'
            . ' AND z.provider_id = j.value ORDER BY z.season_number, z.episode_number, z.position LIMIT 1) ORDER BY j.key) y) END';
    }

    /**
     * A JSON list column as `json_each()` reads it, as SQL. A malformed value reads as an empty
     * list, because `json_each()` of malformed JSON fails the whole statement, which would stop the
     * merge of every title in the pass over one bad row.
     */
    private static function jsonList(string $column): string
    {
        return 'CASE WHEN json_valid(' . $column . ') THEN ' . $column . " ELSE '[]' END";
    }

    /** Whether a title kind is one a metadata provider serves, a movie or a series. */
    private static function isProviderKind(mixed $kind): bool
    {
        return in_array($kind, [MediaKind::Movie->titleKind(), MediaKind::Series->titleKind()], true);
    }

    /**
     * @param list<array{member_id: int, fields: array<string, mixed>, summary_only: bool}> $updates
     * @return int|false rows written, or false to abort the transaction
     */
    private function applyMemberUpdates(array $updates): int|false
    {
        if ($updates === []) {
            return 0;
        }

        // A summary is written alone where nothing else changed, because a write of `name` rebuilds
        // the entry in the search index.
        $stmt = $this->db->prepare(
            'UPDATE media_entries SET name = :name, release_date = :release_date, duration = :duration, summary_id = ' . self::SUMMARY_ID_SQL . ', updated_at = :updated_at WHERE id = :id',
        );
        $summaryStmt = $this->db->prepare('UPDATE media_entries SET summary_id = ' . self::SUMMARY_ID_SQL . ', updated_at = :updated_at WHERE id = :id');
        if ($stmt === false || $summaryStmt === false) {
            $this->logger->error('applyMemberUpdates prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return false;
        }

        $now = DbClock::now();
        $written = 0;
        foreach ($updates as $update) {
            $f = $update['fields'];
            $bindings = [
                ':id'         => [$update['member_id'], SQLITE3_INTEGER],
                ':updated_at' => [$now, SQLITE3_TEXT],
                ':summary_id' => [$f['summary_id'] ?? null, SQLITE3_INTEGER],
            ];
            if (!$update['summary_only']) {
                $bindings += [
                    ':name'         => [$f['name'] ?? null, SQLITE3_TEXT],
                    ':release_date' => [$f['release_date'] ?? null, SQLITE3_TEXT],
                    ':duration'     => [$f['duration'] ?? null, SQLITE3_FLOAT],
                ];
            }
            if (!$this->executeBound($update['summary_only'] ? $summaryStmt : $stmt, $bindings, 'applyMemberUpdates')) {
                return false;
            }
            $written++;
        }

        return $written;
    }

    /**
     * Computes the canonical media_volumes updates from the media server and metadata provider
     * satellites, the name and the summary, scoped to the same titles as the title merge. A
     * volume with no satellite row is left untouched, unless its title's provider data was just
     * removed, when a movie or series volume blanks what no source names, as a scan writes it.
     *
     * @param array<string, array{0: mixed, 1: int}> $bindings non-empty; the chunk's title ids
     * @param list<string> $precedence
     * @return list<array{group_id: int, fields: array<string, mixed>}>|null
     */
    private function gatherGroupUpdates(array $bindings, array $precedence, ?MetadataChoiceSet $choices, bool $pathFallback, bool $readsNfo, bool $wroteNfo): ?array
    {
        [$sql, $groupBindings] = self::groupSelect($bindings, $readsNfo, $wroteNfo);
        /* sql-identifier: the joins and the WHERE are literal fragments groupSelect() builds, with every value bound */
        $fetch = $this->sqliteStatementRunner->fetchAll($sql, $groupBindings, 'group merge fetch', LogCategory::forClass(self::class));
        $this->resultHandler->log($fetch, __METHOD__);
        if ($fetch->isFailure()) {
            return null;
        }

        $updates = [];
        foreach ($fetch->getValue() as $row) {
            $groupId = RowCast::int($row['group_id'] ?? null);
            $titleId = RowCast::int($row['title_id'] ?? null);
            // A volume no source has a row for keeps its name, unless its title's source data was
            // just removed. The tag refiner names a disc, and no table holds that name to read
            // again, so a disc keeps its name then too. A summary goes with its source.
            $sourced = $this->hasAnySourceRow($row);
            if ($groupId < 1 || (!$pathFallback && !$sourced && ($row['summary_id'] ?? null) === null && ($row['own_row_id'] ?? null) === null)) {
                continue;
            }
            $row = NfoOwnRow::prepared($row, NfoOwnRow::VOLUME, $this->sourcesHolding($row, $precedence));
            $fields = [];
            $orders = (isset($choices?->byTitle[$titleId]) ? self::chosenOrders($choices, $titleId, array_keys(self::groupFieldMap()), $precedence) : null) ?? [];
            if (isset($orders['name'])) {
                $orders['name'] = self::nameOrder($orders['name'], $row, $choices?->for($titleId)->languageChosen === true);
            }
            foreach (self::groupFieldMap() as $canonicalField => $sourceColumns) {
                $fields[$canonicalField] = $this->pickValue($row, $sourceColumns, $orders[$canonicalField] ?? $precedence, false);
            }
            if (!$sourced && (!$pathFallback || !self::isProviderKind($row['title_kind'] ?? null))) {
                $fields['name'] = $row['name'] ?? null;
            }
            // A file Tabularr wrote comes after all of them.
            foreach ($fields as $canonicalField => $value) {
                $fields[$canonicalField] = $value === null || $value === '' ? $this->ownPick($row, $canonicalField)['value'] ?? null : $value;
            }
            if ($this->changedFields($row, $fields, $titleId) === []) {
                continue;
            }
            $updates[] = ['group_id' => $groupId, 'fields' => $fields];
        }

        return $updates;
    }

    /**
     * The read of the bound titles' seasons with each source's winning row.
     *
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return array{0: string, 1: array<string, array{0: mixed, 1: int}>}
     */
    private static function groupSelect(array $bindings, bool $readsNfo, bool $wroteNfo = false): array
    {
        $where = ' WHERE mv.media_title_id IN (' . implode(',', array_keys($bindings)) . ')';

        $select = [];
        $joins = [];
        foreach (self::mediaServerSources() as $service) {
            $prefix = $service->tableAlias();
            $alias = $prefix . 'v';
            $echo = self::providerEchoAlias($service, $alias);
            foreach (self::mediaServerSelectColumns($prefix, $alias, self::MEDIA_SERVER_VOLUME_COLUMNS, [], $echo, MediaServerProviderEcho::VOLUME_FIELDS) as $column) {
                $select[] = $column;
            }
            $joins[] = "\n                LEFT JOIN mediaserver_volumes " . $alias
                . ' ON ' . $alias . '.id = ' . MediaServerWinningRow::subRowWinningIdSubquery(
                    'mediaserver_volumes',
                    'p.media_volume_id = mv.id' . MediaServerWinningRow::servicePredicate('p', $service) . MediaServerNfoEcho::usedPredicate('p', 'mediaserver_volumes'),
                );
            if ($echo !== null) {
                $joins[] = MediaServerProviderEcho::join($echo, $alias);
            }
        }
        $groupBindings = $bindings;
        foreach (ConnectionRole::MetadataProvider->types() as $index => $type) {
            $parameter = ':metadata_provider_' . $index;
            $groupBindings[$parameter] = [$type, SQLITE3_TEXT];
            $titleAlias = $type . 'pt';
            $alias = $type . 'pv';
            $select[] = $alias . '.id AS ' . $type . '_row_id';
            foreach (array_unique(self::METADATA_PROVIDER_VOLUME_COLUMNS) as $column) {
                $select[] = $alias . '.' . $column . ' AS ' . $type . '_' . $column;
            }
            $joins[] = self::metadataProviderEpisodeTitleJoin($titleAlias, 'mv.media_title_id', $parameter);
            // The map marks the seasons whose files are that season's episodes.
            $joins[] = "\n                LEFT JOIN metadataprovider_volumes " . $alias . ' ON ' . $alias . '.id = (SELECT x.id FROM metadataprovider_volumes x'
                . ' WHERE x.media_title_id = mv.media_title_id AND x.connection_id = ' . $titleAlias . '.connection_id'
                . ' AND x.season_number = mv.number AND x.joined = 1 LIMIT 1)';
        }
        if ($readsNfo) {
            array_push($select, 'nfov.id AS nfo_row_id', 'nfov.season_title AS nfo_title', 'nfov.season_summary_id AS nfo_summary_id');
            $joins[] = "\n                LEFT " . NfoWinningRow::volumeJoin('nfov', 'mv.media_title_id', 'mv.number');
        }
        if ($wroteNfo) {
            $own = NfoOwnRow::sql('nfo_volumes', NfoOwnRow::VOLUME, 'o.media_title_id = mv.media_title_id AND o.volume_number = mv.number');
            array_push($select, ...$own['select']);
            $joins[] = $own['join'];
        }
        $sql = 'SELECT mv.id AS group_id, mv.media_title_id AS title_id, mt.kind AS title_kind, mv.number AS group_number, mv.name, mv.summary_id'
            . ',
                       ' . implode(', ', $select) . '
                FROM media_volumes mv
                JOIN media_titles mt ON mt.id = mv.media_title_id'
            . implode('', $joins)
            . $where;

        return [$sql, $groupBindings];
    }

    /**
     * @param list<array{group_id: int, fields: array<string, mixed>}> $updates
     * @return int|false rows written, or false to abort the transaction
     */
    private function applyGroupUpdates(array $updates): int|false
    {
        if ($updates === []) {
            return 0;
        }

        $stmt = $this->db->prepare('UPDATE media_volumes SET name = :name, summary_id = ' . self::SUMMARY_ID_SQL . ', updated_at = :updated_at WHERE id = :id');
        if ($stmt === false) {
            $this->logger->error('applyGroupUpdates prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return false;
        }

        $now = DbClock::now();
        $written = 0;
        foreach ($updates as $update) {
            $bindings = [
                ':id'         => [$update['group_id'], SQLITE3_INTEGER],
                ':name'       => [$update['fields']['name'] ?? null, SQLITE3_TEXT],
                ':summary_id' => [$update['fields']['summary_id'] ?? null, SQLITE3_INTEGER],
                ':updated_at' => [$now, SQLITE3_TEXT],
            ];
            if (!$this->executeBound($stmt, $bindings, 'applyGroupUpdates')) {
                return false;
            }
            $written++;
        }

        return $written;
    }

    private function bindNullable(SqliteStatement $stmt, string $key, mixed $value, int $type): void
    {
        if ($value === null || $value === '') {
            $stmt->bindValue($key, null, SQLITE3_NULL);
            return;
        }
        if ($type === SQLITE3_INTEGER) {
            $stmt->bindValue($key, RowCast::int($value), SQLITE3_INTEGER);
            return;
        }
        if ($type === SQLITE3_FLOAT) {
            $stmt->bindValue($key, (float) (is_scalar($value) ? $value : 0), SQLITE3_FLOAT);
            return;
        }
        $stmt->bindValue($key, is_scalar($value) ? (string) $value : '', SQLITE3_TEXT);
    }

    /**
     * The ordered source list, resolved once per merge call.
     *
     * It delegates to {@see MetadataSourcePrecedence} rather than reading the setting here, so
     * the resolve rule has one owner.
     *
     * @return list<string>
     */
    private function resolvePrecedence(): array
    {
        return $this->precedence->resolveValues();
    }
}

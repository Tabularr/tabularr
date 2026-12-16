<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Models;

/**
 * Registry of wire-format details for each supported Servarr connection type.
 *
 * Every property that would otherwise need an isRadarr() ternary lives here as one map entry
 * per type: the endpoint, the idField, the API paths, the expected response keys and the
 * labels a reader sees. Adding another type is one addition to MAP.
 *
 * @phpstan-type MetaEntry = array{
 *     type: string, apiVersion: string, endpoint: string, titleRoute: string, deleteExclusionParam: string,
 *     exclusionCollectionPath: string,
 *     idField: string, idType: string, externalIdField: string,
 *     rescanCommand: string, fileRenameIdField: string, fileEditorIdField: string,
 *     fileEditorEndpoint: string, fileApiPath: string, fileApiSingular: string,
 *     filePathField: string, entityLabel: string, fileLabel: string,
 *     releaseDateField: string, homeReleaseDateField: string, fileKeys: list<string>, qualityProfileKeys: list<string>,
 *     itemKeys: list<string>, itemNestedKeys: array<string, list<string>>,
 *     itemFlattenKeys: array<string, string>, itemJoinKeys: array<string, list<string>>,
 *     lookupOmitsLibraryFields: bool, refreshCommand: string,
 *     titleEditFields: list<ServarrTitleEditField>
 * }
 */
final readonly class ServarrTypeMeta
{
    /** The separator between the fields {@see $itemJoinKeys} joins, which no title holds. */
    public const string JOINED_FIELD_SEPARATOR = "\x1F";

    /**
     * Every top-level key {@see \App\Connections\Servarr\Services\ServarrSyncService}'s title mappers read
     * off a Sonarr or Radarr item. It is the union across both types, since a movie has no
     * `network` and a series no `studio`, because the mappers read the same field names for
     * either. A per-type list makes dropping a field a data loss the day one of them starts
     * answering with it.
     *
     * @var list<string>
     */
    private const array TITLE_ITEM_KEYS = [
        'id', 'path', 'title', 'titleSlug', 'sortTitle', 'originalTitle', 'alternateTitles',
        'year', 'status', 'runtime', 'overview',
        'monitored', 'added', 'certification', 'genres', 'tags', 'ratings', 'studio',
        'network', 'qualityProfileId', 'originalLanguage', 'imdbId', 'tmdbId', 'tvdbId',
        'images',
    ];

    /**
     * The title-variant list both Sonarr and Radarr answer, flattened to bare strings at
     * ingest; see {@see $itemFlattenKeys}. Radarr's entries are
     * `{sourceType, movieMetadataId, title, id}` and Sonarr's are
     * `{title, seasonNumber, sceneSeasonNumber?, sceneOrigin?, comment?}`. Only `title` is
     * read, and the surrounding object is what makes this list expensive to hold.
     *
     * @var array<string, string>
     */
    private const array TITLE_FLATTEN_KEYS = ['alternateTitles' => 'title'];

    /**
     * @var array<string, MetaEntry>
     */
    private const array MAP = [
        'radarr' => [
            'type'               => 'radarr',
            'apiVersion'         => 'v3',
            'endpoint'           => 'movie',
            'titleRoute'         => 'movie',
            // Not the Sonarr spelling. Radarr's is
            // `DeleteMovie(int id, bool deleteFiles = false, bool addImportExclusion = false)`
            // in Radarr.Api.V3/Movies/MovieController.cs, against Sonarr's
            // `DeleteSeries(int id, bool deleteFiles = false, bool addImportListExclusion = false)`
            // in Sonarr.Api.V3/Series/SeriesController.cs. ASP.NET ignores a query parameter
            // it does not bind, so sending Sonarr's name to Radarr deletes the movie, answers
            // 200 and creates no exclusion, and the import list re-adds it and it downloads
            // again, which is the outcome the option promises to prevent. These two strings
            // differ, and they stay different.
            'deleteExclusionParam' => 'addImportExclusion',
            // Its collection is at a different route again. Measured 2026-09-01: GET
            // /api/v3/importlistexclusion is a 404 on Radarr, while Sonarr and Lidarr serve
            // it. One feature, three spellings.
            'exclusionCollectionPath' => '/exclusions',
            'idField'            => 'movieId',
            'idType'             => 'tmdb',
            'externalIdField'    => 'tmdbId',
            'rescanCommand'      => 'RescanMovie',
            'fileRenameIdField'  => 'movieFileId',
            'fileEditorIdField'  => 'movieFileIds',
            'fileEditorEndpoint' => '/moviefile/editor',
            'fileApiPath'        => '/moviefile',
            'fileApiSingular'    => 'moviefile',
            'filePathField'      => 'path',
            'entityLabel'        => 'movie',
            'fileLabel'          => 'movie',
            // The premiere, which TMDB and the media servers call the release date. Radarr's
            // `releaseDate` is the home release, the first of the digital and physical dates.
            'releaseDateField'   => 'inCinemas',
            'homeReleaseDateField' => 'releaseDate',
            'fileKeys'           => [
                'movieId', 'relativePath', 'path', 'size', 'dateAdded', 'releaseGroup',
                'edition', 'sceneName', 'languages', 'quality', 'customFormats',
                'customFormatScore', 'indexerFlags', 'mediaInfo', 'originalFilePath',
                'qualityCutoffNotMet', 'id',
            ],
            'qualityProfileKeys' => [
                'name', 'upgradeAllowed', 'cutoff', 'items',
                'minFormatScore', 'cutoffFormatScore', 'minUpgradeFormatScore',
                'formatItems', 'language', 'id',
            ],
            // `movieFile`, which is a full file record with mediaInfo, and `statistics` are the
            // bulk of a /movie record and neither is read. Images survive only through the
            // coverType sub-projection below, and `alternateTitles` and the `collection`'s
            // title only as strings.
            'itemKeys'           => [...self::TITLE_ITEM_KEYS, 'inCinemas', 'releaseDate', 'collection'],
            // Availability needs the cover type claim rather than the upstream image URLs.
            'itemNestedKeys'     => ['images' => ['coverType']],
            'itemFlattenKeys'    => [...self::TITLE_FLATTEN_KEYS, 'collection' => 'title'],
            'itemJoinKeys'       => [],
            // Radarr's lookup includes a held movie's alternate titles.
            'lookupOmitsLibraryFields' => false,
            'refreshCommand'     => 'RefreshMovie',
            'titleEditFields'    => [
                ServarrTitleEditField::Monitored,
                ServarrTitleEditField::QualityProfile,
                ServarrTitleEditField::MinimumAvailability,
                ServarrTitleEditField::Path,
                ServarrTitleEditField::Tags,
            ],
        ],
        'sonarr' => [
            'type'               => 'sonarr',
            'apiVersion'         => 'v3',
            'endpoint'           => 'series',
            'titleRoute'         => 'series',
            // See the Radarr entry above. Sonarr's parameter carries the extra "List".
            'deleteExclusionParam' => 'addImportListExclusion',
            'exclusionCollectionPath' => '/importlistexclusion',
            'idField'            => 'seriesId',
            'idType'             => 'tvdb',
            'externalIdField'    => 'tvdbId',
            'rescanCommand'      => 'RescanSeries',
            'fileRenameIdField'  => 'episodeFileId',
            'fileEditorIdField'  => 'episodeFileIds',
            'fileEditorEndpoint' => '/episodefile/editor',
            'fileApiPath'        => '/episodefile',
            'fileApiSingular'    => 'episodeFile',
            'filePathField'      => 'relativePath',
            'entityLabel'        => 'series',
            'fileLabel'          => 'episode',
            'releaseDateField'   => 'firstAired',
            'homeReleaseDateField' => '',
            'fileKeys'           => [
                'seriesId', 'seasonNumber', 'relativePath', 'path', 'size', 'dateAdded',
                'sceneName', 'releaseGroup', 'languages', 'quality', 'customFormats',
                'customFormatScore', 'indexerFlags', 'releaseType', 'mediaInfo',
                'qualityCutoffNotMet', 'id',
            ],
            'qualityProfileKeys' => [
                'name', 'upgradeAllowed', 'cutoff', 'items',
                'minFormatScore', 'cutoffFormatScore', 'minUpgradeFormatScore',
                'formatItems', 'id',
            ],
            // `seasons` survives for syncSeasons(), with the fields it reads, which are the
            // season's number, its monitored flag, and three of the figures in its `statistics`
            // block, whose other figures and release groups nothing reads. Sonarr 5 adds the metadata `language`, the episode order `seasonType`,
            // the orders TVDB offers in `seasonTypes` and the per-language `translations`;
            // see {@see SonarrSeriesFields} and {@see ServarrTitleNames}.
            'itemKeys'           => [
                ...self::TITLE_ITEM_KEYS, 'firstAired', 'seasons', 'seriesType',
                'language', 'seasonType', 'seasonTypes', 'translations',
            ],
            'itemNestedKeys'     => [
                'seasons' => [
                    'seasonNumber', 'monitored',
                    'statistics.episodeFileCount', 'statistics.totalEpisodeCount', 'statistics.sizeOnDisk',
                ],
                'images' => ['coverType'],
                'seasonTypes' => ['type', 'name'],
            ],
            'itemFlattenKeys'    => self::TITLE_FLATTEN_KEYS,
            // A translation's overview is most of its size and nothing reads it.
            'itemJoinKeys'       => ['translations' => ['language.name', 'title']],
            // Sonarr's lookup omits alternate titles, so held series need a read by internal id.
            'lookupOmitsLibraryFields' => true,
            'refreshCommand'     => 'RefreshSeries',
            'titleEditFields'    => [
                ServarrTitleEditField::Monitored,
                ServarrTitleEditField::NewSeasons,
                ServarrTitleEditField::SeasonFolder,
                ServarrTitleEditField::QualityProfile,
                ServarrTitleEditField::SeriesType,
                ServarrTitleEditField::MetadataLanguage,
                ServarrTitleEditField::EpisodeOrder,
                ServarrTitleEditField::Path,
                ServarrTitleEditField::Tags,
            ],
        ],
        // Lidarr is artist-centric: one artist spans many album media_titles, so its sync
        // uses its own artist walk rather than the title-centric generic path, which
        // ServarrSyncService guards. The wire-format fields below match the live v1 API
        // shapes; see docs/MEDIA_MANAGERS.md "API versions". `endpoint` is artist, so the
        // reusable ServarrBulkClient keys artists by their folder `path` for the artist
        // match.
        'lidarr' => [
            'type'               => 'lidarr',
            'apiVersion'         => 'v1',
            'endpoint'           => 'artist',
            'titleRoute'         => 'album',
            // Measured on Lidarr 3.1.3.4956 on 2026-08-29: DELETE /album/{id} binds
            // `addImportListExclusion`, and a successful delete with that flag created an
            // exclusion whose foreignId was the album's foreignAlbumId. ASP.NET ignores
            // unknown query parameters, so the measured spelling stays here.
            'deleteExclusionParam' => 'addImportListExclusion',
            'exclusionCollectionPath' => '/importlistexclusion',
            'idField'            => 'artistId',
            'idType'             => 'musicbrainz',
            // The lookup by musicbrainz id is a name search, so its first record names
            // another artist's id as often as not.
            'externalIdField'    => '',
            // Measured on Lidarr 3.1.3.4956 on 2026-08-29: RescanFolders accepts a `folders`
            // list and completes over the named folder. RefreshArtist exists and is scoped to
            // artist metadata, and RescanArtist is rejected. Post-file-operation work
            // therefore uses RescanFolders and never expands one album into a discography.
            'rescanCommand'      => 'RescanFolders',
            'fileRenameIdField'  => 'trackFileId',
            'fileEditorIdField'  => 'trackFileIds',
            'fileEditorEndpoint' => '/trackfile/editor',
            'fileApiPath'        => '/trackfile',
            'fileApiSingular'    => 'trackFile',
            'filePathField'      => 'path',
            'entityLabel'        => 'artist',
            'fileLabel'          => 'track',
            'releaseDateField'   => 'releaseDate',
            'homeReleaseDateField' => '',
            'fileKeys'           => [
                'artistId', 'albumId', 'path', 'size', 'dateAdded', 'quality',
                'customFormats', 'customFormatScore', 'indexerFlags', 'qualityCutoffNotMet',
                'qualityWeight', 'mediaInfo', 'id',
            ],
            'qualityProfileKeys' => [
                'name', 'upgradeAllowed', 'cutoff', 'items',
                'minFormatScore', 'cutoffFormatScore', 'minUpgradeFormatScore',
                'formatItems', 'id',
            ],
            // Lidarr's bulk endpoint is /artist, and the artist walk reads only these plus
            // `statistics.totalTrackCount`, which decides between the bulk and the per-album
            // track fetch.
            'itemKeys'           => [
                'id', 'path', 'artistName', 'foreignArtistId', 'genres', 'tags', 'status',
                'qualityProfileId', 'added', 'statistics', 'images',
            ],
            // Availability needs the cover type claim rather than the upstream image URLs.
            'itemNestedKeys'     => ['images' => ['coverType']],
            // Lidarr's artist record carries no title-variant list.
            'itemFlattenKeys'    => [],
            'itemJoinKeys'       => [],
            // The artist walk reads the bulk catalog and never the lookup.
            'lookupOmitsLibraryFields' => false,
            'refreshCommand'     => 'RefreshArtist',
            // Lidarr's Edit dialog edits the artist, which every album of it shares, so Edit
            // Title offers it nothing. See docs/MEDIA_MANAGER_TITLE_EDIT.md "The rows".
            'titleEditFields'    => [],
        ],
    ];

    // Properties, one per map entry.

    public string $type;
    /** The wire API version segment. Radarr and Sonarr use `v3` and Lidarr uses `v1`. */
    public string $apiVersion;
    public string $endpoint;
    /** The title route below the web URL, using an album id for Lidarr. */
    public string $titleRoute;
    /**
     * The query parameter that asks this instance to add an import-list exclusion when
     * deleting an item: `addImportExclusion` on Radarr, and `addImportListExclusion` on
     * Sonarr and Lidarr. The exclusion is what stops a re-download, and a wrong name here is
     * invisible, because the delete still answers 200.
     */
    public string $deleteExclusionParam;
    /**
     * The collection route this *arr keeps its import-list exclusions at, relative to the
     * API prefix.
     *
     * A second per-product spelling of the same feature, which is why it is declared here
     * rather than composed at the call site: `/importlistexclusion` on Sonarr and Lidarr, and
     * `/exclusions` on Radarr, which answers 404 on the other name. The read-back that proves
     * a Lidarr album exclusion exists goes through this, and anything that grows the same
     * guard for the other two needs it right on the first try.
     */
    public string $exclusionCollectionPath;
    public string $idField;
    public string $idType;
    /**
     * The record key holding the external id that {@see $idType} names, or empty where the
     * lookup is a search. An unheld lookup record whose value here differs from the id asked
     * for is the record the provider moved that id to, as when TVDB retires a duplicate series.
     */
    public string $externalIdField;
    public string $rescanCommand;
    public string $fileRenameIdField;
    public string $fileEditorIdField;
    public string $fileEditorEndpoint;
    public string $fileApiPath;
    public string $fileApiSingular;
    public string $filePathField;
    public string $entityLabel;
    public string $fileLabel;
    public string $releaseDateField;
    /** The item field holding a home release date apart from the premiere, empty for a type that has none. */
    public string $homeReleaseDateField;
    /** @var list<string> */
    public array $fileKeys;
    /** @var list<string> */
    public array $qualityProfileKeys;
    /**
     * The only keys of a bulk catalog item this app reads.
     * {@see \App\Connections\Servarr\Clients\ServarrBulkClient} drops everything else at ingest. The bulk
     * map is one entry per title held for a whole run, 35,000 movies and 11,000 series on the
     * production server, so the unread bulk of each record is the difference between a 649 MB
     * map and a 226 MB one. Reading a new field means adding it here first, or it is absent
     * on the bulk path and present on the targeted one.
     *
     * @var list<string>
     */
    public array $itemKeys;
    /**
     * A sub-projection for a kept key that holds a list of objects, mapping the key to the
     * object keys to keep. Applied after {@see $itemKeys}.
     *
     * @var array<string, list<string>>
     */
    public array $itemNestedKeys;
    /**
     * A sub-projection for a kept key that holds a list of objects, or one object, of which one
     * scalar field is read, mapping the key to that field. The list is replaced by the bare values,
     * and the object by a list of its one.
     *
     * Measured against a production Radarr of 37,000 movies and 131,000 alternate titles:
     * 13.5 MB flattened against about 61 MB for the same data as one-element arrays, which is
     * the difference between a title-variant feature that costs 5% of the bulk map and one
     * that costs a quarter of it. Applied after {@see $itemNestedKeys} and only on the bulk
     * path, because the targeted clients answer the provider's own shape and a reader accepts
     * both; see {@see \App\Connections\Servarr\Models\ServarrTitleNames}.
     *
     * @var array<string, string>
     */
    public array $itemFlattenKeys;
    /**
     * A sub-projection for a kept key that holds a list of objects of which several scalar
     * fields are read, mapping the key to those fields. Each object becomes its fields joined by
     * {@see JOINED_FIELD_SEPARATOR}, in order, and a field may name a nested object's field with
     * a dot, as `language.name` does.
     *
     * Measured for 10,800 series of 15 translations each: 16.5 MB joined against 79.8 MB as
     * `{language, title}` objects. Applied on the bulk path only, so a reader accepts the
     * provider's own shape as well.
     *
     * @var array<string, list<string>>
     */
    public array $itemJoinKeys;
    /**
     * A held lookup record needs a read by internal id to include library fields.
     * Sonarr's lookup omits alternate titles. Radarr's lookup includes them.
     */
    public bool $lookupOmitsLibraryFields;
    /** The command that refreshes one item's metadata, which some edits make the app queue itself. */
    public string $refreshCommand;
    /**
     * The fields Edit Title shows for this type, in display order. An empty list means the type
     * has no Edit Title.
     *
     * @var list<ServarrTitleEditField>
     */
    public array $titleEditFields;

    /**
     * @param MetaEntry $entry
     */
    private function __construct(array $entry)
    {
        $this->type = $entry['type'];
        $this->apiVersion = $entry['apiVersion'];
        $this->endpoint = $entry['endpoint'];
        $this->titleRoute = $entry['titleRoute'];
        $this->deleteExclusionParam = $entry['deleteExclusionParam'];
        $this->exclusionCollectionPath = $entry['exclusionCollectionPath'];
        $this->idField = $entry['idField'];
        $this->idType = $entry['idType'];
        $this->externalIdField = $entry['externalIdField'];
        $this->rescanCommand = $entry['rescanCommand'];
        $this->fileRenameIdField = $entry['fileRenameIdField'];
        $this->fileEditorIdField = $entry['fileEditorIdField'];
        $this->fileEditorEndpoint = $entry['fileEditorEndpoint'];
        $this->fileApiPath = $entry['fileApiPath'];
        $this->fileApiSingular = $entry['fileApiSingular'];
        $this->filePathField = $entry['filePathField'];
        $this->entityLabel = $entry['entityLabel'];
        $this->fileLabel = $entry['fileLabel'];
        $this->releaseDateField = $entry['releaseDateField'];
        $this->homeReleaseDateField = $entry['homeReleaseDateField'];
        $this->fileKeys = $entry['fileKeys'];
        $this->qualityProfileKeys = $entry['qualityProfileKeys'];
        $this->itemKeys = $entry['itemKeys'];
        $this->itemNestedKeys = $entry['itemNestedKeys'];
        $this->itemFlattenKeys = $entry['itemFlattenKeys'];
        $this->itemJoinKeys = $entry['itemJoinKeys'];
        $this->lookupOmitsLibraryFields = $entry['lookupOmitsLibraryFields'];
        $this->refreshCommand = $entry['refreshCommand'];
        $this->titleEditFields = $entry['titleEditFields'];
    }

    // Factory.

    public static function forType(string $type): ?self
    {
        return isset(self::MAP[$type]) ? new self(self::MAP[$type]) : null;
    }
}

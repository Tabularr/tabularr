<?php

declare(strict_types=1);

namespace Tests\Support\Contracts;

use App\Core\Utils\Cast;

/**
 * The single authority for where contract fixtures live, what they are called, and what host,
 * paths and names a committed recording is normalized to.
 *
 * Both sides read it. `tools/record-integration-fixtures.php` writes files here under these
 * names, and the contract tests under `tests/Integration/Contracts/` load them back. Anything
 * either side would otherwise have to assume about the other is a constant here: the canonical
 * base URL a replayed client must be pointed at, the placeholder media root a path assertion
 * expects, and which keys hold a name.
 */
final class ContractFixtureLibrary
{
    /**
     * Products with recordings.
     *
     * Emby is listed beside Jellyfin because the client and mapper are one implementation for
     * both, and the divergence list, `Tags` against `TagItems`, an absent `LocationType` and
     * `AlbumId` against `ParentId`, only shows up when both are recorded. TMDB is recorded
     * against public titles rather than the user's library, so its ids stay as recorded.
     *
     * @var list<string>
     */
    public const array PRODUCTS = ['sonarr', 'radarr', 'lidarr', 'plex', 'jellyfin', 'emby', 'themoviedb', 'thetvdb'];

    /**
     * The manifest, naming which cases each product is expected to hold.
     *
     * The recorder names its cases from this list and the inventory test checks both
     * directions: every expected case is on disk, and every file on disk is expected. Without
     * it, a case whose URL another case had already recorded is skipped with one line of output
     * and leaves a file that is simply absent, with nothing that would ever notice. A case that
     * has to go must be removed here, which is a diff somebody reads.
     *
     * A `-404` style suffix on a case name declares the status it recorded. See
     * {@see expectedStatus()}.
     *
     * @var array<string, list<string>>
     */
    public const array EXPECTED_CASES = [
        'sonarr' => [
            'bulk-catalog',
            'episodes',
            'files',
            'import-list-exclusions',
            'item-detail',
            'item-lookup',
            'quality-profile',
            'tags',
        ],
        'radarr' => [
            'bulk-catalog',
            'files',
            'import-list-exclusions',
            'import-list-exclusions-404',
            'item-detail',
            'item-lookup',
            'quality-profile',
            'tags',
        ],
        'lidarr' => [
            'albums-by-ids',
            'bulk-catalog',
            'files',
            'import-list-exclusions',
            'item-detail',
            'item-lookup',
            'quality-profile',
            'tags',
            'tracks-by-album',
            'tracks-by-artist',
        ],
        'plex' => [
            'all-leaves-page-1',
            'children',
            'identity',
            'metadata-batch',
            'section-items-page-1',
            'section-items-page-2',
            'sections',
            'show-section-items',
        ],
        'jellyfin' => [
            'find-artists-by-name',
            'items-albums-page-1',
            'items-by-ids-albums',
            'items-by-ids-movies',
            'items-count-probe',
            'items-movies-page-1',
            'libraries',
            'newest-item-created-at',
            'system-info-public',
            'users',
        ],
        // Not a product. It is the throwaway name
        // {@see \Tests\Unit\Support\Contracts\CaseRecorderTest} records under when it needs a
        // real file on disk for the pruning path. It is absent from PRODUCTS, so the inventory
        // test never looks for it. That test writes it under a temporary root of its own, so
        // two suites running in one checkout never share the directory.
        'contract-self-test' => ['tags', 'files'],
        'themoviedb' => [
            'authentication',
            'authentication-401',
            'change-movie-title',
            'changes-movie',
            'changes-movie-past-last-page-400',
            'changes-series',
            'find-imdb-movie',
            'find-miss',
            'find-tvdb-series',
            'search-series',
            'title-movie',
            'title-movie-credits',
            'title-series',
            'episodes-aired',
            'episodes-group',
            'title-series-credits',
            'title-series-airing',
            'title-movie-collection',
            'episodes-finales',
            'title-series-details',
            'title-movie-details',
        ],
        'thetvdb' => [
            'login',
            'title-series',
            'title-series-people',
            'title-movie',
            'title-series-crew',
            'title-movie-crew',
            'episodes-official',
            'episodes-official-2',
            'episodes-alternate',
            'title-series-airing',
            'episodes-specials',
            'episodes-specials-2',
            'episodes-specials-3',
            'season-translation',
            'remoteid-imdb-movie',
            'remoteid-tmdb-series',
            'remoteid-miss',
            'search-series',
            'updates-series',
            'updates-episodes',
            'updates-movies',
        ],
        'emby' => [
            'find-artists-by-name',
            'items-albums-page-1',
            'items-by-ids-albums',
            'items-by-ids-albums-2',
            'items-by-ids-movies',
            'items-count-probe',
            'items-movies-page-1',
            'libraries',
            'newest-item-created-at',
            'system-info-public',
            'users',
        ],
    ];

    /**
     * The media root every recorded path is rewritten onto. Committed fixtures name no
     * real share, and a path assertion has one prefix to expect on every product.
     */
    public const string MEDIA_ROOT = '/fixtures/media';

    /** Where a recorded server's own data/config directory lands. */
    public const string DATA_ROOT = '/fixtures/data';

    /**
     * What a bare host name becomes when it appears without its scheme and port, in a
     * `LocalAddress` or a URL inside a payload. The scheme-and-port form is rewritten to
     * {@see baseUrl()} first, because the substitution pass takes the longest match.
     */
    public const string HOST_PLACEHOLDER = 'media.fixture';

    /**
     * The Jellyfin and Emby administrator id every recording is normalized onto.
     *
     * A user GUID is machine identity rather than a credential, and it appears in the request
     * URL of every user-scoped call, which is the replay lookup key. It is canonicalized rather
     * than erased, so a contract test passes this value back in and the client under test
     * rebuilds the recorded URL.
     */
    public const string FIXTURE_USER_ID = '00000000000000000000000000000001';

    /**
     * Non-administrator users are canonicalized too, onto this stem plus an index. They
     * are not a replay key, but they are still someone's account id.
     */
    public const string FIXTURE_USER_ID_STEM = '0000000000000000000000000000';

    /**
     * Key names whose value is a name, meaning a title, a person, a folder label, or free text
     * the user's library is identifiable from.
     *
     * {@see FixtureNameAnonymizer} substitutes these, and the inventory test asserts that every
     * eligible one in a committed file is a pseudonym.
     *
     * The list is the union across all six products. A key that only Radarr sends is still a
     * name, and a per-product list is how one of them ends up unhandled.
     *
     * @var list<string>
     */
    public const array NAME_KEYS = [
        // Servarr
        'title', 'sortTitle', 'originalTitle', 'cleanTitle', 'titleSlug', 'overview',
        'artistName', 'albumTitle', 'cleanName', 'sortName', 'disambiguation',
        'releaseGroup', 'sceneName', 'label', 'movieTitle', 'mediumName',
        'studio', 'network',
        // Not `albumType` or `edition`. Those are enum-ish vocabulary the product chooses, such
        // as "Album", "EP" and "Director's Cut", rather than something the user named.
        // Substituting a word that generic rewrites it wherever else it appears and refuses
        // whole runs.
        // Plex
        'titleSort', 'summary', 'tagline', 'slug', 'title1', 'title2', 'parentTitle',
        'grandparentTitle', 'originalTitleSort', 'librarySectionTitle',
        'parentSlug', 'grandparentSlug', 'parentStudio', 'alt', 'oneLiner',
        // Jellyfin / Emby
        'Name', 'SortName', 'OriginalTitle', 'Overview', 'Taglines', 'AlbumArtist',
        'ForcedSortName', 'SeriesName', 'Album', 'Artists', 'AlbumArtists', 'Tags',
        'Title', 'Prefix',
        // `Key` is `UserData.Key`, which reads like an opaque handle and is not. Jellyfin
        // builds it out of the item's own name, as `Artist-<the artist>`. `DisplayTitle` next
        // to it stays out, because that one is vocabulary such as "1080p HEVC" or
        // "English AAC 5.1", assembled from the stream's properties.
        'Key',
        // TMDB
        'original_title', 'original_name',
    ];

    /**
     * Keys whose value is somebody's data only because of the key above them.
     *
     * Plex hangs its people off `Role`, `Director`, `Writer` and `Producer`, and the user's own
     * vocabulary off `Label` and `Collection`, all of them lists of `{tag, role, …}`. `tag` on
     * its own says nothing. The identical shape under `Genre` and `Country` holds "Animation"
     * and "Japan", which are the product's words and must survive verbatim.
     *
     * @var array<string, list<string>> parent key => child keys that hold a name
     */
    public const array PARENT_NAME_KEYS = [
        'Role'       => ['tag', 'role'],
        'Director'   => ['tag', 'role'],
        'Writer'     => ['tag', 'role'],
        'Producer'   => ['tag', 'role'],
        'Label'      => ['tag', 'role'],
        'Collection' => ['tag', 'role'],
        // Lidarr's `links` are the artist's own pages. `name` is the site handle, which is
        // routinely the artist's name spelled without spaces.
        'links'      => ['name'],
    ];

    /**
     * Keys whose value is an external identifier, a provider's id for one of the user's titles,
     * in whatever spelling that provider uses.
     *
     * An id is anonymized rather than kept. It is a stable public handle on one film, series or
     * artist, so a committed `tvdbId` names the user's library as surely as the title does. It
     * is anonymized in kind, with digits staying digits, hex staying hex and a scheme prefix
     * like `tt` or `tmdb://` surviving, because the parsers under test split, prefix and
     * validate these and a `[redacted]` here would prove nothing.
     *
     * A container is enough. Everything under `ProviderIds` and `Guid` is an id whatever the
     * child key is called, and {@see classify()} inherits the standing downward.
     *
     * @var list<string>
     */
    public const array ID_KEYS = [
        // Servarr
        'tvdbId', 'tmdbId', 'imdbId', 'tvRageId', 'tvMazeId', 'youTubeTrailerId',
        'foreignArtistId', 'foreignAlbumId', 'foreignTrackId', 'foreignRecordingId',
        'foreignReleaseId', 'foreignId',
        // Plex
        'guid', 'parentGuid', 'grandparentGuid',
        // Jellyfin and Emby. Both are containers, and Plex's `Guid` is a list of `{id}`.
        'ProviderIds', 'Guid',
        // `PresentationUniqueKey` reads like an opaque server handle and is one on Jellyfin,
        // where it is a bare hash. On Emby it is `p-tmdb-Movie-<tmdbId>-<hash>`, and that middle
        // field is the real provider id. Left in `VOCABULARY_KEYS` it is committed verbatim
        // while the `ProviderIds.Tmdb` two lines below it in the same object is a pseudonym,
        // which is the failure this suite exists to avoid: one spelling anonymized, another
        // spelling of the same fact committed as recorded.
        'PresentationUniqueKey',
        // A picture's hash and its blur preview, which is a tiny copy of the picture, name the
        // poster as surely as its title does. So does the Plex handle of a person.
        'ImageTags', 'ImageBlurHashes', 'BackdropImageTags', 'ParentBackdropImageTags',
        'PrimaryImageTag', 'tagKey',
        // TMDB, which also names a title on Wikidata, Freebase and the social sites.
        'imdb_id', 'tvdb_id', 'wikidata_id', 'freebase_mid', 'freebase_id', 'facebook_id',
        'instagram_id', 'twitter_id', 'credit_id',
    ];

    /**
     * Keys whose value may be an absolute URL out to somebody else's service.
     *
     * These are replaced wholesale rather than substituted. A link's path carries the title in
     * whatever spelling the destination site chose, as in
     * `chartsite.example/<artist>/Alben/<album>-125694` and
     * `lyricsite.example/albums/<Artist-name>/…`, and no substitution map built from the
     * payload's own strings will ever match those. The host goes to
     * {@see URL_HOST_PLACEHOLDER} and the path is redrawn in the same shape.
     *
     * A relative url under one of these keys is the product's own artwork route, such as
     * `/MediaCover/1/poster.jpg`, and is left alone, because there is nobody's data in it.
     *
     * @var list<string>
     */
    public const array URL_KEYS = ['remoteUrl', 'remotePoster', 'url', 'Url', 'website', 'homepage'];

    /** The host every rewritten absolute URL points at. */
    public const string URL_HOST_PLACEHOLDER = 'link.fixture';

    /**
     * Query parameters whose value is the user's data rather than the API's vocabulary.
     *
     * The name and id maps reach these and nothing else in a URL. `NameStartsWith=<artist>` and
     * `term=tvdb:<id>` are replay lookup keys and have to change in the URL as they change in
     * the body. `Fields=Path,MediaSources,Genres,RemoteTrailers` is a value too, and rewriting
     * a name there turns the client's own field list into `Zpcsms,RemoteXtvmfdys`. These are
     * the values that hold the user's data.
     *
     * `term` is the *arr lookup parameter, spelled `tvdb:301824`. Its scheme prefix is
     * vocabulary and its id is not, which is the split {@see FixtureValueKind::Id} makes.
     * `ServarrClientContractTest` reads the id back out of this URL to drive the replay, so the
     * two spellings agreeing is what keeps that test working.
     *
     * @var list<string>
     */
    public const array NAME_QUERY_PARAMS = ['NameStartsWith', 'searchTerm', 'term'];

    /**
     * Key names whose value is a filesystem path.
     *
     * Everything below a configured media root in one of these is a folder or file name the
     * user chose, so it is harvested segment by segment.
     *
     * @var list<string>
     */
    public const array PATH_KEYS = [
        'path', 'Path', 'relativePath', 'rootFolderPath', 'file', 'Locations',
        // `folderName` and `folder` read like names and hold absolute paths. They belong here
        // rather than in NAME_KEYS, because minting a whole path as one string produces a
        // pseudonym for the root as well, and the root rewrite then has nothing left to
        // recognize. {@see FixtureNameAnonymizer::harvest()} reroutes either way.
        'folderName', 'folder',
    ];

    /**
     * Key names whose value is erased in every recording, matched case-insensitively.
     *
     * `machineidentifier` and `serverid` sit here with the credentials because they are the two
     * payload fields that name the user's machine. The code that reads them only asks whether
     * they are non-empty, so a placeholder keeps the contract intact.
     *
     * @var list<string>
     */
    public const array SENSITIVE_KEYS = [
        'apikey',
        'api_key',
        'x-api-key',
        'token',
        'accesstoken',
        'access_token',
        'password',
        'secret',
        'machineidentifier',
        'serverid',
    ];

    /**
     * Every string-valued key a recording carries that is committed as recorded, because its
     * value is the product's own word or its own internal handle rather than anything of the
     * user's.
     *
     * `ContractFixtureInventoryTest` walks the committed corpus and fails on any string key that
     * is in none of {@see NAME_KEYS}, {@see PATH_KEYS}, {@see ID_KEYS}, {@see URL_KEYS},
     * {@see PARENT_NAME_KEYS} or this list. That test is the reason the list exists. The leaks
     * found by hand, `movieTitle`, `tag`, `Key`, `links[].name`, `alt`, `parentSlug` and
     * `oneLiner`, were all keys nobody had thought about, and the way to stop thinking about
     * them one at a time is to make an unclassified key a failure. Adding a key here is a claim,
     * and it is reviewed as one.
     *
     * A key here is matched anywhere it appears, and a container listed here covers everything
     * under it.
     *
     * @var list<string>
     */
    public const array VOCABULARY_KEYS = [
        // The product's words for a format, a codec or a state.
        'Type', 'type', 'MediaType', 'VideoType', 'LocationType', 'MarkerType',
        'CollectionType', 'ContentType', 'Container', 'container', 'Codec', 'codec',
        'audioCodec', 'videoCodec', 'Protocol', 'TranscodingSubProtocol', 'Profile',
        'profile', 'videoProfile', 'audioProfile', 'PixelFormat', 'format', 'mediumFormat',
        'VideoRange', 'VideoRangeType', 'AudioSpatialFormat', 'ExtendedVideoType',
        'ExtendedVideoSubType', 'ExtendedVideoSubTypeDescription', 'AspectRatio',
        'ChannelLayout', 'audioChannelLayout', 'audioBitRate', 'audioBits',
        'audioSampleRate', 'videoDynamicRange', 'videoDynamicRangeType', 'videoResolution',
        'resolution', 'videoFrameRate', 'scanType', 'chromaLocation', 'chromaSubsampling',
        'colorRange', 'colorPrimaries', 'ColorPrimaries', 'colorSpace', 'ColorSpace',
        'colorTrc', 'ColorTransfer', 'NalLengthSize', 'TimeBase', 'runTime', 'indexes',
        'modifier', 'chapterSource', 'source', 'sourceType', 'coverType', 'extension',
        'DisplayTitle', 'displayTitle', 'extendedDisplayTitle', 'trackNumber',
        'albumType', 'edition', 'artistType', 'seriesType', 'releaseType', 'status',
        'monitorNewItems', 'minimumAvailability', 'certification', 'contentRating',
        'OfficialRating', 'SeasonZeroDisplayName', 'viewGroup', 'scanner', 'agent',
        'RefreshStatus', 'IntroSkipMode', 'SubtitleMode', 'SyncPlayAccess',
        'AllowEmbeddedSubtitles', 'filter', 'mediaTagPrefix', 'identifier',
        // Two keys that are vocabulary here and a name somewhere else, which is what
        // {@see PARENT_NAME_KEYS} exists for. `name` is a quality such as "MP3-320", a language
        // such as "English" or a Plex field such as "thumb" almost everywhere, and the artist's
        // own web handle under `links`. `tag` is "Animation" under `Genre` and a person's name
        // under `Role`. The parent decides, and this entry is the default.
        'name', 'tag',
        // Languages, everywhere they are spelled.
        'Language', 'language', 'languageTag', 'languageCode', 'audioLanguages',
        'subtitles', 'DisplayLanguage', 'OriginalLanguage', 'PreferredMetadataLanguage',
        'PreferredImageLanguage', 'SubtitleLanguagePreference', 'MetadataCountryCode',
        'LocalizedDefault', 'LocalizedExternal', 'LocalizedForced',
        'LocalizedHearingImpaired', 'LocalizedLanguage', 'LocalizedOriginal',
        'LocalizedUndefined',
        // Dates. A year is what a title parser is checked against, so they are kept.
        'DateCreated', 'DateModified', 'PremiereDate', 'ImageDateModified',
        'LastActivityDate', 'LastLoginDate', 'dateAdded', 'added', 'releaseDate',
        'firstAired', 'lastAired', 'previousAiring', 'inCinemas', 'physicalRelease',
        'digitalRelease', 'originallyAvailableAt', 'airDate', 'airDateUtc', 'airTime',
        'lastSearchTime',
        // The server's own internal handles. Not vocabulary in the dictionary sense, but
        // committed as recorded for the same reason: they are the replay key. A test hands `Id`
        // back to the client under test and the recorded URL has to be the one it rebuilds. They
        // name a row in the user's server rather than a title anyone can look up.
        'Id', 'ItemId', 'ServerId', 'ParentBackdropItemId', 'PrimaryImageItemId',
        'ETag', 'key', 'ratingKey', 'parentRatingKey',
        'grandparentRatingKey', 'parentKey', 'grandparentKey', 'primaryExtraKey',
        'librarySectionKey', 'librarySectionUUID', 'uuid', 'machineIdentifier',
        'thumb', 'art', 'theme', 'parentThumb', 'grandparentThumb', 'grandparentArt',
        'parentTheme', 'grandparentTheme', 'image', 'audienceRatingImage', 'ratingImage',
        // The kinds of picture under `ImageTags` and `ImageBlurHashes`, whose values are ids.
        'Primary', 'Thumb', 'Logo', 'Banner', 'Backdrop', 'Art',
        // Plex's ultrablur corner colors, six hex digits each.
        'topLeft', 'topRight', 'bottomLeft', 'bottomRight',
        // The server describing itself.
        'ProductName', 'ServerName', 'Version', 'version', 'apiVersion',
        'OperatingSystem', 'LocalAddress', 'CastReceiverId',
        'AuthenticationProviderId', 'PasswordResetProviderId',
        // TMDB's own words: its error text, its codes for a language, a country and a kind,
        // its image paths, its dates, a release's note and certification, and a credit's
        // department, job and the public character a cast member plays.
        'known_for_department', 'department', 'job', 'character',
        'status_message', 'original_language', 'origin_country', 'iso_3166_1', 'iso_639_1',
        'english_name', 'media_type', 'episode_type', 'production_code', 'backdrop_path',
        'poster_path', 'logo_path', 'still_path', 'profile_path', 'release_date',
        'first_air_date', 'air_date', 'last_air_date', 'note', 'rating',
        // TMDB's change list of a public title: what was done, when, the image path it named,
        // and the video site it named.
        'action', 'time', 'file_path', 'site',
        // TMDB's seasons and episode groups: a crew member's department and job and a guest
        // star's character in a public title, a group's description, and TMDB's own handles of
        // a season (`_id`) and an episode group (`id`), which are its records, not a library's.
        // Every other product answers `id` as an integer, which this check never reads.
        'department', 'job', 'known_for_department', 'character', 'description', '_id', 'id',
        // TheTVDB's own words about the public titles the recorder names: its alpha-3 country
        // and ISO 639-2 language codes, its dates and times, a company type's help text, a
        // content rating's full name, a movie's money, a public credit and its picture, an
        // update record's entity and method, and the search index's handles and artwork.
        // `translations` is the search index's title in each language, keyed by its code. The
        // recorder erases `overviews`, every translation's text, and `token` is the login
        // answer's, which SENSITIVE_KEYS erases before it is committed. `finaleType` is the
        // part of a series an episode ends, and `alternateName` the name a season type goes by.
        'activeDate', 'aired', 'airsTime', 'alternateName', 'finaleType', 'boxOffice', 'boxOfficeUS', 'budget', 'category',
        'companyTypeName', 'contentType', 'country', 'date', 'entityType', 'extraInfo',
        'first_air_time', 'fullname', 'helpText', 'image_url', 'lastUpdated', 'method',
        'nextAired', 'objectID', 'originalCountry', 'originalLanguage', 'peopleType',
        'personImgURL', 'personName', 'primary_language', 'primary_type', 'recordType',
        'sourceName', 'tagName', 'thumbnail', 'type_name', 'year', 'translations', 'overviews',
        'token',
    ];

    private function __construct() {}

    /**
     * What a value is, and therefore what happens to it. {@see FixtureValueKind} holds the
     * cases.
     *
     * The classification is structural. It is decided by the key, its parent and what it
     * inherits, never by looking at the value. A blind string replacement rewrites
     * `"Type": "Movie"` and `Fields=…,Genres,…` when the user has a library called `Movie` and
     * something called `Genres`, turning the API's own words into gibberish in the very files
     * that exist to record what the API says. A name is a name where it sits under a name key,
     * and nowhere else.
     *
     * @param int|string         $key       this node's key; an int is a list index
     * @param FixtureValueKind   $inherited what the enclosing node resolved to
     * @param string|null        $parentKey the nearest enclosing string key, so a list of
     *                                      objects still knows it is a `Role`
     */
    public static function classify(
        int|string       $key,
        FixtureValueKind $inherited = FixtureValueKind::Vocabulary,
        ?string          $parentKey = null,
    ): FixtureValueKind {
        // A list inherits its parent key's standing: `Taglines` holds names, `Locations`
        // holds paths, `Guid` holds ids, and the indices say nothing either way.
        if (!is_string($key)) {
            return $inherited;
        }

        if (in_array($key, self::NAME_KEYS, true)) {
            return FixtureValueKind::Name;
        }
        if (in_array($key, self::PATH_KEYS, true)) {
            return FixtureValueKind::Path;
        }
        if (in_array($key, self::ID_KEYS, true)) {
            return FixtureValueKind::Id;
        }
        if (in_array($key, self::URL_KEYS, true)) {
            return FixtureValueKind::Url;
        }
        if ($parentKey !== null && in_array($key, self::PARENT_NAME_KEYS[$parentKey] ?? [], true)) {
            return FixtureValueKind::Name;
        }

        // Only Id reaches through a string key, because only Id has containers whose child
        // keys are data: `ProviderIds` is keyed by provider name and `Guid[]` by position.
        // A Name or a Path that held an object would be a different thing under a new key,
        // so those stop here.
        return $inherited === FixtureValueKind::Id ? FixtureValueKind::Id : FixtureValueKind::Vocabulary;
    }

    /**
     * The parent key a child should be classified against, which is the nearest enclosing
     * string key, so `Role` survives the list index between it and `tag`.
     */
    public static function parentKeyFor(int|string $key, ?string $parentKey): ?string
    {
        return is_string($key) ? $key : $parentKey;
    }

    /**
     * The base URL a replayed client must be pointed at for `$product`.
     *
     * A recording carries the URL the live client built, with the real host substituted for
     * this one, so the replay lookup matches only when the client under test assembles the same
     * path and query.
     */
    public static function baseUrl(string $product): string
    {
        return 'http://' . strtolower(trim($product)) . '.fixture';
    }

    /**
     * The HTTP status a case name declares.
     *
     * A recording is a 200 unless its name says otherwise. `import-list-exclusions-404` pins
     * that Radarr answers 404 on the route its siblings serve, and naming the status is what
     * keeps that from reading as a broken recording.
     */
    public static function expectedStatus(string $case): int
    {
        $matches = [];

        return preg_match('/-(\d{3})$/', $case, $matches) === 1 ? (int) $matches[1] : 200;
    }

    /**
     * The directory holding `$product`'s recordings.
     *
     * @param string|null $root the fixture root, {@see root()} when null. A test that writes
     *                          real files passes a temporary directory of its own.
     */
    public static function directory(string $product, ?string $root = null): string
    {
        return ($root ?? self::root()) . '/' . strtolower(trim($product));
    }

    /** `tests/Fixtures/Contracts`. */
    public static function root(): string
    {
        return str_replace('\\', '/', dirname(__DIR__, 2)) . '/Fixtures/Contracts';
    }

    public static function path(string $product, string $case, ?string $root = null): string
    {
        return self::directory($product, $root) . '/' . $case . '.json';
    }

    /**
     * The committed list of every pseudonym the recording run minted.
     *
     * It holds no real value, only what replaced them. The inventory test asserts that every
     * name in every fixture is one of these, so a recording written without the anonymizer, or
     * a file hand-edited back toward something real, fails there rather than being noticed by
     * whoever reads the repository next.
     */
    public static function pseudonymPath(): string
    {
        return self::root() . '/pseudonyms.json';
    }

    /**
     * @return list<string>
     */
    public static function pseudonyms(): array
    {
        $raw = @file_get_contents(self::pseudonymPath());
        if ($raw === false) {
            return [];
        }
        /** @var mixed $decoded */
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }

        $out = [];
        foreach ($decoded as $entry) {
            $out[] = Cast::toString($entry);
        }

        return $out;
    }

    /**
     * Loads one recording.
     *
     * It returns the reason as a string rather than throwing. The callers are a test that wants
     * the reason in its failure message and a recorder that wants it on stderr, and neither is
     * served by an exception. This is test support, so a plain union stands in for the `Result`
     * that `docs/RESULT_FLOW.md` requires of the app.
     */
    public static function load(string $product, string $case): ContractFixture|string
    {
        $path = self::path($product, $case);
        if (!is_file($path)) {
            return 'no fixture at ' . $path . ' — run tools/record-integration-fixtures.php';
        }

        $raw = file_get_contents($path);
        if ($raw === false) {
            return 'could not read ' . $path;
        }

        /** @var mixed $decoded */
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return $path . ' does not hold a JSON object';
        }

        $fixture = ContractFixture::fromArray($decoded);

        return is_string($fixture) ? $path . ': ' . $fixture : $fixture;
    }

    /**
     * Every recording for a product, in file-name order.
     *
     * A case that fails to parse is returned as its reason string, so an inventory test
     * reports the broken file instead of skipping it.
     *
     * @return array<string, ContractFixture|string> case => fixture or reason
     */
    public static function loadProduct(string $product): array
    {
        $out = [];
        foreach (self::caseNamesOnDisk($product) as $case) {
            $out[$case] = self::load($product, $case);
        }

        return $out;
    }

    /**
     * The case names a product's directory actually holds, in name order.
     *
     * @return list<string>
     */
    public static function caseNamesOnDisk(string $product, ?string $root = null): array
    {
        $files = glob(self::directory($product, $root) . '/*.json');
        if ($files === false) {
            return [];
        }
        sort($files);

        return array_map(static fn(string $file): string => basename($file, '.json'), $files);
    }

    /**
     * The fixtures for a product that parsed, ready to hand to {@see ReplayHttpClient}.
     *
     * @return list<ContractFixture>
     */
    public static function replayable(string $product): array
    {
        $out = [];
        foreach (self::loadProduct($product) as $fixture) {
            if ($fixture instanceof ContractFixture) {
                $out[] = $fixture;
            }
        }

        return $out;
    }
}

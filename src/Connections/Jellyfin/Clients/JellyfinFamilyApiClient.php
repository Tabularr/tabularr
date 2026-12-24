<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\Clients;

use App\Config\SettingsRegistry;
use App\Connections\Jellyfin\Support\JellyfinFamilyAuth;
use App\Connections\Jellyfin\Support\JellyfinFamilyItemMapper;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionNameAt;
use App\Core\Http\HttpClient;
use App\Core\Http\HttpDate;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Net\UrlRedactor;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\MediaServer\Notify\MediaServerUpdateType;
use JsonException;
use Throwable;

/**
 * Adapter boundary for the Jellyfin HTTP API. It sends the {@see JellyfinFamilyAuth}
 * credential headers and `Accept: application/json` on every request and returns plain
 * arrays. Every cURL and JSON exception is caught here and turned into a
 * `Result::*Failure()`, so none crosses into the sync service.
 *
 * HTTP goes through the shared {@see HttpClient} transport, as
 * {@see \App\Connections\Plex\Clients\PlexApiClient} does.
 *
 * It is not shaped like PlexApiClient. Plex answers a `MediaContainer`-wrapped body and
 * pages with `X-Plex-Container-Start`, where Jellyfin answers
 * `{Items: [...], TotalRecordCount: N}` and pages with `StartIndex` and `Limit`. Jellyfin
 * also has one listing route for every grain, with the grain chosen by `IncludeItemTypes`,
 * so where the Plex client has `getSections`, `getSectionItems`, `getChildren` and
 * `getAllLeaves`, this has {@see getLibraries()} and {@see getItems()}.
 *
 * Emby speaks the same API: the same credential headers and the same
 * `/Library/VirtualFolders` and `/Items` shapes, with the measured read divergence at mapper
 * level. Only the Views and user-data routes branch on Emby, through each method's `$emby`
 * flag, and nothing else in here is Jellyfin-specific beyond the name.
 */
// Not final: the sync depends on this adapter directly, and JellyfinFamilySyncServiceTest
// substitutes a test double for it, as PlexApiClient allows.
class JellyfinFamilyApiClient
{
    /**
     * The name a failed request's line gives a server at no connection's address. The client serves
     * Jellyfin and Emby alike and is handed a server's address alone, so a line names the connection
     * at that address, {@see label()}, and this only when there is none.
     */
    private const string LABEL = 'The media server';

    /**
     * The order a Jellyfin library walk asks for, so each page's items sort by the keys the walk
     * checks the listing with, see {@see \App\MediaServer\Sync\MediaServerSatelliteWriter::eachPage()}.
     * Jellyfin 10.11 returns the items that share every key asked in another order on each page,
     * which the walk's check allows for, and it ignores `Id`, as its source and the lab show, so
     * the walk asks for the name and the date added after the sort name. Thousands of tracks can
     * share one sort name, which the lab measured with 6,998, but items that share all three are
     * as good as never more than a page holds. Emby takes {@see self::WALK_ORDER_EMBY} instead,
     * which ends on the item id, so no two of its items tie.
     */
    public const string WALK_ORDER = 'SortName,Name,DateCreated';

    /** The order an Emby library walk asks for, which breaks every tie of the sort name by the item id. */
    public const string WALK_ORDER_EMBY = 'SortName,Id';

    /**
     * The order of {@see getItemsSavedSince()}: an episode by its series, season, and number, a
     * track by its album artist, album, disc, and number, and then by name.
     */
    public const string SAVED_ITEMS_ORDER = 'SeriesSortName,AlbumArtist,Album,ParentIndexNumber,IndexNumber,SortName';

    /**
     * `Fields` for the video walk over Movie, Series, Season and Episode.
     *
     * Only fields the listing returns are requested. `ChildCount` and `RecursiveItemCount`
     * are included because both servers return them on the ordinary listing when a
     * full-access `UserId` is supplied, measured 2026-08-08. `DateLastSaved` is absent on
     * both servers. `Etag` is asked for only by a walk that keeps it, see {@see getItems()}.
     */
    private const string VIDEO_FIELDS = 'Path,MediaSources,ProviderIds,Genres,Studios,Overview,Taglines,OfficialRating,PremiereDate,ProductionYear,CommunityRating,CriticRating,DateCreated,DateModified,SortName,OriginalTitle,LocalTrailerCount,RemoteTrailers,Tags,TagItems,Trickplay,Chapters,PresentationUniqueKey,ChildCount,RecursiveItemCount';

    /**
     * `Fields` for a video listing that may hold a series, which adds the series' `DisplayOrder`.
     * Emby carries `DisplayOrder` only when it is named, and Jellyfin carries it when a series sets
     * one, both measured on guest 687 on 2026-12-01, and a movie has none.
     */
    private const string SERIES_FIELDS = self::VIDEO_FIELDS . ',DisplayOrder';

    /**
     * `Fields` for the music walk over MusicAlbum and Audio. It is narrower than the video
     * set, because `summary`, `studio`, `content_rating` and every `rating_*` measure as
     * absent on both music grains, so requesting them only costs server-side work. Counts,
     * labels, durable ids and modification times stay useful on albums and tracks.
     */
    private const string MUSIC_FIELDS = self::MUSIC_FIELDS_WITHOUT_COUNTS . ',ChildCount,RecursiveItemCount';

    /**
     * The music set without `ChildCount` and `RecursiveItemCount`, for a page whose counts the
     * caller takes from elsewhere.
     *
     * Emby 4.9.5 counts each album's children per item when a user context asks for them.
     * Measured 2026-11-14 on a 500-album page, warm: 30.7 s with both counts and 0.58 s
     * without, against 0.97 s for Jellyfin 12.4 with them.
     */
    private const string MUSIC_FIELDS_WITHOUT_COUNTS = 'Path,MediaSources,ProviderIds,Genres,DateCreated,DateModified,SortName,ProductionYear,RemoteTrailers,Tags,TagItems,Chapters,PresentationUniqueKey';

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly HttpClient      $httpClient,
        private readonly ?ConnectionNameAt $names = null,
    ) {}

    /**
     * GET /Library/VirtualFolders, returning the configured libraries, each carrying
     * `ItemId`, `Name`, `CollectionType` and a `Locations` list of server-side paths.
     *
     * `Locations` is a flat list of path strings, where Plex's `/library/sections` returns
     * a list of `{path: …}` objects.
     *
     * @return Result<list<array<array-key, mixed>>>
     */
    public function getLibraries(string $baseUrl, #[\SensitiveParameter] string $token): Result
    {
        $result = $this->getJson($baseUrl, $token, '/Library/VirtualFolders');
        if ($result->isFailure()) {
            return $result;
        }

        $out = [];
        foreach ($result->getValue() as $folder) {
            if (is_array($folder)) {
                $out[] = $folder;
            }
        }

        return Result::successWithArray($out, count($out) . ' library/libraries loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * GET /Libraries/AvailableOptions, each source of episode metadata the server has installed, in its
     * order, and whether a series library that chooses none uses it.
     *
     * @return Result<array<string, bool>>
     */
    public function getEpisodeSources(string $baseUrl, #[\SensitiveParameter] string $token): Result
    {
        $result = $this->getJson($baseUrl, $token, '/Libraries/AvailableOptions?libraryContentType=tvshows');
        if ($result->isFailure()) {
            return $result;
        }
        $types = $result->getValue()['TypeOptions'] ?? null;
        $sources = [];
        foreach (is_array($types) ? $types : [] as $type) {
            $fetchers = is_array($type) && ($type['Type'] ?? '') === 'Episode' ? $type['MetadataFetchers'] ?? null : null;
            foreach (is_array($fetchers) ? $fetchers : [] as $fetcher) {
                $name = is_array($fetcher) ? Cast::toString($fetcher['Name'] ?? '') : '';
                if ($name !== '') {
                    $sources[$name] = ($fetcher['DefaultEnabled'] ?? false) === true;
                }
            }
        }

        return Result::successWithArray($sources, 'Episode sources read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Notify Jellyfin or Emby about path-scoped library changes.
     *
     * Both families accept the same `/Library/Media/Updated` body and the shared
     * {@see JellyfinFamilyAuth} headers used by the read side. A 2xx response may
     * legitimately carry no body.
     *
     * @param list<array{path: string, type: MediaServerUpdateType}> $updates
     * @return Result<null>
     */
    public function notifyLibraryUpdates(
        string $baseUrl,
        #[\SensitiveParameter]
        string $token,
        array $updates,
    ): Result {
        if (trim($token) === '') {
            return Result::invalidArgumentFailure('Missing API key.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        if ($updates === []) {
            return Result::success('No media-server updates to send.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // Each path goes in the server's own spelling, because Emby for Windows takes a share path
        // with forward slashes for no folder it holds and scans its whole library instead.
        $payload = ['Updates' => array_map(
            static fn(array $update): array => [
                'Path' => PathNormalizer::spelledForService($update['path']),
                'UpdateType' => $update['type']->value,
            ],
            $updates,
        )];
        $url = rtrim($baseUrl, '/') . '/Library/Media/Updated';

        try {
            $response = $this->httpClient->request('POST', $url, [
                'Accept: application/json',
                ...JellyfinFamilyAuth::headers($token),
            ], $payload, [
                'connect_timeout' => SettingsRegistry::MEDIA_SERVER_NOTIFY_HTTP_TIMEOUT_SECONDS,
                'timeout' => SettingsRegistry::MEDIA_SERVER_NOTIFY_HTTP_TIMEOUT_SECONDS,
                'follow_location' => true,
                'log_failure' => false,
            ]);
            $refused = $this->notTaken($response, 'POST', $url, $token);
            if ($refused !== null) {
                return $refused;
            }

            return Result::success(
                CountFormatter::withNoun(count($updates), 'media-server path update', 'media-server path updates') . ' sent.',
                LogLevel::Debug,
            )->withCategory(LogCategory::forClass(self::class));
        } catch (Throwable $e) {
            return Result::runtimeFailure(
                'Media-server update request failed for ' . UrlRedactor::redact($url) . ': ' . $e->getMessage(),
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }
    }

    /**
     * GET /System/Info/Public, returning the server's own `Id`, which the Jellyfin and Emby
     * web clients carry as `serverId` on a detail route.
     *
     * The public variant is the one endpoint both servers answer identically and without a
     * credential, so identity discovery cannot fail on the auth-header divergence
     * {@see JellyfinFamilyAuth} covers. Measured 2026-08-09: Emby 4.9.5 and Jellyfin 12.0.0
     * both return a 32-character hex `Id`, and Emby's response carries no `LocalAddress`.
     *
     * @return Result<string>
     */
    public function getServerId(string $baseUrl, #[\SensitiveParameter] string $token): Result
    {
        $result = $this->getJson($baseUrl, $token, '/System/Info/Public');
        if ($result->isFailure()) {
            return $result;
        }

        $serverId = trim(Cast::toString($result->getValue()['Id'] ?? ''));
        if ($serverId === '') {
            return Result::runtimeFailure(
                '/System/Info/Public answered without an Id.',
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithString(
            $serverId,
            'Server identity loaded.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * GET /System/Configuration, returning the seconds the server waits after it hears of a changed
     * folder, from a library scan request or its own folder watcher, before it reads the folder.
     * Jellyfin names it `LibraryMonitorDelay` and Emby `LibraryMonitorDelaySeconds`, 60 and 90 by
     * default (Jellyfin 10.11.11 and Emby 4.9.5, 2026-12-19), and both answer it to an
     * administrator's key.
     *
     * @return Result<int>
     */
    public function getLibraryMonitorDelay(string $baseUrl, #[\SensitiveParameter] string $token): Result
    {
        $result = $this->getJson($baseUrl, $token, '/System/Configuration');
        if ($result->isFailure()) {
            return $result;
        }
        $delay = $result->getValue()['LibraryMonitorDelay'] ?? $result->getValue()['LibraryMonitorDelaySeconds'] ?? null;
        if (!is_int($delay) || $delay < 0) {
            return Result::runtimeFailure('/System/Configuration answered without the library monitor delay.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt($delay, 'Library monitor delay loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * GET /System/Info, returning the system the server runs on as `OperatingSystem` names it, such
     * as "Windows" or "Linux", or '' where the answer holds none. Both servers answer it to an
     * administrator's key.
     *
     * @return Result<string>
     */
    public function getOperatingSystem(string $baseUrl, #[\SensitiveParameter] string $token): Result
    {
        $result = $this->getJson($baseUrl, $token, '/System/Info');

        return $result->isFailure() ? $result : Result::successWithString(
            trim(Cast::toString($result->getValue()['OperatingSystem'] ?? '')),
            'Server operating system loaded.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The server's version, '' where its answer holds none.
     *
     * @return Result<string>
     */
    public function getServerVersion(string $baseUrl, #[\SensitiveParameter] string $token): Result
    {
        $result = $this->getJson($baseUrl, $token, '/System/Info/Public');

        return $result->isFailure() ? $result : Result::successWithString(
            ConnectionHttp::reportedVersion($result->getValue()['Version'] ?? ''),
            'Server version loaded.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * GET /Sessions, returning the server path of every item a session plays or holds paused.
     * Jellyfin and Emby both put it in `NowPlayingItem.Path`.
     *
     * The read waits the playback check's short timeouts, and a failure logs at debug,
     * because the check counts a silent server as playing nothing and reports the outage once.
     *
     * @return Result<list<string>>
     */
    public function getPlayingFiles(string $baseUrl, #[\SensitiveParameter] string $token): Result
    {
        $result = $this->getJson(
            $baseUrl,
            $token,
            '/Sessions',
            SettingsRegistry::FILE_USE_PLAYBACK_CONNECT_TIMEOUT_SECONDS,
            SettingsRegistry::FILE_USE_PLAYBACK_FETCH_TIMEOUT_SECONDS,
        );
        if ($result->isFailure()) {
            return $result->withLogLevel(LogLevel::Debug);
        }

        $files = [];
        foreach ($result->getValue() as $session) {
            $item = is_array($session) ? ($session['NowPlayingItem'] ?? null) : null;
            $file = is_array($item) ? trim(Cast::toString($item['Path'] ?? '')) : '';
            if ($file !== '') {
                $files[] = $file;
            }
        }

        return Result::successWithArray($files, 'Sessions loaded.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The names of the media segment providers the server offers a TV library, which
     * `/Libraries/AvailableOptions` lists. Jellyfin 12.4 lists none until a plugin that makes
     * segments, such as Chapter Segments Provider from its own plugin catalog, is installed, and
     * then `/MediaSegments` answers for each episode the segments it made.
     *
     * @return Result<list<string>>
     */
    public function getMediaSegmentProviders(string $baseUrl, #[\SensitiveParameter] string $token): Result
    {
        $result = $this->getJson($baseUrl, $token, '/Libraries/AvailableOptions?LibraryContentType=tvshows');
        if ($result->isFailure()) {
            return $result;
        }
        $providers = $result->getValue()['MediaSegmentProviders'] ?? null;
        $names = [];
        foreach (is_array($providers) ? $providers : [] as $provider) {
            $name = is_array($provider) ? trim(Cast::toString($provider['Name'] ?? '')) : '';
            if ($name !== '') {
                $names[] = $name;
            }
        }

        return Result::successWithArray($names, 'Media segment providers read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The types of the intro and outro segments the server holds for one episode, from
     * `/MediaSegments/{id}`, which is `Intro`, `Outro`, both, or neither. Jellyfin calls the
     * credits at the end of an episode its outro.
     *
     * @return Result<list<string>>
     */
    public function getMediaSegmentTypes(string $baseUrl, #[\SensitiveParameter] string $token, string $itemId): Result
    {
        $result = $this->getJson($baseUrl, $token, '/MediaSegments/' . rawurlencode($itemId) . '?includeSegmentTypes=Intro&includeSegmentTypes=Outro');
        if ($result->isFailure()) {
            return $result;
        }
        $items = $result->getValue()['Items'] ?? null;
        $types = [];
        foreach (is_array($items) ? $items : [] as $segment) {
            $type = is_array($segment) ? trim(Cast::toString($segment['Type'] ?? '')) : '';
            if ($type !== '') {
                $types[$type] = true;
            }
        }

        return Result::successWithArray(array_map(strval(...), array_keys($types)), 'Media segments read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Returns an enabled administrator id for user-scoped item fields, or null when the
     * server exposes no full-access user.
     *
     * `ChildCount` and `RecursiveItemCount` are absent from otherwise identical `/Items`
     * responses on both servers until a `UserId` is supplied. Selecting an administrator
     * alone avoids persisting a restricted user's partial library count as the server-wide
     * total. The sync stays usable without one and leaves those two optional fields null.
     *
     * @return Result<string|null>
     */
    public function getAdministratorUserId(string $baseUrl, #[\SensitiveParameter] string $token): Result
    {
        $result = $this->getJson($baseUrl, $token, '/Users');
        if ($result->isFailure()) {
            return $result;
        }

        foreach ($result->getValue() as $user) {
            if (!is_array($user)) {
                continue;
            }
            $policy = $user['Policy'] ?? null;
            if (!is_array($policy)
                || !Cast::toBool($policy['IsAdministrator'] ?? false)
                || Cast::toBool($policy['IsDisabled'] ?? false)
            ) {
                continue;
            }
            $userId = trim(Cast::toString($user['Id'] ?? ''));
            if ($userId !== '') {
                return Result::successWithString(
                    $userId,
                    'Full-access user context loaded.',
                    LogLevel::Debug,
                )->withCategory(LogCategory::forClass(self::class));
            }
        }

        /** @var Result<string|null> */
        return Result::success(
            'No enabled administrator is available; user-scoped fields will remain unknown.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * GET /Items?ParentId=…&Recursive=true&IncludeItemTypes=…&StartIndex=…&Limit=…, which is
     * one page of a library walk plus the library's total for that grain.
     *
     * `$itemTypes` is required. Measured: the same probe against a large music library
     * answers in 1.0 s with `IncludeItemTypes=Audio` and does not return within 40 s without
     * it, because an unfiltered `Recursive=true` walks folder and artist nodes too. An empty
     * `$itemTypes` is therefore rejected as an invalid argument rather than sent as a slow,
     * correct-looking request.
     *
     * `$parentId` is any container id rather than only a library's. Passing a series id
     * scopes the recursion to that one show, which is how the targeted path fetches its
     * episodes and seasons. Measured on both servers: `TotalRecordCount` and every item's
     * `SeriesId` come back series-scoped, in about 0.1 s.
     *
     * `$minDateLastSaved`, an ISO-8601 UTC instant such as `2026-08-06T00:00:00.000Z`,
     * prunes the result server-side to items the server saved at or after that instant. It
     * is one of the two levers with an effect on this endpoint's cost, which is charged per
     * item returned rather than per item scanned, so a filter matching nothing answers in
     * 0.38 s where the unfiltered page costs 14.5 s. Ten other request tunings measurably do
     * nothing.
     *
     * The caller depends on two properties, both measured on Jellyfin 10.11.x and Emby
     * 4.9.x. `TotalRecordCount` comes back filtered, as 0 rather than the library total, so
     * the pagination loop condition needs no special case. And the parameter's failure
     * direction is safe, because a server that ignored it returns everything, which is slow
     * and complete, rather than a fast, partial answer.
     *
     * `DateLastSaved` is not readable as a field on either server; see {@see VIDEO_FIELDS}.
     * That says nothing about the filter, which works.
     *
     * `$albumArtistIds` prunes a music listing server-side to the albums those artists are
     * credited on, and is the other lever with a real effect here. Measured exact on
     * 2026-08-12 against the completed full walk's own output: a large library's seven
     * scoped artist folders returned 3,308 files across 261 album folders, 0 missing and 0
     * extra on both servers, in 3.9 s on Jellyfin and 4.4 s on Emby against walks of 31 and
     * 56 minutes.
     *
     * Two things about it matter. It is `AlbumArtistIds` rather than `ArtistIds`, because
     * the latter also matches guest credits and drags in items from outside the scanned
     * scope, adding 169 files on Jellyfin and 316 on Emby in the same measurement, where
     * album-artist credit is what a folder-per-artist library means. And the list is
     * comma-separated rather than pipe-separated, because Jellyfin ignores a pipe-separated
     * list and answers with the entire library, `TotalRecordCount` unchanged,
     * HTTP 200. That failure is invisible at the call site, which is why the joining lives
     * here and callers pass a list.
     *
     * This filter's failure direction is safe only because the caller proves coverage
     * afterwards, since an id that resolves to the wrong artist returns fewer items rather
     * than more. {@see \App\Connections\Jellyfin\Services\JellyfinFamilySyncService} checks every
     * in-scope album was decorated and falls back to the walk when one is not.
     *
     * @param list<string> $itemTypes Jellyfin item types, such as `['Movie']` or `['Episode']`
     * @param string|null $userId full-access user context; required for child counts
     * @param list<string> $albumArtistIds album-artist ids to scope a music listing to
     * @param bool $childCounts whether a music page asks for `ChildCount` and
     *        `RecursiveItemCount`. See {@see MUSIC_FIELDS_WITHOUT_COUNTS} for what they cost.
     * @param string|null $sortBy the `SortBy` names, in ascending order, such as
     *        {@see self::WALK_ORDER}, or null to ask no order
     * @param bool $etag whether the page asks for each item's `Etag` too, which changes with every
     *        save of the item. A walk that serves Get Recent Changes from Managers and Servers keeps
     *        it with the item's ID, the key the change feed gives the item's change, see
     *        {@see \App\MediaServer\Support\MediaServerReadKeys}. Every other walk leaves it out,
     *        so it sends the request the contract recordings hold.
     * @return Result<array{items: list<array<array-key, mixed>>, total: int, bytes: int, offset?: int}>
     */
    public function getItems(
        string  $baseUrl,
        #[\SensitiveParameter]
        string  $token,
        string  $parentId,
        array   $itemTypes,
        int     $startIndex,
        int     $limit,
        bool    $musicFields = false,
        ?string $minDateLastSaved = null,
        ?string $userId = null,
        array   $albumArtistIds = [],
        bool    $childCounts = true,
        ?string $sortBy = null,
        bool    $etag = false,
    ): Result {
        $typeGuard = $this->requireItemTypes($itemTypes);
        if ($typeGuard !== null) {
            return $typeGuard;
        }

        $query = [
            'ParentId'         => $parentId,
            'Recursive'        => 'true',
            'IncludeItemTypes' => implode(',', $itemTypes),
            'StartIndex'       => max(0, $startIndex),
            'Limit'            => max(1, $limit),
            'Fields'           => ($etag ? 'Etag,' : '') . match (true) {
                !$musicFields && in_array('Series', $itemTypes, true) => self::SERIES_FIELDS,
                !$musicFields => self::VIDEO_FIELDS,
                $childCounts  => self::MUSIC_FIELDS,
                default       => self::MUSIC_FIELDS_WITHOUT_COUNTS,
            },
        ];
        if ($minDateLastSaved !== null && trim($minDateLastSaved) !== '') {
            $query['MinDateLastSaved'] = trim($minDateLastSaved);
        }
        if ($userId !== null && trim($userId) !== '') {
            $query['UserId'] = trim($userId);
        }
        $artistIds = self::cleanIdList($albumArtistIds);
        if ($artistIds !== []) {
            $query['AlbumArtistIds'] = implode(',', $artistIds);
        }
        if ($sortBy !== null && $sortBy !== '') {
            $query['SortBy'] = $sortBy;
            $query['SortOrder'] = 'Ascending';
        }
        $path = '/Items?' . http_build_query($query);

        $result = $this->getJsonWithHeaders($baseUrl, $token, $path, refusalIsFinal: true);
        if ($result->isFailure()) {
            return self::pageFailure($result);
        }

        $body = $result->getValue()['data'];
        $items = [];
        $raw = $body['Items'] ?? null;
        if (is_array($raw)) {
            foreach ($raw as $item) {
                if (is_array($item)) {
                    $items[] = $item;
                }
            }
        }

        // A missing TotalRecordCount is a protocol breach rather than a one-page total.
        // Defaulting it to count($items) ends the walk after page 1 with pages_failed = 0,
        // and a force run's stale sweep then deletes every satellite row past that page,
        // which is the mass-delete the pages_failed guard exists to prevent, with the guard
        // bypassed. Both servers send the count on every response, empty ones included, so
        // failing loudly here costs nothing when things work.
        if (!isset($body['TotalRecordCount']) || !is_numeric($body['TotalRecordCount'])) {
            return Result::runtimeFailure(
                '/Items response carried no TotalRecordCount (' . LogText::path($path) . ')',
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        // The bytes of the answer let a walk that grows its page for items that share one sort
        // key keep the next page within what a worker can hold.
        $page = [
            'items' => $items,
            'total' => Cast::toInt($body['TotalRecordCount']),
            'bytes' => $result->getValue()['bytes'],
        ];
        // Jellyfin says which offset it answered at and Emby does not, so only Jellyfin's page
        // is held against the offset the pager asked for.
        if (isset($body['StartIndex']) && is_numeric($body['StartIndex'])) {
            $page['offset'] = Cast::toInt($body['StartIndex']);
        }

        return Result::successWithArray($page);
    }

    /**
     * GET /Items?ParentId=<library>&IncludeItemTypes=Series&UserId=…, one page of a TV library's
     * shows, each with its id, its folder, the number of episodes the server holds under it in
     * `RecursiveItemCount`, and the stamps that say when it last changed.
     *
     * The count needs the administrator as the user, because both servers leave it out of a
     * listing that names none. Measured on lab guest 648 on 2026-11-30 against Jellyfin 10.11
     * and Emby 4.9 with 1,000 stand-in shows of 20,000 episodes: the listing took 0.8 s on
     * Jellyfin and 0.2 s on Emby, and every show's count equaled the episode files in its folder
     * and the episodes the server listed under it. Emby folds the episodes of one show that share
     * a `PresentationUniqueKey` into one when a user is named, so a show whose episode numbers it
     * could not read counts fewer episodes than it holds; the caller reads such a show again
     * rather than trusting it. Jellyfin gives a show no save time, so `DateLastMediaAdded`, its
     * newest episode's file time, and `DateCreated` say when it last changed, and Emby's
     * `DateModified` does the same.
     *
     * @return Result<array{items: list<array<array-key, mixed>>, total: int}>
     */
    public function getSeriesCounts(
        string $baseUrl,
        #[\SensitiveParameter]
        string $token,
        string $libraryId,
        string $userId,
        int    $startIndex,
        int    $limit,
        string $sortBy,
    ): Result {
        $path = '/Items?' . http_build_query([
            'ParentId'         => $libraryId,
            'Recursive'        => 'true',
            'IncludeItemTypes' => 'Series',
            'StartIndex'       => max(0, $startIndex),
            'Limit'            => max(1, $limit),
            'Fields'           => 'Path,SortName,RecursiveItemCount,DateCreated,DateLastMediaAdded,DateModified',
            'EnableImages'     => 'false',
            'UserId'           => trim($userId),
            'SortBy'           => $sortBy,
            'SortOrder'        => 'Ascending',
        ]);

        $result = $this->getJson($baseUrl, $token, $path, refusalIsFinal: true);
        if ($result->isFailure()) {
            return self::pageFailure($result);
        }
        $body = $result->getValue();
        // As in getItems(), a missing count is a protocol breach, because the pager would end
        // after one page and the caller would take the shows it never read for gone.
        if (!isset($body['TotalRecordCount']) || !is_numeric($body['TotalRecordCount'])) {
            return Result::runtimeFailure(
                '/Items response carried no TotalRecordCount (' . LogText::path($path) . ')',
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }
        $items = [];
        $raw = $body['Items'] ?? null;
        if (is_array($raw)) {
            foreach ($raw as $item) {
                if (is_array($item)) {
                    $items[] = $item;
                }
            }
        }

        return Result::successWithArray(['items' => $items, 'total' => Cast::toInt($body['TotalRecordCount'])]);
    }

    /**
     * The incremental walk's opening move: how many items of one grain the library holds
     * now, unfiltered, plus the server's own clock at that moment.
     *
     * `Limit=0` returns `{"Items":[],"TotalRecordCount":N}`, which is the count without
     * paying for a single item. Measured warm at 0.48 to 0.80 s for Jellyfin Audio across
     * a large music library, 0.33 s for Jellyfin MusicAlbum and 0.73 s for Emby Audio. That makes
     * deletion detection affordable without a walk: the caller compares this total against
     * the stored total plus the additions the filtered walk returned, and any shortfall
     * means something disappeared, which forces a full walk and sweep.
     *
     * `server_time` is why this returns a pair. The next run's `MinDateLastSaved` bound is
     * evaluated by the server against its own clock, so the watermark has to be a value in
     * the server's clock domain. A local `time()` would be wrong by the host-to-host skew,
     * and skew is the error the overlap margin absorbs rather than one it also covers. It is
     * taken from the HTTP `Date` header, which RFC 7231 section 7.1.1.2 defines as always
     * UTC, and is null when the header is absent or unparseable, which the caller reads as
     * no usable baseline rather than substituting a local clock.
     *
     * Probed before the walk, because a watermark stamped after a two-hour walk would
     * exclude everything saved while it ran.
     *
     * @param list<string> $itemTypes see {@see getItems()}. Required for the same measured
     *        reason: an unfiltered recursive listing does not return within 40 s.
     * @return Result<array{total: int, server_time: int|null}>
     */
    public function probeLibraryTotal(string $baseUrl, #[\SensitiveParameter] string $token, string $parentId, array $itemTypes): Result
    {
        $typeGuard = $this->requireItemTypes($itemTypes);
        if ($typeGuard !== null) {
            return $typeGuard;
        }

        $path = '/Items?' . http_build_query([
            'ParentId'         => $parentId,
            'Recursive'        => 'true',
            'IncludeItemTypes' => implode(',', $itemTypes),
            'StartIndex'       => 0,
            'Limit'            => 0,
        ]);

        $result = $this->getJsonWithHeaders($baseUrl, $token, $path);
        if ($result->isFailure()) {
            return Result::runtimeFailure($result->getMessage(), LogLevel::Warning);
        }

        $payload = $result->getValue();
        $body = $payload['data'];
        // As in getItems(), a missing count is a protocol breach, and defaulting it would
        // feed the caller's deletion arithmetic a fabricated number.
        if (!isset($body['TotalRecordCount']) || !is_numeric($body['TotalRecordCount'])) {
            return Result::runtimeFailure(
                '/Items count probe carried no TotalRecordCount (' . LogText::path($path) . ')',
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray([
            'total'       => Cast::toInt($body['TotalRecordCount']),
            'server_time' => HttpDate::toUnixTime($payload['headers']['date'] ?? null),
        ]);
    }

    /**
     * GET /Items?Recursive=true&MinDateLastSaved=…&UserId=…, the movies, episodes and tracks the
     * server saved since a moment, across every library, with their paths and etags, plus the
     * server's own clock from the `Date` header. A null `$userId` sends no `UserId`.
     *
     * Jellyfin is asked as a user because Jellyfin 10.11 applied `MinDateLastSaved` only with a
     * user context when it was measured in the lab on 2026-11-21. Jellyfin 10.11.11 and Emby 4.9.5
     * apply it to this recursive query with or without a user and with or without a `ParentId`,
     * measured on 2026-11-28, which {@see countItemsSavedSince()} relies on. Emby is asked with no
     * user, because Emby shows a request that names a user only one of the items that share a
     * `PresentationUniqueKey`. Emby applies `MinDateLastSaved` before it folds them, so a request
     * for the administrator missed a change only when two such items were saved since the moment,
     * as when Emby refreshes a show or a movie, and on lab guest 616 on 2026-11-29 it gave one of
     * two movies saved again where a request with no user gave both.
     *
     * The items come in {@see self::SAVED_ITEMS_ORDER}, so the episodes of one series, and the
     * tracks of one album, follow each other, because with no order the server listed them in
     * the order it saved them, and on 2026-11-28 each part of 5,000 changes named about 4,100
     * series, nearly the same series in every part. Saving an item again moves no item in this
     * order, because the order reads no date.
     *
     * `$tieOnId` adds the item id as the last name of the order, which only Emby takes. Emby 4.9
     * orders by it, while Jellyfin 10.11 ignores it, and Emby answers HTTP 500 to a name it does
     * not know, measured in the lab on 2026-11-28, so the id is added for Emby alone.
     *
     * @return Result<array{items: list<array<array-key, mixed>>, total: int, server_time: int|null}>
     */
    public function getItemsSavedSince(string $baseUrl, #[\SensitiveParameter] string $token, ?string $userId, int $since, int $startIndex, int $limit, bool $tieOnId = false): Result
    {
        $path = '/Items?' . http_build_query([
            'Recursive'        => 'true',
            'IncludeItemTypes' => 'Movie,Episode,Audio',
            'MinDateLastSaved' => gmdate('Y-m-d\TH:i:s\Z', $since),
            'SortBy'           => self::SAVED_ITEMS_ORDER . ($tieOnId ? ',Id' : ''),
            'SortOrder'        => 'Ascending',
            ...($userId === null ? [] : ['UserId' => trim($userId)]),
            'Fields'           => 'Path,Etag',
            'StartIndex'       => max(0, $startIndex),
            'Limit'            => max(1, $limit),
        ]);

        $result = $this->getJsonWithHeaders($baseUrl, $token, $path);
        if ($result->isFailure()) {
            return Result::runtimeFailure($result->getMessage(), LogLevel::Warning);
        }

        $payload = $result->getValue();
        $body = $payload['data'];
        if (!isset($body['TotalRecordCount']) || !is_numeric($body['TotalRecordCount'])) {
            return Result::runtimeFailure('/Items response carried no TotalRecordCount (' . LogText::path($path) . ')', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $items = [];
        foreach (is_array($body['Items'] ?? null) ? $body['Items'] : [] as $item) {
            if (is_array($item)) {
                $items[] = $item;
            }
        }

        return Result::successWithArray([
            'items'       => $items,
            'total'       => Cast::toInt($body['TotalRecordCount']),
            'server_time' => HttpDate::toUnixTime($payload['headers']['date'] ?? null),
        ]);
    }

    /**
     * GET /Items?Recursive=true&Limit=0, how many movies, episodes and tracks the server holds,
     * those it saved since `$since` when one is given, and those of the library `$parentId`
     * when one is given, from the answer's `TotalRecordCount` alone. A null `$userId` sends no
     * `UserId`, as {@see getItemsSavedSince()} asks Emby, so the count holds what the listing does.
     *
     * After a full refresh of one library of two, both Jellyfin 10.11.11 and Emby 4.9.5 counted
     * that library's items under its `ParentId` and none under the other, measured in the lab on
     * 2026-11-28, so one request per library says which libraries a server saved again.
     *
     * @return Result<int>
     */
    public function countItemsSavedSince(string $baseUrl, #[\SensitiveParameter] string $token, ?string $userId, ?int $since = null, ?string $parentId = null): Result
    {
        $query = ['Recursive' => 'true', 'IncludeItemTypes' => 'Movie,Episode,Audio'];
        if ($since !== null) {
            $query['MinDateLastSaved'] = gmdate('Y-m-d\TH:i:s\Z', $since);
        }
        if ($parentId !== null) {
            $query['ParentId'] = $parentId;
        }
        if ($userId !== null) {
            $query['UserId'] = trim($userId);
        }
        $query += ['StartIndex' => 0, 'Limit' => 0];
        $path = '/Items?' . http_build_query($query);

        $result = $this->getJsonWithHeaders($baseUrl, $token, $path);
        if ($result->isFailure()) {
            return Result::runtimeFailure($result->getMessage(), LogLevel::Warning);
        }
        $body = $result->getValue()['data'];
        if (!isset($body['TotalRecordCount']) || !is_numeric($body['TotalRecordCount'])) {
            return Result::runtimeFailure('/Items count carried no TotalRecordCount (' . LogText::path($path) . ')', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt(Cast::toInt($body['TotalRecordCount']), '', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * GET /Items?Ids=…&Fields=…, the targeted fetch: the named items in one request,
     * wherever they live.
     *
     * It is the one listing route that omits `IncludeItemTypes`, and {@see getItems()}'s
     * rule does not apply here rather than being excepted. The 40-second hazard there is
     * `Recursive=true` enumerating folder and artist nodes on the way down, where `Ids=` is
     * an exact-id filter with no recursion to explode, measured at 0.11 s on Jellyfin and
     * 0.06 s on Emby for a series. The ids are comma-separated, so a batch of movies costs
     * one round trip.
     *
     * Returns the items the server recognized. An id that is gone does not come back, so a
     * short list is a normal answer rather than a failure, and the caller's sweep removes
     * its rows.
     *
     * `int` is accepted alongside `string` because PHP coerces a numeric-string array key to
     * int and Emby's remote ids are numeric strings, so a caller that keyed a map by remote
     * id gets ints back from `array_keys()` without PHPStan noticing. A strict `trim($id)`
     * here would turn that coercion into a runtime TypeError.
     *
     * An empty answer is retried without the user context, because on Emby one grain refuses
     * to be fetched inside one. Measured 2026-08-12 against both servers:
     * `/Items?Ids=…&UserId=…` returns every id for `Series`, `Season`, `Movie` and `Audio`,
     * and zero items for `MusicAlbum` on Emby, with HTTP 200, `TotalRecordCount: 0` and no
     * error. Dropping the same request's `UserId` returns all of them, and Jellyfin is
     * unaffected either way.
     *
     * The user context cannot simply be dropped, because `ChildCount` and
     * `RecursiveItemCount` come back null without it on both servers and that is where a
     * series' season and episode counts come from. It is sent first and given up on the
     * evidence of an empty response. The retry costs one extra request in a case that would
     * otherwise return nothing, and the fallback path loses only the two counts an album has
     * little use for.
     *
     * `$series` asks for the fields of a series, which a fetch of series or of a series library
     * passes, so a series keeps the episode order its server sets.
     *
     * @param list<string|int> $ids
     * @param string|null $userId full-access user context; required for child counts
     * @return Result<list<array<array-key, mixed>>>
     */
    public function getItemsByIds(string $baseUrl, #[\SensitiveParameter] string $token, array $ids, bool $musicFields = false, ?string $userId = null, bool $series = false): Result
    {
        $clean = [];
        foreach ($ids as $id) {
            $trimmed = trim((string) $id);
            if ($trimmed !== '') {
                $clean[] = $trimmed;
            }
        }
        if ($clean === []) {
            return Result::invalidArgumentFailure(
                'getItemsByIds requires at least one ID.',
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $userContext = $userId !== null && trim($userId) !== '' ? trim($userId) : null;
        $fields = match (true) {
            $musicFields => self::MUSIC_FIELDS,
            $series      => self::SERIES_FIELDS,
            default      => self::VIDEO_FIELDS,
        };
        $result = $this->requestItemsByIds($baseUrl, $token, $clean, $fields, $userContext);
        if ($result->isFailure()) {
            return $result;
        }
        $items = $result->getValue();
        if ($items === [] && $userContext !== null) {
            $retry = $this->requestItemsByIds($baseUrl, $token, $clean, $fields, null);
            if ($retry->isFailure()) {
                return $retry;
            }
            $items = $retry->getValue();
            if ($items !== []) {
                return Result::successWithArray(
                    $items,
                    count($items) . ' of ' . CountFormatter::withNoun(count($clean), 'targeted item', 'targeted items') . ' returned without a user context (the server returned none with one).',
                    LogLevel::Debug,
                )->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::successWithArray(
            $items,
            count($items) . ' of ' . CountFormatter::withNoun(count($clean), 'targeted item', 'targeted items') . ' returned.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * One `/Items?Ids=…` round trip. Split out so {@see getItemsByIds()} can make the
     * same request twice with and without a user context.
     *
     * @param list<string> $ids
     * @return Result<list<array<array-key, mixed>>>
     */
    private function requestItemsByIds(string $baseUrl, #[\SensitiveParameter] string $token, array $ids, string $fields, ?string $userId): Result
    {
        $query = [
            'Ids'    => implode(',', $ids),
            'Fields' => $fields,
        ];
        if ($userId !== null) {
            $query['UserId'] = $userId;
        }

        $result = $this->getJson($baseUrl, $token, '/Items?' . http_build_query($query));
        if ($result->isFailure()) {
            return Result::runtimeFailure($result->getMessage(), LogLevel::Warning);
        }

        $items = [];
        $raw = $result->getValue()['Items'] ?? null;
        if (is_array($raw)) {
            foreach ($raw as $item) {
                if (is_array($item)) {
                    $items[] = $item;
                }
            }
        }

        return Result::successWithArray($items, 'targeted fetch complete.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every `MusicArtist` item in a library whose name matches `$name` exactly. This is the
     * lookup that turns an artist folder the app scanned into the ids a scoped music fetch
     * filters on.
     *
     * It returns all of them rather than the first. Emby mints an artist entity per credited
     * string and had two named "Sharon Cuneta" on a production server, and the album
     * folder under that name was linked to the second, so taking the first exact hit dropped
     * 20 tracks from an otherwise perfect scoped fetch. Duplicate name entities are normal
     * there, with fifteen times the artists of Jellyfin's, so a list is the shape that matches
     * the data.
     *
     * There are two lookups, because neither alone is correct. Measured on both servers on
     * 2026-08-12:
     *
     * | folder | `NameStartsWith` | `searchTerm` |
     * |---|---|---|
     * | `Depeche Mode` | 1 hit, 0.08 s | 22 hits, 0.56 s |
     * | `Anthony Braxton` | 3 hits, 0.08 s | 234 hits, truncated at the limit, 0.57 s |
     * | `The Residents` | 0 hits | 2 hits |
     *
     * `NameStartsWith` matches the server's sort name, which drops a leading article, so it
     * cannot find "The Residents" on either server and answers zero rather than an error.
     * `searchTerm` finds it and is fuzzy enough on Emby to bury the exact match behind
     * hundreds of near misses, where "UFO" also answers `Ufo Fev` and `Uforo "Bongo" Ebong`.
     * Emby's `TotalRecordCount` on that route is unreliable, observed as 0 alongside six
     * returned items, so truncation cannot be detected.
     *
     * The tight lookup therefore runs first and the fuzzy one only when it found nothing. A
     * name that survives neither returns an empty list, and the caller's rule is that an
     * unresolved folder falls back to the full walk, which is the safe direction.
     *
     * `Path` is returned when the server has one. Jellyfin derives artists from folders and
     * does, and Emby's are virtual and do not, which lets a caller prefer a path match over
     * a name match where it is available.
     *
     * @param string|null $userId full-access user context
     * @return Result<list<array{id: string, name: string, path: string|null}>>
     */
    public function findArtistsByName(string $baseUrl, #[\SensitiveParameter] string $token, string $libraryId, string $name, ?string $userId = null): Result
    {
        $needle = trim($name);
        if ($needle === '') {
            return Result::invalidArgumentFailure(
                'findArtistsByName requires a name.',
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $failure = null;
        foreach (['NameStartsWith', 'searchTerm'] as $filter) {
            $result = $this->searchArtists($baseUrl, $token, $libraryId, $filter, $needle, $userId);
            if ($result->isFailure()) {
                // Remembered rather than returned, because the second lookup may still
                // answer and only a run where both failed has learned nothing.
                $failure = $result;
                continue;
            }
            $matches = $result->getValue();
            if ($matches !== []) {
                return Result::successWithArray(
                    $matches,
                    '"' . $needle . '" matched ' . CountFormatter::withNoun(count($matches), 'artist item', 'artist items') . ' via ' . $filter . '.',
                    LogLevel::Debug,
                )->withCategory(LogCategory::forClass(self::class));
            }
        }

        if ($failure !== null) {
            return $failure;
        }

        return Result::successWithArray(
            [],
            '"' . $needle . '" matched no artist item.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Searches one library for movie or series candidates whose paths the caller verifies.
     * @return Result<list<array<array-key, mixed>>>
     */
    public function findTitlesByName(string $baseUrl, #[\SensitiveParameter] string $token, string $libraryId, string $itemType, string $name): Result
    {
        $query = [
            'ParentId' => $libraryId,
            'Recursive' => 'true',
            'IncludeItemTypes' => $itemType,
            'searchTerm' => $name,
            'Fields' => 'Path,ProviderIds',
            'Limit' => SettingsRegistry::MEDIASERVER_TITLE_SEARCH_LIMIT,
        ];
        $result = $this->getJson($baseUrl, $token, '/Items?' . http_build_query($query));
        if ($result->isFailure()) {
            return $result;
        }
        $items = $result->getValue()['Items'] ?? [];
        return Result::successWithArray(is_array($items) ? array_values(array_filter($items, is_array(...))) : []);
    }

    /**
     * The items of one type in a library that hold any of the provider ids, each given as
     * `Provider.id` such as `Tvdb.80814` or `Tmdb.17803`, with their path and provider ids.
     *
     * Only Emby honors `AnyProviderIdEquals`. Jellyfin 10.11.11 ignores it and returns its whole
     * library, so a caller asks Emby alone and still takes only an item whose own provider ids
     * hold one of the ids.
     *
     * @param non-empty-list<string> $providerIds
     * @return Result<list<array<array-key, mixed>>>
     */
    public function findTitlesByProviderIds(string $baseUrl, #[\SensitiveParameter] string $token, string $libraryId, string $itemType, array $providerIds): Result
    {
        $query = [
            'ParentId' => $libraryId,
            'Recursive' => 'true',
            'IncludeItemTypes' => $itemType,
            'AnyProviderIdEquals' => implode(',', $providerIds),
            'Fields' => 'Path,ProviderIds',
            'Limit' => SettingsRegistry::MEDIASERVER_TITLE_SEARCH_LIMIT,
        ];
        $result = $this->getJson($baseUrl, $token, '/Items?' . http_build_query($query));
        if ($result->isFailure()) {
            return $result;
        }
        $items = $result->getValue()['Items'] ?? [];
        return Result::successWithArray(is_array($items) ? array_values(array_filter($items, is_array(...))) : []);
    }

    /**
     * One `MusicArtist` lookup under `$filter`, reduced to the exact name matches.
     *
     * @return Result<list<array{id: string, name: string, path: string|null}>>
     */
    private function searchArtists(string $baseUrl, #[\SensitiveParameter] string $token, string $libraryId, string $filter, string $needle, ?string $userId): Result
    {
        $query = [
            'ParentId'         => $libraryId,
            'Recursive'        => 'true',
            'IncludeItemTypes' => 'MusicArtist',
            $filter            => $needle,
            'Limit'            => SettingsRegistry::MEDIASERVER_ARTIST_SEARCH_LIMIT,
            'Fields'           => 'Path',
        ];
        if ($userId !== null && trim($userId) !== '') {
            $query['UserId'] = trim($userId);
        }

        $result = $this->getJson($baseUrl, $token, '/Items?' . http_build_query($query));
        if ($result->isFailure()) {
            return Result::runtimeFailure($result->getMessage(), LogLevel::Warning);
        }

        $matches = [];
        $raw = $result->getValue()['Items'] ?? null;
        if (is_array($raw)) {
            foreach ($raw as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $itemName = trim(Cast::toString($item['Name'] ?? ''));
                $id = trim(Cast::toString($item['Id'] ?? ''));
                if ($id === '' || mb_strtolower($itemName) !== mb_strtolower($needle)) {
                    continue;
                }
                $path = trim(Cast::toString($item['Path'] ?? ''));
                $matches[] = ['id' => $id, 'name' => $itemName, 'path' => $path === '' ? null : $path];
            }
        }

        return Result::successWithArray($matches);
    }

    /**
     * Trims a caller's id list and drops the empties.
     *
     * Shared so no query builder here grows its own idea of what an empty id is. An empty
     * string joined into `AlbumArtistIds` produces a trailing comma, which both servers
     * accept and then answer with the whole library.
     *
     * @param list<string> $ids
     * @return list<string>
     */
    private static function cleanIdList(array $ids): array
    {
        $clean = [];
        foreach ($ids as $id) {
            $trimmed = trim($id);
            if ($trimmed !== '') {
                $clean[] = $trimmed;
            }
        }

        return $clean;
    }

    /**
     * When the server's library scan task last finished in full, as its raw `EndTimeUtc`, or
     * null when the task never completed.
     *
     * `GET /ScheduledTasks` lists every scheduled task, and the library scan is the one keyed
     * `RefreshLibrary` on Jellyfin and Emby alike. That task looks at every folder of every
     * library, which a folder refresh or the real-time monitor does not, so its end is the scan
     * an owed read counts. A run that failed or was canceled is not a scan.
     *
     * @return Result<string|null>
     */
    public function getLibraryScanEndedAt(string $baseUrl, #[\SensitiveParameter] string $token): Result
    {
        $result = $this->getJson($baseUrl, $token, '/ScheduledTasks');
        if ($result->isFailure()) {
            return Result::runtimeFailure($result->getMessage(), LogLevel::Warning);
        }

        foreach ($result->getValue() as $task) {
            if (!is_array($task) || Cast::toString($task['Key'] ?? '') !== 'RefreshLibrary') {
                continue;
            }
            $last = $task['LastExecutionResult'] ?? null;
            $ended = is_array($last) && Cast::toString($last['Status'] ?? '') === 'Completed'
                ? trim(Cast::toString($last['EndTimeUtc'] ?? ''))
                : '';

            /** @var Result<string|null> */
            return $ended !== ''
                ? Result::successWithString($ended, 'library scan end read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))
                : Result::success('the library scan has not completed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('the server lists no library scan task.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The freshness probe: the `DateCreated` of the newest item of the given grain in a
     * library, as a raw ISO-8601 string, or null when the library holds none.
     *
     * One sorted-desc `Limit=1` request per library. It is the only freshness signal
     * Jellyfin offers, because `DateLastSaved` is absent from both the listing and the
     * detail, so there is no server-side library-version counter to compare. It detects
     * additions, which is what a plain scan gates on; see docs/LIBRARY_SCAN_CONTRACT.md.
     * Deletions and in-place metadata edits belong to the force refresh, which never
     * consults a watermark.
     *
     * @param list<string> $itemTypes see {@see getItems()}. Required for the same measured
     *        reason: the unfiltered probe does not return within 40 s.
     * @return Result<string|null>
     */
    public function getNewestItemCreatedAt(string $baseUrl, #[\SensitiveParameter] string $token, string $parentId, array $itemTypes): Result
    {
        $typeGuard = $this->requireItemTypes($itemTypes);
        if ($typeGuard !== null) {
            return $typeGuard;
        }

        $path = '/Items?' . http_build_query([
            'ParentId'         => $parentId,
            'Recursive'        => 'true',
            'IncludeItemTypes' => implode(',', $itemTypes),
            'SortBy'           => 'DateCreated',
            'SortOrder'        => 'Descending',
            'Limit'            => 1,
            'Fields'           => 'DateCreated',
        ]);

        $result = $this->getJson($baseUrl, $token, $path);
        if ($result->isFailure()) {
            return Result::runtimeFailure($result->getMessage(), LogLevel::Warning);
        }

        $items = $result->getValue()['Items'] ?? null;
        $first = is_array($items) ? ($items[0] ?? null) : null;
        $created = is_array($first) ? trim(Cast::toString($first['DateCreated'] ?? '')) : '';

        /** @var Result<string|null> */
        return $created !== ''
            ? Result::successWithString($created, 'newest DateCreated probed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))
            : Result::success('library holds no item of the probed type.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The newest items of the given grain in a library by `DateCreated`, newest first, each with
     * its `Id` and its `DateCreated`. One request.
     *
     * It is the one listing that names an item the server has created and not saved yet, because
     * Jellyfin writes a new item's row first and stamps its `DateLastSaved` only when its first
     * metadata refresh ends, which took 1 to 418 s after the library listing showed the item on
     * lab guest 650 on 2026-11-30, and a listing filtered by `MinDateLastSaved` leaves such an
     * item out while the library's count holds it.
     *
     * @param list<string> $itemTypes see {@see getItems()}
     * @return Result<list<array<array-key, mixed>>>
     */
    public function getNewestCreatedItems(string $baseUrl, #[\SensitiveParameter] string $token, string $parentId, array $itemTypes, int $limit): Result
    {
        $typeGuard = $this->requireItemTypes($itemTypes);
        if ($typeGuard !== null) {
            return $typeGuard;
        }

        $path = '/Items?' . http_build_query([
            'ParentId'         => $parentId,
            'Recursive'        => 'true',
            'IncludeItemTypes' => implode(',', $itemTypes),
            'SortBy'           => 'DateCreated',
            'SortOrder'        => 'Descending',
            'Limit'            => max(1, $limit),
            'Fields'           => 'DateCreated',
        ]);

        $result = $this->getJson($baseUrl, $token, $path);
        if ($result->isFailure()) {
            return Result::runtimeFailure($result->getMessage(), LogLevel::Warning);
        }
        $items = [];
        $raw = $result->getValue()['Items'] ?? null;
        foreach (is_array($raw) ? $raw : [] as $item) {
            if (is_array($item)) {
                $items[] = $item;
            }
        }

        return Result::successWithArray($items);
    }

    /**
     * @param list<string> $itemTypes
     * @return Result<never>|null null when the types are usable
     */
    private function requireItemTypes(array $itemTypes): ?Result
    {
        foreach ($itemTypes as $type) {
            if (trim($type) !== '') {
                return null;
            }
        }

        return Result::invalidArgumentFailure(
            'IncludeItemTypes is required. An unfiltered recursive listing enumerates folder and artist nodes and does not return on a large library.',
            LogLevel::Warning,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * GET /Users, every account of the server.
     *
     * @return Result<list<array{id: string, name: string, disabled: bool}>>
     */
    public function getUsers(string $baseUrl, #[\SensitiveParameter] string $token): Result
    {
        $result = $this->getJson($baseUrl, $token, '/Users');
        if ($result->isFailure()) {
            return $result;
        }
        $users = [];
        foreach ($result->getValue() as $user) {
            $user = Cast::toStringKeyedArray($user);
            $id = trim(Cast::toString($user['Id'] ?? ''));
            if ($id !== '') {
                $policy = Cast::toStringKeyedArray($user['Policy'] ?? null);
                $users[] = ['id' => $id, 'name' => Cast::toString($user['Name'] ?? ''), 'disabled' => Cast::toBool($policy['IsDisabled'] ?? false)];
            }
        }

        return Result::successWithArray($users, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * One page of the items a user sees, each with what the user has watched of it.
     *
     * @param array<string, string> $query what narrows the listing, its item types among it
     * @return Result<array{items: list<array<array-key, mixed>>, total: int}>
     */
    public function getUserItems(string $baseUrl, #[\SensitiveParameter] string $token, string $userId, array $query, int $startIndex, int $limit): Result
    {
        $result = $this->getJson($baseUrl, $token, '/Items?' . http_build_query([
            'UserId'           => $userId,
            'Recursive'        => 'true',
            // Emby leaves the play count and the date out of a listing unless they are named.
            'Fields'           => 'Path,MediaSources,UserDataPlayCount,UserDataLastPlayedDate',
            'EnableUserData'   => 'true',
            'EnableImages'     => 'false',
            'StartIndex'       => max(0, $startIndex),
            'Limit'            => max(1, $limit),
        ] + $query));
        if ($result->isFailure()) {
            return $result;
        }
        $body = $result->getValue();
        if (!isset($body['TotalRecordCount']) || !is_numeric($body['TotalRecordCount'])) {
            return Result::runtimeFailure('A list of watched items carried no total.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        $items = [];
        foreach (Cast::toList($body['Items'] ?? null) as $item) {
            if (is_array($item)) {
                $items[] = $item;
            }
        }

        return Result::successWithArray(['items' => $items, 'total' => Cast::toInt($body['TotalRecordCount'])], '', LogLevel::Debug);
    }

    /**
     * The server's own clock, from its `Date` header.
     *
     * @return Result<int> a Unix time
     */
    public function getServerTime(string $baseUrl, #[\SensitiveParameter] string $token): Result
    {
        $result = $this->getJsonWithHeaders($baseUrl, $token, '/System/Info/Public');
        if ($result->isFailure()) {
            return $result;
        }
        $time = HttpDate::toUnixTime($result->getValue()['headers']['date'] ?? null);

        return $time !== null
            ? Result::successWithInt($time, '', LogLevel::Debug)
            : Result::runtimeFailure('The server did not say its time.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The libraries a user sees.
     *
     * The answer is believed only as a whole list: an object that carries `Items` as a list, with as
     * many rows as its `TotalRecordCount` where it gives one. Anything else is a failed read,
     * because a caller that saves watch history takes an account with no library for one that
     * watched nothing.
     *
     * @return Result<list<array{id: string, name: string, kind: string}>>
     */
    public function getUserViews(string $baseUrl, #[\SensitiveParameter] string $token, bool $emby, string $userId): Result
    {
        $result = $this->getJson($baseUrl, $token, $emby ? '/Users/' . rawurlencode($userId) . '/Views' : '/UserViews?userId=' . rawurlencode($userId));
        if ($result->isFailure()) {
            return $result;
        }
        $body = $result->getValue();
        $rows = $body['Items'] ?? null;
        $total = $body['TotalRecordCount'] ?? null;
        if (!is_array($rows) || !array_is_list($rows) || (is_numeric($total) && Cast::toInt($total) !== count($rows))) {
            return Result::runtimeFailure('The list of libraries did not come whole.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        $views = [];
        foreach ($rows as $view) {
            $view = Cast::toStringKeyedArray($view);
            $id = Cast::toString($view['Id'] ?? '');
            if ($id !== '') {
                $views[] = ['id' => $id, 'name' => Cast::toString($view['Name'] ?? ''), 'kind' => Cast::toString($view['CollectionType'] ?? '')];
            }
        }

        return Result::successWithArray($views, '', LogLevel::Debug);
    }

    /**
     * The id of the library an item is in, '' where the server names none. Jellyfin answers 404 for
     * an item the user cannot see, which is a file not found failure, and Emby answers 500.
     *
     * @return Result<string>
     */
    public function getLibraryIdOf(string $baseUrl, #[\SensitiveParameter] string $token, string $userId, string $itemId): Result
    {
        $result = $this->getJson($baseUrl, $token, '/Items/' . rawurlencode($itemId) . '/Ancestors?UserId=' . rawurlencode($userId), classifyNotFound: true);
        if ($result->isFailure()) {
            return $result;
        }

        foreach ($result->getValue() as $ancestor) {
            $ancestor = Cast::toStringKeyedArray($ancestor);
            if (Cast::toString($ancestor['Type'] ?? '') === 'CollectionFolder') {
                return Result::successWithString(Cast::toString($ancestor['Id'] ?? ''), '', LogLevel::Debug);
            }
        }

        return Result::successWithString('', '', LogLevel::Debug);
    }

    /**
     * The movies or series whose state Emby may keep as one with an item's: those that have an id of
     * any provider in common with the movie, or with the episode's series. Emby 4.9 compares one
     * provider's id alone, so this names more than share it. The item's own title is among them.
     *
     * @return Result<list<string>>
     */
    public function getTitlesSharingState(string $baseUrl, #[\SensitiveParameter] string $token, string $userId, string $itemId): Result
    {
        $title = $this->getItemWithProviderIds($baseUrl, $token, $userId, $itemId);
        $seriesId = $title->isSuccess() ? Cast::toString($title->getValue()['SeriesId'] ?? '') : '';
        if ($seriesId !== '') {
            $title = $this->getItemWithProviderIds($baseUrl, $token, $userId, $seriesId);
        }
        if ($title->isFailure()) {
            return $title;
        }
        $ids = [];
        foreach (Cast::toStringKeyedArray($title->getValue()['ProviderIds'] ?? null) as $provider => $id) {
            $id = trim(Cast::toString($id));
            if ($id !== '' && !str_contains($id, ',')) {
                $ids[] = strtolower($provider) . '.' . $id;
            }
        }
        $titleId = Cast::toString($title->getValue()['Id'] ?? '');
        if ($ids === []) {
            return Result::successWithArray([$titleId], '', LogLevel::Debug);
        }
        $result = $this->getJson($baseUrl, $token, '/Items?Recursive=true&IncludeItemTypes=' . ($seriesId !== '' ? 'Series' : 'Movie')
            . '&UserId=' . rawurlencode($userId) . '&AnyProviderIdEquals=' . rawurlencode(implode(',', $ids)));
        if ($result->isFailure()) {
            return $result;
        }
        $found = array_map(static fn(mixed $item): string => Cast::toString(Cast::toStringKeyedArray($item)['Id'] ?? ''), Cast::toList($result->getValue()['Items'] ?? null));

        return Result::successWithArray(array_values(array_unique(array_filter([$titleId, ...$found], static fn(string $id): bool => $id !== ''))), '', LogLevel::Debug);
    }

    /** @return Result<array<string, mixed>> */
    private function getItemWithProviderIds(string $baseUrl, #[\SensitiveParameter] string $token, string $userId, string $itemId): Result
    {
        $result = $this->getJson($baseUrl, $token, '/Items?Fields=ProviderIds&UserId=' . rawurlencode($userId) . '&Ids=' . rawurlencode($itemId));
        if ($result->isFailure()) {
            return $result;
        }
        $item = Cast::toStringKeyedArray(Cast::toList($result->getValue()['Items'] ?? null)[0] ?? null);

        return $item !== []
            ? Result::successWithArray($item, '', LogLevel::Debug)
            : Result::runtimeFailure('The server no longer names item ' . $itemId . '.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every episode of a series as a user sees it, or as the server holds it where `$userId` is
     * empty, each with the IDs of its providers, its files, and the day it first aired. Both servers answer `/Shows/{id}/Episodes` whole, in one page.
     * Where the server matched two folders to the same show, Jellyfin answers either series with
     * the episodes of both, each naming its own series, so an episode that names another series
     * is left out.
     *
     * @return Result<list<array<array-key, mixed>>>
     */
    public function getSeriesEpisodes(string $baseUrl, #[\SensitiveParameter] string $token, string $userId, string $seriesId): Result
    {
        $result = $this->getJson($baseUrl, $token, '/Shows/' . rawurlencode($seriesId) . '/Episodes?' . http_build_query([
            ...($userId === '' ? [] : ['UserId' => $userId]),
            'Fields'         => 'ProviderIds,Path,MediaSources,PremiereDate',
            'EnableImages'   => 'false',
            'EnableUserData' => 'false',
        ]), classifyNotFound: true);
        if ($result->isFailure()) {
            return $result;
        }
        $episodes = [];
        foreach (Cast::toList($result->getValue()['Items'] ?? null) as $episode) {
            $series = is_array($episode) ? JellyfinFamilyItemMapper::remoteId($episode['SeriesId'] ?? null) : null;
            if (is_array($episode) && ($series === null || $series === $seriesId)) {
                $episodes[] = $episode;
            }
        }

        return Result::successWithArray($episodes, '', LogLevel::Debug);
    }

    /**
     * Asks the server to fetch an item's metadata again, its seasons and episodes included, and to
     * fill in what is missing without replacing what it holds, because a replace of everything
     * empties a field whose provider fails. Both servers answer 204 and refresh in the background.
     *
     * @return Result<null>
     */
    public function refreshItem(string $baseUrl, #[\SensitiveParameter] string $token, string $itemId): Result
    {
        if (trim($token) === '') {
            return Result::invalidArgumentFailure('Missing API key.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        $url = rtrim($baseUrl, '/') . '/Items/' . rawurlencode($itemId) . '/Refresh?' . http_build_query([
            'Recursive'           => 'true',
            'MetadataRefreshMode' => 'FullRefresh',
            'ImageRefreshMode'    => 'Default',
            'ReplaceAllMetadata'  => 'false',
            'ReplaceAllImages'    => 'false',
        ]);
        try {
            $response = $this->httpClient->request('POST', $url, ['Accept: application/json', ...JellyfinFamilyAuth::headers($token)], null, [
                'connect_timeout' => SettingsRegistry::JELLYFIN_FAMILY_API_CONNECT_TIMEOUT_SECONDS,
                'timeout'         => SettingsRegistry::JELLYFIN_FAMILY_API_FETCH_TIMEOUT_SECONDS,
                'follow_location' => true,
                'log_failure'     => false,
            ]);
        } catch (Throwable $e) {
            return Result::runtimeFailure('Refresh request failed: ' . UrlRedactor::redactHttpMessage($e->getMessage(), $url, JellyfinFamilyAuth::headers($token)), LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return $this->notTaken($response, 'POST', $url, $token)
            ?? Result::success('Refresh asked for.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The name of every tag the server's movies, series, and music albums carry, read in one
     * request. A tag that only albums carry is left out of an answer that names only movies and
     * series, so the albums are named too, as measured on the lab on 2026-12-13, where Album Night
     * on 141 albums was missing from both servers' answers until MusicAlbum was added.
     *
     * Jellyfin answers the names in the `Tags` list of `/Items/Filters`, and Emby, which has no
     * such route, answers `{Name, Id}` objects at `/Tags`. Both read with the user that
     * {@see getAdministratorUserId()} gives. Measured on 2026-12-08 on Jellyfin 10.11.11 with
     * 2,282 tags in 0.06 s, and on Emby 4.9.5.0 in 0.01 s. Neither route answers which titles
     * carry a tag, which the library walk reads from each title's own `Tags` or `TagItems`.
     *
     * @return Result<list<string>>
     */
    public function getTagNames(string $baseUrl, #[\SensitiveParameter] string $token, bool $emby, string $userId): Result
    {
        $query = http_build_query(['Recursive' => 'true', 'IncludeItemTypes' => 'Movie,Series,MusicAlbum', 'UserId' => $userId]);
        $result = $this->getJson($baseUrl, $token, ($emby ? '/Tags?' : '/Items/Filters?') . $query);
        if ($result->isFailure()) {
            return $result;
        }
        $names = $emby
            ? array_map(static fn(mixed $tag): mixed => Cast::toStringKeyedArray($tag)['Name'] ?? null, Cast::toList($result->getValue()['Items'] ?? null))
            : Cast::toList($result->getValue()['Tags'] ?? null);

        return Result::successWithArray(
            Cast::toUniqueTrimmedNonEmptyStringList($names),
            'Tag names read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Changes the tags of one item, and answers the tags the server holds for it afterwards.
     *
     * The server saves an item through `POST /Items/{id}`, which replaces the whole item with the
     * body, so a field the body leaves out is emptied. So the item is read whole first, from
     * `/Items/{id}?userId=` on Jellyfin and from the user's `/Users/{user}/Items/{id}` on Emby,
     * whose plain `/Items/{id}` answers 404, only its tags are changed, Jellyfin's `Tags` list or
     * Emby's `TagItems`, and all of it is posted back as it was read. The JSON is decoded to
     * objects, so an empty object such as `ImageBlurHashes` goes back as an object and not as a
     * list. The item is then read again, and its tags as the server then holds them are the
     * answer. `$tag` is added, or with `$add` false removed, matched without letter case, because
     * both servers find a title by a tag without it. An item whose tags would not change is not
     * written, and its tags as read are the answer.
     *
     * Measured on 2026-12-08 on Jellyfin 10.11.11 and Emby 4.9.5.0: the write answers 204, every
     * other field reads back as it was, the item's `DateLastSaved` moves, so the next filtered walk
     * reads it, and neither server starts a refresh of the item.
     *
     * @return Result<list<string>>
     */
    public function updateItemTags(string $baseUrl, #[\SensitiveParameter] string $token, bool $emby, string $userId, string $itemId, string $tag, bool $add): Result
    {
        $path = $emby
            ? '/Users/' . rawurlencode($userId) . '/Items/' . rawurlencode($itemId)
            : '/Items/' . rawurlencode($itemId) . '?' . http_build_query(['userId' => $userId]);
        $read = $this->readItemObject($baseUrl, $token, $path);
        if ($read->isFailure()) {
            return $read;
        }
        $item = $read->getValue();
        $before = self::itemTagNames($item, $emby);
        $others = array_values(array_filter($before, static fn(string $name): bool => mb_strtolower($name) !== mb_strtolower($tag)));
        $after = $add ? (count($others) === count($before) ? [...$before, $tag] : $before) : $others;
        if ($after === $before) {
            return Result::successWithArray($before, 'The item carries those tags already.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        if ($emby) {
            $kept = [];
            foreach (Cast::toList($item->TagItems ?? null) as $tagItem) {
                if ($tagItem instanceof \stdClass) {
                    $kept[Cast::toString($tagItem->Name ?? '')] = $tagItem;
                }
            }
            $item->TagItems = array_map(static fn(string $name): \stdClass => $kept[$name] ?? (object) ['Name' => $name], $after);
        } else {
            $item->Tags = $after;
        }

        $url = rtrim($baseUrl, '/') . '/Items/' . rawurlencode($itemId);
        $body = Json::encodeValue($item, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        if ($body === null) {
            return Result::invalidJsonFailure('The item ' . $itemId . ' could not be encoded to send back.')->withCategory(LogCategory::forClass(self::class));
        }
        try {
            $response = $this->httpClient->request('POST', $url, [
                'Accept: application/json',
                ...JellyfinFamilyAuth::headers($token),
            ], $body, [
                'connect_timeout' => SettingsRegistry::JELLYFIN_FAMILY_API_CONNECT_TIMEOUT_SECONDS,
                'timeout'         => SettingsRegistry::JELLYFIN_FAMILY_API_FETCH_TIMEOUT_SECONDS,
                'follow_location' => false,
                'log_failure'     => false,
            ]);
        } catch (Throwable $e) {
            return Result::runtimeFailure(
                'The item update failed: ' . UrlRedactor::redactHttpMessage($e->getMessage(), $url, JellyfinFamilyAuth::headers($token)),
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }
        $refused = $this->notTaken($response, 'POST', $url, $token);
        if ($refused !== null) {
            return $refused;
        }

        $again = $this->readItemObject($baseUrl, $token, $path);
        if ($again->isFailure()) {
            return $again;
        }

        return Result::successWithArray(self::itemTagNames($again->getValue(), $emby), 'Item tags written.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Each item's `People`, by item ID, for the movies and series `$ids` names.
     *
     * The field is asked for alone, because it is what makes it cost: on Jellyfin 10.11.11, 50
     * movies by ID took 0.38 s with `People` and 0.01 s without, and a page of 500 movies 4.1 s
     * against 0.5 s. So the walk asks for no `People` and this reads them for the titles that need them.
     *
     * @param list<string> $ids
     * @return Result<array<string, array<array-key, mixed>>>
     */
    public function getPeopleByIds(string $baseUrl, #[\SensitiveParameter] string $token, array $ids, ?string $userId): Result
    {
        $items = $this->requestItemsByIds($baseUrl, $token, $ids, 'People', $userId);
        if ($items->isFailure()) {
            return $items;
        }
        $byId = [];
        foreach ($items->getValue() as $item) {
            $id = trim(Cast::toString($item['Id'] ?? ''));
            if ($id !== '') {
                $byId[$id] = $item;
            }
        }

        return Result::successWithArray($byId, self::readWithPeopleLine(count($byId), count($ids)), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * One item read whole and decoded to objects, so it can be posted back as it was read.
     *
     * @return Result<\stdClass>
     */
    private function readItemObject(string $baseUrl, #[\SensitiveParameter] string $token, string $path): Result
    {
        $url = rtrim($baseUrl, '/') . $path;
        try {
            $response = $this->httpClient->get($url, ['Accept: application/json', ...JellyfinFamilyAuth::headers($token)], [
                'connect_timeout' => SettingsRegistry::JELLYFIN_FAMILY_API_CONNECT_TIMEOUT_SECONDS,
                'timeout'         => SettingsRegistry::JELLYFIN_FAMILY_API_FETCH_TIMEOUT_SECONDS,
                'follow_location' => false,
                'log_failure'     => false,
            ]);
            $refused = $this->notTaken($response, 'GET', $url, $token);
            if ($refused !== null) {
                return $refused;
            }
            $item = json_decode($response['body'], false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            return Result::invalidJsonFailure('Invalid JSON from ' . UrlRedactor::redact($url) . ': ' . $e->getMessage())->withCategory(LogCategory::forClass(self::class));
        } catch (Throwable $e) {
            return Result::runtimeFailure('The item read failed: ' . UrlRedactor::redactHttpMessage($e->getMessage(), $url, JellyfinFamilyAuth::headers($token)), LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }
        if (!$item instanceof \stdClass || trim(Cast::toString($item->Id ?? '')) === '') {
            return Result::runtimeFailure('The server answered no item at ' . UrlRedactor::redact($url) . '.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithObject($item, 'Item read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The tag names an item read whole carries: Jellyfin's `Tags` strings, or the names of Emby's `TagItems`.
     *
     * @return list<string>
     */
    private static function itemTagNames(\stdClass $item, bool $emby): array
    {
        $tags = $emby
            ? array_map(static fn(mixed $tag): mixed => $tag instanceof \stdClass ? ($tag->Name ?? null) : null, Cast::toList($item->TagItems ?? null))
            : Cast::toList($item->Tags ?? null);

        return Cast::toUniqueTrimmedNonEmptyStringList($tags);
    }

    /**
     * Writes what a user has watched of one item. Jellyfin moved the route in 10.9, and Emby keeps
     * the one both had. A date or a rating of null leaves what is there.
     *
     * @param array<string, mixed> $data
     * @return Result<null>
     */
    public function updateUserData(string $baseUrl, #[\SensitiveParameter] string $token, bool $emby, string $userId, string $itemId, array $data): Result
    {
        return $this->sendUserData($baseUrl, $token, 'POST', $emby
            ? '/Users/' . rawurlencode($userId) . '/Items/' . rawurlencode($itemId) . '/UserData'
            : '/UserItems/' . rawurlencode($itemId) . '/UserData?userId=' . rawurlencode($userId), $data);
    }

    /**
     * Takes away a user's mark, count, date, and position of one item. The rating stays.
     *
     * @return Result<null>
     */
    public function clearPlayed(string $baseUrl, #[\SensitiveParameter] string $token, bool $emby, string $userId, string $itemId): Result
    {
        return $this->sendUserData($baseUrl, $token, 'DELETE', $emby
            ? '/Users/' . rawurlencode($userId) . '/PlayedItems/' . rawurlencode($itemId)
            : '/UserPlayedItems/' . rawurlencode($itemId) . '?userId=' . rawurlencode($userId));
    }

    /**
     * Takes away a user's rating of one item.
     *
     * @return Result<null>
     */
    public function clearRating(string $baseUrl, #[\SensitiveParameter] string $token, bool $emby, string $userId, string $itemId): Result
    {
        return $this->sendUserData($baseUrl, $token, 'DELETE', $emby
            ? '/Users/' . rawurlencode($userId) . '/Items/' . rawurlencode($itemId) . '/Rating'
            : '/UserItems/' . rawurlencode($itemId) . '/Rating?userId=' . rawurlencode($userId));
    }

    /**
     * @param array<string, mixed>|null $data
     * @return Result<null>
     */
    private function sendUserData(string $baseUrl, #[\SensitiveParameter] string $token, string $method, string $path, ?array $data = null): Result
    {
        if (trim($token) === '') {
            return Result::invalidArgumentFailure('Missing API key.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        $url = rtrim($baseUrl, '/') . $path;

        try {
            $response = $this->httpClient->request($method, $url, [
                'Accept: application/json',
                ...JellyfinFamilyAuth::headers($token),
            ], $data, [
                'connect_timeout' => SettingsRegistry::JELLYFIN_FAMILY_API_CONNECT_TIMEOUT_SECONDS,
                'timeout'         => SettingsRegistry::JELLYFIN_FAMILY_API_FETCH_TIMEOUT_SECONDS,
                'follow_location' => true,
                'log_failure'     => false,
            ]);
            $refused = $this->notTaken($response, $method, $url, $token);
            if ($refused !== null) {
                return $refused;
            }

            return Result::success('Watch state written.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        } catch (Throwable $e) {
            return Result::runtimeFailure(
                'Watch state request failed: ' . UrlRedactor::redactHttpMessage($e->getMessage(), $url, JellyfinFamilyAuth::headers($token)),
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }
    }

    /**
     * Fetches a path and returns the decoded JSON body.
     *
     * Jellyfin answers a bare array for `/Library/VirtualFolders` and an object for
     * `/Items`, so this returns whichever the endpoint produced; callers pick out what
     * they need.
     *
     * @return Result<array<array-key, mixed>>
     */
    private function getJson(
        string $baseUrl,
        #[\SensitiveParameter]
        string $token,
        string $path,
        int $connectTimeout = SettingsRegistry::JELLYFIN_FAMILY_API_CONNECT_TIMEOUT_SECONDS,
        int $fetchTimeout = SettingsRegistry::JELLYFIN_FAMILY_API_FETCH_TIMEOUT_SECONDS,
        bool $classifyNotFound = false,
        bool $refusalIsFinal = false,
    ): Result {
        $result = $this->getJsonWithHeaders($baseUrl, $token, $path, $connectTimeout, $fetchTimeout, $classifyNotFound, $refusalIsFinal);
        if ($result->isFailure()) {
            return $result;
        }

        /** @var Result<array<array-key, mixed>> */
        return Result::successWithArray($result->getValue()['data']);
    }

    /**
     * {@see getJson()} plus the response headers, lowercased by name, and the size of the body.
     *
     * Separate from `getJson()` rather than replacing it, because one caller,
     * {@see probeLibraryTotal()}, needs one specific header, the server's `Date`. Widening
     * every call's return shape for that would make the headers look like something callers
     * routinely read.
     *
     * `$refusalIsFinal` makes a request the server refused, as
     * {@see ConnectionFailure::refusesTheRequest()} reads it, an invalid argument failure, which
     * tells the walk not to ask for that page of a listing again. Every other request keeps the
     * runtime failure its callers read.
     *
     * @return Result<array{data: array<array-key, mixed>, headers: array<string, string>, bytes: int}>
     */
    private function getJsonWithHeaders(
        string $baseUrl,
        #[\SensitiveParameter]
        string $token,
        string $path,
        int $connectTimeout = SettingsRegistry::JELLYFIN_FAMILY_API_CONNECT_TIMEOUT_SECONDS,
        int $fetchTimeout = SettingsRegistry::JELLYFIN_FAMILY_API_FETCH_TIMEOUT_SECONDS,
        bool $classifyNotFound = false,
        bool $refusalIsFinal = false,
    ): Result {
        if (trim($token) === '') {
            return Result::invalidArgumentFailure('Missing API key.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        $url = rtrim($baseUrl, '/') . $path;

        try {
            // A failed answer's Result is its one line, which names the server, its address, and
            // why, then the request and the transfer library's words, so the HTTP client logs none.
            $headers = ['Accept: application/json', ...JellyfinFamilyAuth::headers($token)];
            $response = $this->httpClient->get($url, $headers, [
                'connect_timeout' => $connectTimeout,
                'timeout'         => $fetchTimeout,
                'follow_location' => true,
                'log_failure'     => false,
            ]);
            $body = $response['body'];
            $status = $response['status'];

            if ($status === 404 && $classifyNotFound) {
                return Result::fileNotFoundFailure('HTTP 404 from ' . UrlRedactor::redact($url), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
            if ($body === '' || $status < 200 || $status >= 300) {
                $line = ConnectionFailure::lineFor($response, $this->label($url), 'GET', $url, $headers);
                $reason = ConnectionFailure::fromResponse($response) ?? ($body === '' ? ConnectionFailure::Unreadable : ConnectionFailure::ServiceError);
                return ($refusalIsFinal && ConnectionFailure::refusesTheRequest($response)
                    ? Result::invalidArgumentFailure($line, LogLevel::Warning, $reason)
                    : Result::runtimeFailure($line, LogLevel::Warning)->withFailureReason($reason))
                    ->withCategory(LogCategory::forClass(self::class));
            }

            /** @var mixed $decoded */
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($decoded)) {
                return Result::runtimeFailure(ConnectionFailure::Unreadable->requestLine($this->label(UrlRedactor::redact($url)), 'GET', UrlRedactor::redact($url), 'the answer was not a JSON array'), LogLevel::Warning)
                    ->withFailureReason(ConnectionFailure::Unreadable)
                    ->withCategory(LogCategory::forClass(self::class));
            }

            /** @var Result<array{data: array<array-key, mixed>, headers: array<string, string>, bytes: int}> */
            return Result::successWithArray([
                'data'    => $decoded,
                'headers' => $response['headers'] ?? [],
                'bytes'   => strlen($body),
            ]);
        } catch (JsonException $e) {
            return Result::invalidJsonFailure(ConnectionFailure::Unreadable->requestLine($this->label(UrlRedactor::redact($url)), 'GET', UrlRedactor::redact($url), $e->getMessage()))
                ->withFailureReason(ConnectionFailure::Unreadable)
                ->withCategory(LogCategory::forClass(self::class));
        } catch (Throwable $e) {
            $this->logger->error('Request failed for ' . UrlRedactor::redact($url) . ': ' . $e->getMessage(), LogCategory::forClass(self::class));
            return Result::runtimeFailure('Request failed: ' . $e->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
    }

    /**
     * The failure of a request the server did not take, worded as ConnectionFailure's one line
     * about a failed request and carrying its kind, or null when the server answered with success.
     * The HTTP client logs nothing about such a request, so this line is the only one.
     *
     * @param array{status: int, ok?: bool, body?: string, error?: string|null, errno?: int, connected?: bool} $response
     * @return Result<never>|null
     */
    private function notTaken(array $response, string $method, string $url, #[\SensitiveParameter] string $token): ?Result
    {
        if ($response['status'] >= 200 && $response['status'] < 300) {
            return null;
        }
        // The line redacts the address and the key, as ConnectionFailure::lineFor() does.
        $line = ConnectionFailure::lineFor($response, $this->label($url), $method, $url, JellyfinFamilyAuth::headers($token));

        return Result::runtimeFailure($line, LogLevel::Warning)
            ->withFailureReason(ConnectionFailure::fromResponse($response) ?? ConnectionFailure::Unreadable)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The failure of one page of a listing, which keeps a request the server refused, the one
     * invalid argument failure that carries the server's failure reason, an invalid argument
     * failure, so the walk does not ask for the page again. Every other failure, a missing
     * API key included, becomes a runtime failure, which the walk asks for once more.
     *
     * @param Result<mixed> $failed
     * @return Result<never>
     */
    private static function pageFailure(Result $failed): Result
    {
        return $failed->isInvalidArgumentFailure() && $failed->getFailureReason() !== null
            ? Result::invalidArgumentFailure($failed->getMessage(), LogLevel::Warning, $failed->getFailureReason())
            : Result::runtimeFailure($failed->getMessage(), LogLevel::Warning);
    }

    /** The name of the connection at the URL's address, which a failed request's line names. */
    private function label(string $url): string
    {
        return $this->names?->nameAt($url, self::LABEL) ?? self::LABEL;
    }

    /** The line that counts the items read with their people of those asked for. */
    private static function readWithPeopleLine(int $read, int $asked): string
    {
        return $read . ' of ' . CountFormatter::withNoun($asked, 'item', 'items') . ' read with ' . CountFormatter::noun($read, 'its', 'their') . ' people.';
    }
}

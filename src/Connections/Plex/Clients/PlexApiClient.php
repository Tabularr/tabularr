<?php

declare(strict_types=1);

namespace App\Connections\Plex\Clients;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionNameAt;
use App\Core\Http\HttpClient;
use App\Core\Http\HttpDate;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Net\UrlRedactor;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use JsonException;
use Throwable;

/**
 * Adapter boundary for the Plex Media Server HTTP API.
 *
 * Sends `X-Plex-Token` and `Accept: application/json` on every request and translates the
 * `MediaContainer`-wrapped JSON into plain arrays. Every cURL and JSON exception is caught
 * here and turned into a `Result::*Failure()`, so none crosses into the sync service.
 *
 * HTTP goes through the shared {@see HttpClient} transport, with the same per-worker
 * persistence rules as MercureTransport.
 */
// Not final: the sync depends on this adapter directly, and PlexSyncServiceTest substitutes
// a test double for it to exercise the partial-run sweep guard.
class PlexApiClient
{
    /**
     * The name a failed request's line gives a server at no connection's address. A read is handed
     * the server's address alone, so a line names the connection at that address, {@see label()},
     * and this only when there is none.
     */
    private const string LABEL = 'Plex';

    /** Plex's `tagType` for a label. */
    private const int LABEL_TAG_TYPE = 11;

    /** The parts of a page the locks need none of, which are two thirds of it. */
    private const string UNREAD_ELEMENTS = 'Role,Director,Writer,Producer,Image,Guid,Genre,Rating,Stream,UltraBlurColors,Chapter,Marker,Collection,Label';

    /** What a watch state request names the library its item is of. */
    private const string LIBRARY_IDENTIFIER = 'com.plexapp.plugins.library';

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly HttpClient      $httpClient,
        private readonly ?ConnectionNameAt $names = null,
    ) {}

    /**
     * GET /identity, returning the stable identifier Plex Web uses to select this server.
     *
     * @return Result<string>
     */
    public function getIdentity(string $baseUrl, #[\SensitiveParameter] string $token): Result
    {
        $result = $this->getContainer($baseUrl, $token, '/identity');
        if ($result->isFailure()) {
            return $result;
        }

        $machineIdentifier = trim(Cast::toString($result->getValue()['machineIdentifier'] ?? ''));
        if ($machineIdentifier === '') {
            return Result::runtimeFailure(
                'Missing machineIdentifier in Plex identity response.',
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithString(
            $machineIdentifier,
            'Plex identity loaded.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The server's own clock, from the `Date` header of `/identity`.
     *
     * @return Result<int> a Unix time
     */
    public function getServerTime(string $baseUrl, #[\SensitiveParameter] string $token): Result
    {
        if (trim($token) === '') {
            return Result::invalidArgumentFailure('Missing Plex token.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        $url = rtrim($baseUrl, '/') . '/identity';
        try {
            // A failed answer's Result is its one line, so the HTTP client writes none of its own.
            $response = $this->httpClient->get($url, ['Accept: application/json', 'X-Plex-Token: ' . $token], [
                'connect_timeout' => SettingsRegistry::PLEX_API_CONNECT_TIMEOUT_SECONDS,
                'timeout'         => SettingsRegistry::PLEX_API_FETCH_TIMEOUT_SECONDS,
                'follow_location' => true,
                'log_failure'     => false,
            ]);
            $time = HttpDate::toUnixTime($response['headers']['date'] ?? null);
            if ($response['status'] < 200 || $response['status'] >= 300) {
                return ConnectionFailure::resultFor($response, $this->label($url), 'GET', $url, ['X-Plex-Token: ' . $token], LogCategory::forClass(self::class), 'token')
                    ?? Result::runtimeFailure('Plex did not say its time. HTTP ' . $response['status'] . ' from ' . UrlRedactor::redact($url), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
            }

            return $time !== null
                ? Result::successWithInt($time, '', LogLevel::Debug)
                : Result::runtimeFailure('Plex did not say its time. HTTP ' . $response['status'] . ' from ' . UrlRedactor::redact($url), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        } catch (Throwable $e) {
            return Result::runtimeFailure(
                'Request failed: ' . UrlRedactor::redactHttpMessage($e->getMessage(), $url, ['X-Plex-Token: ' . $token]),
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }
    }

    /**
     * GET /status/sessions, returning the server path of every part a session plays or holds
     * paused. A paused session stays listed until its client stops.
     *
     * The read waits the playback check's short timeouts, and a failure logs at debug,
     * because the check counts a silent server as playing nothing and reports the outage once.
     *
     * @return Result<list<string>>
     */
    public function getPlayingFiles(string $baseUrl, #[\SensitiveParameter] string $token): Result
    {
        $result = $this->getContainer(
            $baseUrl,
            $token,
            '/status/sessions',
            SettingsRegistry::FILE_USE_PLAYBACK_CONNECT_TIMEOUT_SECONDS,
            SettingsRegistry::FILE_USE_PLAYBACK_FETCH_TIMEOUT_SECONDS,
        );
        if ($result->isFailure()) {
            return $result->withLogLevel(LogLevel::Debug);
        }

        $files = [];
        foreach ($this->extractList($result->getValue(), 'Metadata') as $session) {
            foreach ($this->extractList($session, 'Media') as $media) {
                foreach ($this->extractList($media, 'Part') as $part) {
                    $file = trim(Cast::toString($part['file'] ?? ''));
                    if ($file !== '') {
                        $files[] = $file;
                    }
                }
            }
        }

        return Result::successWithArray($files, 'Plex sessions loaded.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Reads Plex filesystem monitoring preferences.
     * @return Result<\App\Connections\Registry\FolderWatchStatus>
     */
    public function getFolderWatchStatus(string $baseUrl, #[\SensitiveParameter] string $token): Result
    {
        $prefs = $this->getContainer($baseUrl, $token, '/:/prefs');
        if ($prefs->isFailure()) {
            return $prefs;
        }
        return Result::successWithObject(\App\Connections\Plex\Support\PlexFolderWatch::fromSettings($prefs->getValue()['Setting'] ?? []));
    }

    /** @return Result<list<array<array-key, mixed>>> */
    public function getSections(string $baseUrl, #[\SensitiveParameter] string $token): Result
    {
        $result = $this->getContainer($baseUrl, $token, '/library/sections');
        if ($result->isFailure()) {
            return $result;
        }
        return Result::successWithArray($this->extractList($result->getValue(), 'Directory'));
    }

    /**
     * The id of the order the section's shows follow when they set none, `tmdbAiring` or `aired`,
     * or '' for a section that has no such setting.
     *
     * @return Result<string>
     */
    public function getSectionEpisodeOrder(string $baseUrl, #[\SensitiveParameter] string $token, string $sectionKey): Result
    {
        $prefs = $this->getContainer($baseUrl, $token, '/library/sections/' . rawurlencode($sectionKey) . '/prefs');
        if ($prefs->isFailure()) {
            return $prefs;
        }
        $setting = array_find($this->extractList($prefs->getValue(), 'Setting'), static fn(array $one): bool => ($one['id'] ?? null) === 'showOrdering');

        return Result::successWithString(Cast::toString($setting['value'] ?? ''), '', LogLevel::Debug);
    }

    /**
     * Ask Plex to scan one server-side folder inside one section, the plain scan that reads only
     * that folder. Plex never takes `force=1` from Tabularr: with a path it refreshes the metadata
     * of every item in the whole section, 230 shows for one folder on Plex 1.43.6.11212
     * (2026-12-16). `$serverPath` is a folder, because Plex takes the path of a file as a folder,
     * answers that it is not one, and adds nothing.
     *
     * @return Result<null>
     */
    public function refreshSectionPath(
        string $baseUrl,
        #[\SensitiveParameter]
        string $token,
        string $sectionKey,
        string $serverPath,
    ): Result {
        return $this->requestRefresh($baseUrl, $token, $sectionKey, '?' . http_build_query(['path' => $serverPath]));
    }

    /**
     * Ask Plex to scan every folder of one section. It is the plain scan, so an item whose files
     * did not change is not refreshed.
     *
     * @return Result<null>
     */
    public function refreshSection(
        string $baseUrl,
        #[\SensitiveParameter]
        string $token,
        string $sectionKey,
    ): Result {
        return $this->requestRefresh($baseUrl, $token, $sectionKey, '');
    }

    /**
     * A successful refresh has an empty body, so this checks the transport and the status
     * rather than routing through getContainer().
     *
     * @return Result<null>
     */
    private function requestRefresh(
        string $baseUrl,
        #[\SensitiveParameter]
        string $token,
        string $sectionKey,
        string $query,
    ): Result {
        if (trim($token) === '') {
            return Result::invalidArgumentFailure('Missing Plex token.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        $url = rtrim($baseUrl, '/') . '/library/sections/' . rawurlencode($sectionKey) . '/refresh' . $query;

        try {
            $response = $this->httpClient->get($url, [
                'Accept: application/json',
                'X-Plex-Token: ' . $token,
            ], [
                'connect_timeout' => SettingsRegistry::MEDIA_SERVER_NOTIFY_HTTP_TIMEOUT_SECONDS,
                'timeout' => SettingsRegistry::MEDIA_SERVER_NOTIFY_HTTP_TIMEOUT_SECONDS,
                'follow_location' => true,
                'log_failure' => false,
            ]);
            $refused = $this->notTaken($response, 'GET', $url, $token);
            if ($refused !== null) {
                return $refused;
            }

            return Result::success('Plex scan requested.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        } catch (Throwable $e) {
            return Result::runtimeFailure(
                'Plex scan request failed for ' . UrlRedactor::redact($url) . ': ' . $e->getMessage(),
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }
    }

    /**
     * GET /library/sections/{key}/all?type={type}&includeGuids=1 with pagination.
     *
     * This route serves a summary item and no query parameter widens it. Measured against
     * Plex 1.43.3: `checkFiles=1` leaves `Part.exists` and `Part.accessible` absent, and
     * `includeMarkers=1` leaves `Marker[]` absent, on every item, so neither is sent here
     * and neither costs server-side work. `Rating[]`, `Label[]` and `Collection[]` are
     * likewise never present, with 0 of 100 sampled items carrying any of them. Those come
     * from {@see getMetadataBatch()}.
     *
     * `includeCollections=1` is not sent either. On the target server it added
     * `type=collection` hub items to the listing, which surface as inert
     * `mediaserver_titles` rows, without providing the per-item `Collection[]` tags.
     *
     * @return Result<array{items: list<array<array-key, mixed>>, total: int|null, offset?: int}>
     */
    public function getSectionItems(string $baseUrl, #[\SensitiveParameter] string $token, string $sectionKey, int $type, int $start, int $size): Result
    {
        $path = sprintf(
            '/library/sections/%s/all?type=%d&includeGuids=1&X-Plex-Container-Start=%d&X-Plex-Container-Size=%d',
            rawurlencode($sectionKey),
            $type,
            max(0, $start),
            max(1, $size),
        );
        $result = $this->getContainer($baseUrl, $token, $path, refusalIsFinal: true);
        if ($result->isFailure()) {
            return self::pageFailure($result);
        }
        return Result::successWithArray($this->page($result->getValue()));
    }

    /**
     * GET /library/sections/{key}/all?type={type}&updatedAt>>={since}, the section's items of
     * one type that Plex updated after `$since`, with their file paths, with pagination.
     *
     * `updatedAt>>=` is strictly after the moment. An item Plex has matched carries an
     * `updatedAt` from when Plex added it or last changed it, but an item Plex has not matched
     * has none, so this never lists it, and {@see getSectionItemsAddedSince()} does. Both were
     * measured against Plex 1.43.3 in the lab, a matched item on 2026-11-21 and a new file that a
     * Plex with no way to its metadata service left unmatched on 2026-11-29. The total is
     * reported only when a container start is sent, which this always sends.
     *
     * @return Result<array{items: list<array<array-key, mixed>>, total: int|null, offset?: int}>
     */
    public function getSectionItemsUpdatedSince(string $baseUrl, #[\SensitiveParameter] string $token, string $sectionKey, int $type, int $since, int $start, int $size): Result
    {
        return $this->getSectionItemsSince($baseUrl, $token, $sectionKey, $type, 'updatedAt', $since, $start, $size);
    }

    /**
     * GET /library/sections/{key}/all?type={type}&addedAt>>={since}, the section's items of one
     * type that Plex added after `$since`, with their file paths, with pagination, which lists a
     * new item Plex has not matched and so gave no `updatedAt`.
     *
     * @return Result<array{items: list<array<array-key, mixed>>, total: int|null, offset?: int}>
     */
    public function getSectionItemsAddedSince(string $baseUrl, #[\SensitiveParameter] string $token, string $sectionKey, int $type, int $since, int $start, int $size): Result
    {
        return $this->getSectionItemsSince($baseUrl, $token, $sectionKey, $type, 'addedAt', $since, $start, $size);
    }

    /**
     * The section's items of one type whose `$field` is after `$since`, one page of them.
     *
     * @param 'addedAt'|'updatedAt' $field
     * @return Result<array{items: list<array<array-key, mixed>>, total: int|null, offset?: int}>
     */
    private function getSectionItemsSince(string $baseUrl, #[\SensitiveParameter] string $token, string $sectionKey, int $type, string $field, int $since, int $start, int $size): Result
    {
        $path = sprintf(
            '/library/sections/%s/all?type=%d&%s%%3E%%3E=%d&X-Plex-Container-Start=%d&X-Plex-Container-Size=%d',
            rawurlencode($sectionKey),
            $type,
            $field,
            $since,
            max(0, $start),
            max(1, $size),
        );
        $result = $this->getContainer($baseUrl, $token, $path, refusalIsFinal: true);
        if ($result->isFailure()) {
            return self::pageFailure($result);
        }
        return Result::successWithArray($this->page($result->getValue()));
    }

    /**
     * The section's items of one type where a field of the token's own account is set, which are
     * those it holds something about. `>>=` is strictly more, so `>>=0` leaves out an empty one.
     * Measured against Plex 1.43.3.
     *
     * @param string $field one of `lastViewedAt`, `userRating`, `viewCount`, and `viewOffset`
     * @return Result<array{items: list<array<array-key, mixed>>, total: int|null, offset?: int, section: string}>
     */
    public function getMarkedItems(string $baseUrl, #[\SensitiveParameter] string $token, string $sectionKey, int $type, string $field, int $start, int $size): Result
    {
        $result = $this->getContainer($baseUrl, $token, sprintf(
            '/library/sections/%s/all?type=%d&%s%%3E%%3E=0&X-Plex-Container-Start=%d&X-Plex-Container-Size=%d',
            rawurlencode($sectionKey),
            $type,
            rawurlencode($field),
            max(0, $start),
            max(1, $size),
        ));
        if ($result->isFailure()) {
            return Result::runtimeFailure($result->getMessage(), LogLevel::Warning);
        }
        return Result::successWithArray($this->page($result->getValue()) + ['section' => $sectionKey]);
    }

    /**
     * The sections of every item with a GUID that the token's account sees, over the whole server.
     *
     * @return Result<list<string>>
     */
    public function getSectionsOfGuid(string $baseUrl, #[\SensitiveParameter] string $token, string $guid): Result
    {
        $result = $this->getContainer($baseUrl, $token, '/library/all?' . http_build_query(['guid' => $guid]));
        if ($result->isFailure()) {
            return $result;
        }

        return Result::successWithArray(array_values(array_unique(array_map(
            static fn(array $item): string => Cast::toString($item['librarySectionID'] ?? ''),
            $this->extractList($result->getValue(), 'Metadata'),
        ))), '', LogLevel::Debug);
    }

    /**
     * The tracks of one music section whose file path contains `$folder`, as
     * `GET /library/sections/{key}/all?type=10&file=…`, with pagination. Plex matches the path
     * as a substring and without regard to case, so a folder given with its closing separator
     * lists the tracks under it, whatever artist Plex files them under. Plex answers a filter it
     * does not know by leaving it out, which lists every track of the section, so the caller
     * checks the paths it gets. Measured against Plex 1.43.5.
     *
     * @return Result<array{items: list<array<array-key, mixed>>, total: int|null, offset?: int}>
     */
    public function getSectionTracksUnderFolder(string $baseUrl, #[\SensitiveParameter] string $token, string $sectionKey, string $folder, int $start, int $size): Result
    {
        $path = sprintf(
            '/library/sections/%s/all?type=10&file=%s&includeGuids=1&X-Plex-Container-Start=%d&X-Plex-Container-Size=%d',
            rawurlencode($sectionKey),
            rawurlencode($folder),
            max(0, $start),
            max(1, $size),
        );
        $result = $this->getContainer($baseUrl, $token, $path, refusalIsFinal: true);
        if ($result->isFailure()) {
            return self::pageFailure($result);
        }

        return Result::successWithArray($this->page($result->getValue()));
    }

    /**
     * The tracks of the albums with the rating keys `$albumKeys` in one music section, as
     * `GET /library/sections/{key}/all?type=10&album.id=a,b,…`, with pagination. Plex 1.43.6
     * answered 40 albums' 468 tracks exactly in one request of 35 to 47 ms, where walking the
     * section reads every track. Plex answers a filter it does not know by leaving it out, which
     * lists every track of the section, and answers `parent.id` with no track at all, so the
     * caller checks that the answer holds only and all of the albums it asked for.
     *
     * @param list<string> $albumKeys
     * @return Result<array{items: list<array<array-key, mixed>>, total: int|null, offset?: int}>
     */
    public function getSectionTracksOfAlbums(string $baseUrl, #[\SensitiveParameter] string $token, string $sectionKey, array $albumKeys, int $start, int $size): Result
    {
        $path = sprintf(
            '/library/sections/%s/all?type=10&album.id=%s&includeGuids=1&X-Plex-Container-Start=%d&X-Plex-Container-Size=%d',
            rawurlencode($sectionKey),
            implode(',', array_map(rawurlencode(...), $albumKeys)),
            max(0, $start),
            max(1, $size),
        );
        $result = $this->getContainer($baseUrl, $token, $path, refusalIsFinal: true);
        if ($result->isFailure()) {
            return self::pageFailure($result);
        }

        return Result::successWithArray($this->page($result->getValue()));
    }

    /**
     * Searches one section by title. The caller proves each candidate by its folder path.
     * @return Result<list<array<array-key, mixed>>>
     */
    public function findTitlesByTitle(string $baseUrl, #[\SensitiveParameter] string $token, string $sectionKey, int $type, string $title): Result
    {
        $query = http_build_query([
            'type' => $type,
            'title' => $title,
            'X-Plex-Container-Start' => 0,
            'X-Plex-Container-Size' => SettingsRegistry::MEDIASERVER_TITLE_SEARCH_LIMIT,
        ]);
        $result = $this->getContainer($baseUrl, $token, '/library/sections/' . rawurlencode($sectionKey) . '/all?' . $query);
        if ($result->isFailure()) {
            return $result;
        }
        return Result::successWithArray($this->extractList($result->getValue(), 'Metadata'));
    }

    /**
     * Returns a rating key's full item, or null when Plex no longer holds it. With
     * `$includePreferences` a show carries its own settings, its episode order among them.
     * A 404 requires a valid Plex identity at the same base URL.
     * @return Result<array<array-key, mixed>|null>
     */
    public function getMetadata(string $baseUrl, #[\SensitiveParameter] string $token, int $ratingKey, bool $includeMarkers = false, bool $includePreferences = false): Result
    {
        $path = '/library/metadata/' . $ratingKey . '?includeGuids=1'
            . ($includeMarkers ? '&includeMarkers=1' : '')
            . ($includePreferences ? '&includePreferences=1' : '');
        $result = $this->getContainer($baseUrl, $token, $path, classifyNotFound: true);
        if ($result->isFailure()) {
            if (!$result->isFileNotFoundFailure()) {
                return $result;
            }
            $identity = $this->getIdentity($baseUrl, $token);
            if ($identity->isFailure()) {
                return $identity->withCause($result);
            }

            return Result::success('item not found for ratingKey ' . $ratingKey, LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class))
                ->withCause($result->withCause($identity));
        }
        $items = $this->extractList($result->getValue(), 'Metadata');
        $item = $items[0] ?? null;
        if ($item === null) {
            /** @var Result<array<array-key, mixed>|null> */
            return Result::success('item not found for ratingKey ' . $ratingKey, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        /** @var Result<array<array-key, mixed>|null> */
        return Result::successWithArray($item);
    }

    /**
     * GET /library/metadata/{k1,k2,…}, returning full metadata for many items in one
     * request as a map from ratingKey to item. Plex accepts a comma-separated rating-key
     * list on the metadata route and answers with one `Metadata` entry per key.
     *
     * This is the only way to obtain the `Producer[]` array and the complete cast, because
     * the paged section listing omits `Producer` and trims `Role`. The section walk's people
     * pass therefore batch-fetches full metadata for its matched titles here, and the
     * targeted path reads full metadata per title through {@see getMetadata()}; see
     * docs/MEDIA_SERVERS.md "How the app reads a server".
     *
     * The same asymmetry holds for four more child arrays the listing omits: `Rating[]` for
     * imdb, tmdb and rottentomatoes, `Label[]` and `Collection[]` with their numeric tag
     * ids, and `Marker[]` for intro and credits. It also holds for the `Part.exists` and
     * `Part.accessible` disk-check flags. Measured against Plex 1.43.3: 0 of 100 listing
     * items carried Rating, Label or Collection, while all 50 keys of one batch did.
     * `$checkFiles` and `$includeMarkers` are honored here and ignored by the listing routes
     * {@see getSectionItems()} and {@see getAllLeaves()}, so the enrichment pass is the only
     * place those columns can be filled.
     *
     * Items are keyed by their own `ratingKey`, so the caller does not rely on response
     * order. A key Plex no longer knows is absent from the map. A batch Plex did not answer in
     * time fails with {@see ConnectionFailure::TimedOut} or {@see ConnectionFailure::Silent}.
     *
     * @param list<int> $ratingKeys
     * @return Result<array<int, array<array-key, mixed>>>
     */
    public function getMetadataBatch(
        string $baseUrl,
        #[\SensitiveParameter]
        string $token,
        array  $ratingKeys,
        bool   $checkFiles = false,
        bool   $includeMarkers = false,
        bool   $includePreferences = false,
        bool   $classifyNotFound = false,
    ): Result {
        $keys = array_values(array_unique(array_filter($ratingKeys, static fn(int $k): bool => $k > 0)));
        if ($keys === []) {
            return Result::successWithArray([]);
        }
        $path = '/library/metadata/' . implode(',', $keys) . '?includeGuids=1'
            . ($checkFiles ? '&checkFiles=1' : '')
            . ($includeMarkers ? '&includeMarkers=1' : '')
            . ($includePreferences ? '&includePreferences=1' : '');
        $result = $this->getContainer($baseUrl, $token, $path, classifyNotFound: $classifyNotFound);
        if ($result->isFailure()) {
            if ($result->isFileNotFoundFailure()) {
                return $result;
            }
            $reason = $result->getFailureReason();
            if ($reason !== null) {
                return Result::runtimeFailure($result->getMessage(), LogLevel::Warning)->withFailureReason($reason);
            }

            return Result::runtimeFailure($result->getMessage(), LogLevel::Warning);
        }
        $byKey = [];
        foreach ($this->extractList($result->getValue(), 'Metadata') as $item) {
            $ratingKey = Cast::toInt($item['ratingKey'] ?? 0);
            if ($ratingKey > 0) {
                $byKey[$ratingKey] = $item;
            }
        }
        return Result::successWithArray($byKey);
    }

    /**
     * GET /library/metadata/{ratingKey}/children, returning seasons, albums or tracks.
     *
     * @return Result<list<array<array-key, mixed>>>
     */
    public function getChildren(string $baseUrl, #[\SensitiveParameter] string $token, int $ratingKey): Result
    {
        $result = $this->getContainer($baseUrl, $token, '/library/metadata/' . $ratingKey . '/children');
        if ($result->isFailure()) {
            return $result;
        }
        return Result::successWithArray($this->extractList($result->getValue(), 'Metadata'));
    }

    /**
     * GET /library/metadata/{ratingKey}/allLeaves, returning every descendant leaf as flat
     * Metadata items, paginated. A show's episodes and an artist's tracks are leaves.
     *
     * The item shape matches a type=4 or type=10 section listing, carrying Media, Part,
     * index, parentRatingKey and grandparentRatingKey, so a targeted title fetch replaces
     * the section walk's member pass one for one.
     *
     * Being a listing route it has the summary shape of {@see getSectionItems()}, and
     * ignores `checkFiles=1` and `includeMarkers=1` for the same measured reason.
     *
     * @param bool $classifyNotFound Whether a 404 is a file not found failure.
     * @return Result<array{items: list<array<array-key, mixed>>, total: int|null, offset?: int, section: string}>
     */
    public function getAllLeaves(string $baseUrl, #[\SensitiveParameter] string $token, int $ratingKey, int $start, int $size, bool $classifyNotFound = false): Result
    {
        return $this->leavesPage($this->getContainer($baseUrl, $token, self::allLeavesPath($ratingKey, $start, $size), classifyNotFound: $classifyNotFound, refusalIsFinal: true));
    }

    /**
     * The first page of the episodes of several series, each as one account sees it, by the
     * caller's keys, with {@see SettingsRegistry::PLEX_WATCH_ACCOUNTS_AT_ONCE} requests in flight
     * at once. It is {@see getAllLeaves()} for a read of every account of a server, which one
     * after another takes a round trip for each of dozens of accounts. A 404 is a file not found
     * failure, as for an account that cannot see the series.
     *
     * @param array<int, array{token: string, ratingKey: int}> $asks
     * @return array<int, Result<array{items: list<array<array-key, mixed>>, total: int|null, offset?: int, section: string}>> Same keys as `$asks`.
     */
    public function getAllLeavesOfEach(string $baseUrl, #[\SensitiveParameter] array $asks, int $size): array
    {
        $requests = [];
        foreach (array_filter($asks, static fn(array $ask): bool => trim($ask['token']) !== '') as $key => $ask) {
            $requests[$key] = ['url' => rtrim($baseUrl, '/') . self::allLeavesPath($ask['ratingKey'], 0, $size), 'headers' => self::headers($ask['token'])];
        }
        // Each failed answer's Result is its one line, so the HTTP client logs none of its own.
        $answers = $requests === [] ? [] : $this->httpClient->getEach($requests, [
            'connect_timeout' => SettingsRegistry::PLEX_API_CONNECT_TIMEOUT_SECONDS,
            'timeout'         => SettingsRegistry::PLEX_API_FETCH_TIMEOUT_SECONDS,
            'follow_location' => true,
            'log_failure'     => false,
        ], SettingsRegistry::PLEX_WATCH_ACCOUNTS_AT_ONCE);
        $pages = [];
        foreach ($asks as $key => $ask) {
            $pages[$key] = trim($ask['token']) === ''
                ? Result::invalidArgumentFailure('Missing Plex token.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class))
                : $this->leavesPage($this->containerOf($answers[$key] ?? ['status' => 0, 'body' => ''], $requests[$key]['url'] ?? '', $ask['token'], true, true));
        }

        return $pages;
    }

    private static function allLeavesPath(int $ratingKey, int $start, int $size): string
    {
        return sprintf('/library/metadata/%d/allLeaves?includeGuids=1&X-Plex-Container-Start=%d&X-Plex-Container-Size=%d', $ratingKey, max(0, $start), max(1, $size));
    }

    /**
     * The failure of one page of a listing, which keeps a request the server refused, the one
     * invalid argument failure that carries the server's failure reason, an invalid argument
     * failure, so the walk does not ask for the page again. Every other failure, a missing
     * token included, becomes a runtime failure, which the walk asks for once more.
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

    /**
     * @param Result<array<string, mixed>> $result
     * @return Result<array{items: list<array<array-key, mixed>>, total: int|null, offset?: int, section: string}>
     */
    private function leavesPage(Result $result): Result
    {
        if ($result->isFailure()) {
            return $result->isFileNotFoundFailure() ? $result : self::pageFailure($result);
        }
        $container = $result->getValue();
        return Result::successWithArray($this->page($container) + ['section' => Cast::toString($container['librarySectionID'] ?? '')]);
    }

    /**
     * GET /library/tags?type=11, every label the server holds, in one request.
     *
     * Plex keeps labels server-wide, so each section's label directory lists the same set.
     * Each entry carries `key`, the numeric label id a listing filters on, and `title`, the
     * label as a user reads it. A label no item carries any longer stays listed, so presence
     * here is not membership.
     *
     * @return Result<list<array{key: string, title: string}>>
     */
    public function getLabelCatalog(string $baseUrl, #[\SensitiveParameter] string $token): Result
    {
        $result = $this->getContainer($baseUrl, $token, '/library/tags?type=' . self::LABEL_TAG_TYPE);
        if ($result->isFailure()) {
            return $result;
        }

        $out = [];
        foreach ($this->extractList($result->getValue(), 'Directory') as $row) {
            $key = trim(Cast::toString($row['id'] ?? ''));
            $title = trim(Cast::toString($row['tag'] ?? ''));
            if ($key !== '' && $title !== '') {
                $out[] = ['key' => $key, 'title' => $title];
            }
        }

        return Result::successWithArray($out);
    }

    /**
     * The rating keys of the albums in one music section that carry any of the labels
     * `$labelKeys` names, as `GET /library/sections/{key}/all?type=9&label=a,b,…`, where Plex reads
     * the comma list as "any of". An album listing carries no `Label` array, so this is how a sync
     * learns which albums to read in full for their labels, measured on Plex 1.43.6 on 2026-12-13.
     * The keys go {@see SettingsRegistry::PLEX_LABEL_FILTER_KEYS_PER_REQUEST} to a request, which
     * keeps the address short whatever the size of the server's label catalog.
     *
     * @param list<string> $labelKeys
     * @return Result<list<int>>
     */
    public function getLabeledAlbumKeys(string $baseUrl, #[\SensitiveParameter] string $token, string $sectionKey, array $labelKeys): Result
    {
        $albums = [];
        foreach (array_chunk($labelKeys, SettingsRegistry::PLEX_LABEL_FILTER_KEYS_PER_REQUEST) as $chunk) {
            $path = sprintf(
                '/library/sections/%s/all?type=9&label=%s',
                rawurlencode($sectionKey),
                implode(',', array_map(rawurlencode(...), $chunk)),
            );
            $result = $this->getContainer($baseUrl, $token, $path);
            if ($result->isFailure()) {
                return Result::runtimeFailure($result->getMessage(), LogLevel::Warning);
            }
            foreach ($this->extractList($result->getValue(), 'Metadata') as $album) {
                $key = Cast::toInt($album['ratingKey'] ?? 0);
                if ($key > 0) {
                    $albums[$key] = $key;
                }
            }
        }

        return Result::successWithArray(array_values($albums));
    }

    /**
     * The rating keys of the items of type `$type` in one section that hold the label whose key is
     * `$labelKey`, as `GET /library/sections/{key}/all?type={type}&label={labelKey}`. It reads back a
     * label write, because the write answers no state: measured on Plex 1.43.6 on 2026-12-14, it is
     * exact for 1 to 1,186 items and costs about 0.13 ms an item listed. A label no item holds
     * answers an empty list.
     *
     * @return Result<list<string>>
     */
    public function getSectionKeysWithLabel(string $baseUrl, #[\SensitiveParameter] string $token, string $sectionKey, int $type, string $labelKey): Result
    {
        $path = sprintf('/library/sections/%s/all?type=%d&label=%s', rawurlencode($sectionKey), $type, rawurlencode($labelKey));
        $result = $this->getContainer($baseUrl, $token, $path);
        if ($result->isFailure()) {
            return Result::runtimeFailure($result->getMessage(), LogLevel::Warning);
        }
        $keys = [];
        foreach ($this->extractList($result->getValue(), 'Metadata') as $item) {
            $key = trim(Cast::toString($item['ratingKey'] ?? ''));
            if ($key !== '') {
                $keys[$key] = $key;
            }
        }

        return Result::successWithArray(array_values($keys));
    }

    /**
     * Adds or removes one label across items of a section, and locks the field.
     *
     * The route is the section batch editor rather than `/library/metadata/{ratingKey}`. The
     * per-item route replaces the whole label set with what the request lists, so adding one
     * label there deletes every other label on the item. This route applies a delta:
     * `label[0].tag.tag=` adds and `label[].tag.tag-=` removes, both idempotent.
     *
     * `type` and `sectionKey` must match the items. Plex answers 200 and changes nothing
     * when either is wrong.
     *
     * @param list<string> $ratingKeys
     * @return Result<null>
     */
    public function editSectionLabel(
        string $baseUrl,
        #[\SensitiveParameter]
        string $token,
        string $sectionKey,
        int $type,
        array $ratingKeys,
        string $label,
        bool $remove,
    ): Result {
        if (trim($token) === '') {
            return Result::invalidArgumentFailure('Missing Plex token.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        if ($ratingKeys === [] || trim($label) === '') {
            return Result::success('Nothing to label.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $query = [
            'type' => (string) $type,
            'id' => implode(',', $ratingKeys),
            $remove ? 'label[].tag.tag-' : 'label[0].tag.tag' => $label,
            'label.locked' => '1',
        ];
        $url = rtrim($baseUrl, '/') . '/library/sections/' . rawurlencode($sectionKey) . '/all?'
            . http_build_query($query);

        try {
            $response = $this->httpClient->request('PUT', $url, [
                'Accept: application/json',
                'X-Plex-Token: ' . $token,
            ], null, [
                'connect_timeout' => SettingsRegistry::PLEX_API_CONNECT_TIMEOUT_SECONDS,
                'timeout'         => SettingsRegistry::PLEX_API_FETCH_TIMEOUT_SECONDS,
                'follow_location' => true,
                'log_failure'     => false,
            ]);
            $refused = $this->notTaken($response, 'PUT', $url, $token);
            if ($refused !== null) {
                return $refused;
            }

            return Result::success(
                sprintf('%s label on %s.', $remove ? 'Removed' : 'Added', CountFormatter::withNoun(count($ratingKeys), 'item', 'items')),
                LogLevel::Debug,
            )->withCategory(LogCategory::forClass(self::class));
        } catch (Throwable $e) {
            return Result::runtimeFailure(
                'Label edit failed for ' . UrlRedactor::redact($url) . ': ' . UrlRedactor::redactHttpMessage($e->getMessage(), $url, ['X-Plex-Token: ' . $token]),
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }
    }

    /**
     * PUT /:/scrobble, /:/unscrobble, /:/progress, or /:/rate, which change what the token's own
     * account has watched of one item. Each answers 200 with an empty body.
     *
     * @param array<string, string> $query
     * @return Result<null>
     */
    public function putWatchState(string $baseUrl, #[\SensitiveParameter] string $token, string $path, string $ratingKey, array $query): Result
    {
        return $this->put($baseUrl, $token, $path, ['identifier' => self::LIBRARY_IDENTIFIER, 'key' => $ratingKey] + $query);
    }

    /**
     * PUT /library/metadata/{ratingKey}/prefs, which makes the server's order of a show the one
     * given. Plex stores any text and unmatches every episode by one it does not offer, so the
     * caller sends an id of the show's own list. Plex refreshes the show by itself.
     *
     * @return Result<null>
     */
    public function putShowOrder(string $baseUrl, #[\SensitiveParameter] string $token, string $ratingKey, string $orderId): Result
    {
        return $this->put($baseUrl, $token, '/library/metadata/' . rawurlencode($ratingKey) . '/prefs', ['showOrdering' => $orderId]);
    }

    /**
     * PUT /library/metadata/{ratingKey}/refresh, which has Plex fetch an item's metadata again.
     *
     * @return Result<null>
     */
    public function putRefresh(string $baseUrl, #[\SensitiveParameter] string $token, string $ratingKey): Result
    {
        return $this->put($baseUrl, $token, '/library/metadata/' . rawurlencode($ratingKey) . '/refresh', []);
    }

    /**
     * PUT /library/metadata/{ratingKey}/refresh, which has Plex read an item's NFO files again, and a
     * show's with those of its episodes. Plex answers before it has read them.
     *
     * @return Result<bool> false where Plex holds no such item
     */
    public function refreshItem(string $baseUrl, #[\SensitiveParameter] string $token, string $ratingKey): Result
    {
        $asked = $this->put($baseUrl, $token, '/library/metadata/' . rawurlencode($ratingKey) . '/refresh', [], classifyNotFound: true);

        if ($asked->isFailure() && !$asked->isFileNotFoundFailure()) {
            return Result::runtimeFailure($asked->getMessage(), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class))->withCause($asked);
        }

        return $asked->isSuccess()
            ? Result::successWithBool(true, 'Plex took the refresh.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))
            : Result::successWithBool(false, 'Plex holds no item ' . $ratingKey . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The pages of many items, which alone say which fields are locked: no list does, and no filter
     * finds a locked one (Plex 1.43.3). `skipRefresh` has Plex answer from its database, which takes
     * about 30 ms for 100 episodes where a plain request takes 450 ms, and fetches nothing.
     *
     * @param list<int> $ratingKeys
     * @param string $language What Plex makes up a title in where an item has none.
     * @return Result<array<int, array<array-key, mixed>>> by rating key, without an item Plex does not hold
     */
    public function getLockPages(string $baseUrl, #[\SensitiveParameter] string $token, array $ratingKeys, string $language): Result
    {
        if ($ratingKeys === []) {
            return Result::successWithArray([]);
        }
        $result = $this->getContainer(
            $baseUrl,
            $token,
            '/library/metadata/' . implode(',', $ratingKeys) . '?skipRefresh=1&X-Plex-Language=' . rawurlencode($language) . '&excludeElements=' . self::UNREAD_ELEMENTS,
            classifyNotFound: true,
        );
        if ($result->isFileNotFoundFailure()) {
            // Plex answers 404 where it holds none of them, and so does any other server at the address.
            $identity = $this->getIdentity($baseUrl, $token);

            return $identity->isFailure() ? $identity->withCause($result) : Result::successWithArray([]);
        }
        if ($result->isFailure()) {
            return $result;
        }
        $pages = [];
        foreach ($this->extractList($result->getValue(), 'Metadata') as $item) {
            $ratingKey = Cast::toInt($item['ratingKey'] ?? 0);
            if ($ratingKey > 0) {
                $pages[$ratingKey] = $item;
            }
        }

        return Result::successWithArray($pages);
    }

    /**
     * PUT /library/sections/{key}/all, which locks or unlocks fields of every item named. Plex answers
     * 200 and changes nothing for an item of another section or type, and edits the whole section when
     * no item is named, so an empty list is refused here.
     *
     * @param list<int> $ratingKeys
     * @param list<string> $fields
     * @return Result<null>
     */
    public function putFieldLocks(string $baseUrl, #[\SensitiveParameter] string $token, string $sectionKey, int $type, array $ratingKeys, array $fields, bool $locked): Result
    {
        if ($ratingKeys === [] || $fields === []) {
            return Result::invalidArgumentFailure('No item to lock.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        $query = ['type' => (string) $type, 'id' => implode(',', $ratingKeys)];
        foreach ($fields as $field) {
            $query[$field . '.locked'] = $locked ? '1' : '0';
        }

        return $this->put($baseUrl, $token, '/library/sections/' . rawurlencode($sectionKey) . '/all', $query);
    }

    /**
     * The order a section's shows follow that set none of their own, '' where it has no such setting.
     *
     * @return Result<string>
     */
    public function getSectionOrder(string $baseUrl, #[\SensitiveParameter] string $token, string $sectionKey): Result
    {
        $result = $this->getContainer($baseUrl, $token, '/library/sections/' . rawurlencode($sectionKey) . '/prefs');
        if ($result->isFailure()) {
            return $result;
        }
        $setting = array_find($this->extractList($result->getValue(), 'Setting'), static fn(array $setting): bool => ($setting['id'] ?? null) === 'showOrdering');

        return Result::successWithString(trim(Cast::toString($setting['value'] ?? '')), '', LogLevel::Debug);
    }

    /**
     * The rating keys of every item with a GUID, over the whole server.
     *
     * @return Result<list<int>>
     */
    public function getKeysOfGuid(string $baseUrl, #[\SensitiveParameter] string $token, string $guid): Result
    {
        $result = $this->getContainer($baseUrl, $token, '/library/all?' . http_build_query(['guid' => $guid]));
        if ($result->isFailure()) {
            return $result;
        }

        return Result::successWithArray(array_values(array_unique(array_filter(array_map(
            static fn(array $item): int => Cast::toInt($item['ratingKey'] ?? 0),
            $this->extractList($result->getValue(), 'Metadata'),
        ), static fn(int $key): bool => $key > 0))), '', LogLevel::Debug);
    }

    /**
     * A PUT that answers with no body.
     *
     * @param array<string, string> $query
     * @return Result<null>
     */
    private function put(string $baseUrl, #[\SensitiveParameter] string $token, string $path, array $query, bool $classifyNotFound = false): Result
    {
        if (trim($token) === '') {
            return Result::invalidArgumentFailure('Missing Plex token.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        $url = rtrim($baseUrl, '/') . $path . ($query === [] ? '' : '?' . http_build_query($query));

        try {
            $response = $this->httpClient->request('PUT', $url, [
                'Accept: application/json',
                'X-Plex-Token: ' . $token,
            ], null, [
                'connect_timeout' => SettingsRegistry::PLEX_API_CONNECT_TIMEOUT_SECONDS,
                'timeout'         => SettingsRegistry::PLEX_API_FETCH_TIMEOUT_SECONDS,
                'follow_location' => true,
                'log_failure'     => false,
            ]);
            if ($response['status'] === 404 && $classifyNotFound) {
                return Result::fileNotFoundFailure('HTTP 404 from ' . UrlRedactor::redact($url), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
            $refused = $this->notTaken($response, 'PUT', $url, $token);
            if ($refused !== null) {
                return $refused;
            }

            return Result::success('Plex took the change.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        } catch (Throwable $e) {
            return Result::runtimeFailure(
                'Request failed for ' . UrlRedactor::redact($url) . ': ' . UrlRedactor::redactHttpMessage($e->getMessage(), $url, ['X-Plex-Token: ' . $token]),
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }
    }

    /**
     * Returns the decoded container and classifies a missing single item when requested.
     * `$refusalIsFinal` is {@see containerOf()}'s.
     *
     * @return Result<array<string, mixed>>
     */
    private function getContainer(
        string $baseUrl,
        #[\SensitiveParameter]
        string $token,
        string $path,
        int $connectTimeout = SettingsRegistry::PLEX_API_CONNECT_TIMEOUT_SECONDS,
        int $fetchTimeout = SettingsRegistry::PLEX_API_FETCH_TIMEOUT_SECONDS,
        bool $classifyNotFound = false,
        bool $refusalIsFinal = false,
    ): Result {
        if (trim($token) === '') {
            return Result::invalidArgumentFailure('Missing Plex token.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        $url = rtrim($baseUrl, '/') . $path;

        try {
            // A failed answer's Result is its one line, so the HTTP client logs none of its own.
            $response = $this->httpClient->get($url, self::headers($token), [
                'connect_timeout' => $connectTimeout,
                'timeout'         => $fetchTimeout,
                'follow_location' => true,
                'log_failure'     => false,
            ]);
        } catch (Throwable $e) {
            $detail = UrlRedactor::redactHttpMessage($e->getMessage(), $url, ['X-Plex-Token: ' . $token]);
            $this->logger->error('Request failed for ' . UrlRedactor::redact($url) . ': ' . $detail, LogCategory::forClass(self::class));
            return Result::runtimeFailure('Request failed: ' . $detail)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->containerOf($response, $url, $token, $classifyNotFound, $refusalIsFinal);
    }

    /** @return list<string> */
    private static function headers(#[\SensitiveParameter] string $token): array
    {
        return ['Accept: application/json', 'X-Plex-Token: ' . $token];
    }

    /**
     * The decoded container of an answer, a missing single item classified when asked. A failed
     * answer's Result is the one line {@see ConnectionFailure::requestLine()} words, which names
     * Plex, its address, and why, then the request and the transfer library's words, and its
     * caller logs it, so the Events page shows one row for the request.
     *
     * `$refusalIsFinal` makes a request Plex refused, as {@see ConnectionFailure::refusesTheRequest()}
     * reads it, an invalid argument failure, which tells the walk not to ask for that page of a
     * listing again. Every other request keeps the runtime failure its callers read.
     *
     * @param array{status: int, body: string, error?: string|null, errno?: int} $response
     * @return Result<array<string, mixed>>
     */
    private function containerOf(array $response, string $url, #[\SensitiveParameter] string $token, bool $classifyNotFound, bool $refusalIsFinal = false): Result
    {
        $body = $response['body'];
        $status = $response['status'];
        $headers = ['X-Plex-Token: ' . $token];

        if ($status === 404 && $classifyNotFound && $body !== '') {
            return Result::fileNotFoundFailure('HTTP 404 from ' . UrlRedactor::redact($url), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        if ($body === '' || $status < 200 || $status >= 300) {
            // A request that ran out of time carries ConnectionFailure::TimedOut or Silent, which
            // a batch of full details meets while Plex reads files it has not read before, so a
            // caller can ask again for a smaller batch.
            $failure = ConnectionFailure::fromResponse($response) ?? ($body === '' ? ConnectionFailure::Unreadable : ConnectionFailure::ServiceError);
            $line = ConnectionFailure::lineFor($response, $this->label($url), 'GET', $url, $headers, 'token');
            return ($refusalIsFinal && ConnectionFailure::refusesTheRequest($response)
                ? Result::invalidArgumentFailure($line, LogLevel::Warning, $failure)
                : Result::runtimeFailure($line, LogLevel::Warning)->withFailureReason($failure))
                ->withCategory(LogCategory::forClass(self::class));
        }
        try {
            /** @var mixed $decoded */
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            return Result::invalidJsonFailure(ConnectionFailure::Unreadable->requestLine($this->label(UrlRedactor::redact($url)), 'GET', UrlRedactor::redact($url), $e->getMessage(), 'token'))
                ->withFailureReason(ConnectionFailure::Unreadable)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $container = is_array($decoded) ? ($decoded['MediaContainer'] ?? null) : null;
        if (!is_array($container)) {
            return Result::runtimeFailure(ConnectionFailure::Unreadable->requestLine($this->label(UrlRedactor::redact($url)), 'GET', UrlRedactor::redact($url), 'the answer holds no MediaContainer', 'token'), LogLevel::Warning)
                ->withFailureReason(ConnectionFailure::Unreadable)
                ->withCategory(LogCategory::forClass(self::class));
        }

        /** @var Result<array<string, mixed>> */
        return Result::successWithArray($container);
    }

    /**
     * One page of a paged listing: its items, the listing's total, and the offset Plex answered
     * at, which the pager holds against the offset it asked for. The total is null when Plex sent
     * no `totalSize`, because `size` counts this page alone.
     *
     * @param array<array-key, mixed> $container
     * @return array{items: list<array<array-key, mixed>>, total: int|null, offset?: int}
     */
    private function page(array $container): array
    {
        $page = [
            'items' => $this->extractList($container, 'Metadata'),
            'total' => isset($container['totalSize']) && is_numeric($container['totalSize']) ? Cast::toInt($container['totalSize']) : null,
        ];
        if (isset($container['offset']) && is_numeric($container['offset'])) {
            $page['offset'] = Cast::toInt($container['offset']);
        }

        return $page;
    }

    /**
     * Extracts a list-valued child array, such as Directory or Metadata, from a
     * MediaContainer. Elements are raw decoded JSON objects, string-keyed in practice and
     * typed loosely.
     *
     * @param array<array-key, mixed> $container
     * @return list<array<array-key, mixed>>
     */
    private function extractList(array $container, string $key): array
    {
        $raw = $container[$key] ?? [];
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $item) {
            if (is_array($item)) {
                $out[] = $item;
            }
        }
        return $out;
    }

    /**
     * The failure of a request Plex did not take, worded as ConnectionFailure's one line about a
     * failed request and carrying its kind, or null when Plex answered with success. The HTTP client
     * logs nothing about such a request, so this line is the only one.
     *
     * @param array{status: int, ok?: bool, body?: string, error?: string|null, errno?: int, connected?: bool} $response
     * @return Result<never>|null
     */
    private function notTaken(array $response, string $method, string $url, #[\SensitiveParameter] string $token): ?Result
    {
        if ($response['status'] >= 200 && $response['status'] < 300) {
            return null;
        }
        // The line redacts the address and the token, as ConnectionFailure::lineFor() does.
        $line = ConnectionFailure::lineFor($response, $this->label($url), $method, $url, ['X-Plex-Token: ' . $token], 'token');

        return Result::runtimeFailure($line, LogLevel::Warning)
            ->withFailureReason(ConnectionFailure::fromResponse($response) ?? ConnectionFailure::Unreadable)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether a paged listing goes on after a page of `$count` items whose next offset is `$next`.
     * With no total, only a full page says there may be more.
     */
    public static function hasMore(?int $total, int $next, int $count, int $pageSize): bool
    {
        return $count > 0 && ($total === null ? $count >= $pageSize : $next < $total);
    }

    /** The name of the connection at the URL's address, which a failed request's line names. */
    private function label(string $url): string
    {
        return $this->names?->nameAt($url, self::LABEL) ?? self::LABEL;
    }
}

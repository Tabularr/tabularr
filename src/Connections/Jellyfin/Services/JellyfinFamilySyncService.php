<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\Services;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient;
use App\Connections\Jellyfin\Cover\JellyfinFamilyCastPhotoSource;
use App\Connections\Jellyfin\Support\JellyfinFamilyEpisodeSource;
use App\Connections\Jellyfin\Support\JellyfinFamilyItemMapper;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Progress\LineChange;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\ListWords;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\PeopleRepository;
use App\MediaServer\Repositories\MediaServerEntryRepository;
use App\MediaServer\Repositories\MediaServerLibraryRepository;
use App\MediaServer\Repositories\MediaServerSweepRepository;
use App\MediaServer\Repositories\MediaServerTargetRepository;
use App\MediaServer\Repositories\MediaServerTitleRepository;
use App\MediaServer\Support\IncrementalWalkTally;
use App\MediaServer\Support\MediaServerArtistFolders;
use App\MediaServer\Support\MediaServerScanTime;
use App\MediaServer\Support\MediaServerTitleLocation;
use App\MediaServer\Support\MediaServerWalkProgress;
use App\MediaServer\Sync\MediaServerLibrary;
use App\MediaServer\Sync\MediaServerLibraryListing;
use App\MediaServer\Sync\MediaServerLibraryWalk;
use App\MediaServer\Sync\MediaServerSatelliteWriter;
use App\MediaServer\Sync\MediaServerSyncAdapter;
use App\MediaServer\Sync\MediaServerSyncPipeline;
use App\MediaServer\Sync\MediaServerSyncRequest;
use App\MediaServer\Sync\MediaServerSyncRun;
use App\MediaServer\Sync\MediaServerTitleWrite;
use App\MediaServer\Sync\MediaServerWalkCover;
use App\MediaServer\ValueObjects\MediaServerLibraryState;

/**
 * The Jellyfin and Emby adapter of the media-server sync. The two servers speak the same API,
 * so one adapter drives both and `App\Emby` does not exist. {@see MediaServerSyncPipeline}
 * runs the pass; this class lists the virtual folders, walks each one, and fetches known titles
 * by id. Rows are shaped by {@see JellyfinFamilyItemMapper} and written by
 * {@see MediaServerSatelliteWriter}. See docs/MEDIA_SERVERS.md "How the app reads a server".
 *
 * The measured divergence between the two servers is fill rate and id format, and one branch
 * at code level, which is the user a listing of movies, episodes, and tracks names, as
 * {@see listingUser()} explains. `AlbumId` is the album link on both, where Emby's `ParentId`
 * is a folder. `LocationType` is absent on Emby and maps to unknown rather than false.
 * `ParentIndexNumber` is partial on both, so the disc-1 default is shared.
 *
 * Its walks differ from Plex's in four ways.
 *
 * There is no enrichment pass. A Jellyfin family page carries the full mapped row, including
 * `ChildCount` and `RecursiveItemCount` under a full-access user context.
 *
 * There is no artist pass in the music walk, because albums carry their own `Genres`.
 *
 * People are read in a pass of their own, see {@see readPeople()}, because asking a listing for
 * them costs about eight times the listing. Each credit names the connection that wrote it, so
 * the cast of a title Plex and Jellyfin both hold stays each server's own.
 *
 * A walk can be narrowed and prove itself complete: the incremental walk filters by
 * `MinDateLastSaved` and reconciles the item count, and the artist-scoped music pass fetches
 * only the artists a scan touched and checks every album in scope came back. See
 * docs/LIBRARY_SCAN_CONTRACT.md "Fetching less is only allowed".
 *
 * @implements MediaServerSyncAdapter<JellyfinFamilySyncOptions, JellyfinFamilyWalkSession>
 *
 * @phpstan-import-type MediaServerInScopeTitle from MediaServerTargetRepository
 * @phpstan-import-type MediaServerRemoteItem from MediaServerTargetRepository
 * @phpstan-import-type MediaServerLocateTitle from MediaServerSyncAdapter
 * @phpstan-import-type MediaServerFetchedItem from MediaServerSyncAdapter
 */
final class JellyfinFamilySyncService implements MediaServerSyncAdapter
{
    /**
     * How many media segment requests in a row may fail before a pass asks about no more
     * episodes, see {@see readSegments()}.
     */
    public const int SEGMENT_FAILURES_IN_A_ROW = 5;

    /**
     * The end of the library scan task each live run read, and the item count of each library it
     * read, by library id, so a run asks for each once. A run is dropped from the map with the run
     * itself.
     *
     * @var \WeakMap<MediaServerSyncRun, array{ended: string, counts: array<string, string>}>|null
     */
    private ?\WeakMap $scanStamps = null;

    /**
     * The titles each live run wrote a row of that the pass may fill, with the remote ids of the
     * items it wrote for each, whose people {@see readPeople()} reads once the run's items are all
     * written. A run is dropped from the map with the run itself.
     *
     * @var \WeakMap<MediaServerSyncRun, array<int, array<string, true>>>|null
     */
    private ?\WeakMap $peopleOwed = null;

    /**
     * The people each live run resolved, by name and photo address, because a person recurs
     * across many titles. A run is dropped from the map with the run itself.
     *
     * @var \WeakMap<MediaServerSyncRun, array<string, int>>|null
     */
    private ?\WeakMap $people = null;

    /**
     * `CollectionType` mapped to the item types each walk pass asks for.
     *
     * Every entry is non-empty, because {@see JellyfinFamilyApiClient::getItems()} rejects an
     * empty type list: an unfiltered recursive listing does not return on a large library,
     * measured at over 40 s against 1.0 s on a large music library.
     *
     * @var array<string, array{title: string, volume: string|null, entry: string}>
     */
    private const array WALK_GRAINS = [
        'movies'  => ['title' => 'Movie', 'volume' => null, 'entry' => 'Movie'],
        'tvshows' => ['title' => 'Series', 'volume' => 'Season', 'entry' => 'Episode'],
        'music'   => ['title' => 'MusicAlbum', 'volume' => null, 'entry' => 'Audio'],
    ];

    /** The entry grains of {@see WALK_GRAINS}, the items that carry the files. */
    private const array ENTRY_TYPES = ['Movie', 'Episode', 'Audio'];

    public function __construct(
        private readonly JellyfinFamilyApiClient         $apiClient,
        private readonly MediaServerSatelliteWriter      $writer,
        private readonly MediaServerTitleRepository      $titleRepository,
        private readonly MediaServerLibraryRepository    $libraryRepository,
        private readonly MediaServerTargetRepository     $targetRepository,
        private readonly JellyfinFamilyIdentityRefresher $identityRefresher,
        private readonly ResultHandler                   $resultHandler,
        private readonly LoggerInterface                 $logger,
        private readonly \App\MediaServer\FolderWatchStatusStore $folderWatchStatus,
        private readonly MediaServerSweepRepository      $sweepRepository,
        private readonly MediaServerEntryRepository      $entryRepository,
        private readonly PeopleRepository                $peopleRepository,
        private readonly ConnectionRegistry              $connectionRegistry,
    ) {}

    /**
     * The members of the family this adapter can drive. Plex speaks a different API and has
     * its own {@see \App\Connections\Plex\Services\PlexSyncService}.
     *
     * @return list<string>
     */
    public static function familyTypes(): array
    {
        return ['jellyfin', 'emby'];
    }

    // The adapter.

    /**
     * Locates each title in matching libraries by its mapped folder path. More than one match
     * is ambiguous.
     * @param array<int, MediaServerLocateTitle> $titles
     * @return array<int, non-empty-list<MediaServerRemoteItem>>
     */
    public function locateTitles(MediaServerSyncRun $run, array $titles): array
    {
        $listing = $this->listLibraries($run);
        $this->resultHandler->log($listing, __METHOD__);
        if ($listing->isFailure()) {
            $run->stats->failedRead($listing);
            return [];
        }
        $located = [];
        // Each library's folders are keyed once for every title, see MediaServerSyncPipeline::libraryFolders().
        $libraryFolders = [];
        foreach ($listing->getValue() as $library) {
            $libraryFolders[$library->id] = MediaServerSyncPipeline::libraryFolders($library, $run->pathMapper);
        }
        foreach ($titles as $titleId => $title) {
            $kind = MediaKind::fromTitleKind($title['kind']);
            if ($kind !== MediaKind::Movie && $kind !== MediaKind::Series) {
                continue;
            }
            $libraries = array_filter(
                $listing->getValue(),
                static fn(MediaServerLibrary $library): bool => $library->id !== '' && $library->kind === $kind
                    && $libraryFolders[$library->id]->overlaps($title['title_path']),
            );
            // Each library searched is a read of it, which a scan's settle needs to close a first
            // fill, see MediaServerLibraryFills::close().
            foreach ($libraries as $library) {
                $run->stats->noteReadFolders(MediaServerSyncPipeline::readFoldersOf($library, $run->pathMapper));
            }
            // A provider id finds the title whatever its name, so it is asked first, and a name
            // only when no id found the folder.
            $matches = $this->locateByProviderIds($run, $kind, $libraries, $title);
            $failed = false;
            $truncated = false;
            // Each name's results include the one before it, so the last name read decides.
            foreach ($matches === [] ? MediaServerTitleLocation::searchTerms($title['title']) : [] as $term) {
                $failed = false;
                $truncated = false;
                foreach ($libraries as $library) {
                    $search = $this->apiClient->findTitlesByName(
                        $run->baseUrl,
                        $run->token,
                        $library->id,
                        $kind === MediaKind::Movie ? 'Movie' : 'Series',
                        $term,
                    );
                    $this->resultHandler->log($search, __METHOD__);
                    if ($search->isFailure()) {
                        $run->stats->failedRead($search);
                        $failed = true;
                        continue;
                    }
                    // A full page may hold the folder's item past its end.
                    if (count($search->getValue()) >= SettingsRegistry::MEDIASERVER_TITLE_SEARCH_LIMIT) {
                        $truncated = true;
                    }
                    $matches += self::folderMatches($run, $kind, $library, $search->getValue(), $title['title_path']);
                }
                if ($matches !== []) {
                    break;
                }
            }
            if (count($matches) > 1) {
                $this->logger->notice($run->connection->id . ': ambiguous folder match for ' . LogText::path($title['title_path']) . '.', LogCategory::forClass(self::class));
            } elseif (!$failed && count($matches) === 1) {
                // A truncated search proves the one match it read, and a failed one may hide a second.
                $located[$titleId] = [array_values($matches)[0]];
            } elseif ($failed || $truncated) {
                $this->logger->info($run->connection->id . ': the search for ' . LogText::path($title['title_path']) . ' failed or was cut short, so its folder is not proven absent.', LogCategory::forClass(self::class));
            }
        }
        return $located;
    }

    /**
     * The items of one search whose folder is the title's folder, keyed by library and item id.
     *
     * @param list<array<array-key, mixed>> $items
     * @return array<string, MediaServerRemoteItem>
     */
    private static function folderMatches(MediaServerSyncRun $run, MediaKind $kind, MediaServerLibrary $library, array $items, string $titlePath): array
    {
        $matches = [];
        foreach ($items as $item) {
            $id = Cast::toString($item['Id'] ?? '');
            $path = Cast::toString($item['Path'] ?? '');
            $paths = $path === '' ? [] : ($kind === MediaKind::Movie ? MediaServerTitleLocation::moviePlaces($path) : [$path]);
            if ($id !== '' && MediaServerTitleLocation::matches($run->pathMapper, $paths, $titlePath)) {
                $matches[$library->id . ':' . $id] = [
                    'remote_id' => $id,
                    'library_type' => $kind->titleKind(),
                    'remote_library_id' => $library->id,
                ];
            }
        }

        return $matches;
    }

    /**
     * The items of Emby that hold one of the title's provider ids at the title's folder, keyed by
     * library and item id, which places a title whose name differs from Emby's before any name
     * search. The ids are the title's `provider_ids`, TheTVDB's and TMDB's as a scan over selected
     * paths hands them, else its TMDB id. Only Emby is asked, because Jellyfin ignores
     * `AnyProviderIdEquals` and returns its whole library, and only an item whose own provider ids
     * hold one of the ids and whose folder is the title's counts, as a name search's answer counts
     * only at the title's folder. A lookup that fails or finds nothing leaves the title to the
     * name search, which decides it as it did before.
     *
     * @param array<array-key, MediaServerLibrary> $libraries
     * @param MediaServerLocateTitle $title
     * @return array<string, MediaServerRemoteItem>
     */
    private function locateByProviderIds(MediaServerSyncRun $run, MediaKind $kind, array $libraries, array $title): array
    {
        $ids = $title['provider_ids'] ?? [];
        $tmdbId = $title['tmdb_id'] ?? null;
        if ($ids === [] && $tmdbId !== null && $tmdbId > 0) {
            $ids = ['tmdb' => (string) $tmdbId];
        }
        if ($run->service->value !== 'emby' || $ids === []) {
            return [];
        }
        $asked = array_values(array_map(
            static fn(string $provider, string $id): string => ucfirst($provider) . '.' . $id,
            array_keys($ids),
            $ids,
        ));
        $matches = [];
        foreach ($libraries as $library) {
            $search = $this->apiClient->findTitlesByProviderIds(
                $run->baseUrl,
                $run->token,
                $library->id,
                $kind === MediaKind::Movie ? 'Movie' : 'Series',
                $asked,
            );
            $this->resultHandler->log($search, __METHOD__);
            if ($search->isFailure()) {
                continue;
            }
            foreach ($search->getValue() as $item) {
                $id = Cast::toString($item['Id'] ?? '');
                $path = Cast::toString($item['Path'] ?? '');
                $held = is_array($item['ProviderIds'] ?? null) ? array_change_key_case($item['ProviderIds']) : [];
                $holds = array_filter($ids, static fn(string $value, string $provider): bool => Cast::toString($held[$provider] ?? '') === $value, ARRAY_FILTER_USE_BOTH);
                if ($id === '' || $path === '' || $holds === []) {
                    continue;
                }
                $paths = $kind === MediaKind::Movie ? MediaServerTitleLocation::moviePlaces($path) : [$path];
                if (MediaServerTitleLocation::matches($run->pathMapper, $paths, $title['title_path'])) {
                    $matches[$library->id . ':' . $id] = [
                        'remote_id' => $id,
                        'library_type' => $kind->titleKind(),
                        'remote_library_id' => $library->id,
                    ];
                }
            }
        }

        return $matches;
    }

    public function types(): array
    {
        return self::familyTypes();
    }

    public function optionsFor(MediaServerSyncRequest $request): JellyfinFamilySyncOptions
    {
        return new JellyfinFamilySyncOptions($request->fullWalk, $request->sweepsAfterCountCheck, $request->keepsReadKeys);
    }

    /** Records the server id the server answers with, through {@see JellyfinFamilyIdentityRefresher}. */
    public function confirmServer(MediaServerSyncRun $run): void
    {
        $this->identityRefresher->refresh($run->connectionId, $run->baseUrl, $run->token);
    }

    /**
     * Resolves the user context that makes child counts visible, and has the pass keep the change
     * key of each item it reads when the options ask for them.
     *
     * @param JellyfinFamilySyncOptions $options
     */
    public function openWalk(MediaServerSyncRun $run, object $options): JellyfinFamilyWalkSession
    {
        if ($options->keepsReadKeys) {
            $run->stats->keepReadKeys();
        }
        return new JellyfinFamilyWalkSession($options->fullWalk, $this->resolveAdministratorUserId($run), $options->sweepsAfterCountCheck);
    }

    /**
     * Every virtual folder `GET /Library/VirtualFolders` reports. Box sets, home videos,
     * photos and books come back with no kind, because the app tracks none of them.
     *
     * @return Result<list<MediaServerLibrary>>
     */
    public function listLibraries(MediaServerSyncRun $run): Result
    {
        $librariesResult = $this->apiClient->getLibraries($run->baseUrl, $run->token);
        $this->folderWatchStatus->recordJellyfin(
            $run->connectionId,
            $run->pathMapper,
            $librariesResult->isFailure() ? null : $librariesResult->getValue(),
        );
        if ($librariesResult->isFailure()) {
            return $librariesResult;
        }

        $sources = $this->episodeSources($run, $librariesResult->getValue());
        $libraries = [];
        foreach ($librariesResult->getValue() as $library) {
            $name = Cast::toString($library['Name'] ?? '');
            $collectionType = strtolower(trim(Cast::toString($library['CollectionType'] ?? '')));
            $libraries[] = new MediaServerLibrary(
                id: trim(Cast::toString($library['ItemId'] ?? '')),
                name: $name,
                // One adapter drives both servers, so the log category cannot say which one
                // is talking, and the library is qualified here instead.
                label: $run->service->label() . '/' . $name,
                kind: match ($collectionType) {
                    'movies'  => MediaKind::Movie,
                    'tvshows' => MediaKind::Series,
                    'music'   => MediaKind::Music,
                    default   => null,
                },
                type: $collectionType,
                locations: self::libraryLocations($library),
                raw: $library,
                listingState: MediaServerLibraryState::fromJellyfinFamilyLibrary(
                    $library,
                    null,
                    self::holdsSeries($library) && $sources !== [] ? JellyfinFamilyEpisodeSource::of($library, $sources)?->value : null,
                ),
            );
        }

        return MediaServerLibraryListing::identified($run, $libraries, 'Listed ' . CountFormatter::withNoun(count($libraries), $run->service->label() . ' library', $run->service->label() . ' libraries') . '.');
    }

    /**
     * Whether the library can hold series: one of series, or one that mixes series and movies, whose type
     * Jellyfin leaves out and Emby may call `mixed`.
     *
     * @param array<array-key, mixed> $library
     */
    private static function holdsSeries(array $library): bool
    {
        return in_array(strtolower(trim(Cast::toString($library['CollectionType'] ?? ''))), ['tvshows', '', 'mixed'], true);
    }

    /**
     * The sources of episode metadata the server has installed, which say with a library's own options
     * which provider it reads its episodes from. They cost one request a listing, and none where no
     * library holds series. A request that fails leaves what an earlier listing stored. An Emby library
     * that chooses no source, as one made through the API can be, asks none (Emby 4.9.5), so none
     * is on there by default, whatever Emby's list calls enabled for a new library's dialog.
     *
     * @param list<array<array-key, mixed>> $libraries
     * @return array<string, bool> Whether a library that chooses no source uses each one.
     */
    private function episodeSources(MediaServerSyncRun $run, array $libraries): array
    {
        if (!array_any($libraries, self::holdsSeries(...))) {
            return [];
        }
        $sources = $this->apiClient->getEpisodeSources($run->baseUrl, $run->token);
        if ($sources->isFailure()) {
            $this->logger->debug('The episode sources of ' . LogText::name($run->service->label()) . ' could not be read. ' . $sources->getMessage(), LogCategory::forClass(self::class));

            return [];
        }

        return $run->service->value === 'emby' ? array_fill_keys(array_keys($sources->getValue()), false) : $sources->getValue();
    }

    /**
     * The newest item's `DateCreated` is the freshness stamp, and it costs one request, so
     * it is probed only when the gate will read it. Otherwise the state carries identity and
     * a null stamp.
     *
     * @param JellyfinFamilyWalkSession $session
     */
    public function reportedState(object $session, MediaServerSyncRun $run, MediaServerLibrary $library, bool $respectWatermark): ?MediaServerLibraryState
    {
        return $respectWatermark ? $this->probeLibraryState($run, $library) : $library->listingState;
    }

    /**
     * The newest item's `DateCreated`, one request. A failed probe gives no state, so a pending
     * read can tell it from a library that holds no entry.
     */
    public function libraryState(MediaServerSyncRun $run, MediaServerLibrary $library): ?MediaServerLibraryState
    {
        return $this->probeLibraryState($run, $library, failedProbeGivesListing: false);
    }

    /**
     * Three parts joined by `|`: the end of the server's last completed library scan task, the
     * state's newest item, and the library's item count.
     *
     * The task scans every library, and the Scan All Libraries button of the dashboard runs it
     * too, so its end is read once per run. A refresh of one library, a path scan such as the one
     * Sonarr and Radarr ask for after an import, and the real-time monitor run no task and leave
     * nothing on the library itself, measured on Jellyfin 10.11.11 and Emby 4.9.5 on 2026-11-30,
     * so such a scan shows only when it changed the library: a newer item moves the newest item,
     * and an item moved in with an old file time, or one the scan removed, moves the count. A
     * scan that changed nothing leaves no part moved, so it is not counted. A part the server
     * could not give is empty, and {@see \App\MediaServer\Sync\MediaServerOwedReads} compares
     * only the parts both stamps give. The count costs one request per library and run.
     */
    public function libraryScanStamp(MediaServerSyncRun $run, MediaServerLibraryState $state): string
    {
        $this->scanStamps ??= new \WeakMap();
        if (!isset($this->scanStamps[$run])) {
            $ended = $this->apiClient->getLibraryScanEndedAt($run->baseUrl, $run->token)->log($this->resultHandler, __METHOD__);
            $this->scanStamps[$run] = ['ended' => $ended->isSuccess() ? (string) $ended->getValue() : '', 'counts' => []];
        }
        $counts = $this->scanStamps[$run]['counts'];
        if (!isset($counts[$state->libraryId])) {
            $entryType = self::WALK_GRAINS[$state->libraryType ?? '']['entry'] ?? null;
            $total = $entryType === null ? null : $this->apiClient->probeLibraryTotal($run->baseUrl, $run->token, $state->libraryId, [$entryType])->log($this->resultHandler, __METHOD__);
            $counts[$state->libraryId] = $total !== null && $total->isSuccess() ? (string) $total->getValue()['total'] : '';
            $this->scanStamps[$run] = ['ended' => $this->scanStamps[$run]['ended'], 'counts' => $counts];
        }
        $parts = [$this->scanStamps[$run]['ended'], (string) ($state->remoteContentChangedAt ?? ''), $counts[$state->libraryId]];

        return implode('', $parts) === '' ? '' : implode('|', $parts);
    }

    /**
     * The newest entry's `DateCreated`, which the server takes from the file's own mtime, so the
     * newest file the library holds. A file older than it was there when the server added that
     * one. A failed probe gives no time. `DateLastSaved` moves on any metadata save, so it is not
     * used.
     */
    public function libraryScannedThrough(MediaServerLibraryState $state): ?int
    {
        return $state->remoteContentChangedAt;
    }

    /**
     * Walks one library, narrowed when a narrowed walk can prove itself complete and in full
     * otherwise.
     *
     * A narrowed walk stamped only the items it fetched, so it never joins the sweep scope.
     * Sweeping it would delete every satellite row the filter legitimately skipped, about
     * every track of a music library.
     *
     * A listing that moves while a walk pages through it is read once more rather than failing
     * the library; see {@see MediaServerSatelliteWriter::eachPage()}. A move in the artist-scoped
     * or the filtered walk sends the library to the full walk, which is that second read, and a
     * full walk whose listing moves walks the library again. A second move in one library counts
     * as a failed page, and the second read goes on to the end of each listing past it.
     *
     * @param JellyfinFamilyWalkSession $session
     */
    public function walkLibrary(object $session, MediaServerSyncRun $run, MediaServerLibrary $library, ?MediaServerLibraryState $stored, ?MediaServerLibraryState $reported): MediaServerLibraryWalk
    {
        $grains = self::WALK_GRAINS[$library->type];
        $ctx = new JellyfinFamilyLibraryContext($library->id, $library->type, $run->progressName($library->name), null, $session->userId);
        if ($library->type === 'tvshows' && !$run->fenced) {
            $session->segments->noteLibrary($library->id);
        }
        $fullWalk = $session->fullWalk;
        $pagesFailedBefore = $run->stats->getPagesFailed();
        $movesBefore = $run->stats->getListingsMoved();

        // Tried before the count probe, because it is the only narrowing available to a
        // library that has never been walked, which is the run that costs the most.
        if ($run->scopePaths !== null
            && $library->kind === MediaKind::Music
            && $this->tryArtistScopedMusicWalk($run, $ctx, $library, $run->scopePaths, $fullWalk, $pagesFailedBefore, $movesBefore, $this->libraryScanTime($stored, $reported), $stored?->lastWalkedAt)) {
            return MediaServerLibraryWalk::narrowed();
        }
        // A scan over selected paths reads the albums of the artists in its folders or nothing,
        // and never counts or walks a library, so the albums it could not read stay owed for the
        // next run that covers them. docs/LIBRARY_SCAN_CONTRACT.md "A scan over selected paths
        // stays inside them" states the rule.
        if ($run->fenced) {
            $this->logger->verbose(sprintf(
                'Library "%s": the scan reads only its own folders, and the server could not be asked about them by artist, so this scan reads nothing in the library, and the next run that covers those folders reads them.',
                LogText::name($library->label),
            ), LogCategory::forClass(self::class));
            return MediaServerLibraryWalk::narrowed();
        }

        // One unfiltered count probe per library, about 0.5 s, taken before any walking. The
        // incremental walk reconciles against it, and a full walk seeds the baseline that
        // makes the next run incremental. A total or a clock read after a two-hour walk would
        // exclude everything that changed while it ran.
        LineChange::before($run->progress);
        $run->progress->note(MediaServerWalkProgress::stage($ctx->libraryName, 'counting items on the server'));
        $baseline = $this->probeIncrementalBaseline($run, $library, $grains['entry']);

        // A proven filtered walk read every item saved since the last walk that covered the
        // library began, so it answered every change up to its start. So did one that waits for
        // items the server has not saved yet, because such an item is in no change the server
        // lists until it is saved, which is after the walk began, and the next read lists it.
        $filtered = $this->tryIncrementalWalk($run, $ctx, $library, $stored, $baseline, $fullWalk, $pagesFailedBefore, $movesBefore);
        if ($filtered === JellyfinFamilyFilteredWalk::Proven || $filtered === JellyfinFamilyFilteredWalk::AwaitsUnsavedItems) {
            return MediaServerLibraryWalk::narrowedThroughItsStart();
        }
        // A TV library whose count differs is checked show by show, and only the shows whose
        // count differs are read again. docs/LIBRARY_SCAN_CONTRACT.md "A differing count reads
        // only the shows that differ" states the rule. The filtered walk before the check read
        // every item saved since the last read, whole, so the check answered every change up to
        // its start too, and an episode the server added or removed without saving it is no change
        // the server lists. A page the check failed keeps the pipeline from noting the library.
        if ($filtered === JellyfinFamilyFilteredWalk::CountDiffers && $library->type === 'tvshows' && $baseline !== null && $stored !== null
            && $this->checkEachShow($run, $session, $ctx, $library, $stored, $baseline, $pagesFailedBefore)) {
            return MediaServerLibraryWalk::narrowedThroughItsStart();
        }

        // The tally counts every entry the full walk saw, which a sweepless walk compares
        // with the probe's total before it may record the baseline.
        $tally = $this->walkInFull($run, $ctx, $library, $movesBefore);

        if ($reported === null) {
            return MediaServerLibraryWalk::complete(null);
        }

        // The force pass has no probe, so it stores identity and last_walked_at with a null
        // content stamp. A null stamp fails hasFreshnessSignal(), so the next plain scan
        // re-probes and re-walks once rather than trusting a watermark this run never took.
        //
        // The incremental baseline is a separate pair, which claims that as of T the library
        // held exactly N items and the app's rows match them. A sweeping full walk records it.
        // A walk that did not sweep records it only when it proves the claim, because a row left
        // for an item the server removed would otherwise be absorbed into the count, and no
        // later filtered walk would see the removal. On a sweeping pass a failed probe writes
        // NULL rather than a guess, which is invariant 2, and the next run walks in full and
        // tries again.
        $proposed = $reported->withIncrementalBaseline(
            $baseline === null ? null : $baseline['server_time'],
            $baseline === null ? null : $baseline['total'],
        );
        if ($run->sweep) {
            return MediaServerLibraryWalk::complete($proposed);
        }
        $kept = $reported->withIncrementalBaseline($stored?->remoteSavedWatermark, $stored?->walkedEntryTotal);
        $proof = $this->sweeplessWalkProof($run, $library, $stored, $baseline, $tally, $pagesFailedBefore);
        if ($proof === JellyfinFamilyFullWalkProof::Count) {
            return MediaServerLibraryWalk::complete($proposed);
        }
        // A full walk the count check started, which saw every item the server counts, removes
        // that library's stale rows in the same pass when the pass asks for it, because those
        // rows are the server's own listing rather than media identity. Without it the stored
        // count never changes, and every plain scan and every run of Get Recent Changes from
        // Managers and Servers walked the library in full again. docs/LIBRARY_SCAN_CONTRACT.md
        // "A plain scan removes the stale rows of a library its count check walked in full"
        // holds the rule.
        if ($proof === JellyfinFamilyFullWalkProof::CountButStaleRows && $session->sweepsAfterCountCheck && $filtered->startedByTheCountCheck()) {
            $this->logger->verbose(sprintf(
                'library "%s": the full walk the count check started saw all %s items the server holds, so this pass removes the rows of items it no longer lists and records the count.',
                LogText::name($library->label),
                CountFormatter::format($tally->seen()),
            ), LogCategory::forClass(self::class));
            return MediaServerLibraryWalk::completeAndSweepable($kept, $proposed);
        }

        return MediaServerLibraryWalk::complete($kept);
    }

    /**
     * Walks the library in full, and walks it once more when its listing moved during the walk.
     * A second move in the library, counting one in the artist-scoped or the filtered walk before
     * it, counts as a failed page, so nothing is swept and no watermark moves. The walk that is
     * the library's second read goes on to the end of each listing past such a move, so every
     * item it reaches is read.
     */
    private function walkInFull(MediaServerSyncRun $run, JellyfinFamilyLibraryContext $ctx, MediaServerLibrary $library, int $movesBefore): IncrementalWalkTally
    {
        $movesAtStart = $run->stats->getListingsMoved();
        $tally = new IncrementalWalkTally(0);
        $this->walkByType($run, $movesAtStart === $movesBefore ? $ctx : $ctx->readingOnPastMoves(), $tally);
        if ($run->stats->getListingsMoved() === $movesAtStart) {
            return $tally;
        }
        if ($movesAtStart === $movesBefore) {
            $this->logger->info(sprintf(
                'Library "%s": the server changed the listing while the full walk read it, so the library is walked once more.',
                LogText::name($library->label),
            ), LogCategory::forClass(self::class));
            $movesAtStart = $run->stats->getListingsMoved();
            $tally = new IncrementalWalkTally(0);
            $this->walkByType($run, $ctx->readingOnPastMoves(), $tally);
            if ($run->stats->getListingsMoved() === $movesAtStart) {
                return $tally;
            }
        }
        $this->logger->warning(sprintf(
            'Library "%s": the server changed the listing again while the library was read once more, so Tabularr read the rest of the library as it stood, and this walk counts as incomplete, so nothing in the library is removed or recorded.',
            LogText::name($library->label),
        ), LogCategory::forClass(self::class));
        $run->stats->incrementPagesFailed();

        return $tally;
    }

    /**
     * What a full walk that did not sweep proved about the incremental baseline, which it may
     * record in place of an absent or a stored one when it proves the pair's claim that the
     * app's rows match exactly N items as of T.
     *
     * It must prove three things. No page failed. It saw as many entries as the server's
     * unfiltered total. The library holds no row this run did not re-stamp, which is a row a
     * sweep would delete. A walk that proves the first two and not the third saw the whole
     * library and left rows of items the server removed, which only a sweep may settle.
     *
     * @param array{total: int, server_time: int}|null $baseline
     */
    private function sweeplessWalkProof(
        MediaServerSyncRun       $run,
        MediaServerLibrary       $library,
        ?MediaServerLibraryState $stored,
        ?array                   $baseline,
        IncrementalWalkTally     $tally,
        int                      $pagesFailedBefore,
    ): JellyfinFamilyFullWalkProof {
        if ($baseline === null || $run->stats->getPagesFailed() !== $pagesFailedBefore) {
            return JellyfinFamilyFullWalkProof::Nothing;
        }
        if ($tally->seen() !== $baseline['total']) {
            $this->logger->info(sprintf(
                'library "%s": the walk saw %s and the server counted %s before it, so no incremental baseline is recorded and the next scan walks it in full.',
                LogText::name($library->label),
                CountFormatter::withNoun($tally->seen(), 'item', 'items'),
                CountFormatter::withNoun($baseline['total'], 'item', 'items'),
            ), LogCategory::forClass(self::class));
            return JellyfinFamilyFullWalkProof::Nothing;
        }
        if ($this->sweepRepository->hasStaleRows($run->connectionId, $run->runNow, $library->id)) {
            $this->logger->debug(sprintf('library "%s": rows a sweep would delete remain, so a pass that does not sweep records no incremental baseline.', LogText::name($library->label)), LogCategory::forClass(self::class));
            return JellyfinFamilyFullWalkProof::CountButStaleRows;
        }
        $storedTotal = $stored !== null && $stored->hasIncrementalBaseline() ? $stored->walkedEntryTotal : null;
        $this->logger->verbose($storedTotal === null
            ? sprintf(
                'library "%s": the walk saw all %s items the server holds and left nothing to sweep, so it records the incremental baseline.',
                LogText::name($library->label),
                CountFormatter::format($tally->seen()),
            )
            : sprintf(
                'library "%s": the walk saw all %s items the server holds and left nothing to sweep, so its count replaces the %s stored.',
                LogText::name($library->label),
                CountFormatter::format($tally->seen()),
                CountFormatter::format($storedTotal),
            ), LogCategory::forClass(self::class));

        return JellyfinFamilyFullWalkProof::Count;
    }

    /**
     * Reads the intro and outro segments of the episodes of the TV libraries the pass walked
     * whose markers no read answered yet, see {@see readSegments()}, and the people of the titles
     * the walks wrote, see {@see readPeople()}.
     *
     * @param JellyfinFamilyWalkSession $session
     */
    public function finishWalks(object $session, MediaServerSyncRun $run): void
    {
        $this->readSegments($run, $session->segments->libraryIds());
        $this->readPeople($run, $session->userId);
    }

    /**
     * Fetches each already-synced title by its stored remote id rather than walking the
     * library that holds it.
     *
     * The freshness probe makes an unchanged library cost one request only on a plain scan.
     * A force refresh never probes, and a library that did change is walked in full.
     * Measured on a production server, refreshing three files walked Emby's entire TV
     * library in about 200 requests and 5m 18s, to decorate
     * one show.
     *
     * A targeted show is three requests, for the series item, its seasons and its episodes,
     * and a targeted movie is one, batched across movies. Both shapes were measured against
     * Jellyfin 10.11.11 and Emby 4.9.5.0: `/Items?Ids=…` returns the item with `Path`,
     * `MediaSources` and `ProviderIds` intact, and `ParentId=<seriesId>` scopes the recursive
     * listing to that series.
     *
     * @param array<int, MediaServerInScopeTitle> $resolved keyed by media_title_id
     * @param JellyfinFamilySyncOptions $options
     * @return list<MediaServerFetchedItem>
     */
    public function syncTargetedTitles(MediaServerSyncRun $run, array $resolved, object $options): array
    {
        $stats = $run->stats;
        $userId = $this->resolveAdministratorUserId($run);

        /** @var list<MediaServerFetchedItem> $fetched */
        $fetched = [];
        // Batched as a list of ids rather than `array_keys()` of the maps below. Emby's
        // remote ids are numeric strings, and PHP coerces a numeric-string array key to int,
        // so `array_keys()` would hand `getItemsByIds()` ints and `trim(int)` under
        // strict_types is a TypeError. Values are never coerced.
        /** @var list<string> $movieRemoteIds */
        $movieRemoteIds = [];
        // The two maps are read back with the same coerced keys they were written with, so
        // their key coercion changes nothing.
        /** @var array<string, int> $movieTitleIdByRemoteId */
        $movieTitleIdByRemoteId = [];
        /** @var array<string, string> $movieLibraryIdByRemoteId */
        $movieLibraryIdByRemoteId = [];
        // A list rather than a map keyed by title, because one title can hold a series in
        // two libraries and each is fetched.
        /** @var list<array{media_title_id: int, remote_id: string, remote_library_id: string}> $shows */
        $shows = [];

        foreach ($resolved as $mediaTitleId => $title) {
            foreach ($title['remote_items'] as $remoteItem) {
                $remoteId = $remoteItem['remote_id'];
                if (trim($remoteId) === '') {
                    continue;
                }
                // A satellite row with no remote_library_id is a partial row. The walk reads
                // the library from the container it is walking, and here that row is the
                // only source, so writing a null would blank a column the row already had.
                $libraryId = $remoteItem['remote_library_id'] ?? '';
                if (MediaKind::fromTitleKind($remoteItem['library_type']) === MediaKind::Movie) {
                    if (!isset($movieTitleIdByRemoteId[$remoteId])) {
                        $movieRemoteIds[] = $remoteId;
                    }
                    $movieTitleIdByRemoteId[$remoteId] = $mediaTitleId;
                    $movieLibraryIdByRemoteId[$remoteId] = $libraryId;
                } else {
                    $shows[] = ['media_title_id' => $mediaTitleId, 'remote_id' => $remoteId, 'remote_library_id' => $libraryId];
                }
            }
        }

        $targetedTotal = count($movieRemoteIds) + count($shows);
        $targetedDone = 0;
        $run->progress->advance(0, $targetedTotal, 'titles');

        // Movies are batched by id, so N movies cost ceil(N / batch) requests.
        foreach (array_chunk($movieRemoteIds, SettingsRegistry::JELLYFIN_FAMILY_TARGETED_ID_BATCH_SIZE) as $batch) {
            $run->progress->advance($targetedDone, $targetedTotal, 'titles');
            $pagesFailedBefore = $stats->getPagesFailed();
            $result = $this->apiClient->getItemsByIds($run->baseUrl, $run->token, $batch, false, self::listingUser($run, ['Movie'], $userId));
            $this->resultHandler->log($result, __METHOD__);
            if ($result->isFailure()) {
                $stats->failedRead($result);
                $targetedDone += count($batch);
                continue;
            }

            $items = $result->getValue();
            $this->writer->inPageTransaction($stats, function () use ($run, $items, $movieLibraryIdByRemoteId, $userId): void {
                foreach ($items as $item) {
                    $remoteId = JellyfinFamilyItemMapper::remoteId($item['Id'] ?? null);
                    if ($remoteId === null) {
                        continue;
                    }
                    $ctx = new JellyfinFamilyLibraryContext($movieLibraryIdByRemoteId[$remoteId] ?? '', 'movies', '', null, $userId);
                    $this->processMovieItem($run, $ctx, $item);
                }
            });

            // A movie id the server no longer returns is gone from it rather than an error.
            // It still counts as cleanly fetched, so the force sweep can remove its stale
            // satellite rows, and a plain pass looks for the title without the id. Jellyfin
            // replaces a renamed movie's item with one under a new id when it rescans.
            if ($stats->getPagesFailed() === $pagesFailedBefore) {
                $returned = [];
                foreach ($items as $item) {
                    $returnedId = JellyfinFamilyItemMapper::remoteId($item['Id'] ?? null);
                    if ($returnedId !== null) {
                        $returned[] = $returnedId;
                    }
                }
                foreach ($batch as $remoteId) {
                    $fetched[] = self::fetchedItem($movieTitleIdByRemoteId[$remoteId], $movieLibraryIdByRemoteId[$remoteId] ?? '');
                    if (!in_array($remoteId, $returned, true)) {
                        $stats->recordGoneTitle($movieTitleIdByRemoteId[$remoteId], $remoteId);
                    }
                }
            }
            $targetedDone += count($batch);
        }

        // Shows cost three requests each: the series item, its episodes and its seasons.
        foreach ($shows as $show) {
            $mediaTitleId = $show['media_title_id'];
            $run->progress->advance($targetedDone, $targetedTotal, 'titles');
            $targetedDone++;
            $pagesFailedBefore = $stats->getPagesFailed();
            $ctx = new JellyfinFamilyLibraryContext($show['remote_library_id'], 'tvshows', '', null, $userId);
            $this->readShowById($run, $ctx, $show['remote_id'], $mediaTitleId);

            if ($stats->getPagesFailed() === $pagesFailedBefore) {
                $fetched[] = self::fetchedItem($mediaTitleId, $show['remote_library_id']);
            }
        }
        $this->readSegments($run, [], array_values(array_filter(array_column($shows, 'media_title_id'), static fn(?int $id): bool => $id !== null)));
        // Read once every item is written, so a title held in two libraries takes its people
        // from the item that wins it.
        $this->readPeople($run, $userId);

        $run->progress->advance($targetedTotal, $targetedTotal, 'finishing up');

        return $fetched;
    }

    /**
     * Fills the Has Intro Marker and Has Credits Marker columns of Jellyfin episodes from the
     * server's media segments, an `Intro` segment for the first and an `Outro` one for the
     * second, for the episodes of the libraries or the titles named whose markers no read has
     * answered yet. Jellyfin has segments only when a plugin makes them, such as Chapter Segments
     * Provider from its own plugin catalog, so a server that lists no segment provider is not
     * asked, and its episodes' markers stay empty, as Emby's always do. A plain pass asks only
     * about the episodes of the titles in its {@see \App\MediaServer\Sync\MediaServerUpdateScope},
     * which are the titles the scan found or changed, and a pass that refreshes asks about every
     * episode left, as docs/LIBRARY_SCAN_CONTRACT.md "A pass writes only what changed" says. Each episode costs one
     * request, which is why a plain pass asks it once: a walk keeps the answer, see
     * {@see MediaServerEntryRepository::episodesWithUnknownMarkers()}. A pass that refreshes, which
     * is Scan & Update, also asks again about each episode answered with neither segment, because
     * Jellyfin makes an episode's segments when its Media Segment Scan reaches the episode, which
     * can be after Tabularr asked.
     * A request that fails leaves that episode unanswered, so the next pass asks again, and after
     * {@see SEGMENT_FAILURES_IN_A_ROW} failures in a row the pass asks about no more episodes,
     * because a server that fails them all would otherwise cost one failed request for each.
     *
     * @param list<string> $libraryIds
     * @param list<int> $titleIds
     */
    private function readSegments(MediaServerSyncRun $run, array $libraryIds, array $titleIds = []): void
    {
        if ($run->service->value !== 'jellyfin' || ($libraryIds === [] && $titleIds === []) || $run->stats->stoppedEarly()) {
            return;
        }
        $unknown = $this->entryRepository->episodesWithUnknownMarkers($run->connectionId, $libraryIds, $titleIds, $run->sweep);
        // A plain pass fills the titles the scan found or changed and leaves every other title's
        // empty columns for Scan & Update, so one new episode in a large library costs the
        // segment requests of its own show and not 90,000.
        if (!$run->updateScope->coversEveryTitle()) {
            $unknown = array_filter($unknown, fn(?int $titleId): bool => $titleId !== null && $this->writer->updatesTitle($run, $titleId));
        }
        $episodes = array_map(strval(...), array_keys($unknown));
        if ($episodes === []) {
            return;
        }
        $providers = $this->apiClient->getMediaSegmentProviders($run->baseUrl, $run->token);
        $this->resultHandler->log($providers, __METHOD__);
        if ($providers->isFailure() || $providers->getValue() === []) {
            $this->logger->debug(sprintf(
                '%s lists no media segment provider, so the intro and credits markers of %s stay empty.',
                LogText::name($run->serverName()),
                CountFormatter::withNoun(count($episodes), 'episode', 'episodes'),
            ), LogCategory::forClass(self::class));
            return;
        }
        $total = count($episodes);
        $failed = 0;
        $failedInARow = 0;
        $asked = 0;
        foreach ($episodes as $index => $remoteId) {
            if ($failedInARow >= self::SEGMENT_FAILURES_IN_A_ROW) {
                break;
            }
            if ($index % SettingsRegistry::JELLYFIN_FAMILY_SYNC_PAGE_SIZE === 0) {
                $run->progress->note(sprintf('reading media segments: %s of %s episodes', CountFormatter::format($index), CountFormatter::format($total)), $index / $total);
            }
            $asked++;
            $types = $this->apiClient->getMediaSegmentTypes($run->baseUrl, $run->token, $remoteId);
            if ($types->isFailure()) {
                $failed++;
                $failedInARow++;
                continue;
            }
            $failedInARow = 0;
            foreach ($this->entryRepository->updateEntryMarkers($run->connectionId, $remoteId, in_array('Intro', $types->getValue(), true), in_array('Outro', $types->getValue(), true), $run->runNow) as $entryId) {
                $run->stats->changedRows()->entry($entryId);
            }
            $run->stats->incrementEntriesEnriched();
        }
        $this->logger->verbose(sprintf(
            '%s: read the media segments of %s from %s%s%s.',
            LogText::name($run->serverName()),
            CountFormatter::withNoun($asked - $failed, 'episode', 'episodes'),
            implode(', ', $providers->getValue()),
            $failed > 0 ? sprintf(', and %s could not be read, so the next pass asks about them again', CountFormatter::withNoun($failed, 'episode', 'episodes')) : '',
            $asked < $total ? sprintf(', and %s %s not asked about, because %d requests in a row failed', CountFormatter::withNoun($total - $asked, 'episode', 'episodes'), $total - $asked === 1 ? 'was' : 'were', self::SEGMENT_FAILURES_IN_A_ROW) : '',
        ), LogCategory::forClass(self::class));
    }

    /**
     * A fetched item with its stored library. An empty library is null, which joins the
     * merge and is never swept.
     *
     * @return MediaServerFetchedItem
     */
    private static function fetchedItem(int $mediaTitleId, string $libraryId): array
    {
        return ['media_title_id' => $mediaTitleId, 'remote_library_id' => $libraryId !== '' ? $libraryId : null];
    }

    /**
     * Streams every item of one grain under an arbitrary container id, such as a series
     * rather than a library, one page at a time. The targeted analog of {@see eachItem()}.
     *
     * Pages are keyed by item id, so a list the server changes during the read is read once
     * more rather than failing the series, and only a second change counts as a failed page.
     * See {@see MediaServerSatelliteWriter::eachListedItem()}.
     *
     * @param list<string> $itemTypes
     * @param callable(array<array-key, mixed>): void $onItem
     */
    private function eachChildItem(MediaServerSyncRun $run, JellyfinFamilyLibraryContext $ctx, string $parentId, array $itemTypes, callable $onItem, bool $batchPageWrites = false): void
    {
        $this->writer->eachListedItem(
            $run->stats,
            SettingsRegistry::JELLYFIN_FAMILY_SYNC_PAGE_SIZE,
            fn(int $start): Result => $this->apiClient->getItems(
                $run->baseUrl,
                $run->token,
                $parentId,
                $itemTypes,
                $start,
                SettingsRegistry::JELLYFIN_FAMILY_SYNC_PAGE_SIZE,
                false,
                null,
                self::listingUser($run, $itemTypes, $ctx->userId),
                etag: $run->stats->keepsReadKeys(),
            ),
            static function (array $item) use ($onItem, $run): void {
                self::noteReadKey($run, $item);
                $onItem($item);
            },
            $batchPageWrites,
            static fn(array $item): ?string => JellyfinFamilyItemMapper::remoteId($item['Id'] ?? null),
            sprintf("%s's list of %s of the series with the ID %s", $run->serverName(), MediaServerWalkProgress::jellyfinUnit($itemTypes), $parentId),
        );
    }

    /**
     * Keeps the change key of a movie, episode, or track the pass read, which the stats keep only
     * when the pass serves Get Recent Changes from Managers and Servers, see
     * {@see \App\MediaServer\Support\MediaServerReadKeys}. A series, season, or album is in no
     * change the feed lists, and an item with no etag matches no change.
     *
     * @param array<array-key, mixed> $item
     */
    private static function noteReadKey(MediaServerSyncRun $run, array $item): void
    {
        if (!in_array(Cast::toString($item['Type'] ?? ''), ['Movie', 'Episode', 'Audio'], true)) {
            return;
        }
        $id = Cast::toString($item['Id'] ?? '');
        $etag = Cast::toString($item['Etag'] ?? '');
        if ($id !== '' && $etag !== '') {
            $run->stats->noteReadKey(JellyfinFamilyChangeFeed::changeKey($id, $etag));
        }
    }

    /**
     * Reads one show by the server's id for it in three requests: the series item, the episodes
     * under it, and its seasons. Each listing is parented on the show, never the library, so it
     * reads nothing of another show. The series item is asked for first, because Jellyfin answers
     * a listing under a parent id it no longer holds with HTTP 400, measured on 10.11.11 and
     * 12.4.0, where Emby answers an empty page. A series the server answers it no longer holds is
     * recorded gone for `$mediaTitleId`, which is the title a stored row links the show to, or
     * null for a show Tabularr holds no row of, and its episodes and seasons are not asked for.
     * Returns the title the show's episodes or that row name.
     */
    private function readShowById(MediaServerSyncRun $run, JellyfinFamilyLibraryContext $ctx, string $remoteId, ?int $mediaTitleId): ?int
    {
        $stats = $run->stats;
        /** @var array<string, int> $volumeIdBySeasonId */
        $volumeIdBySeasonId = [];
        /** @var array<string, int> $titleIdBySeriesId */
        $titleIdBySeriesId = [];
        /** @var array<string, int> $seasonNumbers */
        $seasonNumbers = [];

        // The series item first, which is written last, because writing it takes the title its
        // episodes name. A series the server no longer holds ends the read here.
        $seriesResult = $this->apiClient->getItemsByIds($run->baseUrl, $run->token, [$remoteId], false, $ctx->userId, series: true);
        $this->resultHandler->log($seriesResult, __METHOD__);
        $seriesItems = $seriesResult->isFailure() ? [] : $seriesResult->getValue();
        if ($seriesResult->isSuccess() && $seriesItems === []) {
            if ($mediaTitleId !== null) {
                $stats->recordGoneTitle($mediaTitleId, $remoteId);
            }

            return $mediaTitleId;
        }
        if ($seriesResult->isFailure()) {
            $stats->failedRead($seriesResult);
        }

        // The episodes under this series only.
        $this->eachChildItem($run, $ctx, $remoteId, ['Episode'], function (array $item) use ($run, $ctx, &$volumeIdBySeasonId, &$titleIdBySeriesId, &$seasonNumbers): void {
            $this->processEpisodeItem($run, $ctx, $item, $volumeIdBySeasonId, $titleIdBySeriesId, $seasonNumbers);
        }, batchPageWrites: true);

        // This series' seasons, into an in-memory map, so no transaction.
        /** @var array<string, array<array-key, mixed>> $seasonsById */
        $seasonsById = [];
        $this->eachChildItem($run, $ctx, $remoteId, ['Season'], static function (array $item) use (&$seasonsById): void {
            $id = JellyfinFamilyItemMapper::remoteId($item['Id'] ?? null);
            if ($id !== null) {
                $seasonsById[$id] = $item;
            }
        });

        if ($seriesItems !== []) {
            $this->writer->inPageTransaction($stats, function () use ($run, $ctx, $seriesItems, $titleIdBySeriesId, $mediaTitleId): void {
                $this->processSeriesItem($run, $ctx, $seriesItems[0], $titleIdBySeriesId, $mediaTitleId);
            });
        }

        $this->writeVolumes($run, $ctx, $volumeIdBySeasonId, $seasonsById, $seasonNumbers);

        return $mediaTitleId ?? ($titleIdBySeriesId[$remoteId] ?? null);
    }

    // The check of each show.

    /**
     * Checks a TV library whose count differs show by show, and reads again only the shows whose
     * count differs, in place of a walk of the whole library. Returns false when the library
     * must be walked in full after all, and true when this check took the library's place in
     * this run, whether or not it could record the count.
     *
     * One listing names every show with the number of episodes the server holds under it. A
     * show is read again when that number differs from the episodes Tabularr holds a file row of
     * for it, which {@see MediaServerTargetRepository::showEpisodeRows()} counts, unless it is
     * lower and equals the count the server gave when Tabularr last read the show, because the
     * episodes it lacks are then ones Tabularr does not track. A show Tabularr holds a row of and
     * the listing no longer names is read again by its id, which records it gone. A show whose
     * folder holds no title Tabularr tracks is left alone, because a server library can hold
     * folders Tabularr never scans. A file Tabularr's own scan finds deleted loses its file rows
     * at once, so a show that lost only that file matches the server without a read. A show
     * that holds a file Tabularr tracked since the last full walk and has no server row of yet
     * is read again whatever its count, because the server may have saved that episode before
     * the last read, which no filtered listing names, as {@see appScopeLacksDecorationSince()}
     * says for the whole library.
     *
     * A show that changed in the {@see SettingsRegistry::MEDIASERVER_SHOW_SETTLE_SECONDS} before
     * the server's count waits for the next run, because the server may still be reading it. A
     * pass that may remove rows removes the stale rows of each show it read again. The library's
     * count and watermark are recorded only when every show adds up: the listing was whole, its
     * counts add up to the library's count, every read finished, the rows were removed, and no
     * show waits. Otherwise the stored ones stay, so the next run checks the library again.
     *
     * The library is walked in full instead when the server gave no administrator to count as,
     * when the library has no full walk yet, when a show carries no count, when the listing does not add up to the
     * library's count, or when the shows to read again hold more than one page of episodes and
     * more than half of the library's, because the walk then costs about as much, as
     * {@see IncrementalWalkTally} decides for a filtered listing.
     *
     * @param array{total: int, server_time: int} $baseline
     */
    private function checkEachShow(
        MediaServerSyncRun           $run,
        JellyfinFamilyWalkSession    $session,
        JellyfinFamilyLibraryContext $ctx,
        MediaServerLibrary           $library,
        MediaServerLibraryState      $stored,
        array                        $baseline,
        int                          $pagesFailedBefore,
    ): bool {
        $userId = $session->userId;
        if ($userId === null) {
            $this->logger->info(sprintf('Library "%s": the server named no administrator to count the episodes of each show as, so the library is walked in full.', LogText::name($library->label)), LogCategory::forClass(self::class));
            return false;
        }
        /** @var int $watermark */
        $watermark = $stored->remoteSavedWatermark;
        $undecorated = $this->titlesLackingDecorationSince($run, $library, $stored->lastWalkedAt, $watermark);
        if ($undecorated === null) {
            $this->logger->info(sprintf(
                'Library "%s": Tabularr has no full walk of it to tell which files the server may have saved before the last read, so the library is walked in full.',
                LogText::name($library->label),
            ), LogCategory::forClass(self::class));
            return false;
        }
        $trackedThrough = $this->targetRepository->newestMediaFileId()->log($this->resultHandler, __METHOD__);

        // The listing of every show with its count, one request a page.
        LineChange::before($run->progress);
        $run->progress->note(MediaServerWalkProgress::stage($ctx->libraryName, 'counting the episodes of each show'));
        /** @var array<string, array{count: int|null, changed: int|null, path: string}> $listed keyed by '#' and the show's id, so a numeric id stays a string */
        $listed = [];
        $listingFailedBefore = $run->stats->getPagesFailed();
        $this->writer->eachListedItem(
            $run->stats,
            SettingsRegistry::JELLYFIN_FAMILY_SYNC_PAGE_SIZE,
            fn(int $start): Result => $this->apiClient->getSeriesCounts(
                $run->baseUrl,
                $run->token,
                $library->id,
                $userId,
                $start,
                SettingsRegistry::JELLYFIN_FAMILY_SYNC_PAGE_SIZE,
                $run->service->value === 'emby' ? JellyfinFamilyApiClient::WALK_ORDER_EMBY : JellyfinFamilyApiClient::WALK_ORDER,
            ),
            static function (array $item) use (&$listed): void {
                $id = JellyfinFamilyItemMapper::remoteId($item['Id'] ?? null);
                if ($id === null) {
                    return;
                }
                $changed = null;
                foreach (['DateLastMediaAdded', 'DateModified', 'DateCreated'] as $field) {
                    $time = self::serverTime($item[$field] ?? null);
                    if ($time !== null && ($changed === null || $time > $changed)) {
                        $changed = $time;
                    }
                }
                $listed['#' . $id] = [
                    'count'   => Cast::toIntOrNull($item['RecursiveItemCount'] ?? null),
                    'changed' => $changed,
                    'path'    => Cast::toString($item['Path'] ?? ''),
                ];
            },
            false,
            static fn(array $item): ?string => JellyfinFamilyItemMapper::remoteId($item['Id'] ?? null),
            sprintf("%s's list of the shows of %s", $run->serverName(), $ctx->libraryName),
        );
        if ($run->stats->getPagesFailed() !== $listingFailedBefore) {
            $this->logger->warning(sprintf(
                'Library "%s": Tabularr could not read the list of its shows with their episode counts, so this run reads nothing more of the library, and the next run checks it again.',
                LogText::name($library->label),
            ), LogCategory::forClass(self::class));
            return true;
        }
        $listedTotal = 0;
        foreach ($listed as $show) {
            if ($show['count'] === null) {
                $this->logger->info(sprintf('Library "%s": the server gave a show no episode count, so the library is walked in full.', LogText::name($library->label)), LogCategory::forClass(self::class));
                return false;
            }
            $listedTotal += $show['count'];
        }
        if ($listedTotal !== $baseline['total']) {
            $this->logger->info(sprintf(
                'Library "%s": the shows the server lists hold %s, and the library counted %s, so the library is walked in full.',
                LogText::name($library->label),
                CountFormatter::withNoun($listedTotal, 'episode', 'episodes'),
                CountFormatter::format($baseline['total']),
            ), LogCategory::forClass(self::class));
            return false;
        }

        $rows = $this->targetRepository->showEpisodeRows($run->connectionId, $library->id);
        if ($rows === null) {
            return false;
        }
        /** @var array<string, int|null> $toRead the title of each show to read again, keyed as $listed is */
        $toRead = [];
        $toReadEpisodes = 0;
        $waiting = 0;
        $settledBefore = $baseline['server_time'] - SettingsRegistry::MEDIASERVER_SHOW_SETTLE_SECONDS;
        foreach ($listed as $key => $show) {
            $count = (int) $show['count'];
            $row = $rows[substr($key, 1)] ?? null;
            if ($row === null) {
                $titleId = $this->liveTitleIdAtAnyPath($run, $show['path']);
                if ($titleId === null) {
                    continue;
                }
                $row = ['media_title_id' => $titleId, 'leaf_count' => null, 'rows' => 0];
            }
            $owed = isset($undecorated[$row['media_title_id']]);
            if (!$owed && ($row['rows'] === $count || ($row['rows'] < $count && $row['leaf_count'] === $count))) {
                continue;
            }
            if ($show['changed'] !== null && $show['changed'] > $settledBefore) {
                $waiting++;
                continue;
            }
            $toRead[$key] = $row['media_title_id'];
            $toReadEpisodes += $count;
        }
        foreach ($rows as $remoteId => $row) {
            if (!isset($listed['#' . $remoteId])) {
                $toRead['#' . $remoteId] = $row['media_title_id'];
            }
        }
        if ($toReadEpisodes > SettingsRegistry::JELLYFIN_FAMILY_SYNC_PAGE_SIZE && $toReadEpisodes * 2 > $baseline['total']) {
            $this->logger->info(sprintf(
                'Library "%s": the %s whose count differs hold %s of the %s in the library, so the library is walked in full, which costs about as much.',
                LogText::name($library->label),
                CountFormatter::withNoun(count($toRead), 'show', 'shows'),
                CountFormatter::withNoun($toReadEpisodes, 'episode', 'episodes'),
                CountFormatter::format($baseline['total']),
            ), LogCategory::forClass(self::class));
            return false;
        }

        // The shows whose count differs, each by its id.
        $readFailedBefore = $run->stats->getPagesFailed();
        $read = 0;
        /** @var list<array{media_title_id: int, remote_library_id: string}> $sweepable */
        $sweepable = [];
        foreach ($toRead as $key => $titleId) {
            $run->progress->note(MediaServerWalkProgress::stage($ctx->libraryName, sprintf('reading show %s of %s whose count differs', CountFormatter::format(++$read), CountFormatter::format(count($toRead)))));
            $titleId = $this->readShowById($run, $ctx, substr($key, 1), $titleId);
            if ($titleId !== null) {
                $sweepable[] = ['media_title_id' => $titleId, 'remote_library_id' => $library->id];
            }
        }
        $clean = $run->stats->getPagesFailed() === $readFailedBefore && $run->stats->getPagesFailed() === $pagesFailedBefore;

        // The stale rows of each show read again, on a pass that may remove them.
        $removed = 0;
        $mayRemove = $run->sweep || $session->sweepsAfterCountCheck;
        if ($clean && $mayRemove && $sweepable !== []) {
            $goneRows = $this->sweepRepository->removeGoneTitleRows($run->connectionId, $run->stats->getGoneRemoteIds())->log($this->resultHandler, __METHOD__);
            $swept = $this->sweepRepository->sweepStaleForTitleLibraries($run->connectionId, $run->runNow, $sweepable)->log($this->resultHandler, __METHOD__);
            $removed = ($goneRows->isSuccess() ? $goneRows->getValue() : 0) + ($swept->isSuccess() ? $swept->getValue() : 0);
            $run->stats->setSwept($run->stats->getSwept() + $removed);
            $run->stats->changedRows()->titles(array_column($sweepable, 'media_title_id'));
            $clean = $goneRows->isSuccess() && $swept->isSuccess();
        }

        $this->logger->verbose(sprintf(
            'Library "%s": the server lists %s, and Tabularr read again the %s whose count differs and removed %s of episodes the server no longer holds%s.',
            LogText::name($library->label),
            CountFormatter::withNoun(count($listed), 'show', 'shows'),
            CountFormatter::withNoun(count($toRead), 'show', 'shows'),
            CountFormatter::withNoun($removed, 'row', 'rows'),
            $waiting === 0 ? '' : sprintf(', and %s that changed in the last %d minutes wait for the next run', CountFormatter::withNoun($waiting, 'show', 'shows'), intdiv(SettingsRegistry::MEDIASERVER_SHOW_SETTLE_SECONDS, 60)),
        ), LogCategory::forClass(self::class));

        $unsettled = match (true) {
            !$clean                         => 'a read of a show did not finish',
            $waiting > 0                    => 'a show changed too recently to be read',
            $sweepable !== [] && !$mayRemove => 'this run removes no rows, so the shows it read again may keep rows of episodes the server removed',
            default                         => null,
        };
        if ($unsettled !== null) {
            $this->logger->info(sprintf('Library "%s": %s, so the stored count stays, and the next run checks the library again.', LogText::name($library->label), $unsettled), LogCategory::forClass(self::class));
            return true;
        }

        if ($trackedThrough->isSuccess()) {
            $this->recordFileAbsences($run, $library, $stored->lastWalkedAt, $watermark, $trackedThrough->getValue());
        }
        $this->libraryRepository->updateIncrementalBaseline($run->connectionId, $library->id, $baseline['server_time'], $baseline['total'], $run->runNow)
            ->log($this->resultHandler, __METHOD__);
        $run->stats->incrementSectionsFresh();

        return true;
    }

    /** A server's date as a Unix time, or null when it gives none. */
    private static function serverTime(mixed $value): ?int
    {
        $text = trim(Cast::toString($value));
        if ($text === '') {
            return null;
        }
        return DbClock::parse($text);
    }

    /** The title Tabularr tracks in a show's folder on the server, read as each local path it may be. */
    private function liveTitleIdAtAnyPath(MediaServerSyncRun $run, string $remotePath): ?int
    {
        if (trim($remotePath) === '') {
            return null;
        }

        return $this->targetRepository->liveTitleIdAtAnyPath(array_values($run->pathMapper->toLocalCandidates($remotePath)));
    }

    /**
     * The titles of this library that hold a file {@see appScopeLacksDecorationSince()} counts,
     * keyed by title id, or null when the library has no full walk to count from or a read
     * failed, so the caller walks the library in full. Each such file may be an episode the
     * server saved before the last read, so the check of each show reads its show again.
     *
     * @return array<int, true>|null
     */
    private function titlesLackingDecorationSince(MediaServerSyncRun $run, MediaServerLibrary $library, ?string $lastWalkedAt, int $savedWatermark): ?array
    {
        if ($lastWalkedAt === null || $lastWalkedAt === '') {
            return null;
        }
        $titles = [];
        foreach ($library->locations as $location) {
            foreach ($run->pathMapper->toLocalCandidates($location) as $candidate) {
                foreach ($run->servedPaths->within($candidate) as $local) {
                    $cover = $run->walkCover;
                    $counts = $cover === null || $cover->fills($local) ? null : $cover->counts(...);
                    $found = $this->targetRepository->titlesWithUndecoratedFilesAddedSince($run->connectionId, $run->service, $local, $lastWalkedAt, $savedWatermark, time(), $counts)
                        ->log($this->resultHandler, __METHOD__);
                    if ($found->isFailure()) {
                        return null;
                    }
                    $titles += $found->getValue();
                }
            }
        }

        return $titles;
    }

    // Incremental walk.

    /**
     * The pre-walk probe: how many entry-grain items the library holds right now, and
     * the server's clock at that instant. Null when either is unavailable.
     *
     * Both halves or neither, which is invariant 2. A total with no server clock cannot
     * anchor a `MinDateLastSaved`, and a clock with no total leaves the next filtered walk
     * unable to prove it missed no deletion. Half a baseline is a walk that reports success
     * without checking anything.
     *
     * @return array{total: int, server_time: int}|null
     */
    private function probeIncrementalBaseline(MediaServerSyncRun $run, MediaServerLibrary $library, string $entryGrain): ?array
    {
        $probe = $this->apiClient->probeLibraryTotal($run->baseUrl, $run->token, $library->id, [$entryGrain]);
        $this->resultHandler->log($probe, __METHOD__);
        if ($probe->isFailure()) {
            $this->logger->debug(sprintf(
                'library "%s": count probe failed — no incremental baseline this run. %s',
                LogText::name($library->label),
                $probe->getMessage(),
            ), LogCategory::forClass(self::class));
            return null;
        }

        $payload = $probe->getValue();
        $serverTime = $payload['server_time'];
        if ($serverTime === null) {
            // No usable server clock. Falling back to this host's would substitute a
            // different clock domain for the one MinDateLastSaved is evaluated in, and the
            // error would be the host-to-host skew, invisible and permanent once written.
            $this->logger->debug(sprintf(
                'library "%s": server sent no usable Date header — no incremental baseline this run.',
                LogText::name($library->label),
            ), LogCategory::forClass(self::class));
            return null;
        }

        return ['total' => $payload['total'], 'server_time' => $serverTime];
    }

    /**
     * Attempts the filtered walk, and says whether it completed and proved itself complete, or
     * why the caller must fall back to a full walk.
     *
     * The filtered walk has to establish three things.
     *
     * 1. No page failed, which is the rule a full walk follows, because a partial fetch may
     *    not advance anything.
     * 2. Nothing was deleted, meaning `total_now === total_then + additions`; see
     *    {@see IncrementalWalkTally}. The filter cannot surface a removal, so the item count
     *    is the only evidence available, and any discrepancy, whether a deletion, a missed
     *    addition or a server that mis-stamped an item, lands on the same side of the
     *    equation and forces the full walk.
     * 3. Nothing the app tracks is left undecorated that the server may have saved before the
     *    stored watermark. A file this app registered after the last full walk may map to a
     *    server item saved years ago, which `MinDateLastSaved` never returns.
     *    {@see appScopeLacksDecorationSince()} checks that, and it runs after the walk so the
     *    walk's own upserts count. A file written after the watermark cannot be such an item,
     *    and a file that accompanies media gets no row, so neither counts.
     *
     * Failing any of them re-walks the library in full during the same pass. That is
     * wasteful and never wrong, because every upsert on this path is idempotent and the
     * filtered attempt's writes are re-made.
     *
     * A filtered listing longer than one page whose first page says it holds more than half of
     * the library's items goes to the full walk at once, because the full walk reads the whole library about as fast
     * as the filtered walk reads that part of it, and the count check would send it there after.
     * While a server saved its whole library again, TV Shows spent 6 minutes on a filtered walk
     * of two thirds of the items before it walked them all.
     *
     * @param array{total: int, server_time: int}|null $baseline
     */
    private function tryIncrementalWalk(
        MediaServerSyncRun           $run,
        JellyfinFamilyLibraryContext $ctx,
        MediaServerLibrary           $library,
        ?MediaServerLibraryState     $stored,
        ?array                       $baseline,
        bool                         $fullWalk,
        int                          $pagesFailedBefore,
        int                          $movesBefore,
    ): JellyfinFamilyFilteredWalk {
        if ($fullWalk) {
            $this->logger->debug(sprintf('library "%s": deep refresh requested — full walk.', LogText::name($library->label)), LogCategory::forClass(self::class));
            return JellyfinFamilyFilteredWalk::NotProven;
        }
        if ($baseline === null) {
            return JellyfinFamilyFilteredWalk::NotProven;
        }
        if ($stored === null || !$stored->hasIncrementalBaseline()) {
            $this->logger->debug(sprintf('library "%s": no stored incremental baseline — full walk%s.', LogText::name($library->label), $run->sweep ? ' (this run seeds one)' : ''), LogCategory::forClass(self::class));
            return JellyfinFamilyFilteredWalk::NotProven;
        }
        /** @var int $watermark */
        $watermark = $stored->remoteSavedWatermark;
        /** @var int $storedTotal */
        $storedTotal = $stored->walkedEntryTotal;

        // The overlap margin applies to the outgoing bound only. The stored watermark stays
        // raw because the tally compares against it, and margining both would count items
        // already in $storedTotal as additions, breaking the arithmetic in the direction
        // that hides deletions.
        $bound = gmdate('Y-m-d\TH:i:s.000\Z', max(0, $watermark - SettingsRegistry::MEDIASERVER_INCREMENTAL_WALK_OVERLAP_SECONDS));
        $tally = new IncrementalWalkTally($watermark, $baseline['total'], SettingsRegistry::JELLYFIN_FAMILY_SYNC_PAGE_SIZE);

        // Read before the listing, so a file with no greater id was tracked before any page of it.
        $trackedThrough = $this->targetRepository->newestMediaFileId()->log($this->resultHandler, __METHOD__);
        $this->walkByType($run, $ctx->withMinDateLastSaved($bound), $tally);

        if ($tally->turnedDownTheListing()) {
            $this->logger->info(sprintf(
                'Library "%s": the items saved since the last read are more than half of the %s items the server holds, so the library is walked in full at once.',
                LogText::name($library->label),
                CountFormatter::format($baseline['total']),
            ), LogCategory::forClass(self::class));
            return JellyfinFamilyFilteredWalk::MostOfLibrary;
        }

        if ($run->stats->getPagesFailed() !== $pagesFailedBefore) {
            $this->logger->warning(sprintf(
                'Library "%s": a full walk runs because a page failed during the incremental walk.',
                LogText::name($library->label),
            ), LogCategory::forClass(self::class));
            return JellyfinFamilyFilteredWalk::NotProven;
        }

        if ($run->stats->getListingsMoved() !== $movesBefore) {
            $this->logger->info(sprintf(
                'Library "%s": the server changed the listing during the incremental walk, so the library is walked in full.',
                LogText::name($library->label),
            ), LogCategory::forClass(self::class));
            return JellyfinFamilyFilteredWalk::NotProven;
        }

        $additions = $tally->additions();
        // An item moved in with an old file time carries an old DateCreated, so the tally took
        // it for an edit. Each one Tabularr first stored after the baseline is an addition too,
        // see IncrementalWalkTally. It is read even when the count adds up without it, because
        // such an item would otherwise balance the count of an item the server removed.
        if ($tally->oldItemIds() !== []) {
            $movedIn = $this->targetRepository->countItemsFirstStoredAfter($run->connectionId, $library->id, $tally->oldItemIds());
            if ($movedIn > 0) {
                $this->logger->debug(sprintf(
                    'library "%s": %s of the items saved since the last read carry a file time older than it and were first read after it, so they count as new.',
                    LogText::name($library->label),
                    CountFormatter::format($movedIn),
                ), LogCategory::forClass(self::class));
            }
            $additions += $movedIn;
        }
        $expectedTotal = $storedTotal + $additions;
        if ($expectedTotal !== $baseline['total']) {
            $this->logger->info(self::countMismatchMessage($library->label, $storedTotal, $additions, $baseline['total']), LogCategory::forClass(self::class));
            if ($library->type !== 'tvshows' && $baseline['total'] > $expectedTotal
                && $this->awaitsUnsavedItems($run, $library, $tally, $watermark - SettingsRegistry::MEDIASERVER_INCREMENTAL_WALK_OVERLAP_SECONDS, $baseline['total'] - $expectedTotal)) {
                return JellyfinFamilyFilteredWalk::AwaitsUnsavedItems;
            }
            return JellyfinFamilyFilteredWalk::CountDiffers;
        }

        if ($this->appScopeLacksDecorationSince($run, $library, $stored->lastWalkedAt, $watermark)) {
            $this->logger->info(sprintf(
                'library "%s": files tracked since the last full walk are still undecorated, and the server may have saved them before the last read — full walk.',
                LogText::name($library->label),
            ), LogCategory::forClass(self::class));
            return JellyfinFamilyFilteredWalk::NotProven;
        }

        if ($trackedThrough->isSuccess()) {
            $this->recordFileAbsences($run, $library, $stored->lastWalkedAt, $watermark, $trackedThrough->getValue());
        }

        // The narrow update rather than upsertLibraryState(), because a filtered walk may
        // advance the resume point and the reconciled total and nothing else.
        // `last_walked_at` still means last seen in full, which is what the app-scope check
        // reads, and the remote_* stamp trio belongs to the plain-scan gate.
        $this->libraryRepository->updateIncrementalBaseline(
            $run->connectionId,
            $library->id,
            $baseline['server_time'],
            $baseline['total'],
            $run->runNow,
        )->log($this->resultHandler, __METHOD__);

        $run->stats->incrementSectionsFresh();
        $this->logger->verbose(sprintf(
            'library "%s": incremental walk complete — %s (%d new) of %s, no full re-read needed.',
            LogText::name($library->label),
            CountFormatter::withNoun($tally->seen(), 'changed item', 'changed items'),
            $tally->additions(),
            CountFormatter::format($baseline['total']),
        ), LogCategory::forClass(self::class));

        return JellyfinFamilyFilteredWalk::Proven;
    }

    /**
     * Whether any media file the app started tracking under this library and the run's served
     * paths since its last full walk still has no satellite row for this connection and may be
     * an item the server saved before `$savedWatermark`, the watermark the filtered walk read from.
     *
     * A timestamp filter cannot close this gap. `MinDateLastSaved` selects on when the
     * server last saved an item, which says nothing about when this app first saw the file.
     * Import a decade-old album today and the server's copy is still decade-old, outside
     * every future filter window, and matched-only decoration happens during a walk.
     * {@see MediaServerTargetRepository::hasUndecoratedFilesAddedSince()} says which files
     * cannot be such an item and are left out.
     *
     * When the scan read the server's change feed up to the present, the run's
     * {@see MediaServerWalkCover} leaves out a file whose title the feed did not name, because
     * the server has not scanned it yet and no walk can find it. A library the scan fills for
     * the first time on this server keeps every file, because a first fill exists to find what
     * the server held before Tabularr tracked it.
     */
    private function appScopeLacksDecorationSince(MediaServerSyncRun $run, MediaServerLibrary $library, ?string $lastWalkedAt, int $savedWatermark): bool
    {
        if ($lastWalkedAt === null || $lastWalkedAt === '') {
            return true;
        }
        foreach ($library->locations as $location) {
            foreach ($run->pathMapper->toLocalCandidates($location) as $candidate) {
                foreach ($run->servedPaths->within($candidate) as $local) {
                    $cover = $run->walkCover;
                    $counts = $cover === null || $cover->fills($local) ? null : $cover->counts(...);
                    if ($this->targetRepository->hasUndecoratedFilesAddedSince($run->connectionId, $run->service, $local, $lastWalkedAt, $savedWatermark, time(), $counts)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Keeps each file of this library that the proven filtered walk found the server had not
     * scanned yet, so the check above leaves it out after later walks move the watermark past it,
     * until the server lists it. See
     * {@see MediaServerTargetRepository::recordFileAbsences()} for which files the walk proves.
     */
    private function recordFileAbsences(MediaServerSyncRun $run, MediaServerLibrary $library, ?string $lastWalkedAt, int $savedWatermark, int $trackedThroughId): void
    {
        if ($lastWalkedAt === null || $lastWalkedAt === '') {
            return;
        }
        foreach ($library->locations as $location) {
            foreach ($run->pathMapper->toLocalCandidates($location) as $candidate) {
                foreach ($run->servedPaths->within($candidate) as $local) {
                    $this->targetRepository->recordFileAbsences($run->connectionId, $run->service, $local, $lastWalkedAt, $savedWatermark, $trackedThroughId, time())
                        ->log($this->resultHandler, __METHOD__);
                }
            }
        }
    }

    // Artist-scoped music pass.

    /**
     * Fetches only the artists the scan touched rather than walking the music library.
     * Returns whether it ran and proved it covered every album in scope.
     *
     * A music library needs its own narrowing. The incremental walk narrows by time, and a
     * first sync has no watermark to narrow with, so the run that costs the most is the one
     * with no filter available. Measured on a production server on 2026-08-11, seeding
     * three libraries from empty: the music scan spent 87 of its 90 minutes inside two
     * media-server walks, enumerating every track to keep the few that belong to the
     * seven artist folders it had just scanned. Plex did the same work in 79 seconds, so
     * this per-item cost is the Jellyfin family's alone.
     *
     * Narrowing by artist needs no prior state, because the scan knows which folders it
     * walked. Measured against the completed walk's own output on 2026-08-12: an identical
     * result with 0 missing and 0 extra, in 3.9 s on Jellyfin and 4.4 s on Emby.
     *
     * The pass proves itself rather than being trusted. The filter is tag-based and the
     * scope is folder-based, and those disagree when an album sits in one artist's folder
     * while credited to someone else, and when the server has split one artist into several
     * entities. Emby had two "Sharon Cuneta", and taking either one alone loses a whole
     * album. Both failures return fewer items with an HTTP 200, so nothing downstream
     * notices. {@see MediaServerTargetRepository::albumTitleIdsInScope()} is the answer:
     * the pass declares which titles it must come home with, and anything short falls back
     * to the full walk.
     *
     * An album whose live files are all newer than `$scannedThrough`, the library's scan time
     * as {@see MediaServerScanTime::isNewerThanTheScan()} reads it, is one the server cannot
     * list yet, so the pass does not wait for it. Its files stay without a row of this server,
     * and the scan records them waiting on the server's next scan of the library, as it does a
     * new movie's files, see {@see \App\MediaServer\Sync\MediaServerOwedReads::recordMisses()}.
     * Waiting for it would send a large music library to the full walk at every scan that
     * reads the album until the server scans it. An album older than the scan time still sends
     * the library to the walk, because its absence then means the server dropped it or credits
     * it to another artist. An artist folder the server has no artist for walks the library the
     * same way, unless every album under it is new.
     *
     * The fallback re-does this pass's writes, as the incremental walk's does, because every
     * upsert here is idempotent, so a failed attempt is wasteful and never wrong.
     *
     * Like the incremental walk, a successful pass stamps nothing. It saw a slice of a
     * library, so it may not advance `last_walked_at`, may not seed an incremental baseline
     * because it never counted the library, and its library must not join the sweep scope.
     *
     * @param list<string> $scopePaths
     */
    private function tryArtistScopedMusicWalk(
        MediaServerSyncRun           $run,
        JellyfinFamilyLibraryContext $ctx,
        MediaServerLibrary           $library,
        array                        $scopePaths,
        bool                         $fullWalk,
        int                          $pagesFailedBefore,
        int                          $movesBefore,
        ?int                         $scannedThrough,
        ?string                      $lastWalkedAt,
    ): bool {
        if ($fullWalk) {
            // A deep refresh is the one pass that exists to re-read everything and sweep.
            // Narrowing it would leave nothing that reconciles against the server.
            return false;
        }

        $scoped = MediaServerArtistFolders::inScope($library, $run->pathMapper, $scopePaths);
        if ($scoped['folders'] === []) {
            $this->logger->debug(sprintf(
                'library "%s": scope does not resolve to artist folders — full walk.',
                LogText::name($library->label),
            ), LogCategory::forClass(self::class));
            return false;
        }
        if (count($scoped['folders']) > SettingsRegistry::MEDIASERVER_MAX_SCOPED_MUSIC_ARTISTS) {
            $this->logger->debug(sprintf(
                'library "%s": %s in scope exceeds the scoped-pass bound of %d — full walk.',
                LogText::name($library->label),
                CountFormatter::withNoun(count($scoped['folders']), 'artist folder', 'artist folders'),
                SettingsRegistry::MEDIASERVER_MAX_SCOPED_MUSIC_ARTISTS,
            ), LogCategory::forClass(self::class));
            return false;
        }

        $expected = $this->targetRepository->albumTitleIdsInScope($scoped['scope']);
        if ($expected === []) {
            // Nothing to check the result against, including when the lookup itself failed,
            // which returns [] for this reason. A pass that cannot be falsified is not
            // believed.
            $this->logger->debug(sprintf(
                'library "%s": no album titles in scope to verify a scoped pass against — full walk.',
                LogText::name($library->label),
            ), LogCategory::forClass(self::class));
            return false;
        }

        $waiting = $this->albumsNewerThanTheScan($expected, $scannedThrough, $run->walkCover);
        $expected = array_diff_key($expected, $waiting);
        if ($waiting !== []) {
            $this->logger->verbose(sprintf(
                'library "%s": %s in scope %s only files newer than the server\'s last scan of the library, so the library is not walked in full when the server does not list %s yet: %s',
                LogText::name($library->label),
                CountFormatter::withNoun(count($waiting), 'album', 'albums'),
                count($waiting) === 1 ? 'holds' : 'hold',
                count($waiting) === 1 ? 'it' : 'them',
                ListWords::firstAndMore(array_values($waiting)),
            ), LogCategory::forClass(self::class));
        }

        LineChange::before($run->progress);
        $run->progress->note(MediaServerWalkProgress::stage($ctx->libraryName, 'looking up artists on the server'));
        $artistIds = $this->resolveScopedArtistIds(
            $run,
            $ctx,
            $scoped['folders'],
            $library->label,
            self::foldersHoldingOnlyNewAlbums($scoped['folders'], $scoped['paths'], $expected, $waiting),
        );
        if ($artistIds === null) {
            return false;
        }

        $touchedBefore = $this->titleIdSet($run->stats->getTouchedTitleIds());
        // No artist id is left when every folder in scope holds only new albums, and a listing
        // with no artist filter would be the whole library.
        if ($artistIds !== []) {
            $this->walkMusic($run, $ctx->withAlbumArtistIds($artistIds), null);
        }

        if ($run->stats->getPagesFailed() !== $pagesFailedBefore) {
            $this->logger->warning(sprintf(
                'Library "%s": a full walk runs because a page failed during the artist-scoped pass.',
                LogText::name($library->label),
            ), LogCategory::forClass(self::class));
            return false;
        }
        if ($run->stats->getListingsMoved() !== $movesBefore) {
            $this->logger->info(sprintf(
                'Library "%s": the server changed the listing during the artist-scoped pass, so the library is walked in full.',
                LogText::name($library->label),
            ), LogCategory::forClass(self::class));
            return false;
        }

        // The delta this pass produced rather than the run's running total. The stats
        // accumulate across every library of the connection, so a title another library
        // touched would otherwise read as covered here without this pass fetching it.
        $touchedNow = $this->titleIdSet($run->stats->getTouchedTitleIds());
        $missing = [];
        foreach ($expected as $titleId => $titlePath) {
            if (!isset($touchedNow[$titleId]) || isset($touchedBefore[$titleId])) {
                $missing[] = $titlePath;
            }
        }
        if ($missing !== []) {
            $this->logger->verbose(sprintf(
                'library "%s": artist-scoped pass covered %s of %s in scope — walking in full. Uncovered: %s',
                LogText::name($library->label),
                CountFormatter::format(count($expected) - count($missing)),
                CountFormatter::withNoun(count($expected), 'album', 'albums'),
                ListWords::firstAndMore($missing),
            ), LogCategory::forClass(self::class));
            if (count($missing) > ListWords::LISTED) {
                $this->logger->verbose(sprintf('library "%s": every uncovered album: %s', LogText::name($library->label), implode(', ', $missing)), LogCategory::forClass(self::class));
            }
            return false;
        }
        // An album newer than the server's last scan need not come back, but one that did is an
        // album the server has read, so its tracks are compared as well.
        $listedNew = [];
        foreach ($waiting as $titleId => $titlePath) {
            if (isset($touchedNow[$titleId]) && !isset($touchedBefore[$titleId])) {
                $listedNew[$titleId] = $titlePath;
            }
        }
        if (!$this->readAlbumsThatCameBackShort($run, $ctx, $library, $expected + $listedNew, $scannedThrough, $lastWalkedAt, $pagesFailedBefore, $movesBefore)) {
            return false;
        }

        $run->stats->incrementSectionsFresh();
        $this->logger->verbose(sprintf(
            'library "%s": artist-scoped pass complete — %s across %s (%s), no full walk needed.%s',
            LogText::name($library->label),
            CountFormatter::withNoun(count($expected), 'album', 'albums'),
            CountFormatter::withNoun(count($scoped['folders']), 'artist folder', 'artist folders'),
            CountFormatter::withNoun(count($artistIds), 'server artist ID', 'server artist IDs'),
            $waiting === [] ? '' : sprintf(
                ' %s newer than the server\'s last scan %s not required to come back, and a file of %s the server did not list waits for its next scan.',
                CountFormatter::withNoun(count($waiting), 'album', 'albums'),
                count($waiting) === 1 ? 'was' : 'were',
                count($waiting) === 1 ? 'it' : 'theirs',
            ),
        ), LogCategory::forClass(self::class));

        return true;
    }

    /**
     * Reads once more, each by its own ID, the server's albums that came back short of tracks,
     * and answers whether the artist-scoped pass may then count the library as read.
     *
     * A listing by album artist leaves out a track the server credits to another album artist,
     * as Emby does for a track with a guest artist, so the album comes back with its other
     * tracks and counted as read. Each album in scope is therefore compared with the tracks the
     * server listed, and the pass owes a read to the server's album that holds a missing track,
     * which it makes here. One title can hold several of the server's albums, so the album is
     * the one the server gives for a track it listed in the same folder, which one request for
     * those tracks by their IDs answers. A track newer than the server's last scan of the library
     * may not be on the server yet, so it waits as a new album does, unless the server listed a
     * track of the album at least as new, which shows the server read the folder after the track
     * was written. A track Tabularr tracked before the library's last full walk is not counted,
     * because that walk settled whether the server lists it, as the incremental walk's check of
     * the files added since that walk does. An album still short after its read, a folder with no
     * listed track to find its album by, more albums than the pass reads one at a time, and a
     * read that failed or moved send the library to the full walk. See
     * docs/LIBRARY_SCAN_CONTRACT.md "Fetching less is only allowed".
     *
     * @param array<int, string> $expected the albums in scope that must come back, by title id
     */
    private function readAlbumsThatCameBackShort(
        MediaServerSyncRun           $run,
        JellyfinFamilyLibraryContext $ctx,
        MediaServerLibrary           $library,
        array                        $expected,
        ?int                         $scannedThrough,
        ?string                      $lastWalkedAt,
        int                          $pagesFailedBefore,
        int                          $movesBefore,
    ): bool {
        $short = $this->albumsShortOfTracks($run, $expected, $scannedThrough, $lastWalkedAt);
        if ($short === null) {
            $this->logger->debug(sprintf('library "%s": the tracks of the albums in scope could not be compared with the server\'s listing, so the library is walked in full.', LogText::name($library->label)), LogCategory::forClass(self::class));
            return false;
        }
        if ($short === []) {
            return true;
        }
        $paths = array_values(array_intersect_key($expected, $short));
        $siblings = [];
        foreach ($short as $trackIds) {
            $siblings = [...$siblings, ...($trackIds ?? [])];
        }
        $siblings = array_values(array_unique($siblings));
        if (in_array(null, $short, true) || count($siblings) > SettingsRegistry::MEDIASERVER_MAX_SCOPED_MUSIC_ARTISTS) {
            $this->logger->verbose(sprintf(
                'library "%s": %s came back short of tracks, and the pass cannot find the server\'s album of each missing track, so the library is walked in full: %s',
                LogText::name($library->label),
                CountFormatter::withNoun(count($short), 'album', 'albums'),
                ListWords::firstAndMore($paths),
            ), LogCategory::forClass(self::class));
            return false;
        }
        $albumIds = [];
        $this->fetchItemsByIds($run, $ctx, 'tracks', $siblings, false, static function (array $item) use (&$albumIds): void {
            $albumId = JellyfinFamilyItemMapper::albumId($item);
            if ($albumId !== null) {
                $albumIds[$albumId] = true;
            }
        });
        if ($run->stats->getPagesFailed() !== $pagesFailedBefore || $albumIds === []) {
            $this->logger->warning(sprintf(
                'Library "%s": a full walk runs because the server did not answer which album holds the tracks beside a missing track.',
                LogText::name($library->label),
            ), LogCategory::forClass(self::class));
            return false;
        }
        $this->logger->verbose(sprintf(
            'library "%s": %s came back short of tracks from the listing by album artist, so the server\'s %s holding the missing tracks %s read by ID: %s',
            LogText::name($library->label),
            CountFormatter::withNoun(count($short), 'album', 'albums'),
            CountFormatter::withNoun(count($albumIds), 'album', 'albums'),
            count($albumIds) === 1 ? 'is' : 'are',
            ListWords::firstAndMore($paths),
        ), LogCategory::forClass(self::class));
        foreach (array_keys($albumIds) as $albumId) {
            $this->walkMusic($run, $ctx->withParentId((string) $albumId), null);
        }
        if ($run->stats->getPagesFailed() !== $pagesFailedBefore || $run->stats->getListingsMoved() !== $movesBefore) {
            $this->logger->warning(sprintf(
                'Library "%s": a full walk runs because the read of an album by its own ID failed or the listing changed during it.',
                LogText::name($library->label),
            ), LogCategory::forClass(self::class));
            return false;
        }
        $still = $this->albumsShortOfTracks($run, array_intersect_key($expected, $short), $scannedThrough, $lastWalkedAt);
        if ($still !== []) {
            $this->logger->verbose(sprintf(
                'library "%s": %s still short of tracks after the read by its own ID, so the library is walked in full: %s',
                LogText::name($library->label),
                CountFormatter::withNoun(count($still ?? $short), 'album is', 'albums are'),
                ListWords::firstAndMore(array_values(array_intersect_key($expected, $still ?? $short))),
            ), LogCategory::forClass(self::class));
            return false;
        }

        return true;
    }

    /**
     * The albums of `$expected` with a track this connection holds no file row of, that Tabularr
     * tracked after the library's last full walk, and that the server can hold, which is a track
     * not newer than its last scan of the library or not newer than a track of the album it
     * listed, keyed by title id, each with the server's IDs of one listed track in each folder
     * that holds a missing track, or null when such a folder has no listed track. A failed read
     * is null.
     *
     * @param array<int, string> $expected
     * @return array<int, list<string>|null>|null
     */
    private function albumsShortOfTracks(MediaServerSyncRun $run, array $expected, ?int $scannedThrough, ?string $lastWalkedAt): ?array
    {
        $unlisted = $this->targetRepository->albumsWithUnlistedTracks($run->connectionId, array_keys($expected), $lastWalkedAt);
        if ($unlisted === null) {
            return null;
        }
        $short = [];
        foreach ($unlisted as $titleId => $album) {
            $serverReadIt = $album['newest_listed'] !== null && $album['oldest'] <= $album['newest_listed'];
            if (!$serverReadIt && $scannedThrough !== null && MediaServerScanTime::isNewerThanTheScan($album['oldest'], $scannedThrough)) {
                continue;
            }
            $short[$titleId] = $album['listed_beside'];
        }

        return $short;
    }

    /**
     * The library's scan time, the later of the one its last complete walk stored and the one
     * the server reports now, or null when neither gives one. The stored time alone is not
     * enough, because a walk that read no probe, as Scan & Update's does, stores a state with
     * no time. The later time is the safer one, because an album is then taken as new only
     * when its files are newer than every file the server added since that walk too.
     */
    private function libraryScanTime(?MediaServerLibraryState $stored, ?MediaServerLibraryState $reported): ?int
    {
        $times = [];
        foreach ([$stored, $reported] as $state) {
            $time = $state === null ? null : $this->libraryScannedThrough($state);
            if ($time !== null) {
                $times[] = $time;
            }
        }

        return $times === [] ? null : max($times);
    }

    /**
     * The albums of `$expected` whose live files are all newer than the library's scan time,
     * as `media_title_id => title_path`. A failed read of the files' times leaves none out.
     *
     * An album whose folder the server's change feed named, read up to the present by the scan
     * this pass serves, is one the server has scanned, so it is not left out, however new its
     * files are. When it does not come back from the read of its folder's artist, the server
     * credits it to another artist, and the library is walked at once rather than once its files
     * are an hour older than the server's newest file. Without a feed read up to the present the
     * time alone decides, as before.
     *
     * @param array<int, string> $expected
     * @return array<int, string>
     */
    private function albumsNewerThanTheScan(array $expected, ?int $scannedThrough, ?MediaServerWalkCover $cover): array
    {
        if ($scannedThrough === null) {
            return [];
        }
        $oldest = $this->targetRepository->oldestLiveFileMtimes(array_keys($expected));
        $waiting = [];
        foreach ($expected as $titleId => $titlePath) {
            if ($cover !== null && $cover->names($titlePath)) {
                continue;
            }
            if (isset($oldest[$titleId]) && MediaServerScanTime::isNewerThanTheScan($oldest[$titleId], $scannedThrough)) {
                $waiting[$titleId] = $titlePath;
            }
        }

        return $waiting;
    }

    /**
     * The artist folders that hold at least one album of `$waiting` and none of `$expected`,
     * as a set of folder names. Such a folder is a new artist the server has not scanned, so
     * it may have no artist on the server yet.
     *
     * @param list<string> $folders the folder names, in the order of `$paths`
     * @param list<string> $paths each folder's local path
     * @param array<int, string> $expected
     * @param array<int, string> $waiting
     * @return array<string, true>
     */
    private static function foldersHoldingOnlyNewAlbums(array $folders, array $paths, array $expected, array $waiting): array
    {
        $out = [];
        foreach ($folders as $index => $folder) {
            $folderPath = PathNormalizer::normalize($paths[$index] ?? '');
            if ($folderPath !== '' && self::folderHoldsAny($folderPath, $waiting) && !self::folderHoldsAny($folderPath, $expected)) {
                $out[$folder] = true;
            }
        }

        return $out;
    }

    /**
     * Whether a title path of `$titlePaths` lies at or under the normalized `$folderPath`.
     *
     * @param array<int, string> $titlePaths
     */
    private static function folderHoldsAny(string $folderPath, array $titlePaths): bool
    {
        foreach ($titlePaths as $titlePath) {
            if (str_starts_with(PathNormalizer::normalize($titlePath) . '/', $folderPath . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every server-side artist id the scoped folders map to, or null when a folder failed to
     * resolve.
     *
     * All or nothing, because a folder with no artist id contributes no filter term, so its
     * albums would be absent from the fetch and the coverage check would force the full walk
     * anyway, after paying for the listing. Failing here is the same outcome one request
     * earlier, with a log line that names the folder. A folder of `$onlyNewAlbums` the server
     * has no artist for is passed over instead, because none of its albums is one the pass
     * must come home with.
     *
     * @param list<string> $folders
     * @param array<string, true> $onlyNewAlbums
     * @return list<string>|null
     */
    private function resolveScopedArtistIds(MediaServerSyncRun $run, JellyfinFamilyLibraryContext $ctx, array $folders, string $libraryLabel, array $onlyNewAlbums): ?array
    {
        $ids = [];
        foreach ($folders as $folder) {
            $result = $this->apiClient->findArtistsByName($run->baseUrl, $run->token, $ctx->libraryId, $folder, $ctx->userId);
            $result->log($this->resultHandler, __METHOD__);
            if ($result->isFailure()) {
                $this->logger->debug(sprintf(
                    'library "%s": artist lookup failed for "%s" — full walk. %s',
                    LogText::name($libraryLabel),
                    LogText::path($folder),
                    $result->getMessage(),
                ), LogCategory::forClass(self::class));
                return null;
            }

            $matches = $result->getValue();
            if ($matches === [] && isset($onlyNewAlbums[$folder])) {
                $this->logger->debug(sprintf(
                    'library "%s": no artist named "%s" on the server yet, and every album under the folder is newer than the server\'s last scan, so the folder is passed over until the server scans it.',
                    LogText::name($libraryLabel),
                    LogText::path($folder),
                ), LogCategory::forClass(self::class));
                continue;
            }
            if ($matches === []) {
                $this->logger->debug(sprintf(
                    'library "%s": no artist named "%s" on the server — full walk.',
                    LogText::name($libraryLabel),
                    LogText::path($folder),
                ), LogCategory::forClass(self::class));
                return null;
            }
            // Every match rather than the best one. Emby mints an artist entity per credited
            // string and had two named "Sharon Cuneta". The folder's album hung off the
            // second, so picking one dropped 20 tracks with no error anywhere.
            //
            // De-duplicated by value rather than through an array key. Emby's ids are
            // numeric strings and PHP coerces a numeric-string key to int, so `array_keys()`
            // of an id-keyed map hands back ints, invisibly to PHPStan, which types the keys
            // as string. The list then reaches a `trim(string)` and dies with a TypeError on
            // the first Emby scoped fetch. The assertion that catches it is `assertSame`.
            foreach ($matches as $match) {
                if (!in_array($match['id'], $ids, true)) {
                    $ids[] = $match['id'];
                }
            }
        }

        return $ids;
    }

    /**
     * A title-id list as a set, for membership tests.
     *
     * @param list<int> $titleIds
     * @return array<int, true>
     */
    private function titleIdSet(array $titleIds): array
    {
        $set = [];
        foreach ($titleIds as $titleId) {
            $set[$titleId] = true;
        }

        return $set;
    }

    // Walks.

    /**
     * Dispatches to the walk shape the library's `CollectionType` calls for.
     *
     * Each walk hands `$tally` to its entry-grain pass, which is the grain the count
     * reconciliation is expressed in. A filtered walk reads its additions, and a full walk
     * reads how many entries it saw.
     */
    private function walkByType(MediaServerSyncRun $run, JellyfinFamilyLibraryContext $ctx, ?IncrementalWalkTally $tally): void
    {
        if ($ctx->libraryType === 'movies') {
            $this->walkMovies($run, $ctx, $tally);
        } elseif ($ctx->libraryType === 'tvshows') {
            $this->walkShows($run, $ctx, $tally);
        } else {
            $this->walkMusic($run, $ctx, $tally);
        }
    }

    /**
     * Movies take one pass, because the item carries both its file and its title metadata.
     *
     * It is the only walk whose filter needs no companion pass, because `Movie` is both the
     * title grain and the entry grain, so anything a filtered page returns is complete.
     */
    private function walkMovies(MediaServerSyncRun $run, JellyfinFamilyLibraryContext $ctx, ?IncrementalWalkTally $tally): void
    {
        $this->eachItem($run, $ctx, ['Movie'], function (array $item) use ($run, $ctx): void {
            $this->processMovieItem($run, $ctx, $item);
        }, batchPageWrites: true, tally: $tally);
    }

    // Per-item processors, shared by the library walk and the targeted path.

    /**
     * Processes one movie: its files, then the title row when at least one matched.
     *
     * @param array<array-key, mixed> $item
     */
    private function processMovieItem(MediaServerSyncRun $run, JellyfinFamilyLibraryContext $ctx, array $item): void
    {
        $targets = $this->writer->writeFiles($run, JellyfinFamilyItemMapper::files($item, $ctx->libraryId));
        // A movie whose video a scan found gone while the server still lists it keeps the row that
        // links it to its title, so the row goes only once the server no longer lists the movie.
        $mediaTitleId = $targets[0]['media_title_id'] ?? $this->writer->storedTitleOf($run, JellyfinFamilyItemMapper::remoteId($item['Id'] ?? null));
        // Matched-only: a movie whose file the app does not track and that no row links to a
        // title gets no title row. The sync decorates the library rather than mirroring the server.
        if ($mediaTitleId === null) {
            return;
        }
        $this->owePeople($run, $mediaTitleId, $item, $this->writer->writeTitle($run, $mediaTitleId, JellyfinFamilyItemMapper::videoTitleData($item, $ctx->libraryId)));
    }

    /**
     * Processes one episode: its files and entry row, recording the season-to-volume and
     * series-to-title maps the later passes need, and the season number the episode gives for
     * its season, which {@see writeVolumes()} uses for a season Jellyfin answers without one.
     *
     * @param array<array-key, mixed> $item
     * @param array<string, int> $volumeIdBySeasonId
     * @param array<string, int> $titleIdBySeriesId
     * @param array<string, int> $seasonNumbers
     */
    private function processEpisodeItem(
        MediaServerSyncRun           $run,
        JellyfinFamilyLibraryContext $ctx,
        array                        $item,
        array                        &$volumeIdBySeasonId,
        array                        &$titleIdBySeriesId,
        array                        &$seasonNumbers,
    ): void {
        $seasonId = JellyfinFamilyItemMapper::remoteId($item['SeasonId'] ?? null);
        $seriesId = JellyfinFamilyItemMapper::remoteId($item['SeriesId'] ?? null);
        $seasonNumber = Cast::toIntOrNull($item['ParentIndexNumber'] ?? null);
        if ($seasonId !== null && $seasonNumber !== null) {
            $seasonNumbers[$seasonId] ??= $seasonNumber;
        }
        $targets = $this->writer->writeFiles($run, JellyfinFamilyItemMapper::files($item, $ctx->libraryId));
        foreach ($targets as $target) {
            if ($seasonId !== null && $target['media_volume_id'] !== null) {
                $volumeIdBySeasonId[$seasonId] = $target['media_volume_id'];
            }
            if ($seriesId !== null) {
                $titleIdBySeriesId[$seriesId] = $target['media_title_id'];
            }
        }
        $this->writer->writeEntry($run, $targets, Cast::toIntOrNull($item['IndexNumber'] ?? null), JellyfinFamilyItemMapper::episodeData($item, $ctx->libraryId));
    }

    /**
     * Processes one series item into its title row, resolving the canonical title from its
     * own episodes first and by external provider id otherwise, for the reason
     * {@see \App\Connections\Plex\Services\PlexSyncService} gives for its shows.
     *
     * `$knownTitleId` is the targeted path's resort after those two, and exists only there. That
     * path fetched this series because a satellite row links it to that canonical title, so the
     * mapping is established fact rather than a guess. The walk passes null, and the last resort
     * of both is the row that links the series to a title, which keeps the row of a series whose
     * episodes a scan found gone while the server still lists the series.
     *
     * @param array<array-key, mixed> $item
     * @param array<string, int> $titleIdBySeriesId
     */
    private function processSeriesItem(
        MediaServerSyncRun           $run,
        JellyfinFamilyLibraryContext $ctx,
        array                        $item,
        array                        $titleIdBySeriesId,
        ?int                         $knownTitleId = null,
    ): void {
        $seriesId = JellyfinFamilyItemMapper::remoteId($item['Id'] ?? null);
        $ids = JellyfinFamilyItemMapper::externalIds($item);
        $mediaTitleId = ($seriesId !== null ? ($titleIdBySeriesId[$seriesId] ?? null) : null)
            ?? $this->targetRepository->resolveTitleIdByGuids($ids['tmdb_id'], $ids['tvdb_id'], $ids['imdb_id'], $run->servedPaths)
            ?? $knownTitleId
            ?? $this->writer->storedTitleOf($run, $seriesId);
        if ($mediaTitleId === null || $mediaTitleId < 1) {
            return;
        }
        $this->owePeople($run, $mediaTitleId, $item, $this->writer->writeTitle($run, $mediaTitleId, JellyfinFamilyItemMapper::videoTitleData($item, $ctx->libraryId, airedIsDefault: $run->service->value === 'emby')));
    }

    /**
     * Records that the run owes the title the people of `$item`, when the write left a row the
     * pass may fill. A title held as it is outside a plain pass's scope owes none, as it owes no
     * other value, and neither does a refused one.
     *
     * @param array<array-key, mixed> $item
     */
    private function owePeople(MediaServerSyncRun $run, int $mediaTitleId, array $item, MediaServerTitleWrite $write): void
    {
        $remoteId = JellyfinFamilyItemMapper::remoteId($item['Id'] ?? null);
        if ($write !== MediaServerTitleWrite::Filled || $remoteId === null) {
            return;
        }
        $this->peopleOwed ??= new \WeakMap();
        $owed = $this->peopleOwed[$run] ?? [];
        $owed[$mediaTitleId][$remoteId] = true;
        $this->peopleOwed[$run] = $owed;
    }

    /**
     * Reads the cast and crew of the titles the run wrote and writes them, each credit naming
     * this connection, so the cast of a title Plex and Jellyfin both hold stays each server's own.
     *
     * A plain pass fills only a title that shows no credit yet, from any source, and leaves the
     * others to Scan & Update, which reads every title it wrote, as docs/LIBRARY_SCAN_CONTRACT.md
     * asks. Only the item that wins the title gives its people, see
     * {@see MediaServerSatelliteWriter::winsTitle()}, so a title held in two libraries does not take
     * two casts in turns, and a title none of whose items is used, as when each matched another
     * work, loses the credits this connection wrote. The people are asked for by ID in batches,
     * with no other field, because `People` is what makes a read cost: 50 movies took 0.38 s with
     * it and 0.01 s without on Jellyfin 10.11.11. A batch the server does not answer leaves its
     * titles' credits as they were, for the next pass.
     */
    private function readPeople(MediaServerSyncRun $run, ?string $userId): void
    {
        $owed = $this->peopleOwed[$run] ?? [];
        if ($this->peopleOwed !== null) {
            unset($this->peopleOwed[$run]);
        }
        if ($owed === [] || $run->stats->stoppedEarly()) {
            return;
        }
        if (!$run->refreshes()) {
            $credited = $this->peopleRepository->titleIdsWithCredits(array_keys($owed));
            if ($credited->isFailure()) {
                $credited->log($this->resultHandler, __METHOD__);
                return;
            }
            foreach ($credited->getValue() as $titleId) {
                unset($owed[$titleId]);
            }
        }

        /** @var list<array{remote_id: string, media_title_id: int}> $toRead */
        $toRead = [];
        foreach ($owed as $mediaTitleId => $remoteIds) {
            $noItemUsed = false;
            foreach (array_keys($remoteIds) as $remoteId) {
                $this->writer->matchedAnotherWork($run, (string) $remoteId);
                $wins = $this->writer->winsTitle($run, $mediaTitleId, (string) $remoteId);
                if ($wins === true) {
                    $toRead[] = ['remote_id' => (string) $remoteId, 'media_title_id' => $mediaTitleId];
                    continue 2;
                }
                $noItemUsed = $noItemUsed || $wins === null;
            }
            if ($noItemUsed) {
                $this->writeTitlePeople($run, $mediaTitleId, []);
            }
        }

        $total = count($toRead);
        $read = 0;
        foreach (array_chunk($toRead, SettingsRegistry::JELLYFIN_FAMILY_TARGETED_ID_BATCH_SIZE) as $batch) {
            if ($run->stats->stoppedEarly()) {
                return;
            }
            $items = $this->apiClient->getPeopleByIds($run->baseUrl, $run->token, array_column($batch, 'remote_id'), $userId);
            $read += count($batch);
            $run->progress->note(sprintf('reading cast and crew: %s of %s titles', CountFormatter::format($read), CountFormatter::format($total)), $read / $total);
            if ($items->isFailure()) {
                $items->log($this->resultHandler, __METHOD__);
                continue;
            }
            foreach ($batch as $title) {
                $item = $items->getValue()[$title['remote_id']] ?? null;
                if ($item !== null) {
                    $this->writeTitlePeople($run, $title['media_title_id'], JellyfinFamilyItemMapper::people($item));
                }
            }
        }
    }

    /**
     * Makes the credits this connection holds for a title the credits an item lists, writing
     * only what differs, and once more when the write fails, because a person deleted since the
     * run resolved them fails it and resolving again creates them anew. A second failure is a
     * warning and counts no credit.
     *
     * @param list<array{name: string, id: string, role_kind: string, character: string|null, image_tag: string|null}> $credits
     */
    private function writeTitlePeople(MediaServerSyncRun $run, int $mediaTitleId, array $credits): void
    {
        $written = $this->replaceTitlePeople($run, $mediaTitleId, $credits);
        if ($written->isFailure()) {
            $written->withLogLevel(LogLevel::Debug)->log($this->resultHandler, __METHOD__);
            unset($this->people[$run]);
            $written = $this->replaceTitlePeople($run, $mediaTitleId, $credits);
        }
        if ($written->isFailure()) {
            $written->withLogLevel(LogLevel::Warning)->log($this->resultHandler, __METHOD__);
            return;
        }
        $run->stats->addPeopleLinks($written->getValue());
    }

    /**
     * Resolves each credit's person and writes the title's credits, in billing order within
     * each role. Two credits the server gives two people who resolve to one person, which a
     * person found by name can, keep the first.
     *
     * @param list<array{name: string, id: string, role_kind: string, character: string|null, image_tag: string|null}> $credits
     * @return Result<int>
     */
    private function replaceTitlePeople(MediaServerSyncRun $run, int $mediaTitleId, array $credits): Result
    {
        $links = [];
        $order = [];
        foreach ($credits as $credit) {
            $personId = $this->resolvePerson($run, $credit['name'], JellyfinFamilyCastPhotoSource::photoUrl($run->service->value, $run->connection->id, $credit['id'], $credit['image_tag']));
            $role = $credit['role_kind'];
            if ($personId < 1 || isset($links[$role . ':' . $personId])) {
                continue;
            }
            $order[$role] = ($order[$role] ?? -1) + 1;
            $links[$role . ':' . $personId] = ['person_id' => $personId, 'role_kind' => $role, 'character_name' => $credit['character'], 'sort_order' => $order[$role]];
        }

        return $this->peopleRepository->replaceTitlePeople($mediaTitleId, array_values($links), $run->runNow, $run->refreshes(), $run->connectionId);
    }

    /**
     * The person a credit names, through the run's cache. A photo address replaces the one the
     * person holds only when that one is this connection's own or names a connection not in use,
     * see {@see PeopleRepository::findOrCreateServerPerson()}.
     */
    private function resolvePerson(MediaServerSyncRun $run, string $name, ?string $photoUrl): int
    {
        $cacheKey = $name . "\n" . ($photoUrl ?? '');
        $this->people ??= new \WeakMap();
        $cached = $this->people[$run][$cacheKey] ?? null;
        if ($cached !== null) {
            return $cached;
        }
        $own = $run->connection->id;
        $personId = $this->peopleRepository->findOrCreateServerPerson($name, $photoUrl, function (string $stored) use ($own): bool {
            $key = JellyfinFamilyCastPhotoSource::connectionKeyOf($stored);

            return $key !== null && ($key === $own || !($this->connectionRegistry->getConnection($key)?->isUsable() ?? false));
        });
        if ($personId > 0) {
            $resolved = $this->people[$run] ?? [];
            $resolved[$cacheKey] = $personId;
            $this->people[$run] = $resolved;
        }

        return $personId;
    }

    /**
     * Shows take three passes, member first. The episodes carry the files, so matching them
     * yields the canonical season and series ids that passes 2 and 3 decorate.
     */
    private function walkShows(MediaServerSyncRun $run, JellyfinFamilyLibraryContext $ctx, ?IncrementalWalkTally $tally): void
    {
        /** @var array<string, int> $volumeIdBySeasonId */
        $volumeIdBySeasonId = [];
        /** @var array<string, int> $titleIdBySeriesId */
        $titleIdBySeriesId = [];
        /** @var array<string, int> $seasonNumbers */
        $seasonNumbers = [];
        $movesBefore = $run->stats->getListingsMoved();

        $this->eachItem($run, $ctx, ['Episode'], function (array $item) use ($run, $ctx, &$volumeIdBySeasonId, &$titleIdBySeriesId, &$seasonNumbers): void {
            $this->processEpisodeItem($run, $ctx, $item, $volumeIdBySeasonId, $titleIdBySeriesId, $seasonNumbers);
        }, batchPageWrites: true, tally: $tally);
        // A listing turned down or moved is read again, so its series and seasons wait for that,
        // unless this is the read that goes on past a move.
        if ($tally?->turnedDownTheListing() === true || ($run->stats->getListingsMoved() !== $movesBefore && !$ctx->readsOnPastMoves)) {
            return;
        }

        $filtered = $ctx->minDateLastSaved !== null;

        if ($titleIdBySeriesId === [] && $volumeIdBySeasonId === [] && ($filtered || !$this->writer->holdsTitlesIn($run, $ctx->libraryId))) {
            // A filtered run still looks for series edited with no episode change. An
            // unfiltered one has nothing under it that the app tracks, unless a row links a
            // series of it to a title whose episodes a scan found gone, and the series pass
            // below writes that row again.
            if (!$filtered) {
                return;
            }
            $this->walkChangedParents($run, $ctx, ['Series'], [], function (array $item, ?int $knownTitleId) use ($run, $ctx): void {
                $this->processSeriesItem($run, $ctx, $item, [], $knownTitleId);
            });
            return;
        }

        // Pass 2, the seasons, fills an in-memory map only, so it opens no transaction. A
        // lock it failed to get would count as a failed page over work with nothing to
        // commit. Under a filter only the seasons pass 1 touched are needed, because
        // writeVolumes() iterates $volumeIdBySeasonId and any other season would be fetched
        // and discarded.
        /** @var array<string, array<array-key, mixed>> $seasonsById */
        $seasonsById = [];
        $collectSeason = static function (array $item) use (&$seasonsById): void {
            $id = JellyfinFamilyItemMapper::remoteId($item['Id'] ?? null);
            if ($id !== null) {
                $seasonsById[$id] = $item;
            }
        };
        if ($filtered) {
            $this->fetchItemsByIds($run, $ctx, 'seasons', array_keys($volumeIdBySeasonId), false, $collectSeason);
        } else {
            $this->eachItem($run, $ctx, ['Season'], $collectSeason);
        }

        // Pass 3, the series, matched by the id discovered from this series' own episodes in
        // pass 1 and otherwise by provider id.
        /** @var array<array-key, true> $seriesRead */
        $seriesRead = [];
        $upsertSeries = function (array $item, ?int $knownTitleId) use ($run, $ctx, $titleIdBySeriesId, &$seriesRead): void {
            $seriesId = JellyfinFamilyItemMapper::remoteId($item['Id'] ?? null);
            if ($seriesId !== null) {
                $seriesRead[$seriesId] = true;
            }
            $this->processSeriesItem($run, $ctx, $item, $titleIdBySeriesId, $knownTitleId);
        };
        if ($filtered) {
            // The same union as the album pass: series whose episodes changed, by id from
            // pass 1, plus series edited on their own, from a filtered series walk.
            $this->fetchItemsByIds($run, $ctx, 'series', array_keys($titleIdBySeriesId), true, static function (array $item) use ($upsertSeries): void {
                $upsertSeries($item, null);
            });
            $this->walkChangedParents($run, $ctx, ['Series'], array_keys($titleIdBySeriesId), $upsertSeries);
        } else {
            $this->eachItem($run, $ctx, ['Series'], static function (array $item) use ($upsertSeries): void {
                $upsertSeries($item, null);
            }, batchPageWrites: true);
        }
        // A series its episodes name that neither read returned shares a presentation key with
        // another, as when the server matched two folders to one show, and the server lists and
        // fetches only one of them to a request that names a user. A fetch by ID that names no
        // user returns each, without the child counts only a user gets.
        $folded = array_values(array_diff(array_map('strval', array_keys($titleIdBySeriesId)), array_map('strval', array_keys($seriesRead))));
        if ($folded !== [] && !$run->stats->stoppedEarly()) {
            $this->fetchItemsByIds($run, $ctx, 'series', $folded, true, static function (array $item) use ($upsertSeries): void {
                $upsertSeries($item, null);
            }, noneIsFailure: false, namesUser: false);
        }

        $this->writeVolumes($run, $ctx, $volumeIdBySeasonId, $seasonsById, $seasonNumbers, !$filtered);
    }

    /**
     * Fetches the named items by id, in batches, and applies `$onItem` to each.
     *
     * The id-scoped counterpart to {@see eachItem()}, used by a filtered walk's parent
     * passes. It costs `ceil(N/50)` requests for the N parents whose children changed,
     * rather than paging the whole grain to match a handful.
     *
     * @param string $unit the noun for the grain being fetched, for the progress line
     * @param list<array-key> $ids
     * @param bool $write whether the callback writes and therefore needs a transaction.
     *        False for passes that only fill an in-memory map.
     * @param callable(array<array-key, mixed>): void $onItem
     * @param bool $noneIsFailure false for a read of items the pass knows only by an ID another
     *        item names, which the server may not answer, so a batch that answers none of them
     *        is noted and is no failed page
     * @param bool $namesUser false for a read of items that share a presentation key with an
     *        item read already, which a request that names a user does not return
     */
    private function fetchItemsByIds(MediaServerSyncRun $run, JellyfinFamilyLibraryContext $ctx, string $unit, array $ids, bool $write, callable $onItem, bool $noneIsFailure = true, bool $namesUser = true): void
    {
        $isMusic = $ctx->libraryType === 'music';
        $total = count($ids);
        $fetched = 0;
        foreach (array_chunk($ids, SettingsRegistry::JELLYFIN_FAMILY_TARGETED_ID_BATCH_SIZE) as $batch) {
            $result = $this->apiClient->getItemsByIds(
                $run->baseUrl,
                $run->token,
                array_values($batch),
                $isMusic,
                $namesUser ? $ctx->userId : null,
                series: $unit === 'series',
            );
            $fetched += count($batch);
            $run->progress->note(
                MediaServerWalkProgress::page($ctx->libraryName, $unit, $fetched, $total),
                count: MediaServerWalkProgress::count($ctx->libraryName, $unit, $fetched, $total),
            );
            $this->resultHandler->log($result, __METHOD__);
            if ($result->isFailure()) {
                $run->stats->failedRead($result);
                continue;
            }
            $items = $result->getValue();
            if ($items === [] && !$noneIsFailure) {
                $this->logger->verbose(sprintf(
                    'library "%s": Jellyfin answered none of the %s asked for by ID.',
                    LogText::name($ctx->libraryName),
                    CountFormatter::withNoun(count($batch), $unit === 'seasons' ? 'season' : 'item', $unit),
                ), LogCategory::forClass(self::class));
                continue;
            }
            if ($items === []) {
                // Every id in this batch came from items this pass fetched moments ago, so
                // an empty batch is the server contradicting itself rather than a set of
                // deleted items. It counts as a failed page, so the callers' `pagesFailed`
                // guards, the scoped pass's fallback and the stale sweep's veto, see it.
                //
                // Emby does this: a 50-album `Ids=` batch returns HTTP 200 with zero items,
                // every batch, and the scoped music pass reports 261 albums covered with no
                // full walk needed having written no album row. Its coverage check proves
                // the tracks arrived, which they had.
                //
                // Zero of N only. A short batch can mean an item was deleted between passes,
                // and failing the whole run over that would suppress every sweep for a
                // routine race.
                $run->stats->incrementPagesFailed();
                $this->logger->warning(sprintf(
                    'library "%s": targeted %s fetch returned none of its %s.',
                    LogText::name($ctx->libraryName),
                    $unit,
                    CountFormatter::withNoun(count($batch), 'requested ID', 'requested IDs'),
                ), LogCategory::forClass(self::class));
                continue;
            }
            $apply = static function () use ($items, $onItem): void {
                foreach ($items as $item) {
                    $onItem($item);
                }
            };
            if ($write) {
                $this->writer->inPageTransaction($run->stats, $apply);
            } else {
                $apply();
            }
        }
    }

    /**
     * Music takes two passes at album grain. The canonical music title is the album, so a
     * track's file resolves to its album's media_title_id and the artist rides on the album
     * row as a denormalized attribute.
     *
     * Two passes suffice because Jellyfin albums carry their own `Genres`. Plex needs a
     * third artist pass because its album listings omit them.
     */
    private function walkMusic(MediaServerSyncRun $run, JellyfinFamilyLibraryContext $ctx, ?IncrementalWalkTally $tally): void
    {
        /** @var array<string, int> $titleIdByAlbumId */
        $titleIdByAlbumId = [];
        /** @var array<string, int> $trackCountByAlbumId */
        $trackCountByAlbumId = [];
        $pagesFailedBefore = $run->stats->getPagesFailed();
        $movesBefore = $run->stats->getListingsMoved();

        $this->eachItem($run, $ctx, ['Audio'], function (array $item) use ($run, $ctx, &$titleIdByAlbumId, &$trackCountByAlbumId): void {
            // AlbumId rather than ParentId. See JellyfinFamilyItemMapper::albumId().
            $albumId = JellyfinFamilyItemMapper::albumId($item);
            if ($albumId !== null) {
                $trackCountByAlbumId[$albumId] = ($trackCountByAlbumId[$albumId] ?? 0) + 1;
            }
            $targets = $this->writer->writeFiles($run, JellyfinFamilyItemMapper::files($item, $ctx->libraryId));
            foreach ($targets as $target) {
                if ($albumId !== null) {
                    $titleIdByAlbumId[$albumId] = $target['media_title_id'];
                }
            }
            $this->writer->writeEntry($run, $targets, Cast::toIntOrNull($item['IndexNumber'] ?? null), JellyfinFamilyItemMapper::trackData($item, $ctx->libraryId), isTrack: true);
        }, batchPageWrites: true, tally: $tally);
        // A listing turned down or moved is read again, so its albums wait for that, unless this
        // is the read that goes on past a move.
        if ($tally?->turnedDownTheListing() === true || ($run->stats->getListingsMoved() !== $movesBefore && !$ctx->readsOnPastMoves)) {
            return;
        }

        $upsertAlbum = function (array $item, ?int $knownTitleId, ?int $trackCount = null) use ($run, $ctx, $titleIdByAlbumId): void {
            $albumId = JellyfinFamilyItemMapper::remoteId($item['Id'] ?? null);
            $mediaTitleId = ($albumId !== null ? ($titleIdByAlbumId[$albumId] ?? null) : null) ?? $knownTitleId
                ?? $this->writer->storedTitleOf($run, $albumId);
            // Matched-only: an album with no tracked track and no row that links it to a title
            // gets no title row. One whose tracks a scan found gone keeps its row while the server
            // lists it.
            if ($mediaTitleId === null || $mediaTitleId < 1) {
                return;
            }
            $this->writer->writeTitle($run, $mediaTitleId, JellyfinFamilyItemMapper::albumTitleData($item, $ctx->libraryId, $trackCount));
        };

        if (!$ctx->isFiltered()) {
            // Nothing under this library belongs to the app, so the album pass is skipped, unless
            // a row links an album of it to a title whose tracks a scan found gone.
            if ($titleIdByAlbumId === [] && !$this->writer->holdsTitlesIn($run, $ctx->libraryId)) {
                return;
            }
            // An unfiltered track pass that lost no page and whose listing held still saw every
            // track of the library, so it holds each album's child and leaf count already. Both
            // servers count an album's children as its tracks, measured equal on 300 albums each
            // on 2026-11-14. The album pages then skip both counts, which cost Emby 30 s a page.
            $tracksComplete = $run->stats->getPagesFailed() === $pagesFailedBefore && $run->stats->getListingsMoved() === $movesBefore;
            $this->eachItem($run, $ctx, ['MusicAlbum'], static function (array $item) use ($upsertAlbum, $tracksComplete, $trackCountByAlbumId): void {
                $albumId = JellyfinFamilyItemMapper::remoteId($item['Id'] ?? null);
                $upsertAlbum($item, null, $tracksComplete && $albumId !== null ? ($trackCountByAlbumId[$albumId] ?? 0) : null);
            }, batchPageWrites: true, childCounts: !$tracksComplete);
            return;
        }

        // Filtered pass 2 is a union, because one source cannot see both cases.
        //
        // First, albums whose tracks changed. Their own saved stamp need not have moved,
        // because editing a track does not re-save its album, so a MinDateLastSaved walk of
        // the album grain misses them. They are fetched by the ids pass 1 collected.
        //
        // Second, albums edited with no track change, such as cover art or a genre fix.
        // Pass 1 never saw them, so they are absent from the map above, and a filtered album
        // walk is the only thing that surfaces them.
        //
        // This replaces paging all 4,600 albums to find the handful that matched: N changed
        // albums cost about ceil(N/50) + 1 requests.
        $this->fetchItemsByIds($run, $ctx, 'albums', array_keys($titleIdByAlbumId), true, static function (array $item) use ($upsertAlbum): void {
            $upsertAlbum($item, null);
        });

        // The second case belongs to the date filter alone. An artist-scoped pass re-fetches
        // every track of its artists on every run, so an album with a tracked track is always
        // in the id set above and has no blind spot for an album edited with no track change.
        // Running the album walk for it would page the whole album grain with no date bound
        // to prune it, which is the cost this path exists to avoid.
        if ($ctx->minDateLastSaved !== null) {
            $this->walkChangedParents($run, $ctx, ['MusicAlbum'], array_keys($titleIdByAlbumId), $upsertAlbum);
        }
    }

    /**
     * Walks a parent grain, meaning an album or a series, filtered by the run's
     * `MinDateLastSaved` and skipping ids the caller already handled. It is the second half
     * of a filtered multi-pass walk.
     *
     * Title ids come from the satellite rows rather than from this run's child map. An item
     * edited with no child change has no entry in that map, and its existing
     * `mediaserver_titles` row records which canonical title it decorates. That link is
     * established fact from an earlier walk, the same prior the targeted path leans on. A
     * parent with no row is skipped, because no tracked child matched it and matched-only
     * decoration has nothing to write.
     *
     * @param list<string> $itemTypes
     * @param list<array-key> $alreadyHandled
     * @param callable(array<array-key, mixed>, int|null): void $upsert
     */
    private function walkChangedParents(MediaServerSyncRun $run, JellyfinFamilyLibraryContext $ctx, array $itemTypes, array $alreadyHandled, callable $upsert): void
    {
        $handled = [];
        foreach ($alreadyHandled as $id) {
            $handled[(string) $id] = true;
        }

        /** @var list<array<array-key, mixed>> $pending */
        $pending = [];
        /** @var list<string> $pendingIds */
        $pendingIds = [];

        // Collected first, then resolved in one lookup. A per-item query would be one round
        // trip to SQLite per changed album, on a path that exists to stop working per item.
        $this->eachItem($run, $ctx, $itemTypes, static function (array $item) use (&$pending, &$pendingIds, $handled): void {
            $remoteId = JellyfinFamilyItemMapper::remoteId($item['Id'] ?? null);
            if ($remoteId === null || isset($handled[$remoteId])) {
                return;
            }
            $pending[] = $item;
            $pendingIds[] = $remoteId;
        });

        if ($pending === []) {
            return;
        }

        $titleIdByRemoteId = $this->titleRepository->resolveTitleIdsByRemoteIds($run->connectionId, $run->service, $pendingIds);
        $this->writer->inPageTransaction($run->stats, static function () use ($pending, $titleIdByRemoteId, $upsert): void {
            foreach ($pending as $item) {
                $remoteId = JellyfinFamilyItemMapper::remoteId($item['Id'] ?? null);
                $upsert($item, $remoteId !== null ? ($titleIdByRemoteId[$remoteId] ?? null) : null);
            }
        });
    }

    /**
     * Writes a volume row for every season resolved to a canonical volume.
     *
     * A season an episode names that the listing of seasons left out is read by its ID first,
     * so its row gets the season's number and name. Jellyfin 12.4 can file an episode under one
     * series item while its season belongs to another, as on lab guest 692, where the episodes
     * of "007 - Road to a Million" and "100 Cooks" sat under the series item of another folder,
     * and a listing of seasons under a series, or of a library's seasons, then leaves that season
     * out. `$listed` is false for seasons a pass already fetched by ID, which are not asked again.
     * A season that has no number even then, because the read by ID did not answer it either, as
     * Jellyfin did for one of three such seasons on that guest, takes the season number its
     * episodes give in `$seasonNumbers`. Such a read that answers none of its seasons is no
     * failed page, because the episodes it decorates were read, and a failed page would keep the
     * library's sweep and first fill waiting on a season Jellyfin never answers.
     *
     * @param array<string, int> $volumeIdBySeasonId
     * @param array<string, array<array-key, mixed>> $seasonsById
     * @param array<string, int> $seasonNumbers
     */
    private function writeVolumes(MediaServerSyncRun $run, JellyfinFamilyLibraryContext $ctx, array $volumeIdBySeasonId, array $seasonsById, array $seasonNumbers, bool $listed = true): void
    {
        $unlisted = $listed ? array_keys(array_diff_key($volumeIdBySeasonId, $seasonsById)) : [];
        if ($unlisted !== []) {
            $this->logger->verbose(sprintf(
                'library "%s": %s that episodes name %s missing from the list of seasons, so Tabularr read %s by ID.',
                LogText::name($ctx->libraryName),
                CountFormatter::withNoun(count($unlisted), 'season', 'seasons'),
                count($unlisted) === 1 ? 'was' : 'were',
                count($unlisted) === 1 ? 'it' : 'them',
            ), LogCategory::forClass(self::class));
            $this->fetchItemsByIds($run, $ctx, 'seasons', $unlisted, false, static function (array $item) use (&$seasonsById): void {
                $id = JellyfinFamilyItemMapper::remoteId($item['Id'] ?? null);
                if ($id !== null) {
                    $seasonsById[$id] = $item;
                }
            }, noneIsFailure: false);
        }
        $volumes = [];
        foreach ($volumeIdBySeasonId as $seasonId => $volumeId) {
            $season = $seasonsById[$seasonId] ?? [];
            if (Cast::toIntOrNull($season['IndexNumber'] ?? null) === null && isset($seasonNumbers[$seasonId])) {
                $season['IndexNumber'] = $seasonNumbers[$seasonId];
            }
            $volumes[] = [
                'media_volume_id' => $volumeId,
                'data'            => JellyfinFamilyItemMapper::volumeData((string) $seasonId, $season, $ctx->libraryId),
            ];
        }
        $this->writer->writeVolumes($run, $volumes);
    }

    // Fetch and freshness helpers.

    /**
     * Resolves the full-access user context that makes child counts visible.
     *
     * It resolves per sync run rather than into an instance cache, because web workers are
     * long-lived and user policy can change between requests. Failure degrades to null,
     * which preserves the complete walk and leaves only the optional counts unknown.
     */
    private function resolveAdministratorUserId(MediaServerSyncRun $run): ?string
    {
        $result = $this->apiClient->getAdministratorUserId($run->baseUrl, $run->token);
        $result->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->warning('Child counts remain unknown because a full-access user context could not be loaded. ' . $result->getMessage(), LogCategory::forClass(self::class));
            return null;
        }

        return $result->getValue();
    }

    /**
     * The user a listing of `$itemTypes` names: none on Emby for movies, episodes, and tracks,
     * and the administrator otherwise.
     *
     * Emby shows a request that names a user only one of the items that share a
     * `PresentationUniqueKey`, while the count of a library names no user and counts each of
     * them. On lab guest 608 Emby 4.9.5 counted 1,186 episodes of a TV library and listed 1,179 to
     * the administrator, because eight episodes of one show share a key, and counted 113 movies
     * and listed 112, because two movies share one. A walk that named the user therefore saw
     * fewer items than the count it is checked against, recorded no count, and walked the
     * library in full on every plain pass, and it never read the items the server folded. A
     * fetch by id that names the user returns one of two such items, and the caller would take
     * the other for gone. Movies, episodes, and tracks carry no child counts, which are what the
     * user is asked for, so they lose nothing. Jellyfin 10.11.11 listed and counted the same
     * movies and episodes with or without a user, so its requests keep the user. Both servers fold
     * series that share a key the same way, so {@see walkShows()} reads by ID with no user each
     * series its episodes name that the listing left out.
     *
     * @param list<string> $itemTypes
     */
    private static function listingUser(MediaServerSyncRun $run, array $itemTypes, ?string $userId): ?string
    {
        if ($run->service->value === 'emby' && array_diff($itemTypes, self::ENTRY_TYPES) === []) {
            return null;
        }

        return $userId;
    }

    /**
     * Streams every item of one library grain, one page at a time.
     *
     * `$ctx->minDateLastSaved` decides whether this is a full or a filtered pass. The loop
     * is identical either way, because `TotalRecordCount` comes back filtered on both
     * servers when measured, so the termination condition holds.
     *
     * Pages are keyed by item id, so a listing the server changes during the walk is counted as
     * moved rather than failed, and the library walk reads it once more. A tally given the
     * library's total turns down a listing that holds most of the library.
     *
     * @param list<string> $itemTypes
     * @param callable(array<array-key, mixed>): void $onItem
     * @param IncrementalWalkTally|null $tally pass only on the entry-grain pass. It is the
     *        numerator of the deletion check and of a full walk's seen count, and counting a
     *        parent grain into it would compare item counts across two grains.
     * @param bool $childCounts false when the caller holds each item's child counts already.
     */
    private function eachItem(MediaServerSyncRun $run, JellyfinFamilyLibraryContext $ctx, array $itemTypes, callable $onItem, bool $batchPageWrites = false, ?IncrementalWalkTally $tally = null, bool $childCounts = true): void
    {
        $isMusic = $ctx->libraryType === 'music';
        $unit = MediaServerWalkProgress::jellyfinUnit($itemTypes);
        $this->writer->eachPage(
            $run->stats,
            SettingsRegistry::JELLYFIN_FAMILY_SYNC_PAGE_SIZE,
            fn(int $start, int $limit = SettingsRegistry::JELLYFIN_FAMILY_SYNC_PAGE_SIZE): Result => $this->apiClient->getItems(
                $run->baseUrl,
                $run->token,
                $ctx->parentId ?? $ctx->libraryId,
                $itemTypes,
                $start,
                $limit,
                $isMusic,
                $ctx->minDateLastSaved,
                self::listingUser($run, $itemTypes, $ctx->userId),
                $ctx->albumArtistIds,
                $childCounts,
                $run->service->value === 'emby' ? JellyfinFamilyApiClient::WALK_ORDER_EMBY : JellyfinFamilyApiClient::WALK_ORDER,
                $run->stats->keepsReadKeys(),
            ),
            // Tallied before processing, so an item the matched-only rule drops still
            // counts. The reconciliation is about what the server holds rather than what the
            // app chose to decorate.
            static function (array $item) use ($onItem, $tally, $run): void {
                $tally?->record($item);
                self::noteReadKey($run, $item);
                $onItem($item);
            },
            $batchPageWrites,
            static fn(array $item): ?string => JellyfinFamilyItemMapper::remoteId($item['Id'] ?? null),
            // Emitted per page rather than per item. Hundreds of notes across a large
            // walk is a rate the dashboard can absorb. The fraction is what moves the bar
            // rather than only the line, because this phase counts libraries and a music
            // library is one unit that takes about 593 pages to cross.
            static function (int $start, int $total, float $pageSeconds) use ($run, $ctx, $unit): void {
                $slow = MediaServerWalkProgress::slowServer($run->serverName(), $pageSeconds);
                $run->progress->note(
                    MediaServerWalkProgress::page($ctx->libraryName, $unit, $start, $total) . $slow,
                    MediaServerWalkProgress::unitFraction($start, $total),
                    MediaServerWalkProgress::count($ctx->libraryName, $unit, $start, $total, $slow),
                );
            },
            $tally === null ? null : $tally->acceptsListingOf(...),
            $ctx->readsOnPastMoves,
            $run->service->value === 'emby' ? self::embySortKey(...) : self::sortKey(...),
        );
    }

    /**
     * An item's key in the order a Jellyfin walk asks for, {@see JellyfinFamilyApiClient::WALK_ORDER},
     * its sort name, name, and date added, which the walk checks the listing by. The names are
     * folded to lower case, so two items the server sorts as equal always share the key.
     *
     * @param array<array-key, mixed> $item
     */
    private static function sortKey(array $item): string
    {
        return mb_strtolower(Cast::toString($item['SortName'] ?? '')) . ""
            . mb_strtolower(Cast::toString($item['Name'] ?? '')) . ""
            . Cast::toString($item['DateCreated'] ?? '');
    }

    /**
     * An item's key in the order an Emby walk asks for, {@see JellyfinFamilyApiClient::WALK_ORDER_EMBY},
     * its sort name folded to lower case and its id, which no other item shares, so a page never
     * grows for a run of items that share one sort name.
     *
     * @param array<array-key, mixed> $item
     */
    private static function embySortKey(array $item): string
    {
        return mb_strtolower(Cast::toString($item['SortName'] ?? '')) . "" . Cast::toString($item['Id'] ?? '');
    }

    /**
     * The reported freshness state for a library: its identity plus the newest contained
     * item's `DateCreated` as an epoch.
     *
     * Returns a state with a null stamp rather than a fabricated one when the probe fails or
     * the library is empty, so {@see MediaServerLibraryState::hasFreshnessSignal()} opens
     * the gate and the library is walked. An owed read passes `$failedProbeGivesListing`
     * false, and a failed probe then gives null.
     */
    private function probeLibraryState(MediaServerSyncRun $run, MediaServerLibrary $library, bool $failedProbeGivesListing = true): ?MediaServerLibraryState
    {
        $entryType = self::WALK_GRAINS[$library->type]['entry'] ?? null;
        if ($entryType === null) {
            return $library->listingState;
        }
        $probe = $this->apiClient->getNewestItemCreatedAt($run->baseUrl, $run->token, $library->id, [$entryType]);
        if ($probe->isFailure()) {
            $this->logger->debug('Freshness probe failed for library ' . $library->id . ($failedProbeGivesListing ? ' — walking. ' : '. ') . $probe->getMessage(), LogCategory::forClass(self::class));
            return $failedProbeGivesListing ? $library->listingState : null;
        }
        $newest = $probe->getValue();
        $epoch = $newest === null ? null : DbClock::parse($newest);

        return MediaServerLibraryState::fromJellyfinFamilyLibrary($library->raw, $epoch, $library->listingState?->episodeOrder);
    }

    /**
     * A library's `Locations`, a flat list of path strings here where Plex nests them.
     *
     * @param array<array-key, mixed> $library
     * @return list<string>
     */
    private static function libraryLocations(array $library): array
    {
        $locations = $library['Locations'] ?? null;
        if (!is_array($locations)) {
            return [];
        }
        $out = [];
        foreach ($locations as $location) {
            $path = trim(Cast::toString($location));
            if ($path !== '') {
                $out[] = $path;
            }
        }

        return $out;
    }

    /**
     * Whether the items a library's count holds over the stored count and the new items can all
     * be items the server has created and not saved yet, so the library waits for the next run in
     * place of a full walk. A TV library has the check of each show for this, which waits on a
     * show that changed in the last minutes.
     *
     * Jellyfin writes a new item's row about a minute after it is told of the file and stamps its
     * `DateLastSaved` only when its first metadata refresh ends, and in that time the library's
     * count holds the item while a listing filtered by `MinDateLastSaved` does not return it. On
     * lab guest 650 on 2026-11-30, 23 of 50 arrivals were listed before Jellyfin saved them, for
     * 1 to 418 s, and every whole scan, Scan & Update, and Get Recent Changes from Managers and
     * Servers in that time walked the movie library in full, and then again, because a full walk
     * while Jellyfin works sees fewer items than the count taken before it and records no count.
     * Emby saves an item when it writes it, so it never waits here.
     *
     * One listing of the library's newest items by `DateCreated` names them: an item created
     * after the filtered walk's bound, the stored watermark less its overlap, that the filtered
     * walk did not return is one the server has not saved yet, because a saved one carries a
     * `DateLastSaved` after its `DateCreated` and the filtered walk returns it. The bound and not
     * the watermark itself, because the server dates an item by its file and writes its row
     * later, so a file that arrived just before the stored count was taken can be missing from
     * that count while its `DateCreated` is before the watermark. When such items are at least as
     * many as the items the count holds over, the stored count and watermark stay, nothing is
     * walked, and the next run reads the items once the server saved them, as the filtered walk
     * from the same watermark then returns them. At least and not exactly, because an unsaved
     * item the stored count already held is named too. A removal the unsaved items hide is found
     * by the first run after the server saved them, because the stored count has not moved.
     * Otherwise, and when more items are missing than one page lists, the library is walked in
     * full as before.
     */
    private function awaitsUnsavedItems(MediaServerSyncRun $run, MediaServerLibrary $library, IncrementalWalkTally $tally, int $bound, int $missing): bool
    {
        if ($missing > SettingsRegistry::JELLYFIN_FAMILY_SYNC_PAGE_SIZE) {
            return false;
        }
        $newest = $this->apiClient->getNewestCreatedItems(
            $run->baseUrl,
            $run->token,
            $library->id,
            [self::WALK_GRAINS[$library->type]['entry']],
            min(SettingsRegistry::JELLYFIN_FAMILY_SYNC_PAGE_SIZE, $missing + 50),
        );
        $this->resultHandler->log($newest, __METHOD__);
        if ($newest->isFailure()) {
            return false;
        }
        $unsaved = 0;
        foreach ($newest->getValue() as $item) {
            $created = self::serverTime($item['DateCreated'] ?? null);
            if ($created === null || $created <= $bound) {
                break;
            }
            $id = JellyfinFamilyItemMapper::remoteId($item['Id'] ?? null);
            if ($id !== null && !$tally->returned($id)) {
                $unsaved++;
            }
        }
        if ($unsaved < $missing) {
            return false;
        }
        $this->logger->info(sprintf(
            'Library "%s": the server counts %s more than expected, and it holds %s it created since the last read and has not saved yet, so the stored count stays, the library is not walked in full, and the next run reads them once the server saved them.',
            LogText::name($library->label),
            CountFormatter::withNoun($missing, 'item', 'items'),
            CountFormatter::withNoun($unsaved, 'item', 'items'),
        ), LogCategory::forClass(self::class));

        return true;
    }

    /**
     * The log line of a library whose item count the server reports differs from the stored count
     * and the new items, in either direction, so a TV library is checked show by show and any other
     * library is walked in full. A higher count means the server holds items the walk did not
     * see as new, and a lower one items it no longer holds.
     */
    public static function countMismatchMessage(string $label, int $storedTotal, int $additions, int $serverTotal): string
    {
        $expected = $storedTotal + $additions;

        return sprintf(
            'Library "%s": the server counts %s items, %s %s than the %s stored and %s new, so %s. Tabularr checks a TV library show by show and walks any other library in full.',
            $label,
            CountFormatter::format($serverTotal),
            CountFormatter::format(abs($serverTotal - $expected)),
            $serverTotal > $expected ? 'more' : 'fewer',
            CountFormatter::format($storedTotal),
            CountFormatter::format($additions),
            $serverTotal > $expected ? 'it holds items the incremental walk did not return' : 'some items were removed',
        );
    }
}

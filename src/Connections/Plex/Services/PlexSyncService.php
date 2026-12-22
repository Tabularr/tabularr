<?php

declare(strict_types=1);

namespace App\Connections\Plex\Services;

use App\Config\Model\MediaKind;
use App\Config\Model\PathMapper;
use App\Config\SettingsRegistry;
use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Plex\ProviderSetup\PlexMetadataAgent;
use App\Connections\Plex\ProviderSetup\PlexProviderAgentLibraries;
use App\Connections\Plex\Support\PlexItemMapper;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionProperty;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Progress\LineChange;
use App\Core\Progress\ProgressCount;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\PeopleRepository;
use App\MediaServer\EpisodeOrders\SameShowCheck;
use App\MediaServer\ProviderSetup\ProviderAgentLibraries;
use App\MediaServer\Repositories\MediaServerEntryRepository;
use App\MediaServer\Repositories\MediaServerFileRepository;
use App\MediaServer\Repositories\MediaServerLibraryRepository;
use App\MediaServer\Repositories\MediaServerTagRepository;
use App\MediaServer\Repositories\MediaServerTargetRepository;
use App\MediaServer\Repositories\MediaServerTitleRepository;
use App\MediaServer\Support\MediaServerArtistFolders;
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
use App\MediaServer\ValueObjects\MediaServerLibraryState;

/**
 * The Plex adapter of the media-server sync. {@see MediaServerSyncPipeline} runs the pass;
 * this class lists the sections, walks each one in the passes Plex's API needs, fetches known
 * titles by rating key, and back-fills what the section listing omits. Rows are shaped by
 * {@see PlexItemMapper} and written by {@see MediaServerSatelliteWriter}.
 *
 * Plex walks differ from the Jellyfin family's in three ways. The section listing is a
 * summary, so a full-metadata enrichment pass runs after the walks. A music section needs a
 * third pass over its artists, because album listings omit `Genre[]`. And Plex is the one
 * source of cast and crew, which {@see PeopleRepository} stores.
 *
 * Idempotent: upserts key on `(connection_id, remote_id)`, or on the part id for files, and
 * the merge writes only on change, so re-running is a no-op.
 *
 * @implements MediaServerSyncAdapter<PlexSyncOptions, PlexWalkSession>
 * @phpstan-import-type MediaServerTitleData from MediaServerTitleRepository
 * @phpstan-import-type MediaServerInScopeTitle from MediaServerTargetRepository
 * @phpstan-import-type MediaServerRemoteItem from MediaServerTargetRepository
 * @phpstan-import-type MediaServerLocateTitle from MediaServerSyncAdapter
 * @phpstan-import-type MediaServerFetchedItem from MediaServerSyncAdapter
 */
final class PlexSyncService implements MediaServerSyncAdapter
{
    /** Plex child-array key mapped to a canonical `media_title_people.role_kind`. */
    private const array PEOPLE_ROLE_MAP = [
        'Role'     => 'actor',
        'Director' => 'director',
        'Writer'   => 'writer',
        'Producer' => 'producer',
    ];

    public function __construct(
        private readonly PlexApiClient               $plexApiClient,
        private readonly MediaServerSatelliteWriter  $writer,
        private readonly MediaServerTitleRepository  $titleRepository,
        private readonly MediaServerEntryRepository  $entryRepository,
        private readonly MediaServerFileRepository   $fileRepository,
        private readonly MediaServerTagRepository    $tagRepository,
        private readonly MediaServerTargetRepository $targetRepository,
        private readonly PeopleRepository            $peopleRepository,
        private readonly ConnectionRepository        $connectionRepository,
        private readonly ResultHandler               $resultHandler,
        private readonly \App\MediaServer\FolderWatchStatusStore $folderWatchStatus,
        private readonly MonotonicClock              $clock,
        private readonly \App\MediaServer\ProviderSetup\ProviderPrimaryLibraries $providerPrimary,
        private readonly PlexProviderAgentLibraries $agentLibraries,
        private readonly ProviderAgentLibraries $providerAgent,
        private readonly MediaServerLibraryRepository $libraryRepository,
        private readonly SameShowCheck $sameShow,
    ) {}

    // The adapter.

    /**
     * Locates each title in matching libraries by its mapped folder path. Candidates that all
     * name the same folders are one title Plex holds more than once, and each is located.
     * Candidates naming different folders are ambiguous.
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
            $matches = [];
            $folders = [];
            $failed = false;
            $truncated = false;
            $metadataReads = 0;
            // Each name's results include the one before it, so the last name read decides.
            foreach (MediaServerTitleLocation::searchTerms($title['title']) as $term) {
                $failed = false;
                $truncated = false;
                foreach ($libraries as $library) {
                    $search = $this->plexApiClient->findTitlesByTitle(
                        $run->baseUrl,
                        $run->token,
                        $library->id,
                        $kind === MediaKind::Movie ? 1 : 2,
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
                    foreach (self::closestNamesFirst($search->getValue(), $term) as $item) {
                        $id = Cast::toString($item['ratingKey'] ?? '');
                        if (Cast::toInt($id) < 1) {
                            continue;
                        }
                        if ($kind === MediaKind::Series) {
                            if ($metadataReads >= SettingsRegistry::PLEX_LOCATE_SHOW_METADATA_LIMIT) {
                                $truncated = true;
                                break;
                            }
                            $metadataReads++;
                            $metadata = $this->plexApiClient->getMetadata($run->baseUrl, $run->token, Cast::toInt($id));
                            $this->resultHandler->log($metadata, __METHOD__);
                            if ($metadata->isFailure()) {
                                $run->stats->failedRead($metadata);
                                $failed = true;
                                continue;
                            }
                            $paths = self::sectionLocations($metadata->getValue() ?? []);
                        } else {
                            // A loose film is its own title, so its file names it when its folder does not.
                            $paths = self::movieFolders($item);
                            if (!MediaServerTitleLocation::matches($run->pathMapper, $paths, $title['title_path'])) {
                                $paths = self::movieFiles($item);
                            }
                        }
                        if (MediaServerTitleLocation::matches($run->pathMapper, $paths, $title['title_path'])) {
                            $folders[$library->id . ':' . $id] = self::folderSet($paths);
                            $matches[$library->id . ':' . $id] = [
                                'remote_id' => $id,
                                'library_type' => $kind->titleKind(),
                                'remote_library_id' => $library->id,
                            ];
                        }
                    }
                }
                if ($matches !== []) {
                    break;
                }
            }
            $match = self::sameFolderItems($matches, $folders);
            if ($matches !== [] && $match === null) {
                Result::noOp($run->connection->id . ': ambiguous folder match for ' . LogText::path($title['title_path']) . '.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);
            } elseif (!$failed && $match !== null && (!$truncated || count($matches) === 1)) {
                // A truncated search proves its one candidate. Another item may sit past its end.
                $located[$titleId] = $match;
            } elseif ($failed || $truncated) {
                Result::noOp($run->connection->id . ': the search for ' . LogText::path($title['title_path']) . ' failed or was cut short, so its folder is not proven absent.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);
            }
        }
        return $located;
    }

    /**
     * Search results with the names nearest the term in length first, so the metadata budget
     * a show search spends reaches the likeliest candidates.
     * @param list<array<array-key, mixed>> $items
     * @return list<array<array-key, mixed>>
     */
    private static function closestNamesFirst(array $items, string $term): array
    {
        $length = mb_strlen($term);
        $distance = static fn(array $item): int => abs(mb_strlen(Cast::toString($item['title'] ?? '')) - $length);
        usort($items, static fn(array $a, array $b): int => $distance($a) <=> $distance($b));
        return $items;
    }

    /**
     * Every candidate, lowest rating key first, when each names the same folders, else null.
     * One folder in two sections, or a movie's editions, is one title held more than once.
     * @param array<string, MediaServerRemoteItem> $matches
     * @param array<string, list<string>> $folders keyed as the matches
     * @return non-empty-list<MediaServerRemoteItem>|null
     */
    private static function sameFolderItems(array $matches, array $folders): ?array
    {
        if ($matches === []) {
            return null;
        }
        foreach (array_keys($matches) as $key) {
            if (($folders[$key] ?? null) !== ($folders[array_key_first($matches)] ?? null)) {
                return null;
            }
        }
        $items = array_values($matches);
        usort($items, static fn(array $a, array $b): int => Cast::toInt($a['remote_id']) <=> Cast::toInt($b['remote_id']));
        return $items;
    }

    /**
     * @param list<string> $paths
     * @return list<string> the normalized folders, sorted and unique
     */
    private static function folderSet(array $paths): array
    {
        $set = array_values(array_unique(array_map(PathNormalizer::normalize(...), $paths)));
        sort($set);
        return $set;
    }

    /**
     * The folders of every movie part in a Plex listing.
     * @param array<array-key, mixed> $item
     * @return list<string>
     */
    private static function movieFolders(array $item): array
    {
        return array_map(static fn(string $file): string => dirname($file), self::movieFiles($item));
    }

    /**
     * The normalized file of every part of every version of a movie item, which names a loose film,
     * whose title is its file.
     *
     * @param array<array-key, mixed> $item
     * @return list<string>
     */
    private static function movieFiles(array $item): array
    {
        $files = [];
        $media = $item['Media'] ?? [];
        foreach (is_array($media) ? $media : [] as $version) {
            if (!is_array($version)) {
                continue;
            }
            $parts = $version['Part'] ?? [];
            foreach (is_array($parts) ? $parts : [] as $part) {
                $file = is_array($part) ? Cast::toString($part['file'] ?? '') : '';
                if ($file !== '') {
                    $files[] = PathNormalizer::normalize($file);
                }
            }
        }
        return $files;
    }

    public function types(): array
    {
        return ['plex'];
    }

    public function optionsFor(MediaServerSyncRequest $request): PlexSyncOptions
    {
        return new PlexSyncOptions($request->checkFiles, $request->enrichLeaves);
    }

    /**
     * @param PlexSyncOptions $options
     */
    public function openWalk(MediaServerSyncRun $run, object $options): PlexWalkSession
    {
        return new PlexWalkSession($options->checkFiles, $options->enrichLeaves);
    }

    /**
     * Every section `GET /library/sections` reports. A photo section and any type the app
     * does not track come back with no kind, so the pipeline skips them.
     *
     * @return Result<list<MediaServerLibrary>>
     */
    public function listLibraries(MediaServerSyncRun $run): Result
    {
        $watch = $this->plexApiClient->getFolderWatchStatus($run->baseUrl, $run->token)->log($this->resultHandler, __METHOD__);
        $this->folderWatchStatus->record($run->connectionId, $watch->isFailure()
            ? \App\Connections\Registry\FolderWatchStatus::Unknown : $watch->getValue());
        $sectionsResult = $this->plexApiClient->getSections($run->baseUrl, $run->token);
        if ($sectionsResult->isFailure()) {
            return $sectionsResult;
        }

        // Plex gives a library its agent's primary identifier, so this costs no request either.
        $this->providerPrimary->record($run->connection, array_values(array_map(
            static fn(array $section): string => Cast::toString($section['title'] ?? ''),
            array_filter($sectionsResult->getValue(), static fn(array $section): bool => PlexMetadataAgent::isAppProvider(Cast::toString($section['agent'] ?? ''))),
        )));
        // A library whose agent holds the provider shows what the provider sent, which the merge then
        // reads as an echo. A server that cannot say keeps the verdict of its last reading.
        $holding = $this->agentLibraries->holding($run->baseUrl, $run->token, array_values($sectionsResult->getValue()))->log($this->resultHandler, __METHOD__);
        if ($holding->isSuccess()) {
            $this->providerAgent->record($run->connection, $holding->getValue());
        }
        $libraries = [];
        /** @var list<string>|false|null $ordersStored read once, at the first library of shows the scan reaches without holding it whole, false when the read failed */
        $ordersStored = null;
        foreach ($sectionsResult->getValue() as $section) {
            $sectionId = Cast::toIntOrNull($section['key'] ?? null);
            $sectionType = strtolower(Cast::toString($section['type'] ?? ''));
            $title = Cast::toString($section['title'] ?? '');
            // A library of series names the order its series follow when they set none in its own
            // settings, one request a library, which the Episode Matching area of Metadata Matches
            // names. A scan that holds the library whole reads it again. A scan that only reaches
            // it, such as a first scan or a scan over selected folders, reads it while no read has
            // stored one, so a later scan asks nothing new. A library that cannot say, and a library
            // the scan does not reach, keep the order stored before.
            $episodeOrder = null;
            $locations = self::sectionLocations($section);
            $readsOrder = false;
            if ($sectionType === 'show' && $sectionId !== null && $sectionId > 0) {
                if (self::holdsWholeLibrary($run, $locations)) {
                    $readsOrder = true;
                } elseif ($run->scopePaths !== null && MediaServerSyncPipeline::overlapsAnyPath($locations, $run->pathMapper, $run->scopePaths)) {
                    if ($ordersStored === null) {
                        $stored = $this->libraryRepository->librariesWithEpisodeOrder($run->connectionId)->log($this->resultHandler, __METHOD__);
                        // A store that cannot say reads as one that holds every order, so a failed read asks Plex nothing.
                        $ordersStored = $stored->isSuccess() ? $stored->getValue() : false;
                    }
                    $readsOrder = is_array($ordersStored) && !in_array((string) $sectionId, $ordersStored, true);
                }
            }
            if ($readsOrder) {
                $order = $this->plexApiClient->getSectionEpisodeOrder($run->baseUrl, $run->token, (string) $sectionId)->log($this->resultHandler, __METHOD__);
                $episodeOrder = $order->isSuccess() ? $order->getValue() : null;
            }
            $libraries[] = new MediaServerLibrary(
                id: $sectionId !== null && $sectionId > 0 ? (string) $sectionId : '',
                name: $title,
                label: $run->service->label() . '/' . $title,
                kind: match ($sectionType) {
                    'movie'  => MediaKind::Movie,
                    'show'   => MediaKind::Series,
                    'artist' => MediaKind::Music,
                    default  => null,
                },
                type: $sectionType,
                locations: $locations,
                raw: $section,
                listingState: MediaServerLibraryState::fromPlexSection($section, $episodeOrder),
            );
        }

        return MediaServerLibraryListing::identified($run, $libraries, 'Listed ' . CountFormatter::withNoun(count($libraries), 'Plex section', 'Plex sections') . '.');
    }

    /**
     * Plex reports a section's freshness stamps on the listing itself, so this costs no
     * request whether or not the gate reads it.
     *
     * @param PlexWalkSession $session
     */
    public function reportedState(object $session, MediaServerSyncRun $run, MediaServerLibrary $library, bool $respectWatermark): ?MediaServerLibraryState
    {
        $session->stampHeeded[$library->id] = $respectWatermark;

        return $library->listingState;
    }

    /** The stamps the section listing carries, at no cost. */
    public function libraryState(MediaServerSyncRun $run, MediaServerLibrary $library): ?MediaServerLibraryState
    {
        return $library->listingState;
    }

    /**
     * The section's `scannedAt`, when its last full scan started, in Plex's clock. A scan of one
     * folder leaves it alone, so Plex lists files newer than it, and a file older than it is one
     * the full scan passed. `updatedAt` also moves on a metadata edit, and `contentChangedAt` is
     * a counter, so neither says when Plex last looked.
     */
    public function libraryScannedThrough(MediaServerLibraryState $state): ?int
    {
        return $state->remoteScannedAt;
    }

    /** The section's `scannedAt`, which only a full scan of the section moves. */
    public function libraryScanStamp(MediaServerSyncRun $run, MediaServerLibraryState $state): string
    {
        return $state->remoteScannedAt === null ? '' : (string) $state->remoteScannedAt;
    }

    /**
     * Walks one section in the passes its kind needs. Every Plex walk is complete, so the
     * section's reported stamps become its watermark once no page failed.
     *
     * A plain scoped pass over a music section reads the scope's albums by their Plex ids
     * instead, through {@see readAlbumsById()}, or else the scope's artists, through
     * {@see readScopedArtists()}, and neither read is a walk.
     *
     * @param PlexWalkSession $session
     */
    public function walkLibrary(object $session, MediaServerSyncRun $run, MediaServerLibrary $library, ?MediaServerLibraryState $stored, ?MediaServerLibraryState $reported): MediaServerLibraryWalk
    {
        $ctx = new PlexSectionContext($library->id, (int) $library->id, $run->progressName($library->name));
        if ($library->kind === MediaKind::Music && $run->scopePaths !== null && (!$run->sweep || $run->fenced)
            && ($this->readAlbumsById($run, $ctx, $library, $run->scopePaths) || $this->readScopedArtists($run, $ctx, $library, $run->scopePaths))) {
            return MediaServerLibraryWalk::narrowed();
        }
        // A scan over selected paths reads the albums of the artists in its folders or nothing,
        // and never reads a whole section, so what it could not read stays owed for the next run
        // that covers those folders. docs/LIBRARY_SCAN_CONTRACT.md "A scan over selected paths
        // stays inside them" states the rule.
        if ($run->fenced) {
            Result::noOp(sprintf(
                'Section "%s": the scan reads only its own folders, and Plex could not be asked about them by artist, so this scan reads nothing in the section, and the next run that covers those folders reads them.',
                LogText::name($library->label),
            ), LogLevel::Verbose)->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);
            return MediaServerLibraryWalk::narrowed();
        }
        if ($library->kind === MediaKind::Movie) {
            $this->syncMovieSection($run, $ctx, $session);
        } elseif ($library->kind === MediaKind::Series) {
            // A plain scan reads only the shows that changed since the last walk, when it can,
            // see checkEachShow().
            $checked = $this->checkEachShow($run, $ctx, $session, $library, $stored, $reported);
            if ($checked !== null) {
                return $checked;
            }
            // Show, season, episode.
            $this->syncHierarchicalSection($run, $ctx, $session, 2, 3, 4);
        } else {
            // Artist, album, track, at album grain: the album is the canonical title, where
            // a show-style walk would map the artist to the title and never match a real
            // album folder.
            $this->syncMusicSection($run, $ctx);
        }

        return MediaServerLibraryWalk::complete($reported);
    }

    // The check of each show.

    /**
     * Checks a TV section whose stamps moved show by show on a plain scan, and reads again only
     * the shows that changed, in place of a walk of the whole section. Returns null when the
     * section must be walked in full, and the walk's result otherwise.
     *
     * Plex moves a section's stamps on every change in it, so a plain scan of a section where one
     * episode arrived walked every show and episode of it, 1,001 shows and 20,001 episodes on lab
     * guest 648 on 2026-11-30. One listing names every show with `leafCount`, the number of
     * episodes Plex holds under it, which equaled the episodes in each show's folder for 1,000 of
     * 1,000 shows on that guest and took 0.16 s. A show is read again when that number is higher
     * than the episodes Tabularr holds a file row of for it, unless it equals the count Plex gave
     * when Tabularr last read the show, because the episodes Tabularr lacks are then ones it does
     * not track. A show is read again too when Plex updated it or one of its episodes since the
     * section's stored `updatedAt`, or since the newest change the last check saw when that is
     * later, because Plex's scan of one folder leaves `updatedAt` as it was, which one more
     * listing names, because a show Plex matched since has values a plain scan fills, and when
     * it holds a file Tabularr tracked since the
     * last full walk that no row of Plex names yet, because Plex may have listed that episode
     * long ago. The list of shows carries no folder, so a show Tabularr holds no row of is found
     * by a batch read of the shows Plex added or changed since, see {@see locateNewShows()}. A
     * show whose folder holds no title Tabularr tracks is left alone, and so is a show that lost
     * episodes or that Plex no longer lists, because a plain scan removes no row, as its walk of
     * the whole section did not either.
     *
     * The section is walked in full instead on a pass that removes rows, on a section the change
     * feed named a title in, on a section with no full walk stored, when a show carries no count,
     * when the rows Tabularr holds cannot be read, when a title holds a file no row names and no
     * listed show stands for it, which happens when Tabularr starts to track a folder of a show
     * Plex listed long ago, or when the shows to read hold more than one page of episodes and
     * reading them one at a time costs more than the walk by the measured costs of
     * {@see SettingsRegistry::PLEX_TARGETED_ITEM_COST_MICROSECONDS} a show and
     * {@see SettingsRegistry::PLEX_WALK_FILE_COST_MICROSECONDS} a walked episode, which for a
     * section of 20,000 episodes is more than about 125 shows. When every show read finished, the
     * section's stamps are stored and the time of its last full walk stays, see
     * {@see MediaServerLibraryWalk::checked()}. Otherwise the stored stamps stay, and the next
     * plain scan checks the section again.
     */
    private function checkEachShow(
        MediaServerSyncRun       $run,
        PlexSectionContext       $ctx,
        PlexWalkSession          $session,
        MediaServerLibrary       $library,
        ?MediaServerLibraryState $stored,
        ?MediaServerLibraryState $reported,
    ): ?MediaServerLibraryWalk {
        if ($run->sweep || !($session->stampHeeded[$library->id] ?? false) || $stored === null || $reported === null
            || $stored->remoteUpdatedAt === null || $stored->lastWalkedAt === null || $stored->lastWalkedAt === '') {
            return null;
        }
        $undecorated = $this->titlesLackingDecorationSince($run, $library, $stored->lastWalkedAt);
        if ($undecorated === null) {
            return null;
        }
        $failedBefore = $run->stats->getPagesFailed();

        // Every show with its count, one request a page.
        LineChange::before($run->progress);
        $run->progress->note(MediaServerWalkProgress::stage($ctx->sectionTitle, 'counting the episodes of each show'));
        /** @var array<string, array{count: int|null, updated: int, path: string}> $listed keyed by '#' and the rating key */
        $listed = [];
        $this->writer->eachListedItem(
            $run->stats,
            SettingsRegistry::PLEX_SYNC_PAGE_SIZE,
            fn(int $start): Result => $this->plexApiClient->getSectionItems($run->baseUrl, $run->token, $ctx->sectionKey, 2, $start, SettingsRegistry::PLEX_SYNC_PAGE_SIZE),
            static function (array $show) use (&$listed): void {
                $ratingKey = self::ratingKeyOf($show);
                if ($ratingKey === null) {
                    return;
                }
                $listed['#' . $ratingKey] = [
                    'count'   => Cast::toIntOrNull($show['leafCount'] ?? null),
                    'updated' => Cast::toInt($show['updatedAt'] ?? 0),
                    'path'    => self::sectionLocations($show)[0] ?? '',
                ];
            },
            false,
            self::ratingKeyOf(...),
            sprintf('%s\'s list of the shows of "%s"', $run->serverName(), $ctx->sectionTitle),
        );
        // The shows whose episodes Plex updated since the stored stamp, or since the newest change
        // the last check saw, because Plex's scan of one folder leaves the section's `updatedAt`
        // as it was, with a margin for a change Plex stamped while the last read went on. The
        // newest change this check sees is in Plex's clock too, and the next check starts there.
        // The margin is for a change Plex's scan stamped before the newest change the last read saw
        // and saved after it, and Plex's scan moves the section's `contentChangedAt` when it saves
        // a change, so on a section whose stamps are still the ones the last check or walk stored
        // the check asks from the newest change without the margin. A Library Scan in lanes
        // checks a section twice, and the second check would otherwise read again every show the
        // first read in the margin, because a plain scan's read leaves the stamps of the episodes
        // Tabularr already held as they were.
        $margin = $reported->hasFreshnessSignal() && $stored->isFreshAgainst($reported) ? 0 : SettingsRegistry::MEDIASERVER_INCREMENTAL_WALK_OVERLAP_SECONDS;
        $since = max($stored->remoteUpdatedAt, $stored->remoteSavedWatermark ?? 0) - $margin;
        // The newest change starts at the last check's, because a check that lists no episode
        // would otherwise store an older one, and the next check would ask from further back.
        $newest = max($stored->remoteUpdatedAt, $stored->remoteSavedWatermark ?? 0);
        foreach ($listed as $show) {
            $newest = max($newest, $show['updated']);
        }
        /** @var array<string, array<array-key, int>> $updatedShows the episodes Plex updated, by show keyed as $listed is, each with its stamp */
        $updatedShows = [];
        if ($run->stats->getPagesFailed() === $failedBefore) {
            $this->writer->eachListedItem(
                $run->stats,
                SettingsRegistry::PLEX_SYNC_PAGE_SIZE,
                fn(int $start): Result => $this->plexApiClient->getSectionItemsUpdatedSince($run->baseUrl, $run->token, $ctx->sectionKey, 4, $since, $start, SettingsRegistry::PLEX_SYNC_PAGE_SIZE),
                static function (array $episode) use (&$updatedShows, &$newest): void {
                    $showKey = Cast::toInt($episode['grandparentRatingKey'] ?? 0);
                    $stamp = Cast::toInt($episode['updatedAt'] ?? 0);
                    if ($showKey > 0) {
                        $updatedShows['#' . $showKey][Cast::toInt($episode['ratingKey'] ?? 0)] = $stamp;
                    }
                    $newest = max($newest, $stamp);
                },
                false,
                self::ratingKeyOf(...),
                sprintf('%s\'s list of the episodes it updated in "%s"', $run->serverName(), $ctx->sectionTitle),
            );
        }
        if ($run->stats->getPagesFailed() !== $failedBefore) {
            Result::noOp(sprintf(
                'Section "%s": Tabularr could not read the list of its shows with their episode counts, so this run reads nothing more of the section, and the next run checks it again.',
                LogText::name($library->label),
            ), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);

            return MediaServerLibraryWalk::narrowed();
        }

        $rows = $this->targetRepository->showEpisodeRows($run->connectionId, $library->id);
        $readStamps = $updatedShows === [] ? [] : $this->targetRepository->entryUpdateStamps($run->connectionId, array_map(strval(...), array_keys(array_replace(...array_values($updatedShows)))));
        if ($rows === null || $readStamps === null) {
            return null;
        }
        if (!$this->locateNewShows($run, $listed, $rows, $updatedShows, $since)) {
            Result::noOp(sprintf(
                'Section "%s": Tabularr could not read the folders of the shows Plex added or changed, so this run reads nothing more of the section, and the next run checks it again.',
                LogText::name($library->label),
            ), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);

            return MediaServerLibraryWalk::narrowed();
        }
        /** @var array<string, int> $toRead the title of each show to read again, keyed as $listed is */
        $toRead = [];
        /** @var array<int, true> $covered the titles a listed show stands for */
        $covered = [];
        $toReadEpisodes = 0;
        $total = 0;
        foreach ($listed as $key => $show) {
            if ($show['count'] === null) {
                Result::noOp(sprintf('Section "%s": Plex gave a show no episode count, so the section is walked in full.', LogText::name($library->label)), LogLevel::Info)
                    ->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);
                return null;
            }
            $count = $show['count'];
            $total += $count;
            $row = $rows[substr($key, 1)] ?? null;
            if ($row === null) {
                $titleId = $show['path'] === '' ? null : $this->targetRepository->liveTitleIdAtAnyPath(array_values($run->pathMapper->toLocalCandidates($show['path'])));
                if ($titleId === null) {
                    continue;
                }
                $row = ['media_title_id' => $titleId, 'leaf_count' => null, 'updated' => null, 'rows' => 0];
            }
            $covered[$row['media_title_id']] = true;
            $changed = ($show['updated'] > $since && ($row['updated'] === null || $show['updated'] > $row['updated']))
                || self::episodeChangedSinceRead($updatedShows[$key] ?? [], $readStamps)
                || isset($undecorated[$row['media_title_id']]);
            if (!$changed && ($row['rows'] >= $count || $row['leaf_count'] === $count)) {
                continue;
            }
            $toRead[$key] = $row['media_title_id'];
            $toReadEpisodes += $count;
        }
        if (array_diff_key($undecorated, $covered) !== []) {
            Result::noOp(sprintf(
                'Section "%s": a title holds a file no row of Plex names yet, and no show Plex lists stands for that title, so the section is walked in full to find it.',
                LogText::name($library->label),
            ), LogLevel::Info)->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);
            return null;
        }
        // Reading the shows one at a time is weighed against a walk of the section by the costs
        // a scan's choice between reading titles and walking their libraries uses, see
        // MediaServerScopeDispatch, and a read of at most a page of episodes always goes ahead.
        $readMs = intdiv(count($toRead) * SettingsRegistry::PLEX_TARGETED_ITEM_COST_MICROSECONDS, 1000);
        $walkMs = intdiv($total * SettingsRegistry::PLEX_WALK_FILE_COST_MICROSECONDS + SettingsRegistry::PLEX_TARGETED_ITEM_COST_MICROSECONDS, 1000);
        if ($toReadEpisodes > SettingsRegistry::PLEX_SYNC_PAGE_SIZE && $readMs >= $walkMs) {
            Result::noOp(sprintf(
                'Section "%s": reading the %s that changed one at a time costs about %s ms, and a walk of the %s in the section about %s ms, so the section is walked in full.',
                LogText::name($library->label),
                CountFormatter::withNoun(count($toRead), 'show', 'shows'),
                CountFormatter::format($readMs),
                CountFormatter::withNoun($total, 'episode', 'episodes'),
                CountFormatter::format($walkMs),
            ), LogLevel::Info)->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);
            return null;
        }

        // The shows that changed, each by its rating key, as a read of one title reads them.
        $read = 0;
        foreach ($toRead as $key => $titleId) {
            $run->progress->note(MediaServerWalkProgress::stage($ctx->sectionTitle, sprintf('reading show %s of %s that changed', CountFormatter::format(++$read), CountFormatter::format(count($toRead)))));
            $session->heldPeople = [];
            $ratingKey = (int) substr($key, 1);
            $this->syncTargetedItem($run, $session, $titleId, $ratingKey, ['remote_id' => (string) $ratingKey, 'library_type' => MediaKind::Series->titleKind(), 'remote_library_id' => $library->id]);
            foreach ($session->releaseHeldPeople() as $heldKey => $item) {
                $this->writeOrClearPeople($run, $session, $item, $titleId, $heldKey);
            }
        }
        $clean = $run->stats->getPagesFailed() === $failedBefore;

        Result::noOp(sprintf(
            'Section "%s": Plex lists %s, and Tabularr read again the %s whose episode count differs or that Plex changed since the last read, in place of a walk of the whole section%s.',
            LogText::name($library->label),
            CountFormatter::withNoun(count($listed), 'show', 'shows'),
            CountFormatter::withNoun(count($toRead), 'show', 'shows'),
            $clean ? '' : ', and a read of a show did not finish, so the next run checks the section again',
        ), LogLevel::Verbose)->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);

        return $clean ? MediaServerLibraryWalk::checked($reported->withIncrementalBaseline($newest, null)) : MediaServerLibraryWalk::narrowed();
    }

    /**
     * Fills in the folder of each listed show that Tabularr holds no row of and that Plex added or
     * changed since the stored stamp, from a batch read of those shows. Plex's list of a section's
     * shows carries no `Location`, so without this read a show Plex added since the last walk
     * could not be told apart from a show whose folder holds no title Tabularr tracks. A show
     * Plex has not changed since needs no read, because the last walk read it already. Returns
     * false when a batch read failed.
     *
     * @param array<string, array{count: int|null, updated: int, path: string}> $listed
     * @param array<array-key, array{media_title_id: int, leaf_count: int|null, updated: int|null, rows: int}> $rows
     * @param array<string, array<array-key, int>> $updatedShows the episodes Plex updated, by show
     */
    private function locateNewShows(MediaServerSyncRun $run, array &$listed, array $rows, array $updatedShows, int $since): bool
    {
        $keys = [];
        foreach ($listed as $key => $show) {
            if ($show['path'] === '' && !isset($rows[substr($key, 1)]) && ($show['updated'] > $since || isset($updatedShows[$key]))) {
                $keys[] = (int) substr($key, 1);
            }
        }
        foreach (array_chunk($keys, SettingsRegistry::PLEX_METADATA_BATCH_SIZE) as $chunk) {
            $batch = $this->plexApiClient->getMetadataBatch($run->baseUrl, $run->token, $chunk);
            $this->resultHandler->log($batch, __METHOD__);
            if ($batch->isFailure()) {
                $run->stats->failedRead($batch);
                return false;
            }
            foreach ($batch->getValue() as $ratingKey => $item) {
                if (isset($listed['#' . $ratingKey])) {
                    $listed['#' . $ratingKey]['path'] = self::sectionLocations($item)[0] ?? '';
                }
            }
        }

        return true;
    }

    /**
     * Whether Plex updated one of a show's episodes `$episodes`, each given with the stamp Plex
     * lists, after Tabularr last read it, which `$readStamps` holds by the episode's rating key.
     * An episode Tabularr holds no stamp of counts as changed. A check lists the episodes Plex
     * updated since the newest change the last check saw, less a margin, so without this every
     * show the last check read in that margin would be read again, 36 shows in each scan's second
     * check on lab guest 650 on 2026-12-01.
     *
     * @param array<array-key, int> $episodes
     * @param array<array-key, int> $readStamps
     */
    private static function episodeChangedSinceRead(array $episodes, array $readStamps): bool
    {
        foreach ($episodes as $ratingKey => $stamp) {
            $read = $readStamps[$ratingKey] ?? null;
            if ($read === null || $stamp > $read) {
                return true;
            }
        }

        return false;
    }

    /**
     * The titles under this section's folders that hold a file Tabularr tracked since the last
     * full walk and that no row of this connection names, keyed by title id, or null when the
     * read failed. Every such file counts, whatever its time, because Plex may list a file
     * replaced in place under an episode it held before, which changes no count.
     *
     * @return array<int, true>|null
     */
    private function titlesLackingDecorationSince(MediaServerSyncRun $run, MediaServerLibrary $library, string $lastWalkedAt): ?array
    {
        $titles = [];
        $now = time();
        foreach ($library->locations as $location) {
            foreach ($run->pathMapper->toLocalCandidates($location) as $candidate) {
                foreach ($run->servedPaths->within($candidate) as $local) {
                    $found = $this->targetRepository->titlesWithUndecoratedFilesAddedSince($run->connectionId, $run->service, $local, $lastWalkedAt, $now, $now)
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

    /**
     * Back-fills what the section listing could not carry, before the pipeline merges.
     *
     * The ordering is a constraint. The merge reads `rating_imdb`, `rating_tmdb`,
     * `rating_rt_critic` and `rating_rt_audience` into `media_title_details`, and
     * `rating_rt_audience` has no other source, so enriching after the merge would leave
     * every merged rating one run stale. Each step is named, because it runs after the page
     * counter has stopped and can take minutes on a large connection.
     *
     * @param PlexWalkSession $session
     */
    public function finishWalks(object $session, MediaServerSyncRun $run): void
    {
        LineChange::before($run->progress);
        $run->progress->note('reading full metadata for matched titles');
        $this->enrichSectionWalkTitles($run, $session);
        if ($session->leafTargets !== null) {
            LineChange::before($run->progress);
            $run->progress->note('reading full metadata for matched episodes');
            $this->enrichSectionWalkLeaves($run, $session->leafTargets, $session->checkFiles);
        }
    }

    /**
     * Fetches each rating key of each already-synced title directly rather than paging a
     * whole section. It is the structural analog of the Servarr path, which holds the
     * tracking id and queries for one title, and it reuses the walk's per-item processors so
     * the rows match. See docs/MEDIA_SERVERS.md "How the app reads a server".
     *
     * A title in two sections has a rating key in each, and every one is fetched. Each
     * fetched item reports the section Plex returned it from, else the stored one, and the
     * pipeline sweeps only that section's rows of the title.
     *
     * The targeted path reads full metadata per item through
     * {@see PlexApiClient::getMetadata()}, which carries everything the listing omits, so it
     * needs no enrichment pass. It never asks Plex to stat files, because the scanner always
     * runs it with `checkFiles` off.
     *
     * @param array<int, MediaServerInScopeTitle> $resolved keyed by media_title_id
     * @param PlexSyncOptions $options
     * @return list<MediaServerFetchedItem>
     */
    public function syncTargetedTitles(MediaServerSyncRun $run, array $resolved, object $options): array
    {
        $session = new PlexWalkSession($options->checkFiles, $options->enrichLeaves);
        $stats = $run->stats;

        $fetched = [];

        // A remote item is this path's unit, so progress is reported against items.
        $targetedTotal = 0;
        foreach ($resolved as $title) {
            $targetedTotal += count($title['remote_items']);
        }
        $targetedDone = 0;
        $run->progress->advance(0, $targetedTotal, 'titles');

        foreach ($resolved as $mediaTitleId => $title) {
            $session->heldPeople = [];
            foreach ($title['remote_items'] as $remoteItem) {
                $run->progress->advance($targetedDone, $targetedTotal, 'titles');
                $targetedDone++;
                // The satellites store remote ids as TEXT. Plex's are integer rating keys,
                // and every endpoint below addresses them as ints.
                $ratingKey = Cast::toInt($remoteItem['remote_id']);
                if ($ratingKey < 1) {
                    continue;
                }

                $pagesFailedBefore = $stats->getPagesFailed();
                $sectionId = $this->syncTargetedItem($run, $session, $mediaTitleId, $ratingKey, $remoteItem);

                // An item with any failed endpoint is left out, because a partial fetch
                // must never sweep.
                if ($stats->getPagesFailed() === $pagesFailedBefore) {
                    $fetched[] = [
                        'media_title_id'    => $mediaTitleId,
                        'remote_library_id' => $sectionId !== null ? (string) $sectionId : null,
                    ];
                }
            }
            foreach ($session->releaseHeldPeople() as $ratingKey => $item) {
                $this->writeOrClearPeople($run, $session, $item, $mediaTitleId, $ratingKey);
            }
        }

        return $fetched;
    }

    /**
     * Fetches one rating key and writes its rows, then returns the section they were
     * written under.
     *
     * The section is the one Plex reports on the item, else the stored one. Falling back
     * keeps an item Plex omitted `librarySectionID` on from blanking the section of rows
     * that already had one, and lets the sweep remove a movie Plex no longer has.
     *
     * @param MediaServerRemoteItem $remoteItem
     */
    private function syncTargetedItem(MediaServerSyncRun $run, PlexWalkSession $session, int $mediaTitleId, int $ratingKey, array $remoteItem): ?int
    {
        $stats = $run->stats;
        $storedSectionId = self::storedSectionId($remoteItem);

        if (MediaKind::fromTitleKind($remoteItem['library_type']) === MediaKind::Movie) {
            $itemResult = $this->plexApiClient->getMetadata($run->baseUrl, $run->token, $ratingKey, false);
            $this->resultHandler->log($itemResult, __METHOD__);
            if ($itemResult->isFailure()) {
                $stats->failedRead($itemResult);

                return $storedSectionId;
            }
            $item = $itemResult->getValue();
            // Null means gone from Plex, so it is skipped, the sweep removes the stale rows of
            // its stored section, and a plain pass looks for the title without the id.
            if ($item === null) {
                $stats->recordGoneTitle($mediaTitleId, (string) $ratingKey);
                return $storedSectionId;
            }
            $sectionId = self::sectionIdOf($item) ?? $storedSectionId;
            $ctx = new PlexSectionContext($sectionId !== null ? (string) $sectionId : '', $sectionId);
            $this->processMovieLeaf($run, $ctx, $session, $item, false);

            return $sectionId;
        }

        // The title read identifies a gone show before either descendant listing.
        $titleItemResult = $this->plexApiClient->getMetadata($run->baseUrl, $run->token, $ratingKey, false, true);
        $this->resultHandler->log($titleItemResult, __METHOD__);
        $titleItem = $titleItemResult->isSuccess() ? $titleItemResult->getValue() : null;
        if ($titleItemResult->isFailure()) {
            $stats->failedRead($titleItemResult);
        } elseif ($titleItem === null) {
            $stats->recordGoneTitle($mediaTitleId, (string) $ratingKey);
            return $storedSectionId;
        }
        $sectionId = ($titleItem !== null ? self::sectionIdOf($titleItem) : null) ?? $storedSectionId;
        $ctx = new PlexSectionContext((string) $ratingKey, $sectionId);

        /** @var array<int, int> $volumeIdByVolumeKey */
        $volumeIdByVolumeKey = [];
        /** @var array<int, int> $titleIdByTitleKey */
        $titleIdByTitleKey = [];
        /** @var array<int, array<array-key, mixed>> $groupsByKey */
        $groupsByKey = [];

        // Pass 1, the leaves, whose files carry the parent and grandparent keys. Leaves
        // write no people, so each page commits as one transaction.
        $this->writer->eachListedItem(
            $stats,
            SettingsRegistry::PLEX_SYNC_PAGE_SIZE,
            fn(int $start): Result => $this->plexApiClient->getAllLeaves($run->baseUrl, $run->token, $ratingKey, $start, SettingsRegistry::PLEX_SYNC_PAGE_SIZE),
            function (array $leaf) use ($run, $ctx, &$volumeIdByVolumeKey, &$titleIdByTitleKey): void {
                $this->processMemberLeaf($run, $ctx, null, $leaf, $volumeIdByVolumeKey, $titleIdByTitleKey);
            },
            true,
            self::ratingKeyOf(...),
            sprintf("%s's list of episodes of %s", $run->serverName(), self::titleNamed($titleItem, $ratingKey)),
        );

        // Pass 2, the seasons, which carry the volume's descriptive fields.
        $childrenResult = $this->plexApiClient->getChildren($run->baseUrl, $run->token, $ratingKey);
        $this->resultHandler->log($childrenResult, __METHOD__);
        if ($childrenResult->isFailure()) {
            $stats->failedRead($childrenResult);
        } else {
            foreach ($childrenResult->getValue() as $group) {
                self::collectGroup($group, $groupsByKey);
            }
        }

        // Pass 3, the title level, resolved by its own leaves or by guid.
        if ($titleItem !== null) {
            $this->processTitleLevel($run, $ctx, $session, $titleItem, $titleIdByTitleKey, false);
        }

        $this->writeVolumes($run, $ctx, $volumeIdByVolumeKey, $groupsByKey);

        return $sectionId;
    }

    /**
     * The stored `remote_library_id` of a remote item as a Plex section id, or null.
     *
     * @param MediaServerRemoteItem $remoteItem
     */
    private static function storedSectionId(array $remoteItem): ?int
    {
        $sectionId = Cast::toIntOrNull($remoteItem['remote_library_id']);

        return $sectionId !== null && $sectionId > 0 ? $sectionId : null;
    }

    /**
     * Whether the run covers the whole library at these server locations: a scan of every library,
     * or a scan whose paths include a folder of the library or one that holds it. A scan over
     * selected paths holds no library whole, and neither does a scan of one folder inside it.
     *
     * @param list<string> $locations
     */
    private static function holdsWholeLibrary(MediaServerSyncRun $run, array $locations): bool
    {
        if ($run->fenced) {
            return false;
        }
        if ($run->scopePaths === null) {
            return true;
        }
        foreach ($locations as $location) {
            foreach ($run->pathMapper->toLocalCandidates($location) as $candidate) {
                $local = PathNormalizer::normalize($candidate);
                foreach ($run->scopePaths as $scopePath) {
                    $scope = PathNormalizer::normalize($scopePath);
                    if ($local !== '' && $scope !== '' && ($local === $scope || str_starts_with($local, rtrim($scope, '/') . '/'))) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * A Plex section's location paths, as plain strings. Plex nests them as
     * `Location: [{path: …}]`.
     *
     * @param array<array-key, mixed> $section
     * @return list<string>
     */
    private static function sectionLocations(array $section): array
    {
        $locations = $section['Location'] ?? null;
        if (!is_array($locations)) {
            return [];
        }

        $paths = [];
        foreach ($locations as $location) {
            if (!is_array($location)) {
                continue;
            }
            $path = Cast::toString($location['path'] ?? '');
            if ($path !== '') {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /**
     * Records the `machineIdentifier` the server answers with, which Plex Web detail routes need
     * and which pauses a connection that reaches another server. A failed `/identity` or database
     * write is logged and does not stop the sync.
     */
    public function confirmServer(MediaServerSyncRun $run): void
    {
        $identityResult = $this->plexApiClient->getIdentity($run->baseUrl, $run->token);
        $this->resultHandler->log($identityResult, __METHOD__);
        if ($identityResult->isFailure()) {
            return;
        }

        $recorded = $this->connectionRepository->recordServerId($run->connectionId, ConnectionProperty::PlexMachineIdentifier, $identityResult->getValue());
        $this->resultHandler->log($recorded, __METHOD__);
    }

    /**
     * Reads `librarySectionID` off a `/library/metadata` item as a positive int, or null.
     *
     * @param array<array-key, mixed> $item
     */
    private static function sectionIdOf(array $item): ?int
    {
        $sectionId = Cast::toIntOrNull($item['librarySectionID'] ?? null);
        return $sectionId !== null && $sectionId > 0 ? $sectionId : null;
    }

    // Section walks.

    /**
     * Walks movie files and title summaries, collecting matched titles for full metadata.
     */
    private function syncMovieSection(MediaServerSyncRun $run, PlexSectionContext $ctx, PlexWalkSession $session): void
    {
        $this->eachItem($run, $ctx, 1, function (array $item) use ($run, $ctx, $session): void {
            $this->processMovieLeaf($run, $ctx, $session, $item, true);
        });
    }

    /**
     * Walks a three-level section of title, group and member: types 2, 3 and 4 for show,
     * season and episode.
     *
     * Member first: the leaves carry the files, so matching them yields the canonical volume
     * and title ids the later passes decorate. A guid match is the fallback for a title with
     * no tracked leaf.
     */
    private function syncHierarchicalSection(MediaServerSyncRun $run, PlexSectionContext $ctx, PlexWalkSession $session, int $titleType, int $groupType, int $memberType): void
    {
        // Pass 1, the members. Batched, because episode leaves write no people.
        /** @var array<int, int> $volumeIdByVolumeKey parentRatingKey to media_volume_id */
        $volumeIdByVolumeKey = [];
        /** @var array<int, int> $titleIdByTitleKey grandparentRatingKey to media_title_id */
        $titleIdByTitleKey = [];
        $this->eachItem($run, $ctx, $memberType, function (array $leaf) use ($run, $ctx, $session, &$volumeIdByVolumeKey, &$titleIdByTitleKey): void {
            $this->processMemberLeaf($run, $ctx, $session, $leaf, $volumeIdByVolumeKey, $titleIdByTitleKey);
        }, batchPageWrites: true);

        // Pass 2, the groups, into an in-memory map. Not batched: a transaction around it
        // would take the writer lock for nothing, and a lock it failed to get would count as
        // a failed page over work with nothing to commit.
        /** @var array<int, array<array-key, mixed>> $groupsByKey */
        $groupsByKey = [];
        $this->eachItem($run, $ctx, $groupType, static function (array $group) use (&$groupsByKey): void {
            self::collectGroup($group, $groupsByKey);
        });

        // Pass 3 matches titles by their own leaves and otherwise by guid.
        $this->eachItem($run, $ctx, $titleType, function (array $title) use ($run, $ctx, $session, $titleIdByTitleKey): void {
            $this->processTitleLevel($run, $ctx, $session, $title, $titleIdByTitleKey, true);
        });

        $this->writeVolumes($run, $ctx, $volumeIdByVolumeKey, $groupsByKey);
    }

    /**
     * Walks a music section at album grain: artist type 8, album type 9, track type 10.
     *
     * A music file's canonical title is the album. The disc number rides on the entry,
     * because Plex has no disc object and so no `mediaserver_volumes` row, and the artist is
     * an album attribute denormalized onto the title row, which the merge sources into
     * `media_titles.artist`.
     *
     * Three passes, all matched-only:
     *   1. Tracks: each file resolves to its album's canonical title, recording the album and
     *      its artist.
     *   2. Artists: each matched artist's `Genre[]` is collected, because album listings omit
     *      it. Read-only, because an artist is not a canonical title.
     *   3. Albums: every album with a matched track gets one title row carrying the artist's
     *      genres and the album's labels, so each album is upserted once. An album with no
     *      matched track whose row already links it to a title keeps that row.
     */
    private function syncMusicSection(MediaServerSyncRun $run, PlexSectionContext $ctx): void
    {
        /** @var array<int, int> $titleIdByAlbumKey parent albumRatingKey to media_title_id */
        $titleIdByAlbumKey = [];
        /** @var array<int, int> $artistKeyByAlbumKey parent albumRatingKey to grandparent artistRatingKey */
        $artistKeyByAlbumKey = [];
        // Batched, because track leaves write no people. This is the largest write pass in
        // the app, 296k tracks on the production server.
        $this->eachItem($run, $ctx, 10, function (array $leaf) use ($run, $ctx, &$titleIdByAlbumKey, &$artistKeyByAlbumKey): void {
            $this->processTrackLeaf($run, $ctx, $leaf, $titleIdByAlbumKey, $artistKeyByAlbumKey);
        }, batchPageWrites: true);

        // Nothing under this section belongs to the app, unless a row links an album of it to a
        // title whose tracks a scan found gone, which the album pass below writes again.
        if ($titleIdByAlbumKey === [] && !$this->writer->holdsTitlesIn($run, (string) $ctx->libraryId())) {
            return;
        }

        // Only the artists that own a matched album, so the work is bounded to the matched
        // set rather than a section of more than 3,000 artists.
        $matchedArtistKeys = array_fill_keys(array_values($artistKeyByAlbumKey), true);
        /** @var array<int, list<string>> $genresByArtistKey */
        $genresByArtistKey = [];
        // Not batched, because the artist pass only fills an in-memory map and has nothing to
        // commit. A batched page here fails the pass when the writer lock is refused.
        $this->eachItem($run, $ctx, 8, static function (array $artist) use ($matchedArtistKeys, &$genresByArtistKey): void {
            $artistKey = Cast::toInt($artist['ratingKey'] ?? 0);
            if ($artistKey < 1 || !isset($matchedArtistKeys[$artistKey])) {
                return;
            }
            $genres = PlexItemMapper::tagNames($artist, 'Genre');
            if ($genres !== []) {
                $genresByArtistKey[$artistKey] = $genres;
            }
        });

        $labelsByAlbumKey = $this->albumLabels($run, $ctx, $titleIdByAlbumKey);

        // Batched, because an album row carries no people.
        $this->eachItem($run, $ctx, 9, function (array $album) use ($run, $ctx, $titleIdByAlbumKey, $genresByArtistKey, $labelsByAlbumKey): void {
            $albumKey = Cast::toInt($album['ratingKey'] ?? 0);
            // An album with no matched track keeps the row that links it to a title while Plex
            // lists it, as after a scan found its tracks gone.
            $mediaTitleId = $albumKey > 0 ? ($titleIdByAlbumKey[$albumKey] ?? $this->writer->storedTitleOf($run, (string) $albumKey)) : null;
            if ($mediaTitleId === null || $mediaTitleId < 1) {
                return;
            }
            $genres = $genresByArtistKey[Cast::toInt($album['parentRatingKey'] ?? 0)] ?? [];
            $data = PlexItemMapper::albumTitleData($album, $genres, $ctx->libraryId());
            // The listing carries no labels, so they come from the reads above. An album those
            // reads did not finish keeps the labels its row holds, and one Plex did not name
            // among the labeled albums carries none. The reads cover matched albums alone, so an
            // album with no matched track keeps the labels its row holds too.
            $data['labels'] = $labelsByAlbumKey === null || !isset($titleIdByAlbumKey[$albumKey]) ? null
                : (array_key_exists($albumKey, $labelsByAlbumKey) ? $labelsByAlbumKey[$albumKey] : []);
            $this->writer->writeTitle($run, $mediaTitleId, $data);
        }, batchPageWrites: true);
    }

    /**
     * The labels of each matched album in a music section that carries any, by album rating key,
     * or null when Plex could not be read, so the walk keeps the labels each row holds.
     *
     * An album listing carries no `Label` array, so the labels come from three reads: the server's
     * label catalog, the albums of the section that carry any of its labels, and the full metadata
     * of those albums the walk matched, {@see SettingsRegistry::PLEX_METADATA_BATCH_SIZE} to a
     * request. A section whose albums carry no label costs two requests, and an album Plex does
     * not name among the labeled ones carries none. A labeled album the metadata read leaves out
     * maps to null, so it keeps the labels its row holds too.
     *
     * A read that fails counts as a failed read of the run, so the sync says so in its result and
     * keeps the section's stored stamps, and the next sync reads the section again rather than
     * skipping it as unchanged with the labels it could not read.
     *
     * @param array<int, int> $titleIdByAlbumKey
     * @return array<int, list<string>|null>|null
     */
    private function albumLabels(MediaServerSyncRun $run, PlexSectionContext $ctx, array $titleIdByAlbumKey): ?array
    {
        $catalog = $this->plexApiClient->getLabelCatalog($run->baseUrl, $run->token);
        $this->resultHandler->log($catalog, __METHOD__);
        if ($catalog->isFailure()) {
            $run->stats->failedRead($catalog);
            return null;
        }
        if ($catalog->getValue() === []) {
            return [];
        }
        $labeled = $this->plexApiClient->getLabeledAlbumKeys($run->baseUrl, $run->token, $ctx->sectionKey, array_column($catalog->getValue(), 'key'));
        $this->resultHandler->log($labeled, __METHOD__);
        if ($labeled->isFailure()) {
            $run->stats->failedRead($labeled);
            return null;
        }
        $matched = array_values(array_filter($labeled->getValue(), static fn(int $albumKey): bool => isset($titleIdByAlbumKey[$albumKey])));

        /** @var array<int, list<string>|null> $labels */
        $labels = array_fill_keys($matched, null);
        foreach (array_chunk($matched, SettingsRegistry::PLEX_METADATA_BATCH_SIZE) as $chunk) {
            $albums = $this->plexApiClient->getMetadataBatch($run->baseUrl, $run->token, $chunk);
            $this->resultHandler->log($albums, __METHOD__);
            if ($albums->isFailure()) {
                $run->stats->failedRead($albums);
                return null;
            }
            foreach ($albums->getValue() as $albumKey => $album) {
                $labels[Cast::toInt($albumKey)] = PlexItemMapper::tagNames($album, 'Label');
            }
        }

        return $labels;
    }

    /**
     * Reads the albums a plain scoped pass names in a music section by their Plex ids, and reports
     * whether it did, which is when neither the read by artist folder nor the section walk is
     * needed.
     *
     * Each album of the scope is asked for by the id the change feed gave it, the
     * `parentRatingKey` of its changed track, or else by the id the connection's last read stored
     * for it in this section. Plex is asked for the tracks of
     * {@see SettingsRegistry::PLEX_ALBUMS_PER_REQUEST} albums at a time through
     * {@see PlexApiClient::getSectionTracksOfAlbums()}, so a part of the feed that names 430
     * albums across hundreds of artist folders costs a few requests, where the read by artist
     * folder stops at {@see SettingsRegistry::MEDIASERVER_MAX_SCOPED_MUSIC_ARTISTS} folders and
     * walks the whole section, 296,000 tracks on a large library. Only tracks inside the pass's
     * scope are written, as the read by artist folder writes them.
     *
     * The read is not used, and the caller reads by artist folder or walks as before, when an
     * album of the scope has no Plex id, such as an album the feed did not name that Plex has not
     * listed yet, or when an answer does not hold exactly the albums asked for. A Plex that does
     * not know the filter leaves it out and lists every track of the section, and one that reads
     * it otherwise can list none, so the first page of the first request is checked before the
     * read writes anything, and an album asked for that no track of the answers names, or a
     * track of an album not asked for, sends the scope to the read by artist folder.
     *
     * @param list<string> $scopePaths
     */
    private function readAlbumsById(MediaServerSyncRun $run, PlexSectionContext $ctx, MediaServerLibrary $library, array $scopePaths): bool
    {
        $scoped = MediaServerArtistFolders::inScope($library, $run->pathMapper, $scopePaths);
        if ($scoped['scope'] === []) {
            return false;
        }
        $expected = $this->targetRepository->albumTitleIdsInScope($scoped['scope']);
        if ($expected === []) {
            return false;
        }
        $stored = $this->targetRepository->storedIdsInLibrary($run->connectionId, $library->id, array_keys($expected));
        /** @var array<string, true> $asked */
        $asked = [];
        $unknown = 0;
        foreach ($expected as $titleId => $titlePath) {
            $ids = $run->feedItemIds[$titlePath] ?? $stored[$titleId] ?? [];
            if ($ids === []) {
                $unknown++;
            }
            foreach ($ids as $id) {
                $asked[(string) $id] = true;
            }
        }
        if ($unknown > 0) {
            $this->note(sprintf(
                'section "%s": %s of %s in scope have no Plex ID from the change feed or an earlier read, so the albums are read by artist folder.',
                $library->label,
                CountFormatter::format($unknown),
                CountFormatter::withNoun(count($expected), 'album', 'albums'),
            ));

            return false;
        }
        $chunks = array_chunk(array_map(strval(...), array_keys($asked)), SettingsRegistry::PLEX_ALBUMS_PER_REQUEST);
        $probe = $this->plexApiClient->getSectionTracksOfAlbums($run->baseUrl, $run->token, $ctx->sectionKey, $chunks[0], 0, SettingsRegistry::PLEX_SYNC_PAGE_SIZE);
        $this->resultHandler->log($probe, __METHOD__);
        if ($probe->isFailure() || self::foreignAlbum($probe->getValue()['items'], $asked) !== null || ($probe->getValue()['items'] === [] && $chunks[0] !== [])) {
            $this->note(self::albumsByArtistLine($library->label, count($asked)), LogLevel::Info);

            return false;
        }

        $touchedBefore = array_fill_keys($run->stats->getTouchedTitleIds(), true);
        /** @var array<int, int> $titleIdByAlbumKey */
        $titleIdByAlbumKey = [];
        /** @var array<int, int> $artistKeyByAlbumKey */
        $artistKeyByAlbumKey = [];
        /** @var array<string, true> $answered the albums a track of the answers names */
        $answered = [];
        $foreign = null;
        $failedBefore = $run->stats->getPagesFailed();
        LineChange::before($run->progress);
        $run->progress->note(MediaServerWalkProgress::stage($ctx->sectionTitle, sprintf('reading the tracks of %s by their Plex IDs', CountFormatter::withNoun(count($asked), 'album', 'albums'))));
        // The probe is the first page of the first request, so it is read once.
        $unread = $probe;
        foreach ($chunks as $chunk) {
            $this->writer->eachListedItem(
                $run->stats,
                SettingsRegistry::PLEX_SYNC_PAGE_SIZE,
                function (int $start) use ($run, $ctx, $chunk, &$unread): Result {
                    $page = $start === 0 && $unread !== null ? $unread : $this->plexApiClient->getSectionTracksOfAlbums($run->baseUrl, $run->token, $ctx->sectionKey, $chunk, $start, SettingsRegistry::PLEX_SYNC_PAGE_SIZE);
                    $unread = null;

                    return $page;
                },
                function (array $leaf) use ($run, $ctx, $scoped, $asked, &$answered, &$foreign, &$titleIdByAlbumKey, &$artistKeyByAlbumKey): void {
                    $album = Cast::toString($leaf['parentRatingKey'] ?? '');
                    if (!isset($asked[$album])) {
                        $foreign ??= $album;
                        return;
                    }
                    $answered[$album] = true;
                    if (self::leafInScope($leaf, $run, $scoped['scope'])) {
                        $this->processTrackLeaf($run, $ctx, $leaf, $titleIdByAlbumKey, $artistKeyByAlbumKey);
                    }
                },
                true,
                self::ratingKeyOf(...),
                sprintf("%s's list of the tracks of %s in \"%s\"", $run->serverName(), CountFormatter::withNoun(count($chunk), 'album', 'albums'), $library->label),
            );
            if ($foreign !== null || $run->stats->getPagesFailed() > $failedBefore) {
                break;
            }
        }
        $missing = array_diff_key($asked, $answered);
        if ($foreign !== null || $missing !== []) {
            $this->note(sprintf(
                'section "%s": Plex answered the read of %s by ID with %s, so the albums are read by artist folder.',
                $library->label,
                CountFormatter::withNoun(count($asked), 'album', 'albums'),
                $foreign !== null ? 'a track of an album not asked for' : CountFormatter::withNoun(count($missing), 'album', 'albums') . ' left out',
            ), LogLevel::Info);

            return false;
        }
        $this->writeScopedAlbums($run, $ctx, $titleIdByAlbumKey, $artistKeyByAlbumKey);

        $touchedNow = array_fill_keys($run->stats->getTouchedTitleIds(), true);
        $missingTitles = [];
        foreach ($expected as $titleId => $titlePath) {
            if (!isset($touchedNow[$titleId]) || isset($touchedBefore[$titleId])) {
                $missingTitles[] = $titlePath;
            }
        }
        $run->stats->incrementSectionsFresh();
        $this->note(self::albumsByIdLine($library->label, count($asked), count($chunks), count($expected) - count($missingTitles), count($expected), self::sample(' Not listed yet: ', $missingTitles)), LogLevel::Info);

        return true;
    }

    /**
     * The id of the first album among the tracks that is not one of `$asked`, or null when every
     * track belongs to an album asked for.
     *
     * @param list<array<array-key, mixed>> $tracks
     * @param array<string, true> $asked
     */
    private static function foreignAlbum(array $tracks, array $asked): ?string
    {
        foreach ($tracks as $track) {
            $album = Cast::toString($track['parentRatingKey'] ?? '');
            if (!isset($asked[$album])) {
                return $album;
            }
        }

        return null;
    }

    /**
     * Reads the artist folders a plain scoped pass names in a music section, and reports
     * whether it did, which is when the section walk is not needed.
     *
     * One changed album otherwise walks the whole section, the artists, the albums and every
     * track, about 1,900 tracks in ten pages on the lab's 23 artists and 296,000 on a large
     * library. A changed album's artist folder is a few requests: the tracks Plex holds under
     * the folder, through {@see PlexApiClient::getSectionTracksUnderFolder()}, then their
     * albums and artists in one metadata batch each. Only tracks inside the pass's scope are
     * written, so the rest of the folder's albums keep the rows they had.
     *
     * Plex is asked by the folder's path and never by the artist's name, because Plex files a
     * folder under the artist its tags or its match name, which need not be the folder's name,
     * and one folder can hold the albums of several Plex artists. A folder Plex lists no track
     * under is one Plex has not scanned yet, so it is left for a later pass, and the pass logs
     * the albums it did not reach. It never walks the section instead, because a plain scan
     * pays for what it changed and Scan & Update walks every section.
     *
     * A Plex that does not know the path filter lists every track of the section for the first
     * folder. That list holds the tracks of every folder in the scope, so the pass writes them
     * from it and asks about no other folder.
     *
     * A scope that names the section's root, or more artist folders than
     * {@see SettingsRegistry::MEDIASERVER_MAX_SCOPED_MUSIC_ARTISTS}, is a delta the walk
     * serves better, and the section is walked as before.
     *
     * Like the Jellyfin family's artist-scoped walk, a read stamps nothing. It saw a slice of
     * the section, so the section keeps its watermark and stays out of the sweep scope.
     *
     * @param list<string> $scopePaths
     */
    private function readScopedArtists(MediaServerSyncRun $run, PlexSectionContext $ctx, MediaServerLibrary $library, array $scopePaths): bool
    {
        $scoped = MediaServerArtistFolders::inScope($library, $run->pathMapper, $scopePaths);
        if ($scoped['folders'] === []) {
            $this->note(sprintf('section "%s": the scope names no artist folder, so the section is walked.', $library->label));
            return false;
        }
        if (count($scoped['folders']) > SettingsRegistry::MEDIASERVER_MAX_SCOPED_MUSIC_ARTISTS) {
            $this->note(sprintf(
                'section "%s": %s in scope exceed the scoped-pass bound of %d, so the section is walked.',
                $library->label,
                CountFormatter::withNoun(count($scoped['folders']), 'artist folder', 'artist folders'),
                SettingsRegistry::MEDIASERVER_MAX_SCOPED_MUSIC_ARTISTS,
            ));
            return false;
        }

        $expected = $this->targetRepository->albumTitleIdsInScope($scoped['scope']);
        $touchedBefore = array_fill_keys($run->stats->getTouchedTitleIds(), true);

        /** @var array<int, int> $titleIdByAlbumKey */
        $titleIdByAlbumKey = [];
        /** @var array<int, int> $artistKeyByAlbumKey */
        $artistKeyByAlbumKey = [];
        $listedWholeSection = false;
        // A folder whose name holds a comma is asked for by a part of its name, whose answer can
        // list a neighbor folder of the scope too, so each folder is asked for once and each track
        // is written once. That part ends without the folder's trailing slash, so it is the same
        // folder as a folder of the scope asked for with its slash, and its answer holds that
        // folder's tracks too. The folders are therefore keyed without the slash, and the form
        // without it is the one asked for.
        /** @var array<string, string> $serverFolders */
        $serverFolders = [];
        foreach ($scoped['paths'] as $folderPath) {
            foreach (self::serverFolders($library, $run->pathMapper, $folderPath) as $serverFolder) {
                $key = rtrim($serverFolder, '/\\');
                if (!isset($serverFolders[$key]) || $serverFolder === $key) {
                    $serverFolders[$key] = $serverFolder;
                }
            }
        }
        /** @var array<string, true> $writtenTracks */
        $writtenTracks = [];
        LineChange::before($run->progress);
        $run->progress->note(MediaServerWalkProgress::stage($ctx->sectionTitle, 'reading the tracks of the artist folders'));
        foreach ($serverFolders as $serverFolder) {
            $this->writer->eachListedItem(
                $run->stats,
                SettingsRegistry::PLEX_SYNC_PAGE_SIZE,
                fn(int $start): Result => $this->plexApiClient->getSectionTracksUnderFolder($run->baseUrl, $run->token, $ctx->sectionKey, $serverFolder, $start, SettingsRegistry::PLEX_SYNC_PAGE_SIZE),
                function (array $leaf) use ($run, $ctx, $scoped, $serverFolder, &$titleIdByAlbumKey, &$artistKeyByAlbumKey, &$listedWholeSection, &$writtenTracks): void {
                    if (!self::leafUnderServerFolder($leaf, $serverFolder)) {
                        $listedWholeSection = true;
                    }
                    $ratingKey = self::ratingKeyOf($leaf);
                    if ($ratingKey !== null && isset($writtenTracks[$ratingKey])) {
                        return;
                    }
                    if (self::leafInScope($leaf, $run, $scoped['scope'])) {
                        $this->processTrackLeaf($run, $ctx, $leaf, $titleIdByAlbumKey, $artistKeyByAlbumKey);
                        if ($ratingKey !== null) {
                            $writtenTracks[$ratingKey] = true;
                        }
                    }
                },
                true,
                self::ratingKeyOf(...),
                sprintf("%s's list of the tracks under %s in \"%s\"", $run->serverName(), $serverFolder, $library->label),
            );
            if ($listedWholeSection) {
                break;
            }
        }
        if ($listedWholeSection) {
            $this->note(sprintf(
                'section "%s": Plex left the folder out of its answer and listed every track, so the tracks of every folder in the scope were read from that one list.',
                $library->label,
            ), LogLevel::Info);
        }
        $this->writeScopedAlbums($run, $ctx, $titleIdByAlbumKey, $artistKeyByAlbumKey);

        $touchedNow = array_fill_keys($run->stats->getTouchedTitleIds(), true);
        $missing = [];
        foreach ($expected as $titleId => $titlePath) {
            if (!isset($touchedNow[$titleId]) || isset($touchedBefore[$titleId])) {
                $missing[] = $titlePath;
            }
        }
        $run->stats->incrementSectionsFresh();
        $this->note(sprintf(
            'section "%s": the read of %s covered %s of %s, with no walk.%s',
            $library->label,
            CountFormatter::withNoun(count($scoped['folders']), 'artist folder', 'artist folders'),
            CountFormatter::format(count($expected) - count($missing)),
            CountFormatter::withNoun(count($expected), 'album', 'albums'),
            self::sample(' Not listed yet: ', $missing),
        ), LogLevel::Info);
        if (count($missing) > ListWords::LISTED) {
            $this->note(sprintf('section "%s": Every album not listed yet: %s.', $library->label, implode(', ', $missing)), LogLevel::Info);
        }

        return true;
    }

    /**
     * One artist folder as the server names it, with its closing separator, once for each of
     * the library's locations that holds it. The location is the server's own spelling of the
     * path, so a Plex on Windows is asked with its backslashes. A folder with a comma in its path
     * comes back as its longest part without one, which lists the folder's tracks and may list
     * a neighbor's: on the lab's Plex 1.43.5, `file=/media/Music/2 Chainz, Lil Wayne/` listed
     * the tracks of `/media/Music/2 Chainz/` as well. The caller asks each such part once and
     * writes each track it lists once.
     *
     * @return list<string>
     */
    private static function serverFolders(MediaServerLibrary $library, PathMapper $pathMapper, string $folderPath): array
    {
        $folders = [];
        foreach ($library->locations as $location) {
            foreach ($pathMapper->toLocalCandidates($location) as $candidate) {
                $local = PathNormalizer::normalize($candidate);
                if ($local === '' || !str_starts_with($folderPath, $local . '/')) {
                    continue;
                }
                $separator = str_contains($location, '\\') ? '\\' : '/';
                $name = substr($folderPath, strlen($local) + 1);
                $folder = rtrim($location, '/\\') . $separator . str_replace('/', $separator, $name) . $separator;
                // Plex reads a comma in a filter as "or", so the folder is asked for by its longest
                // part without one, and the caller keeps the tracks inside its scope.
                $parts = explode(',', $folder);
                usort($parts, static fn(string $x, string $y): int => strlen($y) <=> strlen($x));
                $folders[$parts[0]] = true;
            }
        }

        return array_map(strval(...), array_keys($folders));
    }

    /**
     * Whether a file of the track lies under the folder as the server names it, compared as Plex
     * compares it, without regard to case.
     *
     * @param array<array-key, mixed> $leaf
     */
    private static function leafUnderServerFolder(array $leaf, string $serverFolder): bool
    {
        foreach (PlexItemMapper::files($leaf, null, null) as $file) {
            if (mb_stripos($file['path'], $serverFolder) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether any of a track's files, translated to local paths, sits inside the scope.
     *
     * @param array<array-key, mixed> $leaf
     * @param list<string> $scope
     */
    private static function leafInScope(array $leaf, MediaServerSyncRun $run, array $scope): bool
    {
        foreach (PlexItemMapper::files($leaf, null, null) as $file) {
            foreach ($run->pathMapper->toLocalCandidates($file['path']) as $candidate) {
                $local = PathNormalizer::normalize($candidate);
                foreach ($scope as $path) {
                    if ($local === $path || str_starts_with($local, $path . '/')) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Writes the title row of each album a scoped read matched, with its artist's genres, from
     * one metadata batch for the albums and one for their artists.
     *
     * @param array<int, int> $titleIdByAlbumKey
     * @param array<int, int> $artistKeyByAlbumKey
     */
    private function writeScopedAlbums(MediaServerSyncRun $run, PlexSectionContext $ctx, array $titleIdByAlbumKey, array $artistKeyByAlbumKey): void
    {
        if ($titleIdByAlbumKey === []) {
            return;
        }
        $albums = $this->plexApiClient->getMetadataBatch($run->baseUrl, $run->token, array_keys($titleIdByAlbumKey));
        $this->resultHandler->log($albums, __METHOD__);
        if ($albums->isFailure()) {
            $run->stats->failedRead($albums);
            return;
        }
        $artists = $this->plexApiClient->getMetadataBatch($run->baseUrl, $run->token, array_values(array_unique(array_values($artistKeyByAlbumKey))));
        $this->resultHandler->log($artists, __METHOD__);
        if ($artists->isFailure()) {
            $run->stats->failedRead($artists);
            return;
        }
        $genresByArtistKey = [];
        foreach ($artists->getValue() as $artistKey => $artist) {
            $genresByArtistKey[$artistKey] = PlexItemMapper::tagNames($artist, 'Genre');
        }

        $albumItems = $albums->getValue();
        $this->writer->inPageTransaction($run->stats, function () use ($run, $ctx, $titleIdByAlbumKey, $artistKeyByAlbumKey, $albumItems, $genresByArtistKey): void {
            foreach ($titleIdByAlbumKey as $albumKey => $mediaTitleId) {
                $album = $albumItems[$albumKey] ?? null;
                if ($album === null) {
                    continue;
                }
                $genres = $genresByArtistKey[$artistKeyByAlbumKey[$albumKey] ?? 0] ?? [];
                $this->writer->writeTitle($run, $mediaTitleId, PlexItemMapper::albumTitleData($album, $genres, $ctx->libraryId()));
            }
        });
    }

    /**
     * A label and the first three names of a list, with how many more there are, or nothing
     * for an empty list. A cut list is logged whole on a line of its own.
     *
     * @param list<string> $names
     */
    private static function sample(string $label, array $names): string
    {
        return $names === [] ? '' : $label . ListWords::firstAndMore($names) . '.';
    }

    /** Logs one line of the scoped music read through the result handler, which this service logs with. */
    private function note(string $message, LogLevel $level = LogLevel::Debug): void
    {
        $this->resultHandler->log(Result::success($message, $level)->withCategory(LogCategory::forClass(self::class)), __METHOD__);
    }

    /**
     * Pages every item of one Plex type in a section, keyed by rating key, so a listing that
     * Plex changes during the walk is read once more rather than failing the section, and only
     * a second change counts as a failed page. See
     * {@see MediaServerSatelliteWriter::eachListedItem()}.
     *
     * @param callable(array<array-key, mixed>): void $onItem
     */
    private function eachItem(MediaServerSyncRun $run, PlexSectionContext $ctx, int $type, callable $onItem, bool $batchPageWrites = false): void
    {
        $unit = MediaServerWalkProgress::plexUnit($type);
        $this->writer->eachListedItem(
            $run->stats,
            SettingsRegistry::PLEX_SYNC_PAGE_SIZE,
            fn(int $start): Result => $this->plexApiClient->getSectionItems($run->baseUrl, $run->token, $ctx->sectionKey, $type, $start, SettingsRegistry::PLEX_SYNC_PAGE_SIZE),
            $onItem,
            $batchPageWrites,
            self::ratingKeyOf(...),
            sprintf("%s's list of %s in \"%s\"", $run->serverName(), $unit, $ctx->sectionTitle),
            // Per page rather than per item. MediaServerWalkProgress says why the library
            // counter alone leaves a large music section looking hung for its whole walk,
            // and the fraction is what moves the bar.
            static function (int $start, int $total, float $pageSeconds) use ($run, $ctx, $unit): void {
                $slow = MediaServerWalkProgress::slowServer($run->serverName(), $pageSeconds);
                $run->progress->note(
                    MediaServerWalkProgress::page($ctx->sectionTitle, $unit, $start, $total) . $slow,
                    MediaServerWalkProgress::unitFraction($start, $total),
                    MediaServerWalkProgress::count($ctx->sectionTitle, $unit, $start, $total, $slow),
                );
            },
        );
    }

    /**
     * The rating key that names a Plex item in a listing, which the walk checks across a page
     * boundary, or null for an item without one.
     *
     * @param array<array-key, mixed> $item
     */
    private static function ratingKeyOf(array $item): ?string
    {
        $ratingKey = Cast::toInt($item['ratingKey'] ?? 0);

        return $ratingKey > 0 ? (string) $ratingKey : null;
    }

    /**
     * A show's name for a log line, in quotation marks, or the rating key Plex numbers it by
     * when the show's own read failed.
     *
     * @param array<array-key, mixed>|null $titleItem
     */
    private static function titleNamed(?array $titleItem, int $ratingKey): string
    {
        $title = trim(Cast::toString($titleItem['title'] ?? ''));

        return $title !== '' ? '"' . $title . '"' : sprintf('the show that Plex numbers %d', $ratingKey);
    }

    // Per-item processors, shared by the section walk and the targeted path.

    /**
     * Processes one movie: its files, then on a match its title row, tag lookups and people.
     *
     * `$collectForEnrichment` is true on the section walk, whose listing item lacks
     * `Producer[]`, `Rating[]`, `Label[]` and `Collection[]`. The targeted path passes a
     * full-metadata item carrying all four, so it collects nothing.
     *
     * @param array<array-key, mixed> $item
     */
    private function processMovieLeaf(MediaServerSyncRun $run, PlexSectionContext $ctx, PlexWalkSession $session, array $item, bool $collectForEnrichment): void
    {
        $ratingKey = Cast::toInt($item['ratingKey'] ?? 0);
        if ($ratingKey < 1) {
            return;
        }

        // The canonical title comes from the first matched file's chain, and otherwise from the
        // row that already links this item to a title, as for a movie whose video a scan found
        // gone while Plex still lists it, so the row stays until Plex no longer lists the movie.
        $targets = $this->writer->writeFiles($run, PlexItemMapper::files($item, PlexItemMapper::editionTitle($item), $ctx->libraryId()));
        $mediaTitleId = $targets[0]['media_title_id'] ?? $this->writer->storedTitleOf($run, (string) $ratingKey);
        // Matched-only: a movie whose file the app does not track and that no row links to a
        // title gets no title row. The sync decorates the library rather than mirroring Plex.
        if ($mediaTitleId === null) {
            return;
        }
        // A held title is one a plain pass leaves to Scan & Update, so nothing more is read
        // or written for it.
        if ($this->writer->writeTitle($run, $mediaTitleId, self::titleData($item, $ctx, $collectForEnrichment)) !== MediaServerTitleWrite::Filled) {
            return;
        }
        $this->upsertTagLookups($run, $item);
        $this->decidePeople($run, $session, $item, $mediaTitleId, $ratingKey, $collectForEnrichment);
    }

    /**
     * Processes one episode leaf: its files and entry row, recording the season and show
     * each file resolved to for the later passes. `$session` collects the leaf for the
     * opt-in leaf enrichment, and is null on the targeted path.
     *
     * @param array<array-key, mixed> $leaf
     * @param array<int, int> $volumeIdByVolumeKey parentRatingKey to media_volume_id
     * @param array<int, int> $titleIdByTitleKey grandparentRatingKey to media_title_id
     */
    private function processMemberLeaf(
        MediaServerSyncRun $run,
        PlexSectionContext $ctx,
        ?PlexWalkSession   $session,
        array              $leaf,
        array              &$volumeIdByVolumeKey,
        array              &$titleIdByTitleKey,
    ): void {
        $ratingKey = Cast::toInt($leaf['ratingKey'] ?? 0);
        if ($ratingKey < 1) {
            return;
        }
        $groupKey = Cast::toInt($leaf['parentRatingKey'] ?? 0);
        $titleKey = Cast::toInt($leaf['grandparentRatingKey'] ?? 0);
        $targets = $this->writer->writeFiles($run, PlexItemMapper::files($leaf, PlexItemMapper::editionTitle($leaf), $ctx->libraryId()));
        foreach ($targets as $target) {
            if ($groupKey > 0 && $target['media_volume_id'] !== null) {
                $volumeIdByVolumeKey[$groupKey] = $target['media_volume_id'];
            }
            if ($titleKey > 0) {
                $titleIdByTitleKey[$titleKey] = $target['media_title_id'];
            }
        }
        $entryId = $this->writer->writeEntry($run, $targets, Cast::toIntOrNull($leaf['index'] ?? null), PlexItemMapper::entryData($leaf, $ctx->libraryId()));
        if ($entryId !== null && $session !== null && $session->leafTargets !== null
            && $this->writer->updatesTitle($run, $targets[0]['media_title_id'])) {
            $session->leafTargets[$ratingKey] = true;
        }
    }

    /**
     * Processes one track leaf at album grain: the track's file resolves to its album's
     * canonical title, so the album's key is recorded against the title id rather than the
     * artist's. The disc number rides on the entry.
     *
     * @param array<array-key, mixed> $leaf
     * @param array<int, int> $titleIdByAlbumKey   parent albumRatingKey to media_title_id
     * @param array<int, int> $artistKeyByAlbumKey parent albumRatingKey to grandparent artistRatingKey
     */
    private function processTrackLeaf(
        MediaServerSyncRun $run,
        PlexSectionContext $ctx,
        array              $leaf,
        array              &$titleIdByAlbumKey,
        array              &$artistKeyByAlbumKey,
    ): void {
        if (Cast::toInt($leaf['ratingKey'] ?? 0) < 1) {
            return;
        }
        $albumKey = Cast::toInt($leaf['parentRatingKey'] ?? 0);
        $artistKey = Cast::toInt($leaf['grandparentRatingKey'] ?? 0);
        $targets = $this->writer->writeFiles($run, PlexItemMapper::files($leaf, null, $ctx->libraryId()));
        foreach ($targets as $target) {
            if ($albumKey > 0) {
                $titleIdByAlbumKey[$albumKey] = $target['media_title_id'];
                if ($artistKey > 0) {
                    $artistKeyByAlbumKey[$albumKey] = $artistKey;
                }
            }
        }
        $this->writer->writeEntry($run, $targets, Cast::toIntOrNull($leaf['index'] ?? null), PlexItemMapper::entryData($leaf, $ctx->libraryId()), isTrack: true);
    }

    /**
     * Keeps one season item by its rating key for {@see writeVolumes()}.
     *
     * @param array<array-key, mixed> $group
     * @param array<int, array<array-key, mixed>> $groupsByKey
     */
    private static function collectGroup(array $group, array &$groupsByKey): void
    {
        $groupKey = Cast::toInt($group['ratingKey'] ?? 0);
        if ($groupKey > 0) {
            $groupsByKey[$groupKey] = $group;
        }
    }

    /**
     * Processes one show item. The canonical title comes from its own leaves first, by
     * external guid next, and last from the row that already links the show to a title: the
     * leaves are files Plex listed under this show, matched by path, where the guid query has no
     * path clause and binds the show to whichever title holds that id in any library.
     *
     * `$collectForEnrichment` has the meaning {@see processMovieLeaf()} gives it.
     *
     * @param array<array-key, mixed> $title
     * @param array<int, int> $titleIdByTitleKey grandparentRatingKey to media_title_id
     */
    private function processTitleLevel(MediaServerSyncRun $run, PlexSectionContext $ctx, PlexWalkSession $session, array $title, array $titleIdByTitleKey, bool $collectForEnrichment): void
    {
        $ratingKey = Cast::toInt($title['ratingKey'] ?? 0);
        if ($ratingKey < 1) {
            return;
        }
        $ids = PlexItemMapper::extractExternalIds($title);
        $mediaTitleId = ($titleIdByTitleKey[$ratingKey] ?? null)
            ?? $this->targetRepository->resolveTitleIdByGuids($ids['tmdb_id'], $ids['tvdb_id'], $ids['imdb_id'], $run->servedPaths)
            ?? $this->writer->storedTitleOf($run, (string) $ratingKey);
        // Matched-only: a show with no tracked leaf, no guid match, and no row that links it to a
        // title gets no row. A show whose episodes a scan found gone keeps the row it had while
        // Plex still lists the show.
        if ($mediaTitleId === null || $mediaTitleId < 1) {
            return;
        }
        // A guid match can name a title under a path that does not name this connection,
        // and writeTitle() refuses it.
        // A held title is one a plain pass leaves to Scan & Update, so nothing more is read
        // or written for it.
        $data = self::titleData($title, $ctx, $collectForEnrichment);
        if ($this->writer->writeTitle($run, $mediaTitleId, $data) !== MediaServerTitleWrite::Filled) {
            return;
        }
        // A new GUID the write held back is written where Plex's list of the show's order holds
        // episodes of the series. The walk's title pass and the targeted path
        // hold no transaction here, so the read of that list keeps no other writer waiting.
        if ($this->sameShow->settle($run->connection, $run->connectionId, $run->baseUrl, $mediaTitleId, $data, $run->runNow)) {
            $run->stats->changedRows()->title($mediaTitleId);
        }
        $this->upsertTagLookups($run, $title);
        $this->decidePeople($run, $session, $title, $mediaTitleId, $ratingKey, $collectForEnrichment);
    }

    /**
     * Judges whether the item the sync just wrote matched another work, then writes its people,
     * holds them until the targeted title's other items are written, or collects the item for
     * the enrichment pass that writes them.
     *
     * @param array<array-key, mixed> $item
     */
    private function decidePeople(MediaServerSyncRun $run, PlexWalkSession $session, array $item, int $mediaTitleId, int $ratingKey, bool $collectForEnrichment): void
    {
        $this->writer->matchedAnotherWork($run, (string) $ratingKey);
        if ($collectForEnrichment) {
            $session->enrichmentTargets[$ratingKey] = $mediaTitleId;
            if (MediaKind::fromTitleKind(PlexItemMapper::titleKind($item['type'] ?? null)) === MediaKind::Series) {
                $session->enrichmentShows[$ratingKey] = true;
            }
            return;
        }
        if ($session->heldPeople !== null) {
            $session->heldPeople[$ratingKey] = $item;
            return;
        }
        $this->writeOrClearPeople($run, $session, $item, $mediaTitleId, $ratingKey);
    }

    /**
     * Writes the title's people from the item that wins the title, the one every other field
     * reads, see {@see MediaServerSatelliteWriter::winsTitle()}. When every item of the title
     * matched another work, it clears the people Plex wrote, and keeps a metadata provider's,
     * by writing an empty list.
     *
     * @param array<array-key, mixed> $item
     */
    private function writeOrClearPeople(MediaServerSyncRun $run, PlexWalkSession $session, array $item, int $mediaTitleId, int $ratingKey): void
    {
        $wins = $this->writer->winsTitle($run, $mediaTitleId, (string) $ratingKey);
        if ($wins === true) {
            $this->populateTitlePeople($run, $session, $item, $mediaTitleId);
        } elseif ($wins === null) {
            $this->populateTitlePeople($run, $session, [], $mediaTitleId);
        }
    }

    /**
     * The title row of one item. A listing item carries no `Label[]`, `Collection[]` or
     * `Rating[]`, and only the first two `Genre[]`, so its row keeps the stored lists,
     * provider ratings and genres until {@see enrichSectionWalkTitles()} writes them. Writing
     * the listing's would read as labels, collections, ratings and genres removed until the
     * enrichment answers, and until the next sync after an enrichment batch that failed. It
     * would also write every walked title twice. A new row takes the listing's two genres,
     * and the enrichment of the same pass writes the whole list.
     *
     * @param array<array-key, mixed> $item
     * @return MediaServerTitleData
     */
    private static function titleData(array $item, PlexSectionContext $ctx, bool $fromListing): array
    {
        $data = PlexItemMapper::titleData($item, $ctx->libraryId());
        if ($fromListing) {
            $data['labels'] = null;
            $data['collections'] = null;
            $data['from_listing'] = true;
        }

        return $data;
    }

    /**
     * Writes a volume row for every season resolved to a canonical volume.
     *
     * @param array<int, int> $volumeIdByVolumeKey
     * @param array<int, array<array-key, mixed>> $groupsByKey
     */
    private function writeVolumes(MediaServerSyncRun $run, PlexSectionContext $ctx, array $volumeIdByVolumeKey, array $groupsByKey): void
    {
        $volumes = [];
        foreach ($volumeIdByVolumeKey as $groupKey => $volumeId) {
            $volumes[] = [
                'media_volume_id' => $volumeId,
                'data'            => PlexItemMapper::volumeData($groupKey, $groupsByKey[$groupKey] ?? [], $ctx->libraryId()),
            ];
        }
        $this->writer->writeVolumes($run, $volumes);
    }

    // Enrichment and people.

    /**
     * Makes a title's actor, director, writer and producer links the item's `Role`,
     * `Director`, `Writer` and `Producer` arrays, in Plex's billing order, writing only what
     * differs. A plain scan's pass keeps a metadata provider's cast. Actors stop at
     * {@see SettingsRegistry::PLEX_CAST_LIMIT}. A person Plex lists twice in one role, as an
     * actor playing two characters, keeps the first billing and both characters.
     *
     * A write that fails drops its people from the pass's cache and runs once more, because a
     * person deleted since the pass resolved them fails it and resolving again creates them
     * anew. A second failure is a warning and counts no links.
     *
     * @param array<array-key, mixed> $item
     */
    private function populateTitlePeople(MediaServerSyncRun $run, PlexWalkSession $session, array $item, int $mediaTitleId): void
    {
        $written = $this->writeTitlePeople($run, $session, $item, $mediaTitleId);
        if ($written->isFailure()) {
            $written->withLogLevel(LogLevel::Debug)->log($this->resultHandler, __METHOD__);
            $written = $this->writeTitlePeople($run, $session, $item, $mediaTitleId);
        }
        if ($written->isFailure()) {
            $written->withLogLevel(LogLevel::Warning)->log($this->resultHandler, __METHOD__);
            return;
        }
        $run->stats->addPeopleLinks($written->getValue());
    }

    /**
     * Resolves the item's people and writes the title's links, and drops those people from the
     * pass's cache when the write fails.
     *
     * @param array<array-key, mixed> $item
     * @return Result<int>
     */
    private function writeTitlePeople(MediaServerSyncRun $run, PlexWalkSession $session, array $item, int $mediaTitleId): Result
    {
        $links = [];
        $cacheKeys = [];
        foreach (self::PEOPLE_ROLE_MAP as $key => $roleType) {
            $entries = $item[$key] ?? null;
            if (!is_array($entries)) {
                continue;
            }
            if ($roleType === 'actor') {
                $entries = array_slice($entries, 0, SettingsRegistry::PLEX_CAST_LIMIT);
            }
            // Keyed by person id, which keeps insertion order and folds a repeated person.
            $roleLinks = [];
            foreach ($entries as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $name = trim(Cast::toString($entry['tag'] ?? ''));
                if ($name === '') {
                    continue;
                }
                $plexKey = Cast::toStringOrNull($entry['tagKey'] ?? null);
                $cacheKey = $plexKey !== null ? 'plex:' . $plexKey : 'name:' . $name;
                $personId = $this->resolvePersonId($session, $cacheKey, $name, $plexKey, Cast::toStringOrNull($entry['thumb'] ?? null));
                if ($personId < 1) {
                    continue;
                }
                $cacheKeys[] = $cacheKey;
                $character = $roleType === 'actor' ? trim(Cast::toString($entry['role'] ?? '')) : '';
                if (isset($roleLinks[$personId])) {
                    if ($character !== '') {
                        $previous = $roleLinks[$personId]['character_name'];
                        $roleLinks[$personId]['character_name'] = $previous === null ? $character : $previous . ' / ' . $character;
                    }
                    continue;
                }
                $roleLinks[$personId] = [
                    'person_id'      => $personId,
                    'role_kind'      => $roleType,
                    'character_name' => $character !== '' ? $character : null,
                    'sort_order'     => count($roleLinks),
                ];
            }
            array_push($links, ...array_values($roleLinks));
        }

        $written = $this->peopleRepository->replaceTitlePeople($mediaTitleId, $links, $run->runNow, $run->refreshes(), $run->connectionId);
        if ($written->isFailure()) {
            foreach ($cacheKeys as $cacheKey) {
                unset($session->personCache[$cacheKey]);
            }
        }

        return $written;
    }

    /**
     * Back-fills everything the paged section listing could not carry, for the titles the
     * walk matched, in one batched `/library/metadata` call per 50 titles.
     *
     * The listing is a summary. Measured against Plex 1.43.3: of 100 sampled movie items,
     * none carried `Producer[]`, `Rating[]`, `Label[]` or `Collection[]`, while a 50-key
     * batch returned producers and ratings for all 50, labels for 45 and collections for 21.
     * With `checkFiles` on it fills movie parts' disk-check flags too, because a movie's own
     * rating key owns its parts. A show's batch asks for its preferences in the same request,
     * which hold its own episode order, so reading the order sends no request of its own.
     *
     * Best-effort: a failed batch is logged and skipped, and the next full sync retries it. Its
     * titles keep the labels an earlier read stored, so they are no read of their tags.
     */
    private function enrichSectionWalkTitles(MediaServerSyncRun $run, PlexWalkSession $session): void
    {
        if ($session->enrichmentTargets === []) {
            return;
        }
        $checkFiles = $session->checkFiles;
        $shows = array_keys($session->enrichmentShows);
        $others = array_keys(array_diff_key($session->enrichmentTargets, $session->enrichmentShows));
        $chunks = [
            ...array_chunk($others, SettingsRegistry::PLEX_METADATA_BATCH_SIZE),
            ...array_chunk($shows, SettingsRegistry::PLEX_METADATA_BATCH_SIZE),
        ];
        $total = count($session->enrichmentTargets);
        $read = 0;
        foreach ($chunks as $chunk) {
            // includeMarkers is off, because markers live on leaves and never on a title.
            $batchResult = $this->plexApiClient->getMetadataBatch($run->baseUrl, $run->token, $chunk, $checkFiles, false, isset($session->enrichmentShows[$chunk[0]]));
            $this->resultHandler->log($batchResult, __METHOD__);
            // Each batch says how far the step has got, failed or not, because a scan stops a lane
            // that reports nothing for SCAN_LANE_STALL_TIMEOUT_SECONDS, and this step can take hours.
            $read += count($chunk);
            $run->progress->note(
                sprintf('reading full metadata: %s of %s matched titles', CountFormatter::format($read), CountFormatter::format($total)),
                $read / $total,
                new ProgressCount('reading full metadata', $read, $total, 'matched titles'),
            );
            if ($batchResult->isFailure()) {
                continue;
            }
            // Each title replaces all credits in its own transaction.
            foreach ($batchResult->getValue() as $ratingKey => $item) {
                $mediaTitleId = $session->enrichmentTargets[$ratingKey] ?? null;
                if ($mediaTitleId === null || $mediaTitleId < 1) {
                    continue;
                }
                $this->writeOrClearPeople($run, $session, $item, $mediaTitleId, Cast::toInt($ratingKey));

                // The four provider ratings and the Label and Collection name arrays are all
                // absent from the listing the walk wrote this row from, the listing cuts the
                // genres to two, and all of them are whole here.
                $ratings = PlexItemMapper::extractRatings($item);
                $changed = $this->titleRepository->updateTitleEnrichment($run->connectionId, (string) $ratingKey, [
                    'rating_imdb'        => $ratings['imdb'],
                    'rating_tmdb'        => $ratings['tmdb'],
                    'rating_rt_critic'   => $ratings['rt_critic'],
                    'rating_rt_audience' => $ratings['rt_audience'],
                    'genres'             => PlexItemMapper::tagNames($item, 'Genre'),
                    'labels'             => PlexItemMapper::tagNames($item, 'Label'),
                    'collections'        => PlexItemMapper::tagNames($item, 'Collection'),
                ], $run->runNow, PlexItemMapper::episodeOrder($item));
                if ($changed) {
                    $run->stats->changedRows()->title($mediaTitleId);
                }
                $run->stats->recordTagsRead($mediaTitleId);
                $run->stats->incrementTitlesEnriched();

                // Label[] and Collection[] carry their numeric tag ids only here, so this is
                // the only place the two lookup tables can be populated.
                $this->upsertTagLookups($run, $item);

                // Episode parts hang off leaf keys and are covered by enrichSectionWalkLeaves().
                if ($checkFiles) {
                    $this->applyPartFlags($run, $item);
                }
            }
        }
    }

    /**
     * Opt-in per-leaf enrichment: the intro and credits markers and the leaf's own
     * disk-check flags, none of which a listing route returns. {@see PlexSyncOptions} says
     * what it costs. Like every enrichment it sees only leaves the walk matched inside the
     * sections it walked; see docs/LIBRARY_SCAN_CONTRACT.md.
     *
     * @param array<int, true> $leafTargets matched leaf ratingKeys
     */
    private function enrichSectionWalkLeaves(MediaServerSyncRun $run, array $leafTargets, bool $checkFiles): void
    {
        if ($leafTargets === []) {
            return;
        }
        $total = count($leafTargets);
        $read = 0;
        // Whether a batch that timed out is still asked for again in smaller batches, see leafDetails().
        $asksSmaller = true;
        foreach (array_chunk(array_keys($leafTargets), SettingsRegistry::PLEX_METADATA_BATCH_SIZE) as $chunk) {
            $items = $this->leafDetails($run, $chunk, $checkFiles, $asksSmaller);
            // Each batch says how far the step has got, as the titles' step does.
            $read += count($chunk);
            $run->progress->note(
                sprintf('reading full metadata: %s of %s matched episodes', CountFormatter::format($read), CountFormatter::format($total)),
                $read / $total,
                new ProgressCount('reading full metadata', $read, $total, 'matched episodes'),
            );
            foreach ($items as $ratingKey => $item) {
                $markers = PlexItemMapper::extractMarkers($item);
                foreach ($this->entryRepository->updateEntryMarkers($run->connectionId, (string) $ratingKey, $markers['intro'], $markers['credits'], $run->runNow) as $entryId) {
                    $run->stats->changedRows()->entry($entryId);
                }
                $run->stats->incrementEntriesEnriched();
                if ($checkFiles) {
                    $this->applyPartFlags($run, $item);
                }
            }
        }
    }

    /**
     * The full details of one batch of episodes, by rating key, with their markers. A batch Plex
     * did not answer within the time limit is asked for once more in smaller batches of
     * {@see SettingsRegistry::PLEX_METADATA_RETRY_BATCH_SIZE}, because Plex reading files over a
     * network share for the first time can take longer than the limit for 50 episodes and not
     * for 10. A batch that failed in another way, or a smaller batch that failed, is left for the
     * next run, as before.
     *
     * A smaller batch that times out as well sets `$asksSmaller` to false, which ends the smaller
     * batches of this batch and of every later batch of the pass, because a Plex that answers ten
     * episodes no sooner than fifty has stopped answering, and each batch would then wait six
     * time limits in place of one.
     *
     * @param list<int> $ratingKeys
     * @return array<int, array<array-key, mixed>>
     */
    private function leafDetails(MediaServerSyncRun $run, array $ratingKeys, bool $checkFiles, bool &$asksSmaller): array
    {
        $batch = $this->plexApiClient->getMetadataBatch($run->baseUrl, $run->token, $ratingKeys, $checkFiles, true);
        if ($batch->isSuccess()) {
            return $batch->getValue();
        }
        if (!$asksSmaller || !self::ranOutOfTime($batch) || count($ratingKeys) <= SettingsRegistry::PLEX_METADATA_RETRY_BATCH_SIZE) {
            $this->resultHandler->log($batch, __METHOD__);

            return [];
        }
        Result::noOp(sprintf(
            'Plex did not send the full details of %s within %d seconds, so Tabularr asks for them again in batches of %d. %s',
            CountFormatter::withNoun(count($ratingKeys), 'episode', 'episodes'),
            SettingsRegistry::PLEX_API_FETCH_TIMEOUT_SECONDS,
            SettingsRegistry::PLEX_METADATA_RETRY_BATCH_SIZE,
            $batch->getMessage(),
        ), LogLevel::Verbose)->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);
        $items = [];
        foreach (array_chunk($ratingKeys, SettingsRegistry::PLEX_METADATA_RETRY_BATCH_SIZE) as $smaller) {
            $retry = $this->plexApiClient->getMetadataBatch($run->baseUrl, $run->token, $smaller, $checkFiles, true);
            $this->resultHandler->log($retry, __METHOD__);
            if ($retry->isSuccess()) {
                $items += $retry->getValue();
            } elseif (self::ranOutOfTime($retry)) {
                $asksSmaller = false;
                break;
            }
        }

        return $items;
    }

    /**
     * Whether a request to Plex ran out of time, which a batch of full details does while Plex
     * reads files it has not read before, so a smaller batch can still be answered.
     *
     * @param Result<mixed> $result
     */
    private static function ranOutOfTime(Result $result): bool
    {
        return in_array(ConnectionFailure::of($result), [ConnectionFailure::TimedOut, ConnectionFailure::Silent], true);
    }

    /**
     * Writes `Part.exists` and `Part.accessible` from a `checkFiles=1` full-metadata item
     * onto the matching file rows. Keyed by Plex's own part id, so a part of a file the app
     * does not track matches no row.
     *
     * @param array<array-key, mixed> $item
     */
    private function applyPartFlags(MediaServerSyncRun $run, array $item): void
    {
        foreach (PlexItemMapper::parts($item) as $part) {
            $partId = Cast::toInt($part['id'] ?? 0);
            if ($partId < 1) {
                continue;
            }
            // Absent means Plex did not answer for this part, so the column is left alone.
            if (!isset($part['exists']) && !isset($part['accessible'])) {
                continue;
            }
            $run->stats->changedRows()->file($this->fileRepository->updateFileStatusFlags(
                $run->connectionId,
                (string) $partId,
                isset($part['exists']) ? (bool) $part['exists'] : null,
                isset($part['accessible']) ? (bool) $part['accessible'] : null,
                $run->runNow,
            ));
            $run->stats->incrementFilesEnriched();
        }
    }

    /**
     * Resolves a person through the pass's cache, because people recur across many titles.
     *
     * A cached person is looked up again for a photo the pass has not recorded yet, as when a
     * director credit without one comes before an actor credit with one, and once
     * {@see SettingsRegistry::PLEX_PERSON_CACHE_SECONDS} have passed since the last lookup.
     */
    private function resolvePersonId(PlexWalkSession $session, string $cacheKey, string $name, ?string $plexKey, ?string $photoUrl): int
    {
        $cached = $session->personCache[$cacheKey] ?? null;
        $now = $this->clock->now();
        if ($cached !== null && ($photoUrl === null || $photoUrl === $cached['photo_url'])
            && $now - $cached['resolved_at'] < SettingsRegistry::PLEX_PERSON_CACHE_SECONDS) {
            return $cached['id'];
        }
        $id = $this->peopleRepository->findOrCreatePlexPerson($name, $plexKey, $photoUrl);
        if ($id > 0) {
            $session->personCache[$cacheKey] = ['id' => $id, 'photo_url' => $photoUrl ?? $cached['photo_url'] ?? null, 'resolved_at' => $now];
        }
        return $id;
    }

    /**
     * Populates the `mediaserver_labels` and `mediaserver_collections` lookups. Only a
     * full-metadata item carries `Label[]` and `Collection[]`, so on a listing item this
     * writes nothing and {@see enrichSectionWalkTitles()} does the fill.
     *
     * @param array<array-key, mixed> $item
     */
    private function upsertTagLookups(MediaServerSyncRun $run, array $item): void
    {
        $labels = PlexItemMapper::tagIdNames($item, 'Label');
        if ($labels !== []) {
            $this->tagRepository->upsertLabels($run->connectionId, $run->service, $labels)
                ->log($this->resultHandler, __METHOD__);
        }
        $collections = PlexItemMapper::tagIdNames($item, 'Collection');
        if ($collections !== []) {
            $this->tagRepository->upsertCollections($run->connectionId, $run->service, $collections)
                ->log($this->resultHandler, __METHOD__);
        }
    }

    /** The line of a section whose albums Plex did not answer a read by ID for, which are read by artist folder. */
    private static function albumsByArtistLine(string $section, int $albums): string
    {
        return sprintf(
            'section "%s": Plex did not answer the read of %s by ID with %s alone, so %s read by artist folder.',
            $section,
            CountFormatter::withNoun($albums, 'album', 'albums'),
            CountFormatter::noun($albums, 'that album', 'those albums'),
            CountFormatter::noun($albums, 'the album is', 'the albums are'),
        );
    }

    /** The line of a section whose albums a read by their Plex IDs covered, with the albums not listed yet. */
    private static function albumsByIdLine(string $section, int $asked, int $requests, int $covered, int $expected, string $notListed): string
    {
        return sprintf(
            'section "%s": the read of %s by %s in %s covered %s of %s, with no walk.%s',
            $section,
            CountFormatter::withNoun($asked, 'album', 'albums'),
            CountFormatter::noun($asked, 'its Plex ID', 'their Plex IDs'),
            CountFormatter::withNoun($requests, 'request', 'requests'),
            CountFormatter::format($covered),
            CountFormatter::withNoun($expected, 'album', 'albums'),
            $notListed,
        );
    }
}

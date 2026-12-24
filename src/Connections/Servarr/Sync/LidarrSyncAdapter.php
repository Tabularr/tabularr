<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Sync;

use App\Config\SettingsRegistry;
use App\Connections\Servarr\Clients\LidarrAlbumClient;
use App\Connections\Servarr\Clients\LidarrTrackClient;
use App\Connections\Servarr\Clients\LidarrTrackFileClient;
use App\Connections\Servarr\Clients\ServarrBulkClient;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Clients\ServarrQualityProfileClient;
use App\Connections\Servarr\Clients\ServarrTagClient;
use App\Connections\Servarr\Models\ServarrCatalog;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Resolution\LidarrArtistResolver;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Services\ServarrHistoryLookup;
use App\Connections\Servarr\Services\ServarrSyncService;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Progress\LineChange;
use App\Core\Progress\NullWorkProgress;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Models\ArtworkFlags;
use App\MediaManager\MediaManagerOwedReads;
use App\MediaManager\MediaManagerPassTiming;
use App\MediaManager\MediaManagerSyncStats;
use App\MediaManager\Models\TitleFileSpellings;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaManager\Repositories\MediaManagerTitleRepository;

/**
 * Lidarr's part of the sync. A Tabularr music title is an album, and Lidarr lists artists, so
 * this adapter walks its catalog for all of its titles together: it finds each album's artist,
 * by the artist an earlier read stored, the history, or the artist list and the resolver, reads
 * each artist's track files, joins them to the album titles by path, and writes the albums, their
 * discs, their tracks, and the track files. It logs under the sync's own category, so a person
 * who filters the log by it sees every line of a sync.
 *
 * @phpstan-import-type MediaTitleRow from MediaManagerSatelliteRepository
 * @phpstan-import-type MediaManagerTitleData from MediaManagerTitleRepository
 * @phpstan-import-type ServarrSyncGroup from ServarrSyncAdapter
 * @phpstan-import-type TitleVerdicts from ServarrSyncPass
 */
final class LidarrSyncAdapter implements ServarrSyncAdapter
{
    public function __construct(
        private readonly LoggerInterface         $logger,
        private readonly ServarrContextProcessor $servarrContextProcessor,
        private readonly ServarrBulkClient       $servarrBulkClient,
        private readonly ServarrItemClient       $servarrItemClient,
        private readonly ServarrTagClient        $servarrTagClient,
        private readonly LidarrAlbumClient       $lidarrAlbumClient,
        private readonly LidarrTrackClient       $lidarrTrackClient,
        private readonly LidarrTrackFileClient   $lidarrTrackFileClient,
        private readonly ServarrFilesClient      $servarrFilesClient,
        private readonly ServarrQualityProfileClient $servarrQualityProfileClient,
        private readonly MediaManagerSatelliteRepository  $mediaManagerSatelliteRepository,
        private readonly MediaManagerTitleRepository  $servarrTitleRepository,
        private readonly MediaWriteTransaction   $mediaWriteTransaction,
        private readonly ResultHandler           $resultHandler,
        private readonly ServarrFetchFailureTracker $fetchFailures,
        private readonly LidarrArtistResolver    $lidarrArtistResolver,
        private readonly ServarrHistoryLookup    $historyLookup,
        private readonly MediaManagerOwedReads   $owedReads,
        private readonly ServarrSyncWrites       $writes,
        private readonly ServarrFileSync         $files,
        private readonly ServarrFilesOnDisk      $filesOnDisk,
    ) {}

    public function types(): array
    {
        return ['lidarr'];
    }

    public function walksCatalog(): bool
    {
        return true;
    }

    /** Every artist Lidarr holds, keyed by Lidarr's path of the artist. */
    public function listCatalog(ServarrContext $context): ServarrCatalog
    {
        return $this->servarrBulkClient->getAllItemsByPath($context);
    }

    /** One artist Lidarr holds, by its ID. */
    public function lookUpItem(ServarrContext $context, int $itemId): Result
    {
        return $this->servarrItemClient->findItem($context, $itemId);
    }

    /**
     * Every track file of one artist, keyed by the track file's ID.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listFiles(ServarrContext $context, int $itemId): array
    {
        return $this->lidarrTrackFileClient->getTrackFiles($context, $itemId);
    }

    /**
     * Walks each connection's artists for its album titles, and then gives each connection its
     * verdicts in the shape the Sonarr and Radarr reconcile gives them. Lidarr exposes no
     * per-album update watermark, so there is nothing else to compare with.
     *
     * A quick pass is told to keep its writes inside the titles it was given, because the walk
     * widens the unit of work from the title to the artist, and a gap-fill scan would otherwise
     * sync whole discographies again; see {@see syncLidarrArtists()}.
     */
    public function reconcile(ServarrSyncPass $pass, array $groups, WorkProgressListener $progress): void
    {
        foreach ($groups as $bucket) {
            $this->reconcileArtists($pass, $bucket, $progress);
        }
        foreach ($groups as $bucket) {
            $this->lidarrArtistResolver->restartCountOfFoundAlbums($bucket['context'], $pass->syncedTitleIds);
            $pass->titleVerdicts[$bucket['context']->getDbId() ?? 0] = self::albumVerdicts($bucket, $pass->unmatchedTitleIds, $pass->syncedTitleIds + $pass->heldElsewhereTitleIds, $pass->unansweredTitleIds, $pass->libraryFolders);
        }
    }

    /**
     * Walks one address's artists for its album titles: first the artists already known, on a
     * partial pass, then the artist list for the titles they did not place, and settles the
     * albums whose artist Lidarr no longer holds.
     *
     * @param ServarrSyncGroup $bucket
     */
    private function reconcileArtists(ServarrSyncPass $pass, array $bucket, WorkProgressListener $progress): void
    {
        LineChange::before($progress);
        $progress->note('loading Lidarr artists');
        $bucketTitles = $bucket['titles'];
        // The walk of this connection is timed, so the next scan's bar prices its owed reads
        // at its own pace. See MediaManagerReadPaces.
        $timing = $this->owedReads->paces()->startPass();
        $failuresAtStart = $this->fetchFailures->count();
        if ($pass->allowTargetedLookup && !$pass->preferBulkPathLookup) {
            $bucketTitles = $this->syncLidarrAlbumsUnderKnownArtists(
                $pass,
                $bucket['context'],
                $bucketTitles,
                $pass->stats,
                $pass->syncedTitleIds,
                $pass->unansweredTitleIds,
                $progress,
                $pass->processed,
                $pass->total,
                restrictToRequestedTitles: !$pass->forceCompare,
                writtenConnectionIds: $pass->writtenConnectionIds,
                timing: $timing,
            );
            if ($bucketTitles === []) {
                $this->owedReads->paces()->record($bucket['context']->getDbId() ?? 0, $timing);
                if ($pass->forceCompare && $this->fetchFailures->count() === $failuresAtStart) {
                    $this->settleDeletedArtists($pass, $bucket['context'], [], true, $failuresAtStart);
                }
                return;
            }
        }
        $catalogFence = $pass->catalogFence;
        $outsideCatalog = array_filter($bucketTitles, static fn(array $bucketTitle): bool => !$catalogFence->holds((string) ($bucketTitle['title_path'] ?? '')));
        if ($outsideCatalog !== []) {
            // The full walk downloads Lidarr's whole artist list, which a scan over selected
            // paths does for the libraries it holds whole alone, so the other albums stay
            // owed for the next scan of their library.
            $this->logger->verbose(sprintf(
                'Left %s for the next scan of their library, because a scan over selected paths downloads no artist list.',
                CountFormatter::withNoun(count($outsideCatalog), 'album', 'albums'),
            ), LogCategory::forClass(ServarrSyncService::class));
            foreach ($outsideCatalog as $bucketTitle) {
                $pass->unansweredTitleIds[(int) $bucketTitle['id']] = true;
            }
            $bucketTitles = array_values(array_diff_key($bucketTitles, $outsideCatalog));
        }
        if ($bucketTitles === []) {
            $this->owedReads->paces()->record($bucket['context']->getDbId() ?? 0, $timing);
            return;
        }
        $bucketFailuresBefore = $this->fetchFailures->count();
        $unmatchedBefore = count($pass->unmatchedTitleIds);
        $this->syncLidarrArtists(
            $pass,
            $bucket['context'],
            $bucketTitles,
            $pass->stats,
            $pass->syncedTitleIds,
            $progress,
            $pass->processed,
            $pass->total,
            restrictToRequestedTitles: !$pass->forceCompare,
            unmatchedTitleIds: $pass->unmatchedTitleIds,
            unplacedTitleIds: $pass->unplacedTitleIds,
            writtenConnectionIds: $pass->writtenConnectionIds,
            heldElsewhereTitleIds: $pass->heldElsewhereTitleIds,
            timing: $timing,
        );
        // An album whose artist is gone from Lidarr is let go by the second full sync in a row
        // that finds neither. A walk with a failed fetch says nothing about it.
        $kept = [];
        if ($this->fetchFailures->count() === $bucketFailuresBefore) {
            $departed = $this->settleDeletedArtists($pass, $bucket['context'], array_column($bucketTitles, 'id'), $outsideCatalog === [], $failuresAtStart);
            $letGo = $departed['letGo'] ?? [];
            $kept = $departed['kept'] ?? [];
            $pass->unmatchedTitleIds = [...array_diff($pass->unmatchedTitleIds, $kept, $letGo), ...$letGo];
            $pass->unplacedTitleIds = [...array_diff($pass->unplacedTitleIds, $letGo), ...$kept];
            $pass->stats->forgetUnplacedTitles($letGo);
        }
        $albumFolders = array_column($bucketTitles, 'title_path', 'id');
        foreach (array_slice($pass->unmatchedTitleIds, $unmatchedBefore) as $albumTitleId) {
            $albumFolder = (string) ($albumFolders[$albumTitleId] ?? '');
            $pass->stats->noteNotListed(basename($albumFolder), ServarrSyncNames::connectionLabel($bucket['context']), leavesLibraryOpen: false, libraryFolder: $pass->libraryFolderOf($albumFolder));
            $pass->releasedConnectionOf[$albumTitleId] = $bucket['context']->getDbId() ?? 0;
            $pass->releasingContexts[$bucket['context']->getDbId() ?? 0] = $bucket['context'];
        }
        // An album kept for the next full sync is one Lidarr does not have all the same, so the
        // closing line counts it as it counts the one let go.
        foreach ($kept as $albumTitleId) {
            $albumFolder = (string) ($albumFolders[$albumTitleId] ?? '');
            $pass->stats->noteNotListed(basename($albumFolder), ServarrSyncNames::connectionLabel($bucket['context']), leavesLibraryOpen: false, libraryFolder: $pass->libraryFolderOf($albumFolder));
        }
        // The walk answers for an artist's albums together, so a failed fetch anywhere in
        // it leaves every album of the bucket unanswered, and a walk that failed keeps no
        // pace, because the failure's wait is not the connection's pace.
        if ($this->fetchFailures->count() !== $bucketFailuresBefore) {
            $pass->answeredInPart[$bucket['context']->getDbId() ?? 0] = true;
            foreach ($bucketTitles as $bucketTitle) {
                $pass->unansweredTitleIds[(int) ($bucketTitle['id'] ?? 0)] = true;
            }
        } else {
            $this->owedReads->paces()->record($bucket['context']->getDbId() ?? 0, $timing);
        }
    }

    /**
     * Sorts the albums of a pass whose artist Lidarr no longer lists, by
     * {@see LidarrArtistResolver::settleAlbumsOfDeletedArtists()}, and notes the pass as a full sync
     * of the connection when it was one and no request of it failed. Wave 2 of a parallel scan reads
     * the albums wave 1 held back, so after a full wave 1 it is full for them.
     *
     * @param list<int> $askedTitleIds The albums the full walk looked for.
     * @param bool $lookedForEach Whether each of the pass's albums was looked for in Lidarr's artist list.
     * @param int $failuresAtStart The failed requests counted before the first of this connection.
     * @return array{letGo?: list<int>, kept?: list<int>, full?: bool}
     */
    private function settleDeletedArtists(ServarrSyncPass $pass, ServarrContext $context, array $askedTitleIds, bool $lookedForEach, int $failuresAtStart): array
    {
        $connectionId = $context->getDbId() ?? 0;
        $handedTitleIds = $pass->handedTitleIds;
        $completesWaveOne = $pass->heldBack?->completeFullSyncOf($connectionId) ?? false;
        $departed = $this->lidarrArtistResolver->settleAlbumsOfDeletedArtists(
            $context,
            fn(): ServarrCatalog => $this->listCatalog($context),
            $askedTitleIds,
            $pass->syncedTitleIds,
            $pass->forceCompare && $lookedForEach
                ? fn(int $titleId, string $titlePath): bool => $completesWaveOne || isset($handedTitleIds[$titleId]) || $this->servarrContextProcessor->create($titlePath)?->getDbId() !== $connectionId
                : null,
            $pass->heldBack?->titleIds,
        );
        if (($departed['full'] ?? false) && $this->fetchFailures->count() === $failuresAtStart) {
            $pass->stats->noteFullSync($connectionId);
        }

        return $departed;
    }

    /**
     * Writes the album titles whose Lidarr artist is already known, by walking only those artists,
     * and returns the titles it did not write, which the caller hands to the full walk.
     *
     * The full walk downloads Lidarr's whole artist list for any album title in a pass, which
     * took 28 seconds for 3,177 artists on a production server, because an album folder carries
     * no id and the artist list is where the resolver nominates candidates. An album's artist is
     * known in two ways that cost no list. The Lidarr row an earlier read wrote for the album
     * holds the artist the album was found under, which is how a changed file of an album
     * Tabularr already knows finds its artist, and the record of the import that wrote a new
     * album's track files names the artist. Lidarr's history is read only when some title has no
     * stored artist, and once it is read it nominates for every title, so a title can be walked
     * under both artists, because the nominations are a union as the resolver's tiers are. Each
     * artist is read by its id and walked as the full walk walks it, so the title gets the same
     * rows, decided by the same exact join of Lidarr's track file paths to the title's files.
     *
     * A title no artist is known for, an artist Lidarr no longer holds or that cannot be read, a
     * folder the history names under two artists, and a title the walk of its artists did not
     * write, as when Lidarr now holds the album under another artist, are returned. The walk
     * records nothing about a title it did not write, so the full walk still decides whether
     * Lidarr holds it. A failed fetch in the walk leaves the titles it wrote unanswered, as the
     * caller's bracket around the full walk does for that walk's titles.
     *
     * @param list<MediaTitleRow> $titles
     * @param array<int, true> $syncedTitleIds
     * @param array<int, true> $unansweredTitleIds
     * @param array<int, true> $writtenConnectionIds
     * @return list<MediaTitleRow>
     */
    private function syncLidarrAlbumsUnderKnownArtists(
        ServarrSyncPass       $pass,
        ServarrContext        $context,
        array                 $titles,
        MediaManagerSyncStats $stats,
        array                 &$syncedTitleIds,
        array                 &$unansweredTitleIds,
        WorkProgressListener  $progress,
        int                   &$processed,
        int                   $total,
        bool                  $restrictToRequestedTitles,
        array                 &$writtenConnectionIds,
        ?MediaManagerPassTiming $timing = null,
    ): array {
        /** @var array<int, array<int, MediaTitleRow>> $titlesByArtistId artist id to the titles nominated under it, by title id */
        $titlesByArtistId = [];
        /** @var array<int, bool> $nominatedByStoredArtist title id to whether its stored artist nominated it */
        $nominatedByStoredArtist = [];
        foreach ($titles as $titleRow) {
            $artistId = self::storedArtistId($titleRow, $context);
            if ($artistId > 0) {
                $titlesByArtistId[$artistId][$titleRow['id']] = $titleRow;
                $nominatedByStoredArtist[$titleRow['id']] = true;
            }
        }

        if (count($nominatedByStoredArtist) < count($titles)) {
            $imports = $this->historyLookup->recentImports($context);
            $pathMapper = $pass->pathMapper($context);
            foreach ($imports->isEmpty() ? [] : $titles as $titleRow) {
                $artistId = $imports->soleItemUnder($pathMapper->toRemoteCandidates($titleRow['title_path']));
                if ($artistId > 0) {
                    $titlesByArtistId[$artistId][$titleRow['id']] = $titleRow;
                    $nominatedByStoredArtist[$titleRow['id']] ??= false;
                }
            }
        }
        if ($titlesByArtistId === []) {
            return $titles;
        }

        /** @var array<int, array{artist: array<string, mixed>, titles: list<MediaTitleRow>}> $artists */
        $artists = [];
        /** @var array<int, MediaTitleRow> $placed */
        $placed = [];
        foreach ($titlesByArtistId as $artistId => $artistTitles) {
            $read = $this->lookUpItem($context, $artistId)->log($this->resultHandler, __METHOD__);
            if (!$read->isSuccess()) {
                continue;
            }
            $artists[$artistId] = ['artist' => $read->getValue(), 'titles' => array_values($artistTitles)];
            $placed += $artistTitles;
        }
        if ($artists === []) {
            return $titles;
        }

        $walkFailuresBefore = $this->fetchFailures->count();
        $walked = 0;
        $this->syncLidarrArtists(
            $pass,
            $context,
            array_values($placed),
            $stats,
            $syncedTitleIds,
            new NullWorkProgress(),
            $walked,
            count($placed),
            $restrictToRequestedTitles,
            writtenConnectionIds: $writtenConnectionIds,
            knownArtists: $artists,
            timing: $timing,
        );
        $walkFailed = $this->fetchFailures->count() !== $walkFailuresBefore;

        $left = [];
        $foundByStoredArtist = 0;
        $foundInHistory = 0;
        foreach ($titles as $titleRow) {
            if (!isset($syncedTitleIds[$titleRow['id']])) {
                $left[] = $titleRow;
                continue;
            }
            if ($nominatedByStoredArtist[$titleRow['id']] ?? false) {
                $foundByStoredArtist++;
            } else {
                $foundInHistory++;
            }
            $processed++;
            if ($walkFailed) {
                $unansweredTitleIds[$titleRow['id']] = true;
            }
        }
        $progress->advance($processed, $total, 'Lidarr albums found under their known artists');
        $this->logger->verbose(self::knownArtistSentence(
            ServarrSyncNames::connectionName($context),
            $foundByStoredArtist,
            $foundInHistory,
            count($artists),
            count($left),
        ), LogCategory::forClass(ServarrSyncService::class));

        return $left;
    }

    /**
     * The Lidarr artist id an earlier read of the title's own connection stored, or 0. As with
     * {@see ServarrItemReconcile::storedRemoteId()}, an id another connection stored names an artist on that server.
     *
     * @param MediaTitleRow $titleRow
     */
    private static function storedArtistId(array $titleRow, ServarrContext $context): int
    {
        $artistId = (int) ($titleRow['artist_remote_id'] ?? 0);
        $connectionId = $context->getDbId();

        return $connectionId !== null && $artistId > 0 && $titleRow['connection_id'] === $connectionId ? $artistId : 0;
    }

    /**
     * The verbose line that says how many album titles their known artists placed, by which
     * way each artist was known, and whether the artist list was still needed.
     */
    private static function knownArtistSentence(string $connectionName, int $byStoredArtist, int $inHistory, int $artists, int $left): string
    {
        if ($byStoredArtist + $inHistory === 0) {
            $pronoun = $left === 1 ? 'it' : 'them';
            return sprintf(
                'The %s known for %s of %s did not hold %s, so the artist list is downloaded for %s.',
                CountFormatter::withNoun($artists, 'artist', 'artists'),
                CountFormatter::withNoun($left, 'album title', 'album titles'),
                $connectionName,
                $pronoun,
                $pronoun,
            );
        }
        $ways = [];
        if ($byStoredArtist > 0) {
            $ways[] = $byStoredArtist . ' by the artist an earlier read stored for the album';
        }
        if ($inHistory > 0) {
            $ways[] = $inHistory . ' by the artist named in its history';
        }

        return sprintf(
            'Found %s of %s under %s%s, %s.',
            CountFormatter::withNoun($byStoredArtist + $inHistory, 'album title', 'album titles'),
            $connectionName,
            CountFormatter::withNoun($artists, 'artist', 'artists'),
            $ways === [] ? '' : ', ' . implode(' and ', $ways),
            $left === 0
                ? 'so the artist list was not downloaded'
                : 'and the artist list is downloaded for the other ' . CountFormatter::withNoun($left, 'album title', 'album titles'),
        );
    }

    /**
     * The media_title_id each Lidarr track file is counted under, through its album.
     *
     * @param array<int|string, mixed> $trackFiles Lidarr track files keyed by their id.
     * @param array<int, int> $albumToTitleId
     * @return array<int, int>
     */
    private function titleIdsByTrackFile(array $trackFiles, array $albumToTitleId): array
    {
        $titleIds = [];
        foreach ($trackFiles as $trackFile) {
            if (!is_array($trackFile)) {
                continue;
            }
            $titleId = $albumToTitleId[Cast::toInt($trackFile['albumId'] ?? 0)] ?? 0;
            $fileId = Cast::toInt($trackFile['id'] ?? 0);
            if ($titleId > 0 && $fileId > 0) {
                $titleIds[$fileId] = $titleId;
            }
        }

        return $titleIds;
    }

    /**
     * An artist's track files whose album reaches one of the given titles.
     *
     * A first fill writes the rows of the titles it was handed. One artist can hold thousands of track
     * files, and the rows of its other albums were filled by the scans that found them.
     *
     * @param array<int, array<string, mixed>> $trackFiles Lidarr track files keyed by their id.
     * @param array<int, array<int, int>> $albumTitleFiles albumId to media_title_id to its track file count
     * @param array<int, true> $titleIds
     * @return array<int, array<string, mixed>>
     */
    private static function trackFilesOfTitles(array $trackFiles, array $albumTitleFiles, array $titleIds): array
    {
        $albums = array_filter($albumTitleFiles, static fn(array $files): bool => array_intersect_key($files, $titleIds) !== []);

        return array_filter(
            $trackFiles,
            static fn(array $file): bool => isset($albums[Cast::toInt($file['albumId'] ?? 0)]),
        );
    }

    /**
     * Counts each title once per artist bucket it is a candidate in, and marks it placed, so a
     * title completes only after its last candidate artist is walked.
     *
     * @param array<int, array{artist: array<string, mixed>, titles: list<MediaTitleRow>}> $buckets
     * @param array<int, int> $remainingCandidateCounts
     * @param array<int, true> $placedTitleIds
     */
    private static function countLidarrCandidates(array $buckets, array &$remainingCandidateCounts, array &$placedTitleIds): void
    {
        foreach ($buckets as $bucket) {
            $bucketTitleIds = [];
            foreach ($bucket['titles'] as $titleRow) {
                if ($titleRow['id'] > 0) {
                    $bucketTitleIds[$titleRow['id']] = true;
                }
            }
            foreach (array_keys($bucketTitleIds) as $titleId) {
                $remainingCandidateCounts[$titleId] = ($remainingCandidateCounts[$titleId] ?? 0) + 1;
                $placedTitleIds[$titleId] = true;
            }
        }
    }

    /**
     * Picks the title each Lidarr album's row goes to, and records every other title its track
     * files reached as held at that title.
     *
     * Lidarr keeps one album per release group, so one album's track files can sit in two
     * local folders. The title that already holds the album keeps it, else the one holding
     * most of its track files, else the first one reached.
     *
     * @param array<int, array<int, int>> $albumTitleFiles albumId to media_title_id to its track file count
     * @param array<int, int> $heldElsewhere media_title_id to the title holding its album, appended to
     * @return array<int, int> albumId to media_title_id
     */
    private function placeLidarrAlbums(int $connectionId, array $albumTitleFiles, array &$heldElsewhere): array
    {
        $albumToTitleId = [];
        foreach ($albumTitleFiles as $albumId => $fileCounts) {
            $titleIds = array_keys($fileCounts);
            $holder = $titleIds[0] ?? 0;
            if (count($titleIds) > 1) {
                $held = $this->servarrTitleRepository->findHolderAmong($connectionId, (string) $albumId, $titleIds)
                    ->log($this->resultHandler, __METHOD__);
                $holder = $held->isSuccess() ? $held->getValue() : 0;
                if ($holder < 1) {
                    $most = 0;
                    foreach ($fileCounts as $titleId => $count) {
                        if ($count > $most) {
                            $holder = $titleId;
                            $most = $count;
                        }
                    }
                }
                foreach ($titleIds as $titleId) {
                    if ($titleId !== $holder) {
                        $heldElsewhere[$titleId] = $holder;
                    }
                }
            }
            if ($holder > 0) {
                $albumToTitleId[$albumId] = $holder;
            }
        }

        return $albumToTitleId;
    }

    /**
     * The artist-centric Lidarr sync. One Lidarr artist spans many album titles, where the
     * Sonarr and Radarr path is title-centric, so this runs seven steps. It bulk-loads
     * /artist keyed by path. It hands the album titles to
     * {@see \App\Connections\Servarr\Resolution\LidarrArtistResolver}, which returns them bucketed under
     * every artist that might own them. It fetches trackfiles once per bucket. It joins each
     * trackfile.path to a local media_title, grouped by albumId, which is the join that
     * decides, because album folder names drift and file paths do not. It fetches those
     * albums by id. It upserts mediamanager_titles, mediamanager_volumes and mediamanager_entries for albums
     * with at least one matched local file, and the mediamanager_files through the generic file
     * path. And it records the synced title ids, so the caller's mergeTitles() materializes
     * the canonical columns. It decorates only, so an album with no matched local file gets
     * no row.
     *
     * Step 2 nominates and step 4 decides. The resolver returns a candidate set, and a title
     * may sit in two buckets, because the step-4 join is exact path equality, so a wrongly
     * nominated artist matches nothing rather than writing something wrong. A bare
     * `$artistMap[dirname($titlePath)]` lookup instead skips every artist whose Lidarr
     * `path`, which is a naming intent rather than a location, disagrees with the on-disk
     * layout, covering 11.4% of a large library's album titles. It must not collapse
     * back to one artist per folder: one artist owns many folders, and one folder holds
     * several artists.
     *
     * $restrictToRequestedTitles is what makes a plain scan a first fill rather than a
     * refresh. The artist walk widens the unit of work from the title to the artist, and
     * widening the writes with it makes one album title with `remote_updated_at IS NULL` pull
     * its artist's entire discography back through upsertTitle, the volumes and a per-album
     * track fetch, so a plain scan refreshes everything Lidarr knows about every artist it
     * touched, which belongs to Scan and Update alone. Quick mode writes only the titles the
     * caller handed over and their albums' files, under whichever artist's track files reach
     * them, and force mode passes every title in scope anyway.
     *
     * Each walk records the folders its track files live in, so the resolver's probe skips
     * the artists the walk reads. A placed title no walk reached goes to a second round, which
     * walks the artists the resolver finds for it. The titles no walk wrote and no answer placed
     * are handed back to the resolver afterwards, which answers them once every artist has been
     * read. A placed title no round reached is recorded as not in Lidarr only when every artist
     * with files was read, so a no match is always an answer.
     *
     * @param list<MediaTitleRow> $titles
     * @param array<int, true> $syncedTitleIds
     * @param list<int> $unmatchedTitleIds Appended to for albums Lidarr answered about and does not have.
     * @param list<int> $unplacedTitleIds Appended to for albums a complete resolution neither placed
     *        nor ruled out.
     * @param array<int, true> $writtenConnectionIds Connection ids a title write lands in, keyed for the caller's tag recount.
     * @param array<int, int> $heldElsewhereTitleIds Appended to for album titles whose track files belong to
     *        an album another title holds, valued by that title.
     * @param array<int, array{artist: array<string, mixed>, titles: list<MediaTitleRow>}>|null $knownArtists
     *        The artists already known for these titles, stored by an earlier read or named in the history, from
     *        {@see syncLidarrAlbumsUnderKnownArtists()}. The walk then reads only them, without the artist list or
     *        the resolver, and settles nothing about a title it does not write, because a title they did not place
     *        is left to the full walk.
     */
    private function syncLidarrArtists(
        ServarrSyncPass      $pass,
        ServarrContext       $context,
        array                $titles,
        MediaManagerSyncStats     $stats,
        array                &$syncedTitleIds,
        WorkProgressListener $progress,
        int                  &$processed,
        int                  $total,
        bool                 $restrictToRequestedTitles,
        array                &$unmatchedTitleIds = [],
        array                &$unplacedTitleIds = [],
        array                &$writtenConnectionIds = [],
        array                &$heldElsewhereTitleIds = [],
        ?array               $knownArtists = null,
        ?MediaManagerPassTiming $timing = null,
    ): void {
        $connectionId = $context->getDbId();
        if ($connectionId === null || $connectionId < 1) {
            foreach ($titles as $_unused) {
                $stats->incrementFailed();
            }
            $processed += count($titles);
            $progress->advance($processed, $total, 'Lidarr connection unavailable');
            return;
        }

        // The tag catalog is read once per connection, as the generic path reads it.
        $this->writes->writeTagCatalog($connectionId, $this->servarrTagClient->getAllTags($context), $stats);

        // A bulk artist map keyed by Lidarr's path, because ServarrBulkClient keys any item by
        // the service path key of its `path`. A walk of the artists already known needs none.
        $artistMap = ServarrCatalog::fromItems([]);
        $resolveFailuresBefore = $this->fetchFailures->count();
        if ($knownArtists === null) {
            $listStarted = $timing?->mark() ?? 0.0;
            $artistMap = $this->listCatalog($context);
            $timing?->artistListRead($listStarted);
        }
        if ($knownArtists === null) {
            $this->logger->verbose(sprintf('Artist map loaded: %s.', CountFormatter::withNoun(count($artistMap), 'artist', 'artists')), LogCategory::forClass(ServarrSyncService::class));
        }
        $artistListWasRead = $this->fetchFailures->count() === $resolveFailuresBefore;

        // Nominate the artists each album title might belong to. It is a candidate set rather
        // than a winner, because the album-to-title join below is exact path equality, so a
        // wrong nomination yields no match rather than a wrong row; see LidarrArtistResolver.
        // `artist.path` alone is not enough, because it is where Lidarr would file the artist
        // rather than where the files are.
        //
        // $restrictToRequestedTitles marks a first fill, which reads the artist-folder cache
        // and probes every artist without a fresh probe for what it left unplaced. A force
        // pass bypasses the cache and probes up to the cap. See
        // docs/LIBRARY_SCAN_CONTRACT.md "Tier T3 of the Lidarr artist resolver".
        //
        // The resolution is bracketed, the artist list included, because it touches the network
        // and an album left unresolved because Lidarr did not answer must not be recorded as an
        // album Lidarr does not have.
        $pathMapper = $pass->pathMapper($context);
        $resolution = $knownArtists !== null
            ? ['byArtist' => $knownArtists, 'unresolvedTitleIds' => [], 'unansweredTitleIds' => []]
            : $this->lidarrArtistResolver->resolve(
                $context,
                $artistMap,
                $titles,
                bypassCache: !$restrictToRequestedTitles,
                progress: $progress,
                pathMapper: $pathMapper,
            );
        /** @var array<int, true> $unansweredUnplaced */
        $unansweredUnplaced = array_fill_keys($resolution['unansweredTitleIds'], true);
        // A walk of the artists already known is not a complete resolution, so it starts no
        // second round and records no answer about a title it does not write.
        $resolutionWasComplete = $knownArtists === null && $this->fetchFailures->count() === $resolveFailuresBefore;

        // Skip accounting happens once, after the walk, because a title can be a candidate
        // under two artists, so counting it per bucket double-counts it and can count it both
        // skipped and updated. $requestedTitleIds is the ledger of everything handed over,
        // and $failedTitleIds keeps a title whose write failed from also being counted
        // skipped. When a later candidate artist succeeds it counts updated, and the earlier
        // failed increment stands for the attempt that failed.
        /** @var array<int, true> $requestedTitleIds */
        $requestedTitleIds = [];
        foreach ($titles as $titleRow) {
            $requestedTitleIds[(int) ($titleRow['id'] ?? 0)] = true;
        }
        /** @var array<int, true> $failedTitleIds */
        $failedTitleIds = [];
        // An album skipped by the walk is an answer only when every candidate artist's fetch
        // succeeded and none of its track files reached the album. A title any track file
        // reached is one Lidarr has, and a title under a failed fetch may belong to the artist
        // that did not answer, so neither is recorded as unmatched.
        /** @var array<int, true> $trackMatchedTitleIds */
        $trackMatchedTitleIds = [];
        /** @var array<int, true> $unansweredTitleIds */
        $unansweredTitleIds = [];
        // The artists whose track files this walk read without a failure. Each one's folders
        // are recorded, so the resolver can answer for the titles no walk reached.
        /** @var array<int, true> $walkedArtistIds */
        $walkedArtistIds = [];
        /** @var array<int, int> $heldElsewhere media_title_id to the title holding its album */
        $heldElsewhere = [];

        // A title can be nominated under several candidate artists, and it is complete only
        // after the last candidate has been walked. Counting the first nomination reports
        // 100% while a later candidate still has API work to do.
        /** @var array<int, int> $remainingCandidateCounts */
        $remainingCandidateCounts = [];
        /** @var array<int, true> $placedTitleIds titles a walk is asked about */
        $placedTitleIds = [];
        self::countLidarrCandidates($resolution['byArtist'], $remainingCandidateCounts, $placedTitleIds);

        /** @var array<int, true> $completedTitleIds */
        $completedTitleIds = [];
        foreach ($resolution['unresolvedTitleIds'] as $titleId) {
            if ($titleId > 0 && isset($requestedTitleIds[$titleId])) {
                $completedTitleIds[$titleId] = true;
                $processed++;
            }
        }
        if ($completedTitleIds !== []) {
            $progress->advance($processed, $total, 'resolved Lidarr album ownership');
        }

        $artistTotal = count($resolution['byArtist']);
        $artistsProcessed = 0;
        $rounds = [$resolution['byArtist']];
        for ($round = 0; $round < count($rounds); $round++) {
            foreach ($rounds[$round] as $artistId => $bucket) {
                $artist = $bucket['artist'];
                $artistTitles = $bucket['titles'];
                $timing?->artistWalked();
                $progress->note(sprintf(
                    'syncing Lidarr artists: %d of %s',
                    $artistsProcessed,
                    CountFormatter::format($artistTotal),
                ));

                // Trackfiles come first, in one call of at most 200 KB for the largest artist.
                // They carry the albumId of everything on disk, which bounds the album fetch.
                $bucketFailuresBefore = $this->fetchFailures->count();
                $bucketLookupFailed = false;
                $trackFiles = $this->listFiles($context, $artistId); // fileId => trackfile
                if ($this->fetchFailures->count() === $bucketFailuresBefore) {
                    $this->lidarrArtistResolver->recordWalkedArtist($context, $artistId, $trackFiles, $pathMapper);
                    $walkedArtistIds[$artistId] = true;
                }

                // The shared fetch supplies both album ownership and file decoration.
                // Without its paths, every candidate album keeps its retry through stamp withdrawal.
                if ($this->fetchFailures->count() !== $bucketFailuresBefore) {
                    $this->writes->withdrawStampsIfFetchFailed(
                        array_values(array_unique(array_map(
                            static fn(array $title): int => (int) ($title['id'] ?? 0),
                            $artistTitles,
                        ))),
                        $connectionId,
                        $bucketFailuresBefore,
                        'Lidarr artist ' . $artistId,
                    );
                }

                // The join that decides: trackfile.path to a local media_title, grouped by
                // albumId. A title is looked up once per folder of an album, because Lidarr keeps
                // one album per release group and its track files can sit in two local folders.
                /** @var array<int, array<int, int>> $albumTitleFiles albumId to media_title_id to its track file count */
                $albumTitleFiles = [];
                /** @var array<int, array<string, int>> $albumFolderTitles albumId to folder to media_title_id */
                $albumFolderTitles = [];
                $pathsSeen = 0;
                $samplePath = '';
                /** @var list<list<string>> $unmatched the local paths of the track files that matched nothing */
                $unmatched = [];
                $artistTitleIds = array_map(static fn(array $title): int => (int) ($title['id'] ?? 0), $artistTitles);
                /** @var array<string, TitleFileSpellings> $spellings */
                $spellings = [];
                foreach ($trackFiles as $trackFile) {
                    if (!is_array($trackFile)) {
                        continue;
                    }
                    $albumId = Cast::toInt($trackFile['albumId'] ?? 0);
                    if ($albumId < 1) {
                        continue;
                    }
                    $path = PathNormalizer::normalize(Cast::toString($trackFile['path'] ?? ''));
                    if ($path === '') {
                        continue;
                    }
                    $folder = dirname($path);
                    $knownTitleId = $albumFolderTitles[$albumId][$folder] ?? 0;
                    if ($knownTitleId > 0) {
                        $albumTitleFiles[$albumId][$knownTitleId]++;
                        continue;
                    }
                    $localCandidates = $pass->pathMapper($context)->toLocalCandidates($path);
                    $titleIdResult = $this->mediaManagerSatelliteRepository->findTitleIdAmongFilePaths($localCandidates);
                    $bucketLookupFailed = $bucketLookupFailed || $titleIdResult->isFailure();
                    $mediaTitleId = $titleIdResult->isSuccess() ? $titleIdResult->getValue() : 0;
                    if ($mediaTitleId === 0 && $titleIdResult->isSuccess()) {
                        $spelled = $this->files->findFileBySpelling($path, $localCandidates, $artistTitleIds, $spellings);
                        $mediaTitleId = $spelled['media_title_id'] ?? 0;
                    }
                    if ($mediaTitleId > 0) {
                        $albumFolderTitles[$albumId][$folder] = $mediaTitleId;
                        $albumTitleFiles[$albumId][$mediaTitleId] = ($albumTitleFiles[$albumId][$mediaTitleId] ?? 0) + 1;
                        $trackMatchedTitleIds[$mediaTitleId] = true;
                    } elseif ($titleIdResult->isSuccess() && $this->files->namesRetiredFile($localCandidates)) {
                        // A track file this app saw leave says nothing about Lidarr's paths.
                        continue;
                    } elseif (count($unmatched) < SettingsRegistry::SERVARR_DISK_CHECK_FILES) {
                        $unmatched[] = $localCandidates;
                    }
                    $pathsSeen++;
                    $samplePath = $samplePath !== '' ? $samplePath : $path;
                }
                $albumToTitleId = $this->placeLidarrAlbums($connectionId, $albumTitleFiles, $heldElsewhere);

                // The album-to-title join is exact path equality, because Lidarr reports the same
                // absolute paths this app indexes and there is no mapping layer. When that stops
                // being true, through Lidarr being remounted elsewhere or a library moving, every
                // album of every artist skips and the music sync does nothing. An artist whose
                // files all failed to match is the signal, said out loud once per artist.
                //
                // The resolver nominates artists it cannot fully verify, so one missing artist is
                // the candidate-set design working. Only a repeat across many artists means what
                // this warning describes. Track files that are on the disk are ones no library scan
                // has added yet, which says nothing about Lidarr's paths either.
                $onDisk = $pathsSeen > 0 && $albumToTitleId === [] ? $this->filesOnDisk->anyIsThere($unmatched) : false;
                if ($onDisk === true) {
                    $this->logger->debug(sprintf(
                        'None of %s for artist %d matches a file in the library yet, and the files are on the disk where Tabularr looks for them. The library scan that adds them reads their albums.',
                        CountFormatter::withNoun($pathsSeen, 'track file path', 'track file paths'),
                        $artistId,
                    ), LogCategory::forClass(ServarrSyncService::class));
                } elseif (is_string($onDisk)) {
                    $this->logger->warning(sprintf(
                        'None of %s for artist %d matches a file in the library, and the disk did not answer when Tabularr looked for %s.',
                        CountFormatter::withNoun($pathsSeen, 'track file path', 'track file paths'),
                        $artistId,
                        LogText::path($onDisk),
                    ), LogCategory::forClass(ServarrSyncService::class));
                } elseif ($pathsSeen > 0 && $albumToTitleId === []) {
                    $this->logger->warning(sprintf(
                        'None of %s for artist %d matches an indexed file. One artist without a match is normal because a nominated candidate can fail to match. If this repeats across many artists, Lidarr\'s paths no longer match the indexed paths, such as "%s".',
                        CountFormatter::withNoun($pathsSeen, 'track file path', 'track file paths'),
                        $artistId,
                        LogText::path($samplePath),
                    ), LogCategory::forClass(ServarrSyncService::class));
                }

                // A first fill writes only what the caller asked for, under whichever artist's
                // track files reach it, because the resolver skips the walked artists when it
                // probes. See the method docblock.
                if ($restrictToRequestedTitles) {
                    $inScope = array_filter(
                        $albumToTitleId,
                        static fn(int $mediaTitleId): bool => isset($requestedTitleIds[$mediaTitleId]),
                    );
                    if (count($inScope) !== count($albumToTitleId)) {
                        $this->logger->debug(sprintf(
                            'First fill scope: %s of %s requested for artist %d.',
                            CountFormatter::format(count($inScope)),
                            CountFormatter::withNoun(count($albumToTitleId), 'matched album', 'matched albums'),
                            $artistId,
                        ), LogCategory::forClass(ServarrSyncService::class));
                    }
                    $albumToTitleId = $inScope;
                }
                $fileRecords = $restrictToRequestedTitles
                    ? self::trackFilesOfTitles($trackFiles, $albumTitleFiles, $requestedTitleIds)
                    : $trackFiles;

                // Only the albums that survived the join and the scope filter are fetched,
                // because /album?artistId= returns the artist's whole known discography.
                $albums = $this->lidarrAlbumClient->getAlbumsByIds($context, array_keys($albumToTitleId));
                if ($bucketLookupFailed || $this->fetchFailures->count() !== $bucketFailuresBefore) {
                    foreach ($artistTitles as $titleRow) {
                        $unansweredTitleIds[(int) ($titleRow['id'] ?? 0)] = true;
                    }
                }

                $albumIds = array_keys($albumToTitleId);
                $albumsStarted = $timing?->mark() ?? 0.0;
                $this->warmLidarrTracks($context, $artist, $artistId, $albumIds);
                $timing?->albumsRead(count($albumIds), $albumsStarted);
                $albumAddedAt = self::earliestTrackFileAddedByAlbum($trackFiles);

                // The same track-file response decorates files through ServarrFilesClient's hydration and field-drift handling.
                // Artists with no matched album have no file pass. It runs before the albums, because
                // syncLidarrTracks() finds each track's entry through the file rows it writes.
                if ($albumToTitleId !== []) {
                    $this->files->syncFiles(
                        $pass,
                        $context,
                        fn(): array => $this->servarrFilesClient->hydrateFiles($context, $fileRecords),
                        titleIdByRemoteFileId: $this->titleIdsByTrackFile($fileRecords, $albumToTitleId),
                        spellingTitleIds: $artistTitleIds,
                        spellings: $spellings,
                    );
                }

                // Each matched album's satellites are upserted.
                foreach ($albumToTitleId as $albumId => $mediaTitleId) {
                    // A title reachable from two candidate artists, in a folder holding albums by
                    // several artists, is written once, because mediamanager_titles holds one row per
                    // (media_title_id, connection_id), so the first match wins and the stats stay
                    // accurate. Whichever artist's track files reached it first is as good an
                    // answer as the other, because both own files there.
                    if (isset($syncedTitleIds[$mediaTitleId])) {
                        continue;
                    }

                    $album = $albums[$albumId] ?? null;
                    if (!is_array($album)) {
                        $this->logger->debug('albumId ' . $albumId . ' matched a file but is absent from /album; skipping.', LogCategory::forClass(ServarrSyncService::class));
                        continue;
                    }

                    $servarrTitleData = $this->mapLidarrAlbumToTitleData($context, $artist, $album, $albumAddedAt[$albumId] ?? null);
                    if ($stats->carriesRenamedTag($connectionId, Cast::toPositiveIntList($artist['tags'] ?? null))) {
                        $stats->changedRows()->title($mediaTitleId);
                    }

                    // Lidarr exposes no per-album change watermark, so the album is compared with
                    // its stored row instead. One that already holds this data and a freshness
                    // stamp is not written again and counts unchanged. A failed read writes.
                    if ($this->writes->holdsTitleRow($mediaTitleId, $connectionId, $servarrTitleData)) {
                        $this->logger->debug('No source diff detected: ' . Cast::toString($album['title'] ?? ('albumId ' . $albumId)), LogCategory::forClass(ServarrSyncService::class));
                        $stats->recordSyncedTitle($mediaTitleId, false);
                    } else {
                        $now = DbClock::now();
                        $ok = $this->mediaWriteTransaction->run(function () use ($mediaTitleId, $connectionId, $servarrTitleData, $now): bool {
                            $result = $this->servarrTitleRepository->upsertTitle($mediaTitleId, $connectionId, $servarrTitleData, $now);
                            $this->resultHandler->log($result, __METHOD__);
                            return !$result->isFailure();
                        });
                        if ($ok !== true) {
                            $this->logger->error('Album title write failed: media_title_id=' . $mediaTitleId, LogCategory::forClass(ServarrSyncService::class));
                            $stats->noteFailure(Cast::toString($album['title'] ?? ('album ' . $albumId)), 'Tabularr could not save what it read, which the line above names');
                            $failedTitleIds[$mediaTitleId] = true;
                            continue;
                        }
                        $stats->recordSyncedTitle($mediaTitleId, true);
                    }

                    $syncedTitleIds[$mediaTitleId] = true;
                    $writtenConnectionIds[$connectionId] = true;

                    // The generic path's contract holds here: the stamp is written, so a failed
                    // track fetch from here withdraws it. That is the case in the runbook's
                    // troubleshooting list where mediamanager_entries is missing on an album whose
                    // title row looks fresh.
                    $fetchFailuresBefore = $this->fetchFailures->count();
                    $this->syncLidarrMedia($album, $mediaTitleId, $connectionId, $stats);
                    $this->syncLidarrTracks($context, $albumId, $mediaTitleId, $connectionId, $album, $stats);
                    $this->writes->withdrawStampIfFetchFailed(
                        $mediaTitleId,
                        $connectionId,
                        $fetchFailuresBefore,
                        Cast::toString($album['title'] ?? ('albumId ' . $albumId)),
                    );
                }

                // This artist's client caches are evicted. Each artist is visited once, so the
                // caches never get a second hit, and left in place they accumulate every album,
                // track and trackfile payload of a walk over thousands of artists, hundreds of thousands of
                // files, in memory for the whole run.
                $this->lidarrTrackClient->clear();
                $this->lidarrAlbumClient->invalidate($context, array_keys($albums));
                $this->lidarrTrackFileClient->invalidate($context, $artistId);
                $this->servarrFilesClient->invalidate($context, $artistId);
                unset($trackFiles, $fileRecords);

                $bucketTitleIds = [];
                foreach ($artistTitles as $titleRow) {
                    $titleId = (int) ($titleRow['id'] ?? 0);
                    if ($titleId > 0) {
                        $bucketTitleIds[$titleId] = true;
                    }
                }
                foreach (array_keys($bucketTitleIds) as $titleId) {
                    $remainingCandidateCounts[$titleId]--;
                    if ($remainingCandidateCounts[$titleId] > 0 || isset($completedTitleIds[$titleId])) {
                        continue;
                    }
                    $completedTitleIds[$titleId] = true;
                    $processed++;
                }
                $artistsProcessed++;
                $progress->advance(
                    $processed,
                    $total,
                    sprintf('Lidarr artists synced: %d of %s', $artistsProcessed, CountFormatter::format($artistTotal)),
                );
            }

            // The placed titles the first round answered nothing for go to a second round,
            // under the artists not walked yet that may own files in their folders.
            if ($round > 0 || !$resolutionWasComplete) {
                continue;
            }
            $unreached = [];
            foreach ($titles as $titleRow) {
                $titleId = $titleRow['id'];
                if (isset($placedTitleIds[$titleId], $requestedTitleIds[$titleId])
                    && !isset($syncedTitleIds[$titleId]) && !isset($failedTitleIds[$titleId])
                    && !isset($trackMatchedTitleIds[$titleId]) && !isset($unansweredTitleIds[$titleId])) {
                    $unreached[] = $titleRow;
                }
            }
            if ($unreached === []) {
                continue;
            }
            $roundFailuresBefore = $this->fetchFailures->count();
            $more = $this->lidarrArtistResolver->placeUnreached($context, $artistMap, $unreached, $walkedArtistIds, $progress, $pathMapper);
            if ($this->fetchFailures->count() !== $roundFailuresBefore) {
                foreach ($unreached as $titleRow) {
                    $unansweredTitleIds[$titleRow['id']] = true;
                }
            }
            if ($more !== []) {
                $rounds[] = $more;
                $artistTotal += count($more);
                self::countLidarrCandidates($more, $remainingCandidateCounts, $placedTitleIds);
            }
        }

        // Every requested title completes even when a malformed resolver result omitted it
        // from both output collections.
        foreach (array_keys($requestedTitleIds) as $titleId) {
            if ($titleId < 1 || isset($completedTitleIds[$titleId])) {
                continue;
            }
            $completedTitleIds[$titleId] = true;
            $processed++;
        }
        $progress->advance($processed, $total, 'finished Lidarr artists');

        // The unplaced titles no walk wrote. Every artist the walk read has recorded its
        // folders, so the resolver can now say which of them Lidarr holds no file for. An artist
        // list that could not be read is empty, which would answer that no artist has them.
        /** @var array<int, MediaTitleRow> $unsettled */
        $unsettled = [];
        foreach ($titles as $titleRow) {
            $titleId = (int) ($titleRow['id'] ?? 0);
            if (isset($unansweredUnplaced[$titleId]) && !isset($syncedTitleIds[$titleId]) && !isset($failedTitleIds[$titleId])) {
                $unsettled[$titleId] = $titleRow;
            }
        }
        if ($unsettled !== [] && $artistListWasRead) {
            $settled = $this->lidarrArtistResolver->settleUnanswered($context, $artistMap, array_values($unsettled), $walkedArtistIds);
            foreach ($settled as $titleId) {
                unset($unansweredUnplaced[$titleId]);
            }
        }

        // One skip pass over the whole walk rather than one per artist bucket. A title can be
        // a candidate under several artists, so per-bucket counting reports the same title
        // skipped more than once, and counts it skipped under one artist while another is
        // updating it. A title is skipped exactly when nothing wrote it and nothing failed
        // writing it, because a failed title is already counted failed.
        //
        // A skipped title is also this walk's verdict when Lidarr answered, either listing no
        // track file in the album folder under any candidate artist or, through a probe of
        // every artist, owning no artist for it. Then it is recorded and its owed read is
        // retired. Only when the resolution and every fetch it depended on were
        // complete; see the brackets above. An album no artist was found for and no probe
        // answered was never asked about, so it holds no row and the next pass looks again.
        //
        // A placed album no round reached is recorded only when every artist with files was
        // read, because only then does the cache name every artist with files in its folder.
        // An album whose track files belong to an album another title holds is answered as
        // held at that title.
        $skipped = 0;
        $everyFolderAnswered = null;
        $unanswerable = 0;
        foreach ($knownArtists === null ? array_keys($requestedTitleIds) : [] as $titleId) {
            if ($titleId > 0 && !isset($syncedTitleIds[$titleId]) && !isset($failedTitleIds[$titleId])) {
                $stats->incrementSkipped();
                $skipped++;
                if (isset($unansweredUnplaced[$titleId])) {
                    $stats->recordUnplacedTitle($titleId);
                    // A resolution that lost a fetch may hide the answer, so the row stays.
                    if ($resolutionWasComplete) {
                        $unplacedTitleIds[] = $titleId;
                    }
                    continue;
                }
                if (isset($heldElsewhere[$titleId]) && $resolutionWasComplete && !isset($unansweredTitleIds[$titleId])) {
                    $heldElsewhereTitleIds[$titleId] = $heldElsewhere[$titleId];
                    continue;
                }
                if (!$resolutionWasComplete || isset($unansweredTitleIds[$titleId]) || isset($trackMatchedTitleIds[$titleId])) {
                    continue;
                }
                if (isset($placedTitleIds[$titleId])
                    && !($everyFolderAnswered ??= $this->lidarrArtistResolver->answersEveryFolder($context, $artistMap, $walkedArtistIds))) {
                    $unanswerable++;
                    continue;
                }
                $unmatchedTitleIds[] = $titleId;
            }
        }
        if ($unanswerable > 0) {
            $this->logger->verbose(sprintf(
                'Left %s unrecorded, because an artist with files has not answered within the TTL. The next scan asks again.',
                CountFormatter::withNoun($unanswerable, 'placed album title', 'placed album titles'),
            ), LogCategory::forClass(ServarrSyncService::class));
        }
        if ($skipped > 0) {
            $this->logger->debug(sprintf(
                '%d of %s undecorated this pass '
                . '(%d could not be placed with any Lidarr artist, %d of them unanswered; the rest matched an artist but no track file).',
                $skipped,
                CountFormatter::withNoun(count($requestedTitleIds), 'album title', 'album titles'),
                count($resolution['unresolvedTitleIds']),
                count($unansweredUnplaced),
            ), LogCategory::forClass(ServarrSyncService::class));
        }
    }

    /**
     * Decides between one artist-wide track pull and N per-album ones, and performs the bulk
     * pull when it wins (the caller's {@see syncLidarrTracks()} then reads it straight out of
     * {@see LidarrTrackClient}'s per-album cache).
     *
     * `GET /track?artistId=` returns the artist's whole known discography rather than the
     * tracks on disk, so the trade runs both ways: 110 tracks in 50 KB in 0.2 s instead of 11
     * round trips for an ordinary artist, and 124,000 tracks in 62 MB in 62 s for J. S. Bach
     * against 199 files. The artist's `statistics.totalTrackCount`, already in hand from the
     * bulk artist map at no extra call, is the guard, paired with a floor on how many albums
     * make the single call worth it.
     *
     * @param array<string, mixed> $artist
     * @param list<int> $albumIds
     */
    private function warmLidarrTracks(ServarrContext $context, array $artist, int $artistId, array $albumIds): void
    {
        if ($this->bulkTrackFetchWins($artist, $artistId, count($albumIds))
            && $this->lidarrTrackClient->warmArtistCache($context, $artistId, $albumIds)) {
            $this->logger->debug(sprintf(
                'Bulk track fetch for artist %d: 1 call covering %s.',
                $artistId,
                CountFormatter::withNoun(count($albumIds), 'album', 'albums'),
            ), LogCategory::forClass(ServarrSyncService::class));
            return;
        }

        // Per-album fetches run concurrently rather than one at a time. They are the
        // requests the syncLidarrTracks() loop below would make itself, and going through the
        // cache overlaps their latency. An album the batch could not fetch is not cached, so
        // that loop makes its own call for it.
        $seeded = $this->lidarrTrackClient->warmAlbumCache($context, $albumIds);
        if ($seeded > 0) {
            $this->logger->debug(sprintf(
                'Concurrent per-album track fetch for artist %d: %d of %s prefetched.',
                $artistId,
                $seeded,
                CountFormatter::withNoun(count($albumIds), 'album', 'albums'),
            ), LogCategory::forClass(ServarrSyncService::class));
        }
    }

    /**
     * Whether one artist-wide track pull beats N per-album ones for this artist.
     *
     * Both branches are concurrent-capable, so the choice is one big response against several
     * small ones rather than bulk against a slow serial walk, and the response size decides
     * it.
     *
     * @param array<string, mixed> $artist
     */
    private function bulkTrackFetchWins(array $artist, int $artistId, int $albumCount): bool
    {
        if ($albumCount < SettingsRegistry::LIDARR_TRACK_BULK_MIN_ALBUMS) {
            return false;
        }

        $statistics = is_array($artist['statistics'] ?? null) ? $artist['statistics'] : [];
        $knownTracks = Cast::toInt($statistics['totalTrackCount'] ?? 0);
        if ($knownTracks < 1 || $knownTracks > SettingsRegistry::LIDARR_TRACK_BULK_MAX_KNOWN_TRACKS) {
            $this->logger->debug(sprintf(
                'Per-album track fetch for artist %d: %s over the %d bulk ceiling.',
                $artistId,
                CountFormatter::withNoun($knownTracks, 'known track', 'known tracks'),
                SettingsRegistry::LIDARR_TRACK_BULK_MAX_KNOWN_TRACKS,
            ), LogCategory::forClass(ServarrSyncService::class));
            return false;
        }

        return true;
    }

    /**
     * Upserts mediamanager_volumes, one per Lidarr medium or disc, for a matched album. It matches
     * existing canonical media_volumes only, through findVolumeId by mediumNumber, and like
     * syncSeasons it never creates identity rows. Lidarr has no per-medium monitored flag, so
     * the album-level monitored value rides each disc.
     *
     * @param array<string, mixed> $album
     */
    private function syncLidarrMedia(array $album, int $mediaTitleId, int $connectionId, MediaManagerSyncStats $stats): void
    {
        $media = is_array($album['media'] ?? null) ? $album['media'] : [];
        if ($media === []) {
            return;
        }
        $monitored = isset($album['monitored']) ? (bool) $album['monitored'] : null;
        $now = DbClock::now();

        $this->mediaWriteTransaction->run(function () use ($media, $mediaTitleId, $connectionId, $monitored, $now, $stats): bool {
            foreach ($media as $medium) {
                if (!is_array($medium) || !isset($medium['mediumNumber'])) {
                    continue;
                }
                $volumeId = $this->mediaManagerSatelliteRepository->findVolumeId($mediaTitleId, Cast::toInt($medium['mediumNumber']));
                if ($volumeId < 1) {
                    continue;
                }
                $figures = ['volume_number' => Cast::toInt($medium['mediumNumber'])];
                if ($this->mediaManagerSatelliteRepository->upsertVolume($volumeId, $connectionId, $monitored, $now, $figures)) {
                    $stats->changedRows()->volume($volumeId);
                }
            }
            return true;
        });
    }

    /**
     * Fetches the album's tracks and upserts mediamanager_entries for each, with the music-only
     * entry columns musicbrainz_track_id, musicbrainz_recording_id and explicit. Lidarr has no
     * per-track monitored flag, so the album's monitored value rides each track.
     *
     * A track joins the entry of the file Lidarr links to it by `trackFileId`, which the file
     * pass matched by exact path, so a song numbered differently from Lidarr's release still
     * gets its own track's data. A track with no file writes nothing, because its number can
     * name another song's entry. The pass then drops this connection's rows on the album's
     * entries it did not write, such as a track an earlier number join left.
     *
     * It matches only. Unlike the Sonarr episode sync, it must not mint canonical entries for
     * tracks with no local file, because a discography would add an entry for every track of
     * every album the artist released, which is a much larger dataset than the episodes of a
     * followed show. See {@see MediaManagerSatelliteRepository::upsertEpisode()}.
     *
     * @param array<string, mixed> $album
     */
    private function syncLidarrTracks(ServarrContext $context, int $albumId, int $mediaTitleId, int $connectionId, array $album, MediaManagerSyncStats $stats): void
    {
        $tracks = $this->lidarrTrackClient->getTracks($context, $albumId);
        if ($tracks === []) {
            return;
        }
        $albumMonitored = isset($album['monitored']) ? (bool) $album['monitored'] : null;
        $now = DbClock::now();
        $entryIdsByFile = $this->mediaManagerSatelliteRepository->trackEntryIdsByRemoteFileId($mediaTitleId, $connectionId);

        $this->mediaWriteTransaction->run(function () use ($tracks, $mediaTitleId, $connectionId, $albumMonitored, $now, $entryIdsByFile, $stats): bool {
            /** @var array<int, array<array-key, mixed>> $placed entry id to the Lidarr track written there */
            $placed = [];
            foreach ($tracks as $track) {
                if (!is_array($track)) {
                    continue;
                }
                // A file Lidarr links that sits in another folder, or that the app does not
                // track, has no entry here, and its number would name another song's.
                $entryId = $entryIdsByFile[(string) Cast::toInt($track['trackFileId'] ?? 0)] ?? 0;
                if ($entryId > 0) {
                    $placed[$entryId] = $track;
                }
            }
            foreach ($placed as $entryId => $track) {
                if (($this->mediaManagerSatelliteRepository->upsertTrack($entryId, $connectionId, self::lidarrTrackData($track, $albumMonitored), $now) ?? 0) > 0) {
                    $stats->changedRows()->entry($entryId);
                }
            }
            if ($this->mediaManagerSatelliteRepository->deleteTrackRowsExcept($mediaTitleId, $connectionId, array_keys($placed)) > 0) {
                $stats->changedRows()->title($mediaTitleId);
            }
            return true;
        });
    }

    /**
     * One Lidarr track as a `mediamanager_entries` row.
     *
     * @param array<array-key, mixed> $track
     * @return array<string, mixed>
     */
    private static function lidarrTrackData(array $track, ?bool $albumMonitored): array
    {
        $durationMs = Cast::toInt($track['duration'] ?? 0);
        $absoluteTrackNumber = Cast::toInt($track['absoluteTrackNumber'] ?? 0);

        return [
            'remote_id'                => Cast::toInt($track['id'] ?? 0) ?: null,
            'name'                     => ($track['title'] ?? '') !== '' ? Cast::toString($track['title']) : null,
            // Lidarr reports milliseconds, and every one of them is kept.
            'duration'                 => $durationMs > 0 ? $durationMs / 1000.0 : null,
            'monitored'                => $albumMonitored,
            'absolute_number'          => $absoluteTrackNumber > 0 ? $absoluteTrackNumber : null,
            // Lidarr's own disc and track number. A vinyl side's track number such as A1 is no
            // number, so it stays empty.
            'volume_number'            => Cast::toIntOrNull($track['mediumNumber'] ?? null),
            'entry_number'             => ctype_digit(Cast::toString($track['trackNumber'] ?? '')) ? Cast::toInt($track['trackNumber']) : null,
            'musicbrainz_track_id'     => ($track['foreignTrackId'] ?? '') !== '' ? Cast::toString($track['foreignTrackId']) : null,
            'musicbrainz_recording_id' => ($track['foreignRecordingId'] ?? '') !== '' ? Cast::toString($track['foreignRecordingId']) : null,
            'explicit'                 => isset($track['explicit']) ? (bool) $track['explicit'] : null,
        ];
    }

    /**
     * The earliest `dateAdded` of each album's track files, keyed by album id, in the database's
     * canonical UTC form. Lidarr's album resource has no added date of its own, so the day its
     * first track file arrived is the day the album arrived. A malformed date is skipped.
     *
     * @param array<int|string, mixed> $trackFiles Lidarr track files keyed by their id.
     * @return array<int, string>
     */
    private static function earliestTrackFileAddedByAlbum(array $trackFiles): array
    {
        $earliest = [];
        foreach ($trackFiles as $trackFile) {
            if (!is_array($trackFile)) {
                continue;
            }
            $albumId = Cast::toInt($trackFile['albumId'] ?? 0);
            $added = DbClock::parse(Cast::toString($trackFile['dateAdded'] ?? ''));
            if ($albumId < 1 || $added === null) {
                continue;
            }
            $earliest[$albumId] = min($earliest[$albumId] ?? $added, $added);
        }

        return array_map(static fn(int $timestamp): string => DbClock::fromTimestamp($timestamp), $earliest);
    }

    /**
     * Maps a Lidarr artist and album pair to the mediamanager_titles satellite shape. Album fields
     * win where present, and the artist's genres, tags and quality profile fill the rest. The
     * genres are the album's and the artist's, de-duplicated.
     *
     * The added date is the album's own, the earliest of its track files, because the artist's
     * date would date every album of the artist to the day the artist was added. The status stays
     * empty, because Lidarr keeps a status for an artist and none for an album.
     *
     * @param array<string, mixed> $artist
     * @param array<string, mixed> $album
     * @param string|null $addedAt the album's earliest track file date, canonical UTC
     * @return MediaManagerTitleData
     */
    public function mapLidarrAlbumToTitleData(ServarrContext $context, array $artist, array $album, ?string $addedAt): array
    {
        $stringList = static function (mixed $raw): array {
            $items = is_array($raw) ? $raw : [];
            return array_values(array_filter(
                array_map(static fn(mixed $v): string => Cast::toString($v), $items),
                static fn(string $v): bool => $v !== '',
            ));
        };

        // Genres take the album's first, then the artist's that are not present.
        $genres = array_values(array_unique(array_merge($stringList($album['genres'] ?? null), $stringList($artist['genres'] ?? null))));

        // Tags are the artist's tag ids, which the mediamanager_tags catalog names.
        $tags = array_values(array_filter(
            array_map(static fn(mixed $t): int => Cast::toInt($t), is_array($artist['tags'] ?? null) ? $artist['tags'] : []),
            static fn(int $t): bool => $t > 0,
        ));

        $ratings = is_array($album['ratings'] ?? null) ? $album['ratings'] : [];
        $durationMs = Cast::toInt($album['duration'] ?? 0);

        $releaseDate = self::lidarrReleaseDate($album);
        $year = ($releaseDate !== null && preg_match('/^(\d{4})/', $releaseDate, $m) === 1) ? (int) $m[1] : null;

        $profileId = Cast::toInt($artist['qualityProfileId'] ?? 0);
        $qualityProfile = $profileId > 0
            ? ($this->servarrQualityProfileClient->getQualityProfile($context, $profileId)?->name ?: null)
            : null;

        return [
            'artwork_flags'     => (isset($album['images']) || isset($artist['images']))
                ? ArtworkFlags::fromLidarrImages(
                    is_array($album['images'] ?? null) ? $album['images'] : [],
                    is_array($artist['images'] ?? null) ? $artist['images'] : [],
                )
                : null,
            'remote_id'         => Cast::toInt($album['id'] ?? 0) ?: null,
            'title'             => ($album['title'] ?? '') !== '' ? Cast::toString($album['title']) : null,
            'slug'              => null,
            'status'            => null,
            'year'              => $year,
            'release_date'      => ServarrProviderInstant::normalize($this->logger, $releaseDate, 'mediamanager_titles.release_date'),
            'duration'          => $durationMs > 0 ? $durationMs / 1000.0 : null,
            'certification'     => null,
            'genres'            => $genres,
            'tags'              => $tags,
            'studio'            => null,
            'original_language' => null,
            'summary'           => ($album['overview'] ?? '') !== '' ? Cast::toString($album['overview']) : null,
            'monitored'         => isset($album['monitored']) ? (bool) $album['monitored'] : null,
            'quality_profile'   => $qualityProfile,
            'rating_community'  => Cast::toFloatOrNull($ratings['value'] ?? null),
            'remote_added_at'   => $addedAt,
            // Music-specific columns.
            'sub_type'          => ($album['albumType'] ?? '') !== '' ? Cast::toString($album['albumType']) : null,
            'artist_title'      => ($artist['artistName'] ?? '') !== '' ? Cast::toString($artist['artistName']) : null,
            'artist_remote_id'  => Cast::toInt($artist['id'] ?? 0) ?: null,
            // Lidarr's foreignAlbumId is the MusicBrainz release-group id, because a Lidarr
            // album carries its releases, each with its own foreignReleaseId.
            'musicbrainz_release_group_id' => ($album['foreignAlbumId'] ?? '') !== '' ? Cast::toString($album['foreignAlbumId']) : null,
            'musicbrainz_artist_id' => ($artist['foreignArtistId'] ?? '') !== '' ? Cast::toString($artist['foreignArtistId']) : null,
        ];
    }

    /**
     * The album's release date as Lidarr sends it, or null when it has none. Lidarr sends
     * `0001-01-01T00:00:00Z` for an album with no release date, so a year below 1000 is no date.
     *
     * @param array<string, mixed> $album
     */
    private static function lidarrReleaseDate(array $album): ?string
    {
        $raw = Cast::toString($album['releaseDate'] ?? '');
        if ($raw === '' || preg_match('/^(\d{4})/', $raw, $m) !== 1 || (int) $m[1] < 1000) {
            return null;
        }

        return $raw;
    }

    /**
     * The verdicts of the albums one Lidarr was asked about, in the shape of the ones the loop over
     * series and movies makes. An album whose fetch failed, and one no answer placed or ruled out,
     * counts as failed, because Lidarr may have it.
     *
     * @param array{context: ServarrContext, titles: list<MediaTitleRow>} $bucket
     * @param list<int> $unmatchedTitleIds
     * @param array<int, mixed> $matchedTitleIds
     * @param array<int, true> $unansweredTitleIds
     * @param list<string> $libraryFolders
     * @return TitleVerdicts
     */
    private static function albumVerdicts(array $bucket, array $unmatchedTitleIds, array $matchedTitleIds, array $unansweredTitleIds, array $libraryFolders): array
    {
        $verdicts = ['context' => $bucket['context'], 'matched' => 0, 'failed' => 0, 'unmatched' => [], 'others' => []];
        $unmatched = array_fill_keys($unmatchedTitleIds, true);
        foreach ($bucket['titles'] as $title) {
            if (isset($unmatched[$title['id']]) && !isset($unansweredTitleIds[$title['id']])) {
                $verdicts['unmatched'][$title['id']] = $title['title_path'];
                continue;
            }
            $verdicts[isset($matchedTitleIds[$title['id']]) ? 'matched' : 'failed']++;
            $verdicts['others'][ServarrSyncNames::libraryFolderOf($title['title_path'], $libraryFolders)] = true;
        }

        return $verdicts;
    }
}

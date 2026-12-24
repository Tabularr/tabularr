<?php

declare(strict_types=1);

namespace App\Library\Scanner\Parallel;

use App\Connections\Registry\ConnectionRunWatch;
use App\Core\Cache\VersionedCache;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\CountFormatter;
use App\Library\Identity\ChangedRows;
use App\Library\Merge\DeferredMerge;
use App\Library\Paths\TitlePathResolver;
use App\MediaManager\MediaManagerScanSyncs;
use App\MediaManager\MediaManagerSyncStats;
use App\MediaServer\MediaServerService;
use App\MediaServer\MusicSectionMode;
use App\MediaServer\Sync\MediaServerOwedReadBatch;
use App\MediaServer\Sync\MediaServerScanFill;
use App\MediaServer\Sync\MediaServerSync;
use App\MediaServer\Sync\MediaServerSyncRequest;
use Throwable;

/**
 * The body of a lane child: one process, one provider, and the same sync call the sequential
 * scan would have made for it. See docs/LIBRARY_SCAN_CONTRACT.md "Running phases in parallel".
 *
 * Parallelism changes when work runs and never which work runs. Every call here has a
 * counterpart in {@see \App\Library\Scanner\ScanEnrichmentRunner}'s sequential path
 * with the same scope and the same flags, so a diff of the two shows only ordering
 * differences. What this class adds is the plumbing a separate process needs: its own
 * progress channel and its own reason to stop. It merges nothing and announces no row, because
 * the parent merges once after every lane and then announces what the lanes reported.
 *
 * A lane runs either the quick shape, a plain scan's gap-fill scoped to the changed-title
 * ledger, or the force shape, Scan & Update and its kin scoped to the scan's directories.
 * `LaneScope::$force` decides, and each branch is the twin of the sequential path's own
 * `populate*` or `forcePopulate*` branch.
 *
 * `LaneScope::$skipTitleIds` names albums whose files this scan is still reading, and
 * `$skipMusicSections` holds their media-server sections back wholesale. Lidarr resolution
 * and media-server track attach read what the mediainfo phase writes, and a premature Lidarr
 * "no match" is a persisted absence row that retires that title's owed read for good. An album with nothing pending is not deferred and rides wave 1 with the video,
 * so the boundary is per title per scan rather than per kind.
 *
 * A metadata provider's lane is {@see MetadataProviderLaneRunner}, which works its pass in rounds
 * until the parent says through the lane's inbox that every source has answered.
 */
final class EnrichmentLaneRunner
{
    public function __construct(
        private readonly MediaManagerScanSyncs      $mediaManagerScanSyncs,
        private readonly MediaServerSync            $mediaServerSync,
        private readonly TitlePathResolver          $titlePathResolver,
        private readonly LaneAbortWatchFactory      $laneAbortWatchFactory,
        private readonly VersionedCache             $cache,
        private readonly LoggerInterface            $logger,
        private readonly LaneProgressWriterFactory $progressWriterFactory,
        private readonly MetadataProviderLaneRunner $metadataProviderLane,
        /**
         * The lane's own run watch, whose connections not read ride on the summary to the scan's
         * process. Optional for the tests, and the container names it.
         */
        private readonly ?ConnectionRunWatch        $runWatch = null,
    ) {}

    /**
     * @param int $pass Which start of the lane this is. A metadata provider's lane that ended its
     *        process to wait is started again as pass 2 and on, and reads back the state it saved.
     * @return int Process exit code: 0 on success, 1 when the lane failed outright.
     */
    public function run(LaneScope $scope, int $pass = 1): int
    {
        // A CLI process outlives a request, so the per-request version memo is reset
        // explicitly or this lane reads settings frozen at boot.
        $this->cache->beginRequest();

        $writer = $this->progressWriterFactory->create($scope->progressFile, $scope->lane->phase());
        $abort = $this->laneAbortWatchFactory->create($writer, $scope->cancelJobId, $scope->parentPid);
        // A lane merges nothing. Its titles go back to the parent in the summary, and the
        // parent merges once after every lane and wave 2 have finished writing.
        $deferredMerge = new DeferredMerge();
        $changedRows = new ChangedRows();
        $serverReads = new LaneServerReads();
        $waveTwo = [];
        $fullSyncs = [];

        $this->logger->verbose(sprintf(
            '%s lane started (%s shape): %s, %s, %d deferred.',
            LogText::name($scope->lane->label()),
            $scope->force ? 'force' : 'quick',
            CountFormatter::withNoun(count($scope->titlePaths), 'title folder', 'title folders'),
            CountFormatter::withNoun(count($scope->scanDirectories), 'scan folder', 'scan folders'),
            count($scope->skipTitleIds),
        ), LogChannel::SCAN_ENRICH_LANE);

        $this->runWatch?->begin();
        try {
            $counts = match (true) {
                $scope->isWaveTwo() => $this->runWaveTwoLane($scope, $writer, $abort, $deferredMerge, $waveTwo),
                $scope->lane->isMetadataProvider() => $this->metadataProviderLane->run($scope, $writer, $abort, new LaneInbox($scope->inboxFile), $deferredMerge, $changedRows, $pass),
                $scope->lane->isMediaManager() => $this->runMediaManagerLane($scope, $writer, $abort, $deferredMerge, $changedRows, $fullSyncs),
                default => $this->runMediaServerLane($scope, $writer, $abort, $deferredMerge, $changedRows, $serverReads),
            };
        } catch (Throwable $throwable) {
            // Reported rather than rethrown, because the parent reads this summary and
            // degrades the scan rather than failing it.
            $this->logger->error(LogText::name($scope->lane->label()) . ' lane failed: ' . $throwable->getMessage(), LogChannel::SCAN_ENRICH_LANE);
            $writer->summary([], false, $throwable->getMessage(), $deferredMerge->titleIds(), $changedRows, notRead: $this->runWatch?->toArray() ?? []);
            return 1;
        } finally {
            $notRead = $this->runWatch?->toArray() ?? [];
            $this->runWatch?->end();
        }

        if ($counts === null) {
            // The lane saved its state and wrote that it ends to wait, so a later pass writes the summary.
            return 0;
        }

        $writer->summary(
            $counts,
            true,
            $abort->reason(),
            $deferredMerge->titleIds(),
            $changedRows,
            $serverReads,
            $waveTwo,
            $notRead,
            $fullSyncs,
        );

        $this->logger->verbose(LogText::name($scope->lane->label()) . ' lane finished.', LogChannel::SCAN_ENRICH_LANE);
        return 0;
    }

    /**
     * One media manager, in whichever shape the scope names, the twin of that manager's
     * bracket on the sequential path.
     *
     *  - The quick shape is the twin of `ScanEnrichmentRunner::runQuickServarrPhase()`'s
     *    ledger pass, over the changed titles minus the deferred set.
     *  - The force shape is the twin of `runForceServarrPhase()`, over the scan's
     *    directories resolved to their title folders, with the deferred albums withheld from
     *    the Lidarr walk by `skipTitleIds`.
     *
     * Neither shape runs the owed read pass. It is unscoped by kind and would drag deferred
     * album titles, and so Lidarr, into wave 1. The parent runs it in wave 2, where the
     * mediainfo output it depends on exists.
     *
     * `$fullSyncs` gets the connections the pass read in full but for the deferred albums, and none
     * when the lane was told to stop.
     *
     * @param list<int> $fullSyncs
     * @return array<string, int>
     */
    private function runMediaManagerLane(
        LaneScope          $scope,
        LaneProgressWriter $writer,
        LaneAbortWatch     $abort,
        DeferredMerge      $deferredMerge,
        ChangedRows        $changedRows,
        array              &$fullSyncs,
    ): array {
        $laneScope = $scope->force ? $this->titlePathsOf($scope->scanDirectories) : $scope->titlePaths;
        if ($laneScope === []) {
            // An empty quick scope means the scan changed nothing, and does nothing. An
            // empty force scope means no directories were configured, which the service reads
            // as the whole library, and a scan with no scope never wants that.
            $writer->endPhase('nothing changed');
            return ['titles' => 0];
        }

        $type = $scope->lane->phase()->mediaManagerType() ?? '';
        $sync = $this->mediaManagerScanSyncs->forType($type);
        if ($sync === null) {
            $writer->endPhase('no sync serves this type');
            return ['titles' => 0];
        }
        $stats = $scope->force
            ? $sync->syncForceForScan(
                $type,
                $scope->fence()->select($laneScope),
                $scope->preferBulkPathLookup,
                $abort,
                $scope->skipTitleIds,
                $deferredMerge,
            )
            : $sync->syncChangedTitlesForScan($type, $scope->fence()->select($laneScope), $abort, $deferredMerge);
        $changedRows->absorb($stats->changedRows());
        $stopped = $abort->aborted();
        $fullSyncs = $stopped ? [] : $stats->fullSyncs();
        $writer->endPhase($stopped ? 'stopped' : '');

        return [
            'updated' => $stats->getUpdated(),
            'unchanged' => $stats->getUnchanged(),
            'skipped' => $stats->getSkipped(),
            'failed' => $stats->getFailed(),
            ...$stats->unlisted()->toCounts(),
        ];
    }

    /**
     * Each directory's title folder, or the directory itself when it sits at or above title
     * depth. A media manager selects titles whose folder lies under the given prefix, so a
     * season folder passed as it is selects nothing.
     *
     * @param list<string> $directories
     * @return list<string>
     */
    private function titlePathsOf(array $directories): array
    {
        $titlePaths = [];
        foreach ($directories as $directory) {
            $titlePath = $this->titlePathResolver->getTitlePath($directory);
            $titlePaths[$titlePath !== '' ? $titlePath : $directory] = true;
        }

        return array_keys($titlePaths);
    }

    /**
     * One media server over the lane's scope, the twin of its `runNamedMediaServerPhase()`
     * call on the sequential path, including the isolation that makes its outage a warning
     * rather than a failed scan.
     *
     * The flags are the sequential path's, picked by shape:
     *
     *  - The quick shape passes `sweep: false`, `respectWatermark: true` and
     *    `fullWalk: false`, scoped to the changed titles minus the deferred set.
     *  - The force shape passes `sweep: true`, `respectWatermark: false` and `fullWalk` per
     *    the deep tier, scoped to the scan's directories.
     *
     * `skipMusicSections` withholds music sections in either shape. It filters at the section
     * level and cannot become title-level, because a completed walk advances the section's
     * watermark and a stale attach that survived a crash before wave 2 would never be
     * revisited. See {@see MusicSectionMode}.
     *
     * A lane reads no change feed and no owed read. The parent reads each server's change feed
     * as the lanes start, and its titles ride the parent's wave 2 pass with the owed reads,
     * because the parent holds the cursor it saves once that pass read them. See
     * docs/LIBRARY_SCAN_CONTRACT.md "A scan reads what each media server says changed before it
     * reads the server".
     *
     * What the pass read of each connection goes into `$serverReads`, which the summary carries to
     * the parent's settle. A pass that threw leaves it empty, and the lane's outcome then says it
     * did not complete.
     *
     * @return array<string, int>
     */
    private function runMediaServerLane(LaneScope $scope, LaneProgressWriter $writer, LaneAbortWatch $abort, DeferredMerge $deferredMerge, ChangedRows $changedRows, LaneServerReads &$serverReads): array
    {
        $counts = ['titles' => 0, 'files' => 0];
        $laneScope = $scope->force ? $scope->scanDirectories : $scope->titlePaths;
        if ($laneScope === []) {
            $writer->endPhase('nothing changed');
            return $counts;
        }

        $phase = $scope->lane->phase();
        $service = MediaServerService::tryFrom($phase->mediaServerType() ?? '');
        if ($service === null) {
            $writer->endPhase('no sync serves this type');
            return $counts;
        }

        try {
            $statsByConnection = $this->mediaServerSync->syncForScan($service, $scope->fence()->select($laneScope), new MediaServerSyncRequest(
                sweep           : $scope->force,
                respectWatermark: !$scope->force,
                fullWalk        : $scope->fullWalk,
                checkFiles      : false,
                musicSections   : $scope->skipMusicSections ? MusicSectionMode::Exclude : MusicSectionMode::Include,
                progress        : $abort,
                deferredMerge   : $deferredMerge,
                // The sequential pass's rule, which runMediaServerPhase() in ScanEnrichmentRunner states.
                sweepsAfterCountCheck: !$scope->force,
            ), MediaServerOwedReadBatch::empty(), MediaServerScanFill::everyLibraryFilled());
            $serverReads = LaneServerReads::fromStats($statsByConnection);

            foreach ($statsByConnection as $connectionId => $stats) {
                $counts['titles'] += $stats->getTitles();
                $counts['files'] += $stats->getFiles();
                // Only a lane that left a page unread says so, so the counts of a clean lane stay as they were.
                if ($stats->getPagesFailed() > 0) {
                    $counts['pagesFailed'] = ($counts['pagesFailed'] ?? 0) + $stats->getPagesFailed();
                }
                $changedRows->absorb($stats->changedRows());
                $this->logger->verbose(sprintf(
                    '%s scoped pass (%s): titles=%s files=%d fresh=%d',
                    LogText::name($phase->label()),
                    $connectionId,
                    CountFormatter::format($stats->getTitles()),
                    $stats->getFiles(),
                    $stats->getSectionsFresh(),
                ), LogChannel::SCAN_ENRICH_LANE);
            }
        } catch (Throwable $throwable) {
            $this->logger->warning(
                LogText::name($phase->label()) . ' failed (the scan continues): ' . $throwable->getMessage(),
                LogChannel::SCAN_ENRICH_LANE,
            );
        }

        $writer->endPhase($abort->aborted() ? 'stopped' : '');

        return $counts;
    }

    /**
     * A wave 2 lane: the passes the scanning process gave it, in order, each the twin of the pass
     * that process makes itself for a source it keeps. A media manager's lane makes its scoped
     * sync, and the scanning process makes the owed read pass after the lanes join, because that
     * pass is unscoped by the ledger. A media server's lane makes its music pass and its growth
     * pass. See docs/LIBRARY_SCAN_CONTRACT.md "Wave 2 reads its sources side by side".
     *
     * Each pass tells the parent its name first, so the lane's row counts it on its own, and its
     * stats go back in the summary, from which the scanning process keeps its books. A lane that
     * stops early sends the passes it made, and the scanning process takes each pass it did not
     * make as one that failed.
     *
     * @param list<WaveTwoPassResult> $results
     * @return array<string, int>
     */
    private function runWaveTwoLane(LaneScope $scope, LaneProgressWriter $writer, LaneAbortWatch $abort, DeferredMerge $deferredMerge, array &$results): array
    {
        $counts = ['titles' => 0, 'files' => 0];
        foreach ($scope->waveTwoPasses as $pass) {
            if ($abort->aborted()) {
                break;
            }
            $writer->beginPass($pass->name, $pass->passesLeft, $pass->walksHeldWork);
            $result = $pass->kind === WaveTwoPassKind::ManagerScoped
                ? $this->runWaveTwoManagerPass($scope, $pass, $abort, $deferredMerge)
                : $this->runWaveTwoServerPass($scope, $pass, $abort, $deferredMerge);
            $results[] = $result;
            if ($result->managerStats !== null) {
                $counts['titles'] += $result->managerStats->getUpdated() + $result->managerStats->getUnchanged();
            }
            foreach ($result->serverStats ?? [] as $stats) {
                $counts['titles'] += $stats->getTitles();
                $counts['files'] += $stats->getFiles();
            }
        }
        // A media manager's row stays open for the owed read pass the scanning process makes next.
        if (!$scope->lane->isMediaManager()) {
            $writer->endPhase($abort->aborted() ? 'stopped' : '');
        }

        return $counts;
    }

    /** A media manager's scoped wave 2 sync, the twin of `ScanEnrichmentRunner::runWaveTwoMediaManager()`'s. */
    private function runWaveTwoManagerPass(LaneScope $scope, WaveTwoPass $pass, LaneAbortWatch $abort, DeferredMerge $deferredMerge): WaveTwoPassResult
    {
        $type = $scope->lane->phase()->mediaManagerType() ?? '';
        $sync = $this->mediaManagerScanSyncs->forType($type);
        if ($sync === null) {
            return new WaveTwoPassResult($pass->kind, managerStats: new MediaManagerSyncStats());
        }
        $paths = $scope->fence()->select($pass->scopePaths);
        $stats = $pass->force
            ? $sync->syncForceForScan($type, $paths, $pass->preferBulkPathLookup, $abort, deferredMerge: $deferredMerge, heldBack: $pass->heldBack)
            : $sync->syncChangedTitlesForScan($type, $paths, $abort, $deferredMerge);

        return new WaveTwoPassResult($pass->kind, managerStats: $stats);
    }

    /**
     * A media server's wave 2 pass, the twin of `ScanEnrichmentRunner::runMediaServerPhase()`,
     * including the isolation that makes its outage a warning rather than a failed scan.
     */
    private function runWaveTwoServerPass(LaneScope $scope, WaveTwoPass $pass, LaneAbortWatch $abort, DeferredMerge $deferredMerge): WaveTwoPassResult
    {
        $phase = $scope->lane->phase();
        $service = MediaServerService::tryFrom($phase->mediaServerType() ?? '');
        $scopePaths = array_values(array_filter(array_map('trim', $pass->scopePaths), static fn(string $path): bool => $path !== ''));
        if ($service === null || ($scopePaths === [] && $pass->pendingTitlePaths === [] && $pass->feedTitles === [])) {
            return new WaveTwoPassResult($pass->kind, serverStats: []);
        }

        try {
            $statsByConnection = $this->mediaServerSync->syncForScanReading($service, $scope->fence()->select($scopePaths), new MediaServerSyncRequest(
                sweep            : $pass->force,
                respectWatermark : $pass->respectWatermark,
                fullWalk         : $pass->fullWalk,
                checkFiles       : false,
                musicSections    : $pass->musicSections,
                progress         : $abort,
                deferredMerge    : $deferredMerge,
                feedTitles       : $pass->feedTitles,
                walkCovers       : $pass->walkCovers,
                // The rule runMediaServerPhase() in ScanEnrichmentRunner states.
                sweepsAfterCountCheck: !$pass->force,
            ), $pass->pendingTitlePaths);
        } catch (Throwable $throwable) {
            $this->logger->warning(
                LogText::name($phase->label()) . ' failed (the scan continues): ' . $throwable->getMessage(),
                LogChannel::SCAN_ENRICH_LANE,
            );

            return new WaveTwoPassResult($pass->kind);
        }
        foreach ($statsByConnection as $connectionId => $stats) {
            $this->logger->verbose(sprintf(
                '%s wave 2 %s pass (%s): titles=%s files=%d fresh=%d swept=%d',
                LogText::name($phase->label()),
                $pass->kind->value,
                $connectionId,
                CountFormatter::format($stats->getTitles()),
                $stats->getFiles(),
                $stats->getSectionsFresh(),
                $stats->getSwept(),
            ), LogChannel::SCAN_ENRICH_LANE);
        }

        return new WaveTwoPassResult($pass->kind, serverStats: $statsByConnection);
    }
}

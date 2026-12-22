<?php

declare(strict_types=1);

namespace App\Library\Scanner\Parallel;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Files\PhpErrorMessage;
use App\Core\Files\TempDirectoryNames;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Progress\ProgressCount;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Scanner\Progress\MediaServerStep;
use App\Library\Scanner\ScanFence;
use App\Library\Scanner\ScanProgressReporter;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanPhase;
use App\MetadataProvider\Models\MetadataProviderPassKind;

/**
 * Decides whether a scan's enrichment runs in parallel and in what shape, and owns the
 * machinery when it does. See docs/LIBRARY_SCAN_CONTRACT.md "Running phases in parallel".
 *
 * The question is whether at least two independent workstreams are each big enough to be
 * worth a process. The candidates are the parent's mediainfo phase and one lane per media
 * manager, media server, and metadata provider type, which share no API hosts, so any two can
 * run at once. A metadata provider's lane reads what the others write, title by title, as
 * {@see MetadataProviderLaneRunner} says.
 *
 * It is not the question of whether the mediainfo phase is big enough to hide the satellites
 * behind. On a Scan & Update the mediainfo gap-fill is often a handful of files while
 * Servarr-force and three media-server force passes run for the better part of an hour, so
 * keying the decision on mediainfo let one tiny workstream veto overlapping the four large
 * ones and excluded the everyday scan from parallelism.
 *
 * No shape is refused by category, and a force pass lanes like anything else. What refuses a
 * plan is emptiness and size: the user's setting, fewer than two sizable workstreams, a scope
 * that partitions to nothing, and a spawn that failed. The sequential path in
 * {@see \App\Library\Scanner\ScanEnrichmentRunner} is the fallback for every one.
 *
 * Nothing here decides what work happens. The lanes run the same calls with the same scopes
 * and flags the sequential path would, and this class changes only which process they run in
 * and when.
 */
class ParallelEnrichmentCoordinator
{
    public function __construct(
        private readonly Config                  $config,
        private readonly MediaIdentityRepository $mediaIdentityRepository,
        private readonly LaneSupervisorFactory   $laneSupervisorFactory,
        private readonly LoggerInterface         $logger,
        private readonly ResultHandler           $resultHandler,
    ) {}

    /**
     * Decides, and partitions the scope when the answer is yes.
     *
     * @param list<string> $satelliteScope Title paths this scan will enrich (the ledger).
     * @param list<int> $pendingMediaInfoIds Files the mediainfo phase is about to process.
     * @param list<ScanPhase> $plannedPhases Enrichment phases the plan actually contains.
     * @param list<string> $scanDirectories The scan's directory scope, which is a force
     *        lane's scope.
     * @param bool $preferBulkServarrLookup Parent-resolved setting for the force Servarr variant.
     */
    public function plan(
        ScanGates $gates,
        array     $satelliteScope,
        array     $pendingMediaInfoIds,
        array     $plannedPhases,
        array     $scanDirectories = [],
        bool      $preferBulkServarrLookup = false,
    ): ParallelEnrichmentPlan {
        if (!$this->config->settingBool('scan.parallel_enrichment')) {
            return ParallelEnrichmentPlan::sequential('disabled by setting', $satelliteScope);
        }

        // The lane shapes.
        $servarrForce = $gates->forcePopulateServarr;
        $mediaServerForce = $gates->hasAnyForceMediaServer();

        // One lane per provider the plan runs, so the slowest provider rather than the sum of
        // a lane's providers is the enrichment's wall time. A metadata provider runs as a lane
        // when the gates give its type a pass.
        $lanes = [];
        $providerPasses = [];
        foreach ($plannedPhases as $plannedPhase) {
            $lane = EnrichmentLane::forPhase($plannedPhase);
            $providerType = $plannedPhase->metadataProviderType();
            if ($lane === null) {
                continue;
            }
            if ($providerType !== null) {
                $pass = $gates->metadataProviderPass($providerType);
                if ($pass === null || !$pass->runsAsLane()) {
                    continue;
                }
                $providerPasses[$providerType] = $pass->value;
            }
            $lanes[] = $lane;
        }
        if ($lanes === []) {
            return ParallelEnrichmentPlan::sequential('no satellite phase in the plan', $satelliteScope);
        }

        // The deferred set.
        $deferred = $this->deferredMusic($gates, $satelliteScope, $pendingMediaInfoIds);
        if ($deferred === null) {
            return ParallelEnrichmentPlan::sequential('could not partition the scope', $satelliteScope);
        }

        $deferredPathSet = array_fill_keys($deferred['paths'], true);
        $laneTitlePaths = array_values(array_filter(
            $satelliteScope,
            static fn(string $path): bool => !isset($deferredPathSet[$path]),
        ));

        // The workstream sizing.
        // A force lane's scope is the configured library, so it is never small. A quick
        // lane's is the ledger minus what was deferred, and has to clear a floor.
        $mediaInfoPlanned = in_array(ScanPhase::mediaInfo(), $plannedPhases, true)
            && ($gates->shouldPopulateMediaInfo() || $gates->forcePopulateMediaInfo);
        $mediaInfoBig = $mediaInfoPlanned
            && (
                $gates->forcePopulateMediaInfo
                || count($pendingMediaInfoIds) >= SettingsRegistry::SCAN_PARALLEL_MIN_MEDIAINFO_FILES
            );

        $satelliteScopeSize = count($laneTitlePaths);
        $quickLaneBig = $satelliteScopeSize >= SettingsRegistry::SCAN_PARALLEL_MIN_QUICK_TITLES;
        $forceScopeIsUsable = $scanDirectories !== [];

        $sizable = $mediaInfoBig ? 1 : 0;
        $laneSizes = [];
        foreach ($lanes as $lane) {
            $isForce = $lane->isMediaManager() ? $servarrForce : $mediaServerForce;
            $big = $isForce ? $forceScopeIsUsable : $quickLaneBig;
            $providerPass = $providerPasses[$lane->phase()->metadataProviderType() ?? ''] ?? null;
            if ($providerPass !== null) {
                // A pass wider than the changed titles covers the scan's directories.
                $big = $providerPass !== MetadataProviderPassKind::Changed->value || $quickLaneBig;
            }
            $laneSizes[] = $lane->value . '=' . ($big ? 'big' : 'small');
            if ($big) {
                $sizable++;
            }
        }

        // Two is the threshold, because one workstream running alone is what the sequential
        // path does, without paying for a spawn.
        if ($sizable < 2) {
            return ParallelEnrichmentPlan::sequential(
                sprintf(
                    // This line lands in the job log as the answer to why a scan did not
                    // parallelize, so it spells the two cases in words and keeps the
                    // measurements that let a reader check the verdict.
                    '%s (mediainfo=%s, scope=%s, %s)',
                    $sizable === 0
                        ? 'no workstream was big enough to be worth a second process'
                        : 'only one workstream was big enough to be worth a second process',
                    CountFormatter::withNoun(count($pendingMediaInfoIds), 'file', 'files'),
                    CountFormatter::withNoun($satelliteScopeSize, 'title', 'titles'),
                    // Never empty, because the no-lane case returned above.
                    implode(' ', $laneSizes),
                ),
                $satelliteScope,
            );
        }

        return ParallelEnrichmentPlan::parallel(
            $laneTitlePaths,
            $deferred['paths'],
            $deferred['ids'],
            $lanes,
            $servarrForce,
            $mediaServerForce,
            $gates->fullMediaServerWalk,
            $preferBulkServarrLookup,
            $providerPasses,
            $gates->recheck,
        );
    }

    /**
     * The albums this scan must not conclude anything about until its mediainfo phase has
     * finished. See docs/LIBRARY_SCAN_CONTRACT.md "Fetching less is only allowed".
     *
     * Two cases apply:
     *
     *  1. A force-mediainfo pass re-reads every live file in scope, so every album is
     *     pending.
     *  2. Otherwise the albums owning at least one file in this scan's pending queue.
     *
     * @param list<string> $satelliteScope
     * @param list<int> $pendingMediaInfoIds
     * @return array{ids: list<int>, paths: list<string>}|null Null on a query failure.
     */
    private function deferredMusic(ScanGates $gates, array $satelliteScope, array $pendingMediaInfoIds): ?array
    {
        if ($gates->forcePopulateMediaInfo) {
            return $this->allMusicIn($satelliteScope);
        }

        if ($pendingMediaInfoIds === []) {
            return ['ids' => [], 'paths' => []];
        }

        $result = $this->mediaIdentityRepository->findMusicTitlesForFileIds($pendingMediaInfoIds);
        if ($result->isFailure()) {
            $result->log($this->resultHandler, __METHOD__);
            return null;
        }

        return $result->getValue();
    }

    /**
     * Every album-kind title in the ledger, the wholesale hold, kept as the worst case of the
     * deferred-set rule rather than as a separate policy.
     *
     * @param list<string> $satelliteScope
     * @return array{ids: list<int>, paths: list<string>}|null
     */
    private function allMusicIn(array $satelliteScope): ?array
    {
        if ($satelliteScope === []) {
            return ['ids' => [], 'paths' => []];
        }

        $identityResult = $this->mediaIdentityRepository->findTitleIdentitiesByPaths($satelliteScope);
        if ($identityResult->isFailure()) {
            $identityResult->log($this->resultHandler, __METHOD__);
            return null;
        }

        $ids = [];
        $paths = [];
        foreach ($satelliteScope as $path) {
            // A path with no title row yet is not music. It is a title the reconcile just
            // created, and treating an unknown as music would send it to wave 2 and cost an
            // extra pass.
            $identity = $identityResult->getValue()[$path] ?? null;
            if ($identity === null || $identity['music'] !== true) {
                continue;
            }
            $paths[] = $path;
            $ids[] = $identity['id'];
        }

        return ['ids' => $ids, 'paths' => $paths];
    }

    /**
     * Builds one scope per lane and starts the children.
     *
     * @param list<string> $scanDirectories
     * @param bool $coversEveryLibrary Whether the scan covers every library, which a metadata provider lane's scope reads.
     * @param array<string, list<string>> $titlePathsByLane A quick lane's own titles, keyed by lane value, which the plan's when a lane has none.
     * @param int $scanFiles How many files the scan walked, which the memory Automatic keeps for the scanning process grows with.
     * @param ScanFence|null $fence The scan's fence, which each lane hands on with its work. Null holds every library.
     * @return LaneSupervisor|null Null when nothing was started; the caller then runs sequentially.
     */
    public function start(
        ParallelEnrichmentPlan $plan,
        array                  $scanDirectories,
        int                    $cancelJobId,
        bool                   $coversEveryLibrary = false,
        array                  $titlePathsByLane = [],
        int                    $scanFiles = 0,
        ?ScanFence             $fence = null,
    ): ?LaneSupervisor {
        $temporaryDirectory = rtrim($this->config->getTempDir(), '/\\') . '/' . TempDirectoryNames::LANES_PREFIX . (int) getmypid() . '.' . uniqid('', true);
        if (!@mkdir($temporaryDirectory, 0777, true) && !is_dir($temporaryDirectory)) {
            $this->logger->warning('Could not create the lane temp folder. Enriching sequentially. ' . LogText::path($temporaryDirectory) . ': ' . PhpErrorMessage::last('the system gave no reason'), LogChannel::PARALLEL_ENRICHMENT);
            return null;
        }

        $scopes = [];
        foreach ($plan->lanes as $lane) {
            $isForce = match (true) {
                $lane->isMediaManager() => $plan->servarrForce,
                $lane->isMetadataProvider() => false,
                default => $plan->mediaServerForce,
            };

            $scopes[] = new LaneScope(
                $lane,
                $titlePathsByLane[$lane->value] ?? $plan->laneTitlePaths,
                $scanDirectories,
                $cancelJobId,
                getmypid() === false ? 0 : (int) getmypid(),
                $temporaryDirectory . '/lane_' . $lane->value . '_progress.ndjson',
                $isForce,
                // fullWalk is a media-server modifier; a media-manager lane has no use for it.
                $lane->phase()->mediaServerType() !== null && $plan->fullMediaServerWalk,
                $plan->preferBulkServarrLookup,
                // The skip set applies only to the force lane of the media manager that syncs
                // music albums. The deferred titles are albums, which only it syncs, and a quick
                // lane's scope already had the deferred paths removed.
                $lane->phase()->syncsMusicAlbums() ? $plan->deferredMusicTitleIds : [],
                // A media-server section is held back whenever any album is deferred,
                // because the filter's granularity is the section rather than the title.
                $lane->phase()->mediaServerType() !== null && $plan->hasDeferredMusic(),
                $plan->providerPasses[$lane->phase()->metadataProviderType() ?? ''] ?? '',
                $coversEveryLibrary,
                $lane->isMetadataProvider() ? $temporaryDirectory . '/lane_' . $lane->value . '_inbox.ndjson' : '',
                // The run's folder name is unique to this scan, so it keys the lane's saved state.
                $lane->isMetadataProvider() ? basename($temporaryDirectory) : '',
                $fence,
                recheck: $lane->isMetadataProvider() && $plan->recheck,
            );
        }

        // One supervisor per scan rather than a container singleton, because it holds live
        // process handles and per-child read offsets while this class outlives every request
        // under FrankenPHP worker mode.
        $supervisor = $this->laneSupervisorFactory->create();
        // Read now rather than when the scan began, because Automatic sizes the limit by the
        // memory available, and the walk and the reconcile before this point have taken
        // their share. The provider lanes start whatever the limit is, so Automatic plans
        // their memory before it counts the others, and the scanning process grows with the
        // number of files the scan walked.
        [$atOnce, $limitReason] = $this->config->scanLanesAtOnce(
            count(array_filter(
                $plan->lanes,
                static fn(EnrichmentLane $lane): bool => $lane->isMetadataProvider(),
            )),
            $scanFiles,
        );
        $spawnResult = $supervisor->spawn($scopes, $temporaryDirectory, $atOnce, $limitReason);
        if ($spawnResult->isFailure()) {
            // A failed spawn does not fail the scan. Whatever started is terminated and the
            // caller does the work in-process.
            $spawnResult->log($this->resultHandler, __METHOD__);
            $supervisor->shutdown();
            return null;
        }

        $this->logger->verbose(sprintf(
            '%s running alongside media info, %d at once (%s; media managers %s, media servers %s): %s in scope, %s held for wave 2. The limit is %s.',
            CountFormatter::withNoun($spawnResult->getValue(), 'lane', 'lanes'),
            min($atOnce, $spawnResult->getValue()),
            implode(', ', array_map(static fn(EnrichmentLane $lane): string => $lane->label(), $plan->lanes)),
            $plan->servarrForce ? 'force' : 'quick',
            $plan->mediaServerForce ? 'force' : 'quick',
            CountFormatter::withNoun(count($plan->laneTitlePaths), 'title folder', 'title folders'),
            CountFormatter::withNoun(count($plan->deferredMusicTitlePaths), 'album', 'albums'),
            $limitReason,
        ), LogChannel::PARALLEL_ENRICHMENT);

        return $supervisor;
    }

    /**
     * Starts wave 2's lanes, one per source the scanning process gave passes, each making its
     * passes in order. See docs/LIBRARY_SCAN_CONTRACT.md "Wave 2 reads its sources side by side".
     *
     * Automatic plans their memory as it plans wave 1's lanes, read now, beside the metadata
     * provider lanes that still run, so a small machine runs fewer at once and the rest wait their
     * turn in the same scan.
     *
     * @param array<string, list<WaveTwoPass>> $passesByLane Each lane's passes, keyed by lane value.
     * @param int $providerLanes The metadata provider lanes still running, which Automatic plans first.
     * @param int $scanFiles How many files the scan holds, which the scanning process's memory grows with.
     * @param ScanFence|null $fence The scan's fence, which each lane hands on with its work.
     * @return array{LaneSupervisor, int}|null The lanes and how many run at once, or null when none started.
     */
    public function startWaveTwo(
        array      $passesByLane,
        int        $cancelJobId,
        int        $providerLanes,
        int        $scanFiles,
        ?ScanFence $fence,
    ): ?array {
        $temporaryDirectory = rtrim($this->config->getTempDir(), '/\\') . '/' . TempDirectoryNames::LANES_PREFIX . (int) getmypid() . '.' . uniqid('', true);
        if (!@mkdir($temporaryDirectory, 0777, true) && !is_dir($temporaryDirectory)) {
            $this->logger->warning('Could not create the wave 2 lane temp folder, so wave 2 reads its sources one after another. ' . LogText::path($temporaryDirectory) . ': ' . PhpErrorMessage::last('the system gave no reason'), LogChannel::PARALLEL_ENRICHMENT);
            return null;
        }

        $scopes = [];
        foreach ($passesByLane as $laneValue => $passes) {
            $lane = EnrichmentLane::tryFrom((string) $laneValue);
            if ($lane === null || $passes === []) {
                continue;
            }
            $scopes[] = new LaneScope(
                $lane,
                [],
                [],
                $cancelJobId,
                getmypid() === false ? 0 : (int) getmypid(),
                $temporaryDirectory . '/wave2_' . $lane->value . '_progress.ndjson',
                fence: $fence,
                waveTwoPasses: $passes,
            );
        }
        if ($scopes === []) {
            @rmdir($temporaryDirectory);
            return null;
        }

        $supervisor = $this->laneSupervisorFactory->create();
        [$atOnce, $limitReason] = $this->config->scanLanesAtOnce($providerLanes, $scanFiles);
        $spawnResult = $supervisor->spawn($scopes, $temporaryDirectory, $atOnce, $limitReason);
        if ($spawnResult->isFailure()) {
            $spawnResult->log($this->resultHandler, __METHOD__);
            $supervisor->shutdown();
            return null;
        }

        $this->logger->verbose(sprintf(
            '%s, %d at once: %s. The limit is %s.',
            self::waveTwoLine($spawnResult->getValue()),
            min($atOnce, $spawnResult->getValue()),
            implode(', ', array_map(static fn(LaneScope $scope): string => $scope->lane->label(), $scopes)),
            $limitReason,
        ), LogChannel::PARALLEL_ENRICHMENT);

        return [$supervisor, max(1, min($atOnce, $spawnResult->getValue()))];
    }

    /**
     * Forwards a lane's progress event into the parent's concurrent group. The parent is the
     * only process that writes `jobs.percent`, so every child event lands here. A `read` event
     * carries the titles and files a media server lane read, from its summary, as `$done` and
     * `$total`.
     */
    public function forwardEvent(
        ScanProgressReporter $progress,
        ScanPhase            $phase,
        string               $type,
        int                  $done,
        int                  $total,
        string               $note,
        float                $unitFraction = 0.0,
        ?ProgressCount       $count = null,
    ): void {
        match ($type) {
            'advance' => $progress->advanceLaneFromChild($phase, $done, $total, $note),
            // A wave 2 lane's next pass: its name, the passes left, and whether it walks held work.
            'pass' => $progress->openLanePass($phase, $note, $done, $total === 1),
            'note' => $progress->noteLane($phase, $note, $unitFraction, $count),
            'end' => $progress->endLane($phase, $note),
            // What a media server lane read, from its summary, so its finished row says so at once.
            'read' => MediaServerStep::in($progress, $phase)?->recordRead($done, $total),
            default => null,
        };
    }

    /** The opening of the line of the sources wave 2 reads in lanes of their own. */
    private static function waveTwoLine(int $sources): string
    {
        return 'Wave 2 reads ' . CountFormatter::withNoun($sources, 'source', 'sources') . ' in ' . CountFormatter::noun($sources, 'a lane of its own', 'lanes of their own');
    }
}

<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\Cli\RunOptions;
use App\Connections\Registry\ConnectionRunWatch;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Progress\StageSnapshot;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Artwork\RefreshedTitlePictures;
use App\Library\Identity\AddedTitleRepository;
use App\Library\Libraries\LibraryRepository;
use App\Library\OwedRefreshes\OwedRefreshSettler;
use App\Library\Scanner\LibraryScanner;
use App\Library\Scanner\RowUpdatePublisherFactory;
use App\Library\Scanner\ScanMediaInfoSwitch;
use App\Library\Scanner\ScanProgressReporter;
use App\Library\Scanner\ScanProgressReporterFactory;
use App\Library\Statistics\LibraryStatisticsCache;
use App\Library\Statistics\LibraryStatisticsCalculator;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanPlan;
use App\Library\ValueObjects\ScanStart;
use App\MediaProcessing\Subtitles\Checks\NewSubtitlesNotifier;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSource;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\MediaServer\ProviderSetup\ProviderTextRefresh;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskRunSummary;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\Support\TaskScanProgressListenerFactory;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\FirstScanHold;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Triggers\Trigger;
use Override;

#[ReadsConnections(through: [ConnectionRunWatch::class], one: self::NOT_READ_ONE, many: self::NOT_READ_MANY)]
class LibraryScanSystemTask implements ExecutableTask
{
    /**
     * What a scan does about a connection it could not read. A connection can stop answering in one
     * lane after it answered another lane and the scan's earlier steps, so the words say what happens
     * to what it did not give, which the scan leaves owed for the next scan of those titles, as
     * docs/LIBRARY_SCAN_CONTRACT.md says, rather than that nothing was read from it.
     */
    private const string NOT_READ_ONE = 'a later scan of the same folders reads what this scan could not read from it';

    /** {@see NOT_READ_ONE} for several connections. */
    private const string NOT_READ_MANY = 'a later scan of the same folders reads what this scan could not read from them';

    /**
     * What a run that does more than a plain scan does about a connection it could not read, such
     * as Get Latest from Jellyfin or Scan & Update. A later plain scan refreshes nothing, so what
     * the run could not refresh or fetch stays as it was rather than waiting for that scan.
     */
    private const string NOT_REFRESHED_ONE = 'what this run could not read from it stays as it was';

    /** {@see NOT_REFRESHED_ONE} for several connections. */
    private const string NOT_REFRESHED_MANY = 'what this run could not read from them stays as it was';

    public function __construct(
        private readonly LibraryRepository               $libraryRepository,
        private readonly LibraryScanner                  $libraryScanner,
        private readonly RowUpdatePublisherFactory       $rowUpdatePublisherFactory,
        private readonly RunOptions                      $runOptions,
        private readonly LoggerInterface                 $logger,
        private readonly ResultHandler                   $resultHandler,
        private readonly TaskScanProgressListenerFactory $taskScanProgressListenerFactory,
        private readonly LibraryStatisticsCache          $libraryStatisticsCache,
        private readonly LibraryStatisticsCalculator     $libraryStatisticsCalculator,
        private readonly UpdateLibraryStatisticsTaskLauncher        $updateLibraryStatisticsTaskLauncher,
        private readonly VersionedCache                  $cache,
        private readonly ScanProgressReporterFactory     $scanProgressReporterFactory,
        private readonly LibraryChangeBroadcaster        $libraryChangeBroadcaster,
        private readonly OwedRefreshSettler              $owedRefreshSettler,
        private readonly TaskRegistry                    $taskRegistry,
        private readonly ScanNotifier                    $scanNotifier,
        private readonly AddedTitleRepository            $addedTitles,
        private readonly RefreshedTitlePictures          $refreshedPictures,
        private readonly NewSubtitlesNotifier            $newSubtitles,
        private readonly ScanMediaInfoSwitch             $mediaInfoSwitch,
        private readonly ProviderTextRefresh             $providerTextRefresh,
        /**
         * The scan's run watch, which every step of the scan, and each lane through its summary,
         * tells about a connection it could not read or left out, so the closing line names each
         * once. Optional for the tests, and the container names it.
         */
        private readonly ?ConnectionRunWatch             $runWatch = null,
        /** Queues the scan after the write of the files this scan left, which the container names. */
        private readonly ?StillWrittenScanLauncher       $stillWrittenScans = null,
    ) {}

    /** @return Result<null> */
    #[Override]
    public function validate(TaskExecutionContext $context): Result
    {
        $config = $context->getConfig();
        $runAll = (bool) ($config['run_all'] ?? false);

        /** @var array<int, string> $targetPaths */
        $targetPaths = is_array($config['target_paths'] ?? null) ? $config['target_paths'] : [];
        $hasTargetPaths = !empty($targetPaths)
            && array_values(array_filter(array_map(static fn(string $p): string => trim($p), $targetPaths), static fn(string $p): bool => $p !== '')) !== [];
        $libraryIds = $this->normalizeLibraryIds($config['library_ids'] ?? []);

        if (!$runAll && !$hasTargetPaths && $libraryIds === []) {
            return Result::invalidArgumentFailure('This scan covers nothing. Add a path under Target Paths, or turn on Include All Libraries.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Input validated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<TaskRunSummary|null> */

    #[Override]
    public function execute(TaskExecutionContext $context, TaskProgressReporter $reporter): Result
    {
        $this->runWatch?->begin();
        try {
            $result = $this->scanAndSettle($context, $reporter);
            $plain = ScanGates::scan()->covers(ScanGates::fromString($this->presetOf($context->getConfig(), $context->getTaskKey())));
            $lead = $this->runWatch?->sentences($plain ? self::NOT_READ_ONE : self::NOT_REFRESHED_ONE, $plain ? self::NOT_READ_MANY : self::NOT_REFRESHED_MANY) ?? '';
        } finally {
            $this->runWatch?->end();
        }
        $summary = $result->isSuccess() ? $result->getValue() : null;
        if ($lead === '' || !$summary instanceof TaskRunSummary) {
            return $result;
        }
        // A connection the scan could not read, or left out because the connection monitor holds
        // it unavailable, leads the closing line once, by its name and with why, whichever step or
        // lane met it. What the scan filled in is unchanged.
        $led = $summary->withClosingLead($lead);

        return Result::successWithObject($led, $led->terminalMessage())->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Runs the scan and settles what it changed.
     *
     * @return Result<mixed>
     */
    private function scanAndSettle(TaskExecutionContext $context, TaskProgressReporter $reporter): Result
    {
        $config = $context->getConfig();
        $this->logger->debug('execute: jobId=' . $context->getJobId(), LogCategory::forClass(self::class));

        // Resolve the target paths, preferring the config target_paths, then the context
        // paths, then the configured library paths.
        $resolvedPaths = [];
        if (!empty($config['target_paths']) && is_array($config['target_paths'])) {
            /** @var array<int, string> $configTargetPaths */
            $configTargetPaths = $config['target_paths'];
            $resolvedPaths = array_values(array_filter(array_map(static fn(string $p): string => trim($p), $configTargetPaths), static fn(string $p): bool => $p !== ''));
        }
        if ($resolvedPaths === []) {
            $resolvedPaths = $context->getTargetPaths();
        }
        // Captured before the library-path fallback below fills $resolvedPaths in. What
        // matters is whether the caller narrowed this run to particular folders, not how
        // many paths it ends up walking. See bumpFieldPopulationHints().
        $narrowedToPaths = $resolvedPaths !== [];
        if ($resolvedPaths === [] && (((bool) ($config['run_all'] ?? false)) || !empty($config['library_ids']))) {
            $resolvedPaths = $this->resolveConfiguredLibraryPaths($config);
            if ($resolvedPaths === []) {
                // A scan of libraries that hold no folder walks nothing, and a completed scan
                // of nothing reads as libraries with no files.
                return Result::invalidArgumentFailure($this->nothingToScan($config), LogLevel::Notice)
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        $targetPath = count($resolvedPaths) === 1 ? $resolvedPaths[0] : '';

        // Gates come first. They decide which phases run, which is what the progress plan
        // is built from, so resolve them before announcing the scan.
        $gates = $this->resolveScanGates($config, $context->getTaskKey());
        $plan = $this->scanProgressReporterFactory->plan($gates);

        // The checklist the monitor renders. It is a closure rather than a value, because
        // it is invoked only when the reporter is about to write, never on a coalesced-away
        // tick, and it has to read the scan's live state at that moment. The scan's own
        // progress reporter does not exist until scan() below builds it.
        //
        // It is wired before the opening emit and falls back to the plan's own list until
        // the scan has one of its own. The opening emit is a milestone, so it always
        // flushes, which means the job has published its full checklist by the time it is
        // first shown as running. The dashboard's Monitor button, which is gated on the job
        // having a checklist, is live from that moment. Wiring this after the emit and
        // leaving the fallback out is what left the button dead for the whole of the
        // reconcile walk's file-list build: minutes of a running scan that had not yet
        // reported a single unit and so had never written a row for the gate to see.
        //
        // The fallback is one-way. `LibraryScanner` publishes its reporter for the duration
        // of `scan()` and nulls it in the same `finally`, so an empty live snapshot means
        // one of two opposite things: the scan has not started, or it has finished. Falling
        // back in both cases would have the run's terminal emit, the one that reports
        // 'completed', overwrite the finished checklist with a list saying phase one is
        // still running. Once a live snapshot has been seen, an empty one is reported as
        // null, meaning no news, which leaves the stored checklist alone.
        $scanner = $this->libraryScanner;
        $scanHasReported = false;
        $lastScanSnapshot = null;
        $reporter->setStageSnapshotProvider(static function () use ($scanner, $plan, &$scanHasReported, &$lastScanSnapshot): ?StageSnapshot {
            $live = $scanner->stageSnapshot();
            if (!$live->isEmpty()) {
                $scanHasReported = true;
                $lastScanSnapshot = $live;
                return $live;
            }

            return $scanHasReported ? null : ScanProgressReporter::pendingSnapshot($plan);
        });

        $reporter->emit('running', 1, $this->startMessage($plan), null, 'info', [
            'target_paths' => $resolvedPaths,
        ]);

        // A schedule's scan leaves out every library whose first scan has not started, and its
        // task log names each one and says why, so a person who reads the log knows what to press.
        $leftOut = TaskJob::leftOutLibrariesOf($config);
        if ($leftOut !== []) {
            $this->logger->notice(FirstScanHold::leftOutLine($leftOut), LogCategory::forClass(self::class));
        }

        // Set the scan directories and files on the run so LibraryScanner finds them. A scan
        // indexes every file type, so it states its filters explicitly rather than inheriting
        // whatever the engine baseline happens to be. Every target goes in as a directory, and
        // ScanScopeResolver makes one that is a file on disk a scope file once its folder has
        // answered, because asking a silent share here would hold this call in the kernel.
        $this->runOptions->setScriptDefaults([
            'directories'    => array_values($resolvedPaths),
            'files'          => [],
            'check_file_use' => false,
            'skip_processed' => false,
            'include_extensions'   => [],
        ]);

        // Wire the Mercure row-update publisher so an open Media Table receives per-file
        // events on the media-rows topic.
        $jobId = $context->getJobId();
        if ($jobId > 0) {
            $publisher = $this->rowUpdatePublisherFactory->create((string) $jobId);
            $this->libraryScanner->setRowUpdatePublisher($publisher);
        }

        // Progress is phase-aware. The scanner owns the percent, because it is the only
        // thing that knows which of the reconcile, mediainfo, Servarr and Plex phases this
        // scan runs and how far into each it is, and this listener lands it on the job. The
        // old inline callback only saw the reconcile walk, which is why every scan froze
        // once file discovery finished, and why a scan with no reconcile phase at all never
        // moved off its opening percent.
        $this->libraryScanner->setProgressListener(
            $this->taskScanProgressListenerFactory->create($reporter, $targetPath !== '' ? $targetPath : null),
        );

        $startTitleId = $this->scanNotifier->begin();
        $highestTitleBefore = $this->highestTitleId();
        // Bazarr 1.5 names only the video's folder when it calls its webhook, so the subtitle it
        // downloaded is found by this run, and New Subtitles lists it as Bazarr's.
        $this->libraryScanner->listNewSubtitlesAs($context->getTriggerSource() === Trigger::SOURCE_BAZARR ? NewSubtitleSource::Bazarr : NewSubtitleSource::Scan);
        try {
            $scanResult = $this->libraryScanner->scan(
                $gates,
                $context->startedByPerson() ? ScanStart::Person : ScanStart::Automatic,
                TaskJob::watchedFilesOf($config),
                TaskJob::feedItemIdsOf($config),
            );
        } catch (\Throwable $e) {
            $this->logger->error('Scan threw: ' . $e->getMessage(), LogCategory::forClass(self::class));
            $reporter->emit('failed', 0, FailedRunLine::of('The library scan', 'it stopped before it finished', 'the scan', Result::runtimeFailure($e->getMessage())), null, 'error');
            return Result::runtimeFailure($e->getMessage())->withCategory(LogCategory::forClass(self::class));
        } finally {
            $this->libraryScanner->listNewSubtitlesAs(NewSubtitleSource::Scan);
            // A Bazarr download the scan listed raises the toast a webhook that names the file
            // raises, once the scan ended, so its Review opens a row that is drawn.
            foreach ($this->libraryScanner->takeBazarrArrivals() as $row) {
                $this->newSubtitles->bazarrDownloaded($row);
            }
        }

        if ($narrowedToPaths && LibraryScanSummary::isNothingToOpen($scanResult)) {
            // The paths it was given are gone or unreachable, which is no fault of the run.
            // It closes completed with the sentence, and no failed-task alert is raised.
            $summary = LibraryScanSummary::nothingToOpen(ReaderMessage::of($scanResult));

            return Result::successWithObject($summary, ReaderMessage::of($scanResult))
                ->withCategory(LogCategory::forClass(self::class));
        }
        if ($scanResult->isFailure()) {
            $reporter->emit('failed', 0, FailedRunLine::of('The library scan', 'it stopped before it finished', 'the scan', $scanResult), null, 'error');
            // The scan's own level travels on, so a notice it chose, such as a scope with
            // nothing to open, stays one Events row rather than three.
            return Result::runtimeFailure(ReaderMessage::of($scanResult), $scanResult->getLogLevel())->withCause($scanResult)->withCategory(LogCategory::forClass(self::class));
        }

        $stats = $scanResult->getValue();
        \assert($stats instanceof \App\Library\Models\ScanStats);
        $scanMetrics = [
            ['label' => 'Scanned', 'value' => $stats->getTotalScanned()],
            ['label' => 'Added', 'value' => $stats->getNewFiles()],
            ['label' => 'Renamed', 'value' => $stats->getRenamed()],
            ['label' => 'Moved', 'value' => $stats->getMoved()],
            ['label' => 'Changed', 'value' => $stats->getChanged()],
            ['label' => 'Missing', 'value' => $stats->getMissing()],
        ];
        $finalStages = $lastScanSnapshot instanceof StageSnapshot
            ? $lastScanSnapshot->stages
            : ScanProgressReporter::pendingSnapshot($plan)->stages;
        $reporter->setStageSnapshotProvider(static fn(): StageSnapshot => new StageSnapshot($finalStages, '', $scanMetrics));
        $this->logger->debug(sprintf('Scan completed. Scanned %d files: %d fast checks, %d full checks, %d new, %d renamed, %d moved, %d changed, %d missing, %d unowned, %d unreadable, and %d with paths too long.', $stats->getTotalScanned(), $stats->getFastPathHits(), $stats->getSlowPathChecks(), $stats->getNewFiles(), $stats->getRenamed(), $stats->getMoved(), $stats->getChanged(), $stats->getMissing(), $stats->getUnownedFiles(), $stats->getUnreadableFiles(), $stats->getPathTooLongFiles()), LogCategory::forClass(self::class));

        $libraryIds = $this->normalizeLibraryIds($config['library_ids'] ?? []);

        $this->launchStatistics($libraryIds, $highestTitleBefore !== null && ($this->highestTitleId() ?? 0) > $highestTitleBefore);
        $this->bumpFieldPopulationHints($narrowedToPaths, $stats->changedAnything() || $this->libraryScanner->changedTitlePaths() !== []);
        if ($narrowedToPaths) {
            $this->refreshedPictures->askAgain($gates, array_values($resolvedPaths));
        }
        $this->stillWrittenScans?->queue($stats->getStillWrittenPaths(), $context->getJobId());
        // A library is settled only when this run walked all of its paths.
        $this->owedRefreshSettler->settleScan($gates, array_values($resolvedPaths));
        $this->libraryChangeBroadcaster->afterScanLedger(
            $this->libraryScanner->changedTitlePaths(),
            $context->getTriggerSource(),
            $this->libraryScanner->moveDestinations(),
            $this->libraryScanner->sidecarOnlyTitlePaths(),
        );
        // A person's decision on Metadata Matches reaches the media servers that take the Tabularr
        // Metadata Provider's text once the fetch it queued is done.
        foreach (TaskJob::decidedTitlesOf($config) as $titleId => $titleFolder) {
            $this->providerTextRefresh->refresh($titleId, $titleFolder);
        }

        // The run's one closing sentence rides on the summary rather than as the Result's
        // message, because the worker reads the outcome's terminalMessage() and never the
        // Result's. LibraryScanSummary builds it the same way for the CLI's owned-job path.
        $summary = LibraryScanSummary::fromStats($stats);
        $this->scanNotifier->finished(
            $jobId,
            $this->taskRegistry->get($context->getTaskKey())?->getLabel() ?? $context->getTaskKey(),
            $startTitleId,
            $stats,
            $this->libraryScanner->changedTitlePaths(),
            $libraryIds,
            $narrowedToPaths ? array_values($resolvedPaths) : [],
            $summary->closingSentence ?? '',
        );

        return Result::successWithObject(
            $summary,
            $summary->closingSentence ?? 'Completed.',
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Invalidate the builders' field-population hints, but only for a scan that was not
     * narrowed to particular folders.
     *
     * This is the one place that bumps {@see CacheNamespace::FIELD_POPULATION}, and the
     * scoping rule is what keeps it cheap. The namespace otherwise expires by age, per
     * {@see CacheNamespace::ttlSeconds()}, because the question it answers, whether this
     * column holds a value anywhere in the library, almost never changes. A whole-library
     * scan is the one event that plausibly changes many answers at once: the user adds a
     * library path, scans it, opens a builder, and must not be told every field is empty.
     *
     * A path-scoped run must not bump, which is why `$narrowedToPaths` is sampled before
     * the library-path fallback rather than read off the final path list. The inotify
     * watcher enqueues one of these per touched folder
     * ({@see \App\Library\Watch\WatchDuty}), and bumping there would invalidate the cache
     * continuously during ordinary file activity.
     *
     * A whole-library scan that changed nothing does not bump either, so a Scan & Update or a
     * Deep Scan & Update of an unchanged library writes no `cache_versions` row, because no column
     * gained or lost a value. {@see \App\Library\Models\ScanStats::changedAnything()} says what
     * counts as a change, and the titles the walk changed count too.
     *
     * It is best-effort. A failed bump costs a stale marker until the TTL expires, never
     * the scan.
     */
    private function bumpFieldPopulationHints(bool $narrowedToPaths, bool $changedAnything): void
    {
        if ($narrowedToPaths || !$changedAnything) {
            return;
        }

        $this->cache->bump(CacheNamespace::FIELD_POPULATION)->log($this->resultHandler, __METHOD__);
    }

    /** The highest title id now, or null when it cannot be read. */
    private function highestTitleId(): ?int
    {
        $highest = $this->addedTitles->highestTitleId()->log($this->resultHandler, __METHOD__);

        return $highest->isSuccess() ? $highest->getValue() : null;
    }

    /**
     * Queues one Update Library Statistics run after the scan's last pass, for its libraries, when it added
     * a title or a library has no statistics yet. The scan itself never computes them.
     *
     * Statistics a person's visit computed while a first scan was still walking count the
     * titles as they stood then, so Recently Added stayed empty until the next visit after the
     * cool-down. A scan that added titles therefore recomputes them whatever payload exists.
     *
     * @param list<int> $libraryIds
     */
    private function launchStatistics(array $libraryIds, bool $addedTitles): void
    {
        try {
            $affectedLibraryIds = $libraryIds !== []
                ? $libraryIds
                : $this->libraryStatisticsCalculator->getAllLibraryIds();
            $missingLibraryIds = $addedTitles ? $affectedLibraryIds : array_values(array_filter(
                $affectedLibraryIds,
                fn(int $libraryId): bool => $this->libraryStatisticsCache->loadRaw($libraryId) === null,
            ));

            // This bypasses the launcher's cool-down. It fires once at the end of a scan that
            // added titles or found a library with no payload, so it cannot re-arm itself the
            // way the panel's render-driven launch can.
            if (count($missingLibraryIds) === 1) {
                $this->updateLibraryStatisticsTaskLauncher->launchIfNotActive($missingLibraryIds[0], bypassCooldown: true);
            } elseif (count($missingLibraryIds) > 1) {
                $this->updateLibraryStatisticsTaskLauncher->launchIfNotActive(null, bypassCooldown: true);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Statistics launch failed: ' . $e->getMessage(), LogCategory::forClass(self::class));
        }
    }

    /**
     * The opening log line, naming the steps this particular scan runs. Scan types differ
     * in what they do, and a Force Update Servarr run does no file discovery at all, so
     * saying it up front is what makes the later per-step progress readable.
     */
    private function startMessage(ScanPlan $plan): string
    {
        if ($plan->isEmpty()) {
            return 'Starting library scan.';
        }

        $labels = array_map(static fn(\App\Library\ValueObjects\ScanPhase $p): string => $p->label(), $plan->phases);

        return sprintf('Library scan starts with %s: %s.', CountFormatter::withNoun($plan->phaseCount(), 'step', 'steps'), implode(', ', $labels));
    }

    /**
     * @param array<string, mixed> $config
     * @return array<int, string>
     */
    private function resolveConfiguredLibraryPaths(array $config): array
    {
        $libraryIds = $this->normalizeLibraryIds($config['library_ids'] ?? []);

        try {
            if ($libraryIds === []) {
                $result = $this->libraryRepository->listActivePaths();
                /** @var array<int, string> $paths */
                $paths = $result->isSuccess() ? $result->getValue() : [];
                return $paths;
            }

            $paths = [];
            foreach ($libraryIds as $libraryId) {
                $result = $this->libraryRepository->listActivePaths([$libraryId]);
                if ($result->isFailure()) {
                    continue;
                }

                foreach ($result->getValue() as $path) {
                    /** @var string $path */
                    if (!PathNormalizer::isBlank($path)) {
                        $paths[] = $path;
                    }
                }
            }

            return array_values(array_unique($paths));
        } catch (\Throwable $e) {
            $this->logger->error('resolveConfiguredLibraryPaths failed: ' . $e->getMessage(), LogCategory::forClass(self::class));
            return [];
        }
    }

    /**
     * Why a scan of libraries found no folder. One whose libraries are all removed says so, because
     * adding a library does not help it. A list of libraries that cannot be read names no reason.
     *
     * @param array<string, mixed> $config
     */
    private function nothingToScan(array $config): string
    {
        $named = $this->normalizeLibraryIds($config['library_ids'] ?? []);
        $here = $named === [] ? null : $this->libraryRepository->listLibraries()->log($this->resultHandler, __METHOD__);
        if ($here !== null && $here->isSuccess()) {
            $ids = array_map(static fn(mixed $row): int => is_array($row) ? Cast::toInt($row['id'] ?? 0) : 0, $here->getValue());
            if (array_intersect($named, $ids) === []) {
                return count($named) === 1
                    ? 'Nothing to scan. The library this scan covers has been removed, so no file was indexed.'
                        . ' Make what starts the scan name a library in ' . SettingsPath::Libraries->value . ', then scan again.'
                    : 'Nothing to scan. The libraries this scan covers have been removed, so no file was indexed.'
                        . ' Make what starts the scan name libraries in ' . SettingsPath::Libraries->value . ', then scan again.';
            }
        }

        return 'Nothing to scan. No library folder is set up for this scan, so no file was'
            . ' indexed and nothing was removed. Add a library in ' . SettingsPath::Libraries->value . ', then scan again.';
    }

    /** @return list<int> */
    private function normalizeLibraryIds(mixed $rawIds): array
    {
        return TaskDefinition::libraryIds($rawIds);
    }

    /**
     * Resolve which scan phases run for this job from its config and its task alone.
     *
     * First is the explicit `scan_gates` config key, recorded on the job by
     * TaskHandler::launch for every scan-family launch. The process environment is never
     * read, because a worker drains many jobs and a value left there belongs to another one.
     *
     * Second is the preset the task declares, so Scan & Update and Get Latest from Media
     * Managers run their gates even when a caller launches them with no explicit scan_gates.
     * It is not a substitute for the config key, because `scan` and
     * `force-populate-mediainfo` both run under Library Scan and its preset cannot tell them
     * apart.
     *
     * @param array<string, mixed> $config
     */
    private function resolveScanGates(array $config, string $taskKey): ScanGates
    {
        $raw = $this->presetOf($config, $taskKey);
        // Read MediaInfo in Library Scans decides here too, and not only in the scanner, because
        // the checklist shown before the scan reports is planned from these gates.
        $gates = $this->mediaInfoSwitch->apply(ScanGates::fromString($raw));
        $this->logger->debug('resolveScanGates: taskKey="' . $taskKey . '" raw="' . $raw . '"; reconcileFiles=' . ($gates->reconcileFiles ? '1' : '0') . ' popMI=' . ($gates->populateMediaInfo ? '1' : '0') . ' forcePopMI=' . ($gates->forcePopulateMediaInfo ? '1' : '0') . ' popSrv=' . ($gates->populateServarr ? '1' : '0') . ' forcePopSrv=' . ($gates->forcePopulateServarr ? '1' : '0') . ' forceMediaServers=' . implode(',', $gates->forcedMediaServers), LogCategory::forClass(self::class));
        return $gates;
    }

    /**
     * The name of the scan preset the run follows: the one its options name, else its task's.
     *
     * @param array<string, mixed> $config
     */
    private function presetOf(array $config, string $taskKey): string
    {
        $raw = is_string($config['scan_gates'] ?? null) ? trim($config['scan_gates']) : '';

        return $raw !== '' ? $raw : ($this->taskRegistry->get($taskKey)?->getScanPreset() ?? 'scan');
    }
}

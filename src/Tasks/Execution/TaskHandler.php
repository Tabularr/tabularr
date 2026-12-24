<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Config\Cli\FinishedOutput;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Background\WorkPause;
use App\Core\Files\AppFileBoundary;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\ProcessSwitch;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\Files\MediaFileRepository;
use App\Library\Services\WorkFolderService;
use App\Library\TitleTags\TitleTagPolicyService;
use App\MediaProcessing\Subtitles\Inventory\WaitingSubtitleFiles;
use App\MediaProcessing\Subtitles\Inventory\WaitingVideoTracks;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Batch\Models\FileSource;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Support\TaskRunEventRecorder;
use App\Tasks\Jobs\FirstScanHold;
use App\Tasks\Jobs\QueuedJobDeferral;
use App\Tasks\Jobs\QueuedScanJoin;
use App\Tasks\Jobs\ScanFoldersOwedRepository;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\Jobs\TaskRunScope;
use App\Tasks\Plans\MovePlan;
use App\Tasks\Plans\PlanInterface;
use App\Tasks\Plans\PlanReadInPagesInterface;
use App\Tasks\Plans\TrackEditPlan;
use App\Tasks\Plans\WritesIntoFolder;
use App\Tasks\TrackEdit\TrackEditLaunchPlanner;
use App\Tasks\TrackEdit\TrackEditPlanAtStart;
use App\Tasks\TrackEdit\TrackPresetChain;
use App\Tasks\User\Convert\EditTracks;
use App\Tasks\User\Manage\MoveFiles;
use App\Tasks\User\Subtitles\EditSubtitleFiles;
use App\Tasks\User\Subtitles\EditSubtitleTracksInStagedFiles;

class TaskHandler
{
    /**
     * The launch key that keeps a scan to joining a waiting scan of its own trigger source, for a
     * caller that finds its scans by their source. It is engine plumbing, as `scan_gates` is.
     */
    public const string JOINS_OWN_SOURCE_INPUT = 'scan_joins_own_source';

    /**
     * The launch key of the files a watcher's events named, which a library scan reads the edge
     * hash of. It lands on the job as {@see TaskJob::WATCHED_FILES_OPTION}.
     */
    public const string WATCHED_FILES_INPUT = TaskJob::WATCHED_FILES_OPTION;

    /** The line on the Tasks page of a run that {@see launchNow()} brought forward, until the run writes its own. */
    public const string BROUGHT_FORWARD_LINE = 'Starts now, because a change you made left work for it.';

    /** The answer to a launch whose files could not be read by their ids. */
    public const string FILES_UNREAD = 'The database did not answer, so the files could not be read. Nothing was changed.';

    /**
     * Set by {@see launchDeferred()} for the duration of one launch() call, so the shared
     * launch path skips the inline queue drain that spawns a worker, and the synchronous
     * Mercure publish. It is engine plumbing rather than a task option. The job is still
     * created and queued, and starts on the next natural drain: a later user launch, a
     * worker pass, or a scheduler tick. See drainQueuedJobs() and TaskWorkerService.
     */
    private bool $deferDrainAndPublish = false;

    /**
     * Set by {@see launchDelayed()} for the duration of one launch() call. It is the
     * instant before which the job may not be claimed, as canonical naive-UTC text, and it
     * also makes the launch queue-only, because a job that may not run yet cannot be
     * drained now. Engine plumbing rather than a task option, and never read from the
     * request.
     */
    private ?string $notBefore = null;

    public function __construct(
        private readonly TaskRegistry               $taskRegistry,
        private readonly TaskJobRepository          $taskJobRepository,
        private readonly TaskJobLifecycleRepository $taskJobLifecycleRepository,
        private readonly TaskQueueRepository        $taskQueueRepository,
        private readonly TaskPresetRepository       $taskPresetRepository,
        private readonly TaskWorkerLauncher         $taskWorkerLauncher,
        private readonly MediaFileRepository        $mediaFileRepository,
        private readonly ResultHandler              $resultHandler,
        private readonly LoggerInterface            $logger,
        private readonly MercurePublisher           $mercurePublisher,
        private readonly Config                     $config,
        private readonly QueuedJobGate              $queuedJobGate,
        // Required, and placed before the optional parameters on purpose. PHP-DI does not
        // autowire an optional constructor parameter, so an injected service landing after
        // the first `= null` is never provided.
        private readonly TaskToolPreflight          $toolPreflight,
        private readonly TaskConnectionPreflight    $connectionPreflight,
        private readonly TaskFirstScanGate          $firstScanGate,
        private readonly LibraryPathGuard           $libraryPathGuard,
        private readonly WritePolicy                $writePolicy,
        private readonly LaunchOptionSanitizer      $launchOptionSanitizer,
        private readonly WorkFolderService          $workFolderService,
        private readonly ScanFoldersOwedRepository  $owedFolders,
        private readonly ?TrackEditLaunchPlanner    $trackEditLaunchPlanner = null,
        private readonly ?TitleTagPolicyService     $titleTagPolicyService = null,
        private readonly ?WaitingSubtitleFiles      $waitingFiles = null,
        private readonly ?WaitingVideoTracks        $waitingTracks = null,
        private readonly ?WorkPause                 $workPause = null,
    ) {}

    /**
     * The paths outside every library left once the files waiting in Staged Files are taken out:
     * the SRT files, for a run of Edit Subtitle Files, and the copies of videos, for a run of Edit
     * Subtitle Tracks in Staged Files. Each writes a waiting file where it waits, which a Custom
     * Folder puts outside every library, and a path passes only when Staged Files holds such a file
     * at exactly that temp path, the same check the reads of Edit Subtitles make.
     *
     * @param list<string> $outside
     * @return list<string>
     */
    private function withoutWaitingSubtitleFiles(TaskDefinition $definition, array $outside): array
    {
        $waitingFiles = $this->waitingFiles;
        $waitingTracks = $this->waitingTracks;
        if ($outside === []) {
            return $outside;
        }
        if ($waitingFiles !== null && $definition->getClassName() === EditSubtitleFiles::class) {
            return array_values(array_filter($outside, static fn(string $path): bool => $waitingFiles->at($path) === null));
        }
        if ($waitingTracks !== null && $definition->getClassName() === EditSubtitleTracksInStagedFiles::class) {
            return array_values(array_filter($outside, static fn(string $path): bool => $waitingTracks->at($path) === []));
        }

        return $outside;
    }

    /**
     * The paths outside every library left once the files that the Undo of Move Files brings back are
     * taken out: each entry its plan marks as returning whose new place is in a library or a work
     * folder. The run moves such a file only when its bytes are those the library held at that place,
     * so the mark opens no other file of the computer. An undo whose run reads its files when it
     * starts leaves none, because its paths are the folders the files are in now and the run asks the
     * same of each file, see {@see \App\Tasks\User\Rename\MoveBackPlan}.
     *
     * @param array<string, mixed> $plan
     * @param list<string> $outside
     * @return list<string>
     */
    private function withoutReturningFiles(TaskDefinition $definition, array $plan, array $outside): array
    {
        if ($outside === [] || $definition->getClassName() !== MoveFiles::class) {
            return $outside;
        }
        /** @var array<string, string> $returning The new place of each, by its path. */
        $returning = [];
        $parsed = MovePlan::fromArray($plan);
        $undo = $parsed->isSuccess() ? $parsed->getValue() : null;
        // An undo whose run reads its files when it starts names the folders they are in now, and the
        // run skips each file outside every library that it does not bring back, as any run does.
        if ($undo instanceof MovePlan && $undo->readsMovesAtStart) {
            return [];
        }
        foreach ($undo instanceof MovePlan && $undo->undoOf > 0 ? $undo->entries() : [] as $entry) {
            if ($entry->returning && $entry->newPath !== null) {
                $returning[$entry->path] = $entry->newPath;
            }
        }
        $returning = array_intersect_key($returning, array_flip($outside));
        // A file goes back into a library or a work folder, which a launch counts as inside alike.
        $refused = array_flip($this->libraryPathGuard->pathsOutsideLibrary(array_values($returning), includeWorkFolders: true));

        return array_values(array_filter($outside, static fn(string $path): bool => !isset($returning[$path]) || isset($refused[$returning[$path]])));
    }

    /**
     * @param array<string, mixed> $input
     * @return Result<mixed>
     */
    public function launch(array $input): Result
    {
        // Ahead of every write, so a preview on a shared data root leaves no queued job for
        // another server's worker. Debug, because a page render launches too.
        if (ProcessSwitch::Jobs->isOff()) {
            return Result::invalidArgumentFailure(ProcessSwitch::Jobs->refusal(), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // Release the PHP session lock immediately, so other requests from the same browser
        // session, such as polling GETs and navigation in another tab, are not serialized
        // behind the subprocess spawn below. This one release protects every call site:
        // manual scan triggers, the auto-scan for missing files, task retries and trash
        // operations.
        //
        // A caller may still read from $_SESSION after this point, and only writes stop
        // being persisted. No caller writes to the session after launching a task.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        // The run is a row of the main database, which takes none while Optimize Databases compacts
        // it, so a launch somebody asked for waits for a short compaction and is told of a long one. While
        // runtime.db is compacted the run is queued, and it starts once that has finished.
        // A deferred launch, which a page makes as it is drawn, does not hold the page up.
        if (!$this->deferDrainAndPublish && $this->workPause?->takesWrites(false) === false) {
            return Result::dependencyFailure(
                'Tabularr is compacting its database, so it cannot take a new task until that has finished. Try again in a few minutes.',
                LogLevel::Notice,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $reconcileResult = $this->taskJobLifecycleRepository->reconcileOrphanedActiveJobs()->log($this->resultHandler, __METHOD__)
            ->log($this->resultHandler, __METHOD__);
        if ($reconcileResult->isFailure()) {
            return $reconcileResult;
        }

        $taskKey = trim(Cast::toString($input['task_key'] ?? ''));
        $presetIds = Cast::toUniquePositiveIntListFromScalarOrArray($input['preset_ids'] ?? null);
        $mediaFileId = isset($input['media_file_id']) ? Cast::toInt($input['media_file_id']) : null;
        $triggerSource = trim(Cast::toString($input['trigger_source'] ?? 'manual'));
        // Where the launch came from, which decides how its run behaves. A route whose caller
        // picks the label sets it, as `POST /api/v1/jobs` does, so no label claims a person's
        // run. Every other launch sets its label itself, and the label is its origin.
        $origin = trim(Cast::toString($input['origin'] ?? ''));
        if ($origin === '') {
            $origin = $triggerSource;
        }
        // Whether the caller has finished writing the paths it names. Only the endpoints
        // whose contract says so set it, as the API's jobs and hooks do. It is a derived fact
        // rather than a request field, so no caller can post its way past the mtime probe.
        // Absent means false, which is the behavior of every internal launch except the sync
        // that BazarrSpeechSync starts, because that sync follows from Bazarr's own hook.
        $writerHandover = Cast::toBool($input['writer_handover'] ?? false);
        $scheduleId = isset($input['schedule_id']) ? Cast::toInt($input['schedule_id']) : null;
        // The run a retry repeats, which only TaskLifecycleService sets. No controller copies
        // it from a request, so a launch cannot claim to retry a run it does not repeat.
        $retryOfJobId = Cast::toInt($input['retry_of_job_id'] ?? 0);
        // The dry run a Run for Real carries out, which only TaskLifecycleService sets too.
        $realRunOfJobId = Cast::toInt($input['real_run_of_job_id'] ?? 0);

        // Per-run option overrides carried on the launch input: the Run Task panel's
        // fields or an API call's `options`. They are sanitized against the task's declared
        // schema once the definition is resolved below, and a key the task never declared
        // is logged and dropped, so a caller's typo cannot inject arbitrary CliOptions.
        // Preset options are not folded in here: they are copied into the immutable job
        // payload below, and the worker never rereads live presets.
        $rawOptions = [];
        if (isset($input['options']) && is_array($input['options'])) {
            $rawOptions = $input['options'];
        } elseif (isset($input['config']) && is_array($input['config'])) {
            $rawOptions = $input['config'];
        }

        $presets = [];
        if ($presetIds !== []) {
            $presetResult = $this->taskPresetRepository->getByIdsOrdered($presetIds, $taskKey);
            if ($presetResult->isFailure()) {
                return $this->refusedLaunch($presetResult);
            }
            $presetResult->log($this->resultHandler, __METHOD__);
            $presets = $presetResult->getValue();
            $taskKey = $presets[0]->taskKey;
            $this->logger->debug(sprintf(
                'Launch request resolved preset_ids=%s task_key=%s trigger_source=%s.',
                implode(',', $presetIds),
                $taskKey,
                $triggerSource,
            ), LogCategory::forClass(self::class));
        }

        if ($taskKey === '') {
            return Result::invalidArgumentFailure('No task was named.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        $definition = $this->taskRegistry->get($taskKey);
        if ($definition === null) {
            $refusal = $this->taskRegistry->retiredRefusal($taskKey) ?? $this->taskRegistry->scriptLaunchRefusal($taskKey) ?? 'Unknown task_key: ' . $taskKey;
            return Result::invalidArgumentFailure($refusal, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        $isEditTracks = $definition->getClassName() === EditTracks::class;
        if (!$isEditTracks && count($presetIds) > 1) {
            return Result::invalidArgumentFailure('Generic tasks accept at most one preset.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        // Edit Tracks may apply a preset in a version that is not saved, and its plan then
        // came from that version, so the job records it instead. Only the dialog hands the
        // launch a chain, and no request can carry one.
        $chain = $input['applied_presets'] ?? null;
        if ($isEditTracks && $chain instanceof TrackPresetChain) {
            $presets = $chain->presets($presets, $taskKey);
        }

        $resolvedOptions = TaskLaunchOptions::resolve(
            $definition,
            $presets,
            $this->launchOptionSanitizer->sanitize($rawOptions, $definition),
        );
        // A Finished Output that equals the task's default came with every other value of the panel,
        // so the run follows the setting. It is compared once the preset's value has been laid
        // under the posted one, because a posted default still wins over what the preset chose.
        $jobOptions = FinishedOutput::withoutDefault(
            $resolvedOptions->options,
            FinishedOutput::defaultOf($definition->getDefaultOptions(), $this->config->runOptions()->getFinishedOutputSettingValue()),
        );
        $optionRefusal = $resolvedOptions->refusal;
        if ($optionRefusal !== null) {
            $this->logger->notice($optionRefusal, LogCategory::forClass(self::class));
            return Result::invalidArgumentFailure($optionRefusal, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        // External-tool pre-flight, which `bin/run.php` asks too. It refuses before a job
        // exists, for the same reason plan validation does below: a launch that cannot
        // succeed should not become a job that fails once per file.
        $toolRefusal = $this->toolPreflight->refusal($definition);
        if ($toolRefusal !== null) {
            $this->logger->notice($toolRefusal, LogCategory::forClass(self::class));

            return Result::invalidArgumentFailure($toolRefusal, LogLevel::Warning);
        }

        // Connection pre-flight, in the same shape. A task that needs Sonarr, Radarr, Lidarr or
        // a media server cannot do its job with none connected, and Run Task already shows it
        // unavailable for that reason.
        $connectionRefusal = $this->connectionPreflight->refusal($definition);
        if ($connectionRefusal !== null) {
            $this->logger->notice($connectionRefusal, LogCategory::forClass(self::class));

            return Result::invalidArgumentFailure($connectionRefusal, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        // A task that writes NFO files is refused while Allow Tabularr to Write NFO Files is off,
        // a dry run too, because Run Task already shows the task refused for that reason.
        $nfoRefusal = TaskNfoPreflight::refusal($definition, $this->config);
        if ($nfoRefusal !== null) {
            $this->logger->notice($nfoRefusal, LogCategory::forClass(self::class));

            return Result::invalidArgumentFailure($nfoRefusal, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        // Library access pre-flight, in the same shape and for the same reason as the
        // external-tool one above. A task that writes the user's files cannot succeed while
        // the general setting is read only, so it is refused before a job exists rather than
        // failing once per file.
        //
        // A dry run is refused too. It is still a launch of a writing task, and letting it
        // through would report a plan the real run then refuses, which is where the surprise
        // would land.
        //
        // The returned warning is what puts this on the Events page, once, when the caller
        // logs it. Every refusal below follows that rule, so its own line is a notice.
        if ($definition->writesFiles() && $this->writePolicy->isReadOnly()) {
            $message = $definition->getLabel() . ' cannot run: ' . WritePolicy::GLOBAL_READ_ONLY_MESSAGE;
            $this->logger->notice($message, LogCategory::forClass(self::class));

            return Result::invalidArgumentFailure($message, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        // Plan validation, for the third input kind. A plan is a structured, per-file
        // instruction set, validated once here so an invalid plan never creates a job, and
        // the task's declared planClass DTO enforces the contract. A requiresPlan task
        // launches only with a plan, and a task that declares no planClass may never carry
        // one, so no caller smuggles arbitrary JSON into a job. A plan is a separate channel
        // from options, so LaunchOptionSanitizer is untouched.
        $rawPlan = [];
        if (isset($input['plan']) && is_array($input['plan'])) {
            foreach ($input['plan'] as $planKey => $planValue) {
                if (is_string($planKey)) {
                    $rawPlan[$planKey] = $planValue;
                }
            }
        }
        if ($isEditTracks && $presetIds === [] && $rawPlan === []) {
            return Result::invalidArgumentFailure(
                NameMark::fromStars('*Edit Tracks* requires at least one preset when no explicit plan is supplied.'),
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }
        $planClass = $definition->getPlanClass();

        if ($definition->requiresPlan() && $rawPlan === []) {
            $this->logger->notice(LogText::name($definition->getLabel()) . ' requires a plan but none was supplied.', LogCategory::forClass(self::class));
            return Result::invalidArgumentFailure(LogText::name($definition->getLabel()) . ' cannot be launched without a plan.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        if ($rawPlan !== [] && $planClass === null) {
            $this->logger->notice(LogText::name($definition->getLabel()) . ' does not accept a plan but one was supplied.', LogCategory::forClass(self::class));
            return Result::invalidArgumentFailure(LogText::name($definition->getLabel()) . ' does not accept a plan.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        // A caller that wrote the plan's entries a page at a time into the draft of this connection, as
        // the dialog of Move Files does, gives the plan without them, see PlanEntryDraft, and names the
        // folders it works on, because a launch never derives a list from entries it does not hold.
        $planFromDraft = $rawPlan !== [] && ($input['plan_from_draft'] ?? false) === true;
        $planTargetPaths = [];
        $validatedPlan = [];
        $destinationFolder = null;
        if ($rawPlan !== [] && $planClass !== null) {
            if (!is_a($planClass, PlanInterface::class, true) || ($planFromDraft && !is_a($planClass, PlanReadInPagesInterface::class, true))) {
                $this->logger->error('planClass ' . $planClass . ' declared by ' . LogText::name($definition->getLabel()) . ' does not implement PlanInterface, or is given a plan whose entries it does not read in pages.', LogCategory::forClass(self::class));
                return Result::invalidArgumentFailure(LogText::name($definition->getLabel()) . ' has a misconfigured plan class.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
            }
            if ($planFromDraft && (!isset($input['target_paths']) || $input['target_paths'] === [])) {
                return Result::logicFailure(LogText::name($definition->getLabel()) . ' was given a plan in pages without the folders it works on.')->withCategory(LogCategory::forClass(self::class));
            }
            $planResult = $planFromDraft && is_a($planClass, PlanReadInPagesInterface::class, true) ? $planClass::withoutEntriesFromArray($rawPlan) : $planClass::fromArray($rawPlan);
            if ($planResult->isFailure()) {
                return $this->refusedLaunch($planResult);
            }
            $planResult->log($this->resultHandler, __METHOD__);
            $planTargetPaths = $planResult->getValue()->targetPaths();
            $validatedPlan = $rawPlan;
            $plan = $planResult->getValue();
            $destinationFolder = $plan instanceof WritesIntoFolder ? $plan->destinationFolder() : null;
        }

        // Per-path exclusivity is keyed on the path alone, across every task, so at most
        // one job touches a given file at a time. Two different tasks that both
        // read-modify-write the same file, such as Remove Subtitles in Other Languages and
        // Convert VTT Subtitles to SRT Tracks, would otherwise run concurrently and clobber each other:
        // each moves the original to trash and installs its own remux, so the last writer
        // wins and the other task's work is lost. Two independent rewrites have no safe
        // merge, so they serialize.
        $shouldQueue = false;
        $queueReasons = [];
        $activePathConflict = false;

        $targetPaths = [];
        if (isset($input['target_paths']) && is_array($input['target_paths'])) {
            // A path names a file or folder on disk, which may end in a space, so it is kept as
            // given and only a blank one is dropped.
            $targetPaths = array_values(array_filter(array_map(static fn(mixed $p): string => Cast::toString($p), $input['target_paths']), static fn(string $p): bool => !PathNormalizer::isBlank($p)));
        }
        // Every folder a parent holds stands for the parent, as Select All in the folder picker
        // chooses them, because a run on the parent finds the same files far faster than a run
        // on thousands of its folders. A task that takes files out of the library never gets a
        // library's folder this way, because it is refused one below.
        $targetPaths = $this->libraryPathGuard->wholeParentFolders(array_values(array_unique($targetPaths)), intoRoots: !$definition->refusesWholeLibraries());

        // Resolve bulk media_file_ids into target_paths server-side, which keeps the ids out
        // of the DOM. A failed read refuses the launch, because a run without those files would
        // start on fewer files than were asked for, or on none.
        if (isset($input['media_file_ids']) && is_array($input['media_file_ids'])) {
            $bulkIds = array_values(array_filter(array_map(static fn(mixed $i): int => Cast::toInt($i, 0), $input['media_file_ids']), static fn(int $i): bool => $i > 0));
            if ($bulkIds !== []) {
                $resolved = $this->mediaFileRepository->findFilePathsByIds($bulkIds);
                if ($resolved->isFailure()) {
                    return self::filesUnread($resolved);
                }
                foreach ($resolved->getValue() as $resolvedPath) {
                    $targetPaths[] = $resolvedPath;
                }
                $targetPaths = array_values(array_unique($targetPaths));
            }
        }

        if ($targetPaths === [] && $mediaFileId !== null && $mediaFileId > 0) {
            $resolved = $this->mediaFileRepository->findFilePathsByIds([$mediaFileId]);
            if ($resolved->isFailure()) {
                return self::filesUnread($resolved);
            }
            $filePath = $resolved->getValue()[$mediaFileId] ?? '';
            if (!PathNormalizer::isBlank($filePath)) {
                $targetPaths[] = $filePath;
            } else {
                $this->logger->warning('Media file not found for id=' . $mediaFileId . '.', LogCategory::forClass(self::class));
            }
        }

        // With no explicit targets, a plan-driven launch takes the plan as its discovery, so
        // the target paths are derived from its entries and per-path locking and worker
        // scoping can see them.
        if ($targetPaths === [] && $planTargetPaths !== []) {
            $targetPaths = array_values(array_unique($planTargetPaths));
        }

        // The launch result names the files an edit-tracks preset skips, which the plan keeps
        // with the reason so the run lists them as skipped, and the files Tracks to Keep leaves
        // as they are.
        $skippedFiles = [];
        $leftFiles = [];
        $removedTracks = [];
        $compileSummary = '';
        if ($isEditTracks && $presets !== [] && $rawPlan === []) {
            if ($this->trackEditLaunchPlanner === null) {
                return Result::logicFailure(NameMark::fromStars('*Edit Tracks* launch planner is unavailable.'))->withCategory(LogCategory::forClass(self::class));
            }
            $launchFileIds = [];
            if (isset($input['media_file_ids']) && is_array($input['media_file_ids'])) {
                $launchFileIds = array_values(array_filter(array_map(static fn(mixed $value): int => Cast::toInt($value, 0), $input['media_file_ids']), static fn(int $value): bool => $value > 0));
            }
            if ($mediaFileId !== null && $mediaFileId > 0) {
                $launchFileIds[] = $mediaFileId;
            }
            $launchFileIds = array_values(array_unique($launchFileIds));
            // A named folder is read from the disk as a run reads one, by File List Source: Disk
            // walks it, Library Database reads the library, and Automatic walks it for a launch no
            // person and no schedule started, such as a trigger's.
            $fileSource = FileSource::normalize(Cast::toString($jobOptions['file_source'] ?? '')) ?? FileSource::AUTOMATIC;
            $walksFolders = $fileSource === FileSource::DISK || ($fileSource === FileSource::AUTOMATIC && !TaskExecutionContext::isPersonOrScheduleSource($origin));
            // A delayed launch, such as a Bazarr trigger's, waits for its files to settle, so its
            // run plans them when it starts, and a video that lands in a named folder during the
            // wait is planned too. The call is answered with the checks that need no plan, and a
            // refusal only the plan finds goes in the run's task log and on the Tasks page.
            if ($this->notBefore !== null) {
                $presetsRefused = $this->trackEditLaunchPlanner->refusedPresets($presets);
                if ($presetsRefused->isFailure()) {
                    return $this->refusedLaunch($presetsRefused);
                }
                $jobOptions[TrackEditPlanAtStart::OPTION] = (new TrackEditPlanAtStart($presets, $launchFileIds, $walksFolders))->toOption();
            } else {
                // A run nobody started by hand reads a waiting file's Detailed MediaInfo itself, as
                // DetailedMediaInfoCheck::readsTheFileItself() says, so the launch reads it first
                // and plans the file from it.
                $readsDetailedFirst = !TaskExecutionContext::isPersonOrScheduleSource($origin) && !Cast::toBool($jobOptions['dry_run'] ?? false);
                $compiled = $this->trackEditLaunchPlanner->compile($presets, $launchFileIds, $targetPaths, TaskExecutionContext::runsAgainOverTheSameFiles($origin), $walksFolders, $readsDetailedFirst, $jobOptions);
                if ($compiled->isFailure()) {
                    return $this->refusedLaunch($compiled);
                }
                $compiled->log($this->resultHandler, __METHOD__);
                $validatedPlan = $compiled->getValue()->plan;
                $skippedFiles = $compiled->getValue()->skipped;
                $leftFiles = $compiled->getValue()->left;
                $compileSummary = $compiled->getValue()->summary();
                if ($compiled->getValue()->removedTracks > 0) {
                    $removedTracks = ['tracks' => $compiled->getValue()->removedTracks, 'files' => $compiled->getValue()->filesLosingTracks];
                }
                $compiledPlan = TrackEditPlan::fromArray($validatedPlan);
                if ($compiledPlan->isFailure()) {
                    return $this->refusedLaunch($compiledPlan);
                }
                $compiledPlan->log($this->resultHandler, __METHOD__);
                $planTargetPaths = $compiledPlan->getValue()->targetPaths();
                $targetPaths = array_values(array_unique($planTargetPaths));
            }
        }

        // Every target this launch will touch is known by now: the request's own
        // `target_paths`, the ids it resolved, the plan it carried, and what the edit-tracks
        // planner compiled. This is the one place all four meet, and the browser, the
        // external API and the webhook all arrive here. `bin/run.php` does not, and
        // CliTaskRunner makes the same check on the targets it was given. A task that is
        // meant to reach outside the library says so on its own attribute; see
        // Task::$acceptsOutsideLibraryPaths.
        //
        // A work folder counts as inside. While "Tasks Outside Libraries" allows it, a
        // target outside every library and work folder becomes a work folder once every
        // refusal below has passed. The setting governs creating one, so a work folder made
        // while it was allowed keeps running, and its staged output can still be accepted.
        $workFoldersToCreate = [];
        if ($targetPaths !== [] && !$definition->acceptsOutsideLibraryPaths()) {
            $outside = $this->withoutWaitingSubtitleFiles($definition, $this->libraryPathGuard->pathsOutsideLibrary($targetPaths, includeWorkFolders: true));
            $outside = $this->withoutReturningFiles($definition, $validatedPlan, $outside);
            if ($outside !== [] && $this->config->fileSettingBool('tasks_outside_libraries')) {
                $foldersResult = $this->workFolderService->foldersToCreate($outside);
                if ($foldersResult->isFailure()) {
                    return $this->refusedLaunch($foldersResult);
                }
                $foldersResult->log($this->resultHandler, __METHOD__);
                $workFoldersToCreate = $foldersResult->getValue();
                $outside = [];
            }
            if ($outside !== []) {
                // Logged with the paths. A refusal here is either a caller's mistake worth
                // seeing or somebody using the task engine to reach the rest of the host,
                // and the path is the only thing that tells the two apart. A notice, because
                // the returned warning is the refusal's one Events row.
                $this->logger->notice(
                    'Refused a launch of ' . LogText::name($definition->getLabel()) . ' naming ' . CountFormatter::withNoun(count($outside), 'path', 'paths')
                    . ' outside every library root: ' . implode(', ', array_slice($outside, 0, 5)),
                    LogCategory::forClass(self::class),
                );

                return Result::invalidArgumentFailure(
                    LibraryPathGuard::outsideLibraryRefusal($outside[0]),
                    LogLevel::Warning,
                )->withCategory(LogCategory::forClass(self::class));
            }
        }

        // A task that takes the files it is given out of the library works one title at a time. A
        // library root, or a folder above one, would send every title of it to the trash, so it is
        // refused here rather than failing once per file. A task that takes out only the files it
        // finds to be of its kind, as Remove Release Leftover Files does, is made for such a run.
        $wholeLibraries = $definition->refusesWholeLibraries() ? $this->libraryPathGuard->pathsHoldingARoot($targetPaths) : [];
        if ($wholeLibraries !== []) {
            $message = LibraryPathGuard::wholeLibraryRefusal($definition->getLabel(), $wholeLibraries[0]);
            $this->logger->notice($message, LogCategory::forClass(self::class));

            return Result::invalidArgumentFailure($message, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        // A run over every library names every title too, whoever asks for it: an API call or a
        // script trigger with `runAll`, or a retry of such a run.
        if ($definition->refusesWholeLibraries() && Cast::toBool($input['run_all'] ?? false)) {
            $message = LibraryPathGuard::everyLibraryRefusal($definition->getLabel());
            $this->logger->notice($message, LogCategory::forClass(self::class));

            return Result::invalidArgumentFailure($message, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        // The same targets, asked a second question: may the app write each of them. The
        // check above is about where a path is, this one about what the install allows
        // there, and a writable install can still hold a read-only library.
        //
        // A launch that names its files is refused rather than trimmed. A user who picked
        // files should hear no instead of getting a partial run they have to reconcile
        // afterwards. A filter-driven run, whose targets are discovered later, is Part B's
        // job: it skips each refused item and counts it.
        if ($targetPaths !== [] && $definition->writesFiles()) {
            foreach ($targetPaths as $targetPath) {
                $verdict = $this->writePolicy->verdictFor($targetPath);
                if (!$verdict->isRefused()) {
                    continue;
                }

                $message = $definition->getLabel() . ' cannot run: ' . $verdict->message;
                $this->logger->notice($message, LogCategory::forClass(self::class));

                return Result::invalidArgumentFailure($message, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
            }
        }

        // The folder a plan writes into, asked the same question before any job exists. The
        // write itself is refused again at the moment it happens, where a link is seen too.
        if ($destinationFolder !== null) {
            $refusal = $this->destinationRefusal($destinationFolder);
            if ($refusal !== null) {
                $message = $definition->getLabel() . ' cannot run: ' . $refusal;
                $this->logger->notice($message, LogCategory::forClass(self::class));

                return Result::invalidArgumentFailure($message, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
            }
        }

        // The title tag safety policies, asked about the targets the launch names. A file the run
        // finds later is skipped and counted by the batch loop, in this run and in one queued
        // before the policy was added.
        if ($this->titleTagPolicyService !== null) {
            $policy = $this->titleTagPolicyService
                ->guardLaunch($definition->runEffect($definition->runsDry($jobOptions)), $targetPaths);
            if ($policy->isFailure()) {
                return $this->refusedLaunch($policy);
            }
            $policy->log($this->resultHandler, __METHOD__);
            $named = $policy->getValue();
            if ($named !== null) {
                $message = $named->message($definition->getLabel());
                $this->logger->notice($message, LogCategory::forClass(self::class));

                return Result::invalidArgumentFailure($message, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
            }
        }

        // A scan the folder watcher, Get Recent Changes from Managers and Servers, a connection's trigger, or a schedule
        // queued reads no library whose first scan has not started, because a person who chose
        // Later expects nothing to scan there, and it queues nothing when that leaves no folder.
        // A schedule's run that queues nothing answers with a warning, which is its one Events
        // row, because no run exists whose task log could say why.
        [$targetPaths, $heldScan, $leftOutLibraries] = $this->firstScanGate->scanTargets($definition, $triggerSource, $targetPaths);
        if ($heldScan !== '') {
            return (FirstScanHold::isScheduledRun($triggerSource)
                ? Result::invalidArgumentFailure($heldScan, LogLevel::Warning)
                : Result::noOp($heldScan))->withCategory(LogCategory::forClass(self::class));
        }

        // A library whose first scan has not finished. The browser asks first, and its notice
        // offers Run Anyway, which posts the launch again acknowledged. A schedule skips this
        // run with a warning, which is its one Events row, and its next run tries again. Any
        // other caller runs with the warning in its answer.
        $firstScanPending = $this->firstScanGate->pendingLibraries($definition, $targetPaths);
        $scheduleSkip = TaskFirstScanGate::scheduleSkip($definition, $origin, $firstScanPending);
        if ($scheduleSkip !== null) {
            return Result::invalidArgumentFailure($scheduleSkip, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        if ($firstScanPending !== []
            && Cast::toBool($input[TaskFirstScanGate::NOTICE_INPUT] ?? false)
            && !Cast::toBool($input[TaskFirstScanGate::ACKNOWLEDGED_INPUT] ?? false)) {
            return TaskFirstScanGate::noticeAnswer($taskKey, $firstScanPending);
        }

        // Nothing below refuses the launch, so a work folder created here always gets its
        // job, and every file the job touches resolves a title inside it.
        if ($workFoldersToCreate !== []) {
            $createdResult = $this->workFolderService->create($workFoldersToCreate)->log($this->resultHandler, __METHOD__);
            if ($createdResult->isFailure()) {
                return $createdResult;
            }
        }

        // Path exclusivity applies only to a task that mutates a file in place, by
        // editing or renaming it. A file-safe task, whether read-only or produce-new, such
        // as a library scan, mediainfo or an analyzer, skips the check and pays no database
        // cost on the hot path. The match here is on the exact path, which is what a repeat of
        // the same launch folds into. A job on a folder also holds what is under it, and
        // QueuedJobGate, which starts every job, makes this one wait for that.
        //
        // A read-only task running alongside a mutating task on the same file is intended:
        // Add Release Group Tags, which is read-only, and convert-vtt, which mutates, both fire
        // for one import and are meant to run concurrently. Do not remove this
        // mutatesFiles() guard to serialize same-file work, which would stall read-only
        // tasks for nothing. See TaskDefinition::mutatesFiles().
        if ($definition->mutatesFiles() && $targetPaths !== []) {
            // Many files are asked about in one read, because a read for each of 50,000 takes minutes.
            $mutatingTaskKeys = $this->taskRegistry->mutatingTaskKeys();
            $activePathResult = (count($targetPaths) === 1
                ? $this->taskQueueRepository->hasActiveJobForPath($targetPaths[0], $mutatingTaskKeys, null, false, true)
                : $this->taskQueueRepository->hasActiveJobForAnyPath($targetPaths, $mutatingTaskKeys))
                ->log($this->resultHandler, __METHOD__);
            if ($activePathResult->isFailure()) {
                return $activePathResult;
            }
            if ($activePathResult->getValue()) {
                // Another mutating job holds one of these exact files, so this one queues behind
                // it rather than being dropped. The job is recorded in the database and
                // drained when the file frees.
                $activePathConflict = true;
                $shouldQueue = true;
                $queueReasons[] = 'active_path_conflict';
            }
        }

        $activeCountResult = $this->taskJobRepository->countActiveByTaskKey($taskKey)->log($this->resultHandler, __METHOD__);
        if ($activeCountResult->isFailure()) {
            return $activeCountResult;
        }
        $activeCount = $activeCountResult->getValue();

        $runningCountResult = $this->taskQueueRepository->countRunningByTaskKey($taskKey)->log($this->resultHandler, __METHOD__);
        if ($runningCountResult->isFailure()) {
            return $runningCountResult;
        }
        $runningCount = $runningCountResult->getValue();

        foreach ($this->taskRegistry->conflictingTaskKeys($definition) as $conflictingTaskKey) {
            $conflictResult = $this->taskQueueRepository->countRunningByTaskKey($conflictingTaskKey)
                ->log($this->resultHandler, __METHOD__);
            if ($conflictResult->isFailure()) {
                return $conflictResult;
            }
            if ($conflictResult->getValue() > 0) {
                $shouldQueue = true;
                $queueReasons[] = 'task_conflict';
                break;
            }
        }

        // Every gate below queues rather than drops. The job is persisted so the user can
        // see it, and it is drained in order when capacity frees.
        if (!$definition->allowDuplicateWhileRunning() && $activeCount > 0) {
            $shouldQueue = true;
            $queueReasons[] = 'active_count';
        }

        if ($runningCount >= $definition->getParallelLimit()) {
            $shouldQueue = true;
            $queueReasons[] = 'parallel_limit';
        }

        // Global worker cap: tasks.max_parallel_workers applies across every task type but one
        // that runs beside every other task, which takes no place under it.
        $besideKeys = $this->taskRegistry->keysBesideEveryTask();
        if (!$shouldQueue && !in_array($taskKey, $besideKeys, true)) {
            $maxWorkers = $this->config->maxParallelTasks();
            if ($maxWorkers > 0) {
                $totalRunningResult = $this->taskQueueRepository->countTotalRunningWorkers($besideKeys)->log($this->resultHandler, __METHOD__);
                if ($totalRunningResult->isSuccess() && $totalRunningResult->getValue() >= $maxWorkers) {
                    $shouldQueue = true;
                    $queueReasons[] = 'global_worker_cap';
                }
            }
        }
        if (!$shouldQueue && $this->notBefore === null && $this->queuedJobGate->waitsForMemory($taskKey, $origin)) {
            if ($this->queuedJobGate->startsByItself($taskKey, $origin)) {
                // A run that Tabularr starts by itself and that has no memory makes no row, because
                // what started it asks again, and a row would be a waiting run on every page.
                return Result::noOp(LogText::name($definition->getLabel()) . ' waits until the runs at work leave enough memory for it.', LogLevel::Debug)
                    ->withCategory(LogCategory::forClass(self::class));
            }
            $shouldQueue = true;
            $queueReasons[] = 'global_worker_cap';
        }

        if ($this->workPause?->reason() !== null) {
            $shouldQueue = true;
            $queueReasons[] = 'work_pause';
        }

        // A delayed launch always queues. Its job carries an instant no drain may claim it
        // before, so there is nothing to start now whatever the capacity says.
        if ($this->notBefore !== null) {
            $shouldQueue = true;
            $queueReasons[] = 'not_before';
        }

        $this->logger->debug(sprintf(
            'Launch decision task_key=%s preset_ids=%s target_paths=[%s] active_path_conflict=%s active_count=%s running_count=%s parallel_limit=%d allow_duplicate=%s system_task=%s queue=%s queue_reasons=%s.',
            $taskKey,
            $presetIds === [] ? 'none' : implode(',', $presetIds),
            implode(', ', array_map(LogText::path(...), $targetPaths)) ?: 'none',
            $activePathConflict ? 'true' : 'false',
            CountFormatter::format($activeCount),
            CountFormatter::format($runningCount),
            $definition->getParallelLimit(),
            $definition->allowDuplicateWhileRunning() ? 'true' : 'false',
            $definition->isSystemTask() ? 'true' : 'false',
            $shouldQueue ? 'true' : 'false',
            $queueReasons === [] ? 'none' : implode(',', array_values(array_unique($queueReasons))),
        ), LogCategory::forClass(self::class));

        // Record the gates on the job, which is the only channel that reaches the worker. A
        // job may run in a process this request never spawned, a finishing worker chaining
        // on or a scheduler tick. Without the key, LibraryScanSystemTask falls back to the
        // preset its task declares, which is right for a preset with its own task and wrong
        // for the two that run under Library Scan.
        //
        // It is written past LaunchOptionSanitizer on purpose: `scan_gates` is engine
        // plumbing chosen by the caller's endpoint rather than a per-run option a task
        // declares, which is why ScheduledTaskLauncher strips it out of a schedule's options
        // and passes it top-level instead.
        //
        // A launch that names no kind records the task's own, so a Library Scan from Run
        // Task, the API or a schedule records the same options as a watch scan of the same
        // folders and the duplicate check below folds one into the other. A scan of another
        // kind records that kind and never folds into a plain scan.
        $scanPreset = $definition->getScanPreset();
        $scanGates = isset($input['scan_gates']) && is_string($input['scan_gates']) ? trim($input['scan_gates']) : '';
        if ($scanPreset !== null) {
            $jobOptions['scan_gates'] = $scanGates !== '' ? $scanGates : $scanPreset;
        }

        // A whole-scope run, which an API call or a script trigger asks for with `runAll` and
        // a retry repeats. It is engine plumbing the caller's endpoint sets, as `scan_gates`
        // is, so it lands on the job past the sanitizer, and only on a task that reads its
        // scope from it.
        if (Cast::toBool($input['run_all'] ?? false) && $definition->takesRunAll()) {
            $jobOptions['run_all'] = true;
        }
        // The staged outputs a run replaces, which StagedRerun names, engine plumbing as well, and
        // only on a task that stages its output.
        $replacedStaged = TaskJob::replacedStagedIdsOf($input);
        if ($replacedStaged !== [] && $definition->stagesOutput()) {
            $jobOptions[TaskJob::REPLACES_STAGED_OPTION] = $replacedStaged;
        }
        // Run Again's mark on the retry it starts, engine plumbing as well, which only a retry carries.
        if (Cast::toBool($input[TaskJob::RUN_AGAIN_OPTION] ?? false) && Cast::toInt($input['retry_of_job_id'] ?? 0) > 0) {
            $jobOptions[TaskJob::RUN_AGAIN_OPTION] = true;
        }
        // The mark of a run the startup wait holds, engine plumbing as well, which StartupWaitDuty reads.
        if (Cast::toBool($input[TaskJob::STARTUP_WAIT_OPTION] ?? false)) {
            $jobOptions[TaskJob::STARTUP_WAIT_OPTION] = true;
        }
        // The dry run whose found files a real run takes, engine plumbing as well, which the run
        // reads from that run's rows a page at a time.
        $foundByDryRun = TaskJob::foundByDryRunOf($input);
        if ($foundByDryRun > 0) {
            $jobOptions[TaskJob::FOUND_BY_DRY_RUN_OPTION] = $foundByDryRun;
        }
        // The files a watcher's events named, engine plumbing as `scan_gates` is. A launch that
        // names them never folds into an exact repeat, so the join below adds them to its job.
        $watchedFiles = is_array($input[self::WATCHED_FILES_INPUT] ?? null) ? TaskJob::watchedFilesOf($input) : [];
        if ($scanPreset !== null && $watchedFiles !== []) {
            $jobOptions[TaskJob::WATCHED_FILES_OPTION] = $watchedFiles;
        }
        // The ids each media server's change gave the folders Get Recent Changes from Managers
        // and Servers queued, engine plumbing as well, which the scan fetches the titles by. A
        // join adds them to the job it joins.
        $feedItemIds = TaskJob::feedItemIdsOf($input);
        if ($scanPreset !== null && $feedItemIds !== []) {
            $jobOptions[TaskJob::FEED_ITEM_IDS_OPTION] = TaskJob::feedItemIdsOption($feedItemIds);
        }
        // The titles a person's decision on Metadata Matches queued the scan for, engine plumbing
        // as well, whose media servers the scan asks to refresh each title once it ends. It stays
        // in the kind of the scan, so the scan never folds into one that would not refresh them.
        $decidedTitles = TaskJob::decidedTitlesOf($input);
        if ($scanPreset !== null && $decidedTitles !== []) {
            $jobOptions[TaskJob::DECIDED_TITLES_OPTION] = TaskJob::decidedTitlesOption($decidedTitles);
        }
        // The libraries a schedule's scan left out, engine plumbing as well, which the scan
        // names in its task log.
        if ($leftOutLibraries !== []) {
            $jobOptions[TaskJob::LEFT_OUT_LIBRARIES_OPTION] = $leftOutLibraries;
        }
        $targetSummary = Cast::toString($input['target_summary'] ?? '');
        if ($targetSummary === '' && $targetPaths === [] && Cast::toBool($jobOptions['run_all'] ?? false)) {
            $targetSummary = TaskRunScope::EVERY_LIBRARY;
        }

        // A user task's run finds its files where File List Source says, and Automatic reads the
        // library for a person's or a schedule's run and walks the disk for any other. A
        // trigger's launch folded into a person's queued job would miss a file no scan has
        // read, so neither collapse below joins two kinds of start. The origins decide, never
        // the labels.
        //
        // A delayed launch joins only a job that waits as well and can still wait long enough.
        // A queued job nobody delayed, or one at the end of its wait, would start before this
        // launch's files settle.
        //
        // A launch whose caller finished writing its files makes the job it joins vouch for
        // them, so it joins no job that names other files beside them.
        $startsByPerson = TaskExecutionContext::isPersonOrScheduleSource($origin);
        $handsOver = $writerHandover && $targetPaths !== [];
        $mayJoin = fn(TaskJob $queued): bool => ($definition->isSystemTask() || TaskExecutionContext::isPersonOrScheduleSource($queued->origin) === $startsByPerson)
            && $this->waitsLongEnough($queued)
            && !($startsByPerson && $this->notBefore === null && self::stillWaits($queued))
            && (!$handsOver || count($queued->targetPaths) === count($targetPaths));

        // Collapse an exact repeat: the same task, the same paths and the same options,
        // already waiting in the queue. Without it, every press of a scan control while a
        // scan runs stacks another identical job. Disabling the button prevents that and
        // also blocks the legitimate case of lining a different scan action up. Making the
        // repeat idempotent here rather than in the browser covers every caller: a second
        // tab, the API, the CLI and a schedule firing.
        //
        // It applies only when this launch would have to wait anyway. A launch that can
        // start now has nothing to collapse into, and treating it as a duplicate would
        // swallow work the user can see is not running.
        if ($shouldQueue && $validatedPlan === []) {
            $exactDupResult = $this->taskQueueRepository
                ->findQueuedDuplicateJob($taskKey, $targetPaths, $jobOptions, $mayJoin)
                ->log($this->resultHandler, __METHOD__);
            $existingJobId = $exactDupResult->isSuccess() ? $exactDupResult->getValue() : 0;

            if ($existingJobId > 0 && !$this->foldsInto($existingJobId, $taskKey, $scanPreset, $origin, $handsOver)) {
                $existingJobId = 0;
            }

            if ($existingJobId > 0) {
                if (isset($input['target_summary'])) {
                    $this->taskJobLifecycleRepository->updateTargetSummary($existingJobId, Cast::toString($input['target_summary']))
                        ->log($this->resultHandler, __METHOD__);
                }
                $this->logger->verbose(sprintf('Reused queued job #%3$d for %1$s because the same work is already queued for %2$s paths.', LogText::name($definition->getLabel()), CountFormatter::format(count($targetPaths)), $existingJobId), LogCategory::forClass(self::class));

                return Result::successWithArray([
                    'job_id' => $existingJobId,
                    'status' => 'queued',
                    'task_key' => $taskKey,
                    'target_paths' => $targetPaths,
                    'trigger_source' => $triggerSource,
                    'queued_only' => true,
                    'deduplicated' => true,
                ], 'Duplicate launch collapsed into existing queued job #' . $existingJobId . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
        }

        // Collapse a webhook storm. When this request would queue behind the same task
        // already touching this file, as it does when Sonarr re-fires a hook, and an
        // identical single-file request is already waiting in the queue, return that pending
        // job instead of stacking another duplicate run. The work is still guaranteed,
        // because the queued job re-processes the file once the current run finishes. A
        // multi-path batch is never collapsed, because its overlap may be partial, and no
        // request is dropped without a record.
        //
        // A launch carrying its caller's plan is never collapsed. The plan says what to do
        // with the file, so a second move of one file to another folder is new work, and
        // folding it into the first move would report success for a move nobody records.
        // An edit-tracks preset launch compiles its plan here rather than carrying one, so
        // a preset storm still collapses, but only into a job holding the same compiled plan.
        if ($shouldQueue && $activePathConflict && count($targetPaths) === 1 && $rawPlan === []) {
            $dupResult = $this->taskQueueRepository
                ->findQueuedJobForPath($targetPaths[0], [$taskKey], $validatedPlan, $jobOptions, $mayJoin)
                ->log($this->resultHandler, __METHOD__);
            $existingJobId = $dupResult->isSuccess() ? $dupResult->getValue() : 0;
            if ($existingJobId > 0 && $this->foldsInto($existingJobId, $taskKey, $scanPreset, $origin, $handsOver)) {
                $this->logger->verbose(sprintf('Reused queued job #%3$d for %1$s because the same work is already queued for %2$s.', LogText::name($definition->getLabel()), $targetPaths[0], $existingJobId), LogCategory::forClass(self::class));
                return Result::successWithArray([
                    'job_id' => $existingJobId,
                    'status' => 'queued',
                    'task_key' => $taskKey,
                    'target_paths' => $targetPaths,
                    'trigger_source' => $triggerSource,
                    'queued_only' => true,
                    'deduplicated' => true,
                ], 'Duplicate request collapsed into existing queued job #' . $existingJobId . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
        }

        // The job a launch queues, which a scan that owes folders queues inside the transaction that found
        // no waiting scan of its kind, see docs/TASK_ENGINE.md "One waiting scan of each kind".
        $createJob = fn(): Result => $this->taskJobLifecycleRepository->createJob([
            'preset_snapshots' => $this->presetSnapshots($presets),
            'task_key' => $taskKey,
            'status' => 'queued',
            'percent' => 0,
            'queue_message' => match (true) {
                in_array('task_conflict', $queueReasons, true) => 'Waiting for a conflicting task to finish.',
                default => null,
            },
            'target_paths' => $targetPaths,
            'media_file_id' => $mediaFileId,
            'trigger_source' => $triggerSource,
            'origin' => $origin,
            // A declaration with no named paths vouches for nothing. The registry matches
            // the paths the launch named, so an empty list would record a true that can
            // never match, and it is not persisted without them.
            'writer_handover' => $writerHandover && $targetPaths !== [],
            'not_before' => $this->notBefore ?? '',
            'target_summary' => $targetSummary,
            'schedule_id' => $scheduleId,
            'retry_of_job_id' => $retryOfJobId,
            'real_run_of_job_id' => $realRunOfJobId,
            'options' => $jobOptions,
            'plan' => $validatedPlan,
            'plan_from_draft' => $planFromDraft,
            'plan_entry_folder' => $planClass !== null && is_a($planClass, PlanReadInPagesInterface::class, true)
                ? static fn(array $entry): ?string => $planClass::folderOfEntry($validatedPlan, Cast::toStringKeyedArray($entry))
                : null,
            'result_snapshot' => $definition->getResultSnapshot(),
            'result_columns' => $definition->getResultColumns(),
        ])->log($this->resultHandler, __METHOD__);

        // A scan that has to wait adds its folders to a scan of the same kind already waiting,
        // so a burst of imports, changes, and presses leaves one waiting scan, whose folders wait
        // in scan_owed_folders, see docs/TASK_ENGINE.md "One waiting scan of each kind". A
        // schedule, a retry, and a Run for Real keep a run of their own, because their records
        // name it. A scan that may start now still keeps its folders there until a worker starts
        // it, because a full queue can leave it waiting, and the launches after it join it then.
        $owesFolders = $validatedPlan === [] && $scanPreset !== null && $targetPaths !== []
            && $retryOfJobId === 0 && $realRunOfJobId === 0 && !TaskExecutionContext::isScheduleSource($origin);
        $queuedByJoin = 0;
        if ($owesFolders && $shouldQueue) {
            $joined = $this->owedFolders->findOrQueueWaitingScan(new QueuedScanJoin(
                taskKey: $taskKey,
                paths: $targetPaths,
                options: $jobOptions,
                presetIds: $presetIds,
                source: $triggerSource,
                byPerson: TaskRunEventRecorder::isStartedByPerson($origin),
                handsOver: $handsOver,
                notBefore: $this->notBefore ?? '',
                onlySource: Cast::toBool($input[self::JOINS_OWN_SOURCE_INPUT] ?? false) ? $triggerSource : null,
                mayJoin: $this->waitsLongEnough(...),
                outsideLibraries: $this->libraryPathGuard->pathsOutsideLibrary($targetPaths) !== [],
            ), $createJob)->log($this->resultHandler, __METHOD__);
            // A join that failed queues the launch's own scan below, as one that found none did.
            $joinedScan = $joined->isSuccess() ? $joined->getValue() : null;
            if ($joinedScan !== null && $joinedScan->queued) {
                $queuedByJoin = $joinedScan->jobId;
            } elseif ($joinedScan !== null && $joinedScan->jobId > 0) {
                if ($joinedScan->startMoved) {
                    $this->announceLaterStart($joinedScan->jobId, $taskKey);
                }
                $this->logger->verbose(sprintf(
                    '%s %s to queued job #%d for %s.',
                    $joinedScan->grew ? 'Added' : 'Found',
                    CountFormatter::withNoun(count($targetPaths), 'path', 'paths'),
                    $joinedScan->jobId,
                    LogText::name($definition->getLabel()),
                ), LogCategory::forClass(self::class));

                return Result::successWithArray([
                    'job_id' => $joinedScan->jobId,
                    'status' => 'queued',
                    'task_key' => $taskKey,
                    'target_paths' => $targetPaths,
                    'trigger_source' => $triggerSource,
                    'queued_only' => true,
                    'deduplicated' => !$joinedScan->grew,
                    'joined' => true,
                ], 'Scan paths joined queued job #' . $joinedScan->jobId . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
        }

        $jobCreateResult = $queuedByJoin > 0 ? Result::successWithInt($queuedByJoin, 'Queued as the waiting scan of its kind.', LogLevel::Debug) : $createJob();

        // A no-op is a second Run for Real of a dry run that already has its real run, whose
        // answer names that run, and nothing was written.
        if ($jobCreateResult->isFailureOrNoOp()) {
            return $jobCreateResult;
        }

        $jobId = $jobCreateResult->getValue();
        // The new waiting scan's folders move into scan_owed_folders, so the launches of its kind
        // that follow add theirs to it. A scan a worker claimed meanwhile keeps them.
        if ($owesFolders && $queuedByJoin === 0) {
            $this->owedFolders->holdFoldersOf($jobId, $triggerSource)->log($this->resultHandler, __METHOD__);
        }

        // A deferred launch, such as a background hygiene scan, skips the synchronous
        // Mercure publish and the inline queue drain. Neither immediacy nor a live push is
        // needed at enqueue time, and both stall a GET render when the hub is unreachable.
        // The job starts on the next natural drain.
        $deferred = $this->deferDrainAndPublish || $this->notBefore !== null;

        if (!$deferred) {
            $this->mercurePublisher->publishJobQueued($jobId, $taskKey, 'queued')
                ->log($this->resultHandler, __METHOD__);

            // Drain the queue: claim and spawn a worker subprocess for every job eligible
            // right now, this job when there is capacity, plus any job stranded by a crashed
            // worker, whose path reconcileOrphanedActiveJobs() above already freed.
            // QueuedJobGate enforces the parallel limit, the global worker cap and per-path
            // exclusivity, so this loop stops when capacity is exhausted. An over-capacity
            // job stays 'queued' and is drained later by a finishing worker, because
            // TaskWorkerService chains into it.
            $this->drainQueuedJobs();
        }

        // Report the job's real state after the drain rather than assuming it. Under a
        // capacity race a launch-now decision can still end up queued, and the reverse. The
        // job exists in the database either way and is never dropped. A deferred launch
        // never drained, so its job is 'queued'.
        $launchedNow = false;
        if (!$deferred) {
            $statusResult = $this->taskJobRepository->getById($jobId)->log($this->resultHandler, __METHOD__);
            if ($statusResult->isSuccess()) {
                $launchedNow = in_array($statusResult->getValue()->status, ['starting', 'running'], true);
            } else {
                $launchedNow = !$shouldQueue;
            }
        }

        if ($launchedNow) {
            $this->logger->info('Launched job #' . $jobId . ' for ' . LogText::name($definition->getLabel()) . '.', LogCategory::forClass(self::class));
        } elseif ($this->notBefore !== null) {
            $this->logger->info(sprintf('Queued job #%d for %s. It starts after %s.', $jobId, LogText::name($definition->getLabel()), $this->notBefore), LogCategory::forClass(self::class));
        } elseif ($this->deferDrainAndPublish) {
            $this->logger->info(sprintf('Queued job #%d for %s. It waits for the next drain of the queue.', $jobId, LogText::name($definition->getLabel())), LogCategory::forClass(self::class));
        } else {
            $this->logger->info(sprintf(
                'Queued job #%d for %s. It is waiting because %s.',
                $jobId,
                LogText::name($definition->getLabel()),
                $queueReasons === [] ? 'worker capacity is full, or another job holds its files or a folder around them' : implode('; ', array_map(
                    static fn(string $reason): string => match ($reason) {
                        'active_path_conflict' => 'another job is using the same path',
                        'task_conflict' => 'a conflicting task is running',
                        'active_count' => 'another run of this task is active',
                        'parallel_limit' => 'this task has reached its parallel limit',
                        'global_worker_cap' => 'all worker slots are occupied',
                        'work_pause' => 'Tabularr is being updated or compacts its database',
                        default => 'worker capacity is full',
                    },
                    array_values(array_unique($queueReasons)),
                )),
            ), LogCategory::forClass(self::class));
        }

        $payload = [
            'job_id' => $jobId,
            'status' => $launchedNow ? 'starting' : 'queued',
            'task_key' => $taskKey,
            'target_paths' => $targetPaths,
            'trigger_source' => $triggerSource,
            'preset_ids' => $presetIds,
            'queued_only' => !$launchedNow,
        ];
        if ($skippedFiles !== []) {
            $payload['skipped_files'] = $skippedFiles;
        }
        if ($leftFiles !== []) {
            $payload['left_files'] = $leftFiles;
        }
        if ($removedTracks !== []) {
            $payload['removed_tracks'] = $removedTracks;
        }
        if ($firstScanPending !== []) {
            $payload['first_scan_warning'] = TaskFirstScanGate::noticeMessage($firstScanPending);
        }
        $compileSuffix = $compileSummary === '' ? '' : ' ' . $compileSummary;
        if ($this->notBefore !== null) {
            $payload['not_before'] = $this->notBefore;

            return Result::successWithArray($payload, 'The task is queued and starts after ' . $this->notBefore . '.' . $compileSuffix, LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $message = match (true) {
            $launchedNow                => 'The task is launched.',
            $this->deferDrainAndPublish => 'The task is queued and starts on the next drain of the queue.',
            default                     => 'The task is queued and starts when capacity frees.',
        };

        return Result::successWithArray(
            $payload,
            $message . $compileSuffix,
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Enqueue a job without the synchronous Mercure publish or the inline queue drain, the
     * two expensive parts of {@see launch()} for a caller that needs neither immediacy nor a
     * live progress push.
     *
     * The job and queue row are created as {@see launch()} creates them, and only the
     * publish and worker-spawn tail is skipped, so the job starts on the next natural drain:
     * a later user {@see launch()}, a worker pass through TaskWorkerService, or a scheduler
     * tick, all of which call drainQueuedJobs and QueuedJobGate. It is engine plumbing
     * rather than a task option, so it does not touch the #[Task] defaults, TaskRunOptions
     * or the settings tiers, and every other caller keeps its behavior.
     *
     * @param array<string, mixed> $input
     * @return Result<mixed>
     */
    public function launchDeferred(array $input): Result
    {
        try {
            $this->deferDrainAndPublish = true;
            return $this->launch($input);
        } finally {
            $this->deferDrainAndPublish = false;
        }
    }

    /**
     * Enqueue a job that no drain may claim until `$delaySeconds` have passed.
     *
     * A directory notification is the caller. It names a folder rather than a file, so
     * {@see \App\Library\FileUse\WriterHandoverRegistry} cannot vouch for anything
     * under it, and the file the notification was about is the one file too fresh for
     * {@see \App\Library\FileUse\Probes\MtimeRecencyProbe} to allow. Waiting out
     * the hot window is what makes the run find it.
     *
     * The wait lives on the `jobs` row, so it survives a restart of every process
     * involved: the scheduling duty drains the queue each tick and picks the job up within
     * one tick of it falling due. A repeat of the same notification extends the waiting
     * job rather than adding another, through the exact-duplicate collapse in
     * {@see launch()}.
     *
     * It is engine plumbing, like {@see launchDeferred()}, so it touches no `#[Task]`
     * default, no {@see \App\Tasks\Execution\TaskRunOptions} key and no settings
     * tier, and it is never read from a request.
     *
     * @param array<string, mixed> $input
     * @return Result<mixed>
     */
    public function launchDelayed(array $input, int $delaySeconds): Result
    {
        try {
            // The queue reads a wait farther ahead than the limit as a clock that was set back.
            $this->notBefore = DbClock::fromTimestamp(time() + min(max(0, $delaySeconds), SettingsRegistry::TASK_LAUNCH_DELAY_LIMIT_SECONDS));
            return $this->launch($input);
        } finally {
            $this->notBefore = null;
        }
    }

    /**
     * Launches as {@see launch()} does, after it brings forward to now each run of the task that
     * waits for a later start, such as the run Tabularr queues by itself for after the startup wait.
     *
     * A save, a restore, or a settings import that a person made calls it for the work the change
     * left, because that person waits for no delay Tabularr chose for itself: the run that waited
     * starts now and the launch joins it, or the launch queues a run of its own beside it when its
     * options differ. Without it the launch would join the waiting run and start only when the
     * wait ends.
     *
     * @param array<string, mixed> $input
     * @return Result<mixed>
     */
    public function launchNow(array $input): Result
    {
        $woken = $this->wakeWaitingRuns(Cast::toString($input['task_key'] ?? ''), DbClock::now(), self::BROUGHT_FORWARD_LINE)
            ->log($this->resultHandler, __METHOD__);
        $launched = $this->launch($input);
        // A launch that joins a waiting run returns before it drains the queue, so the run brought
        // forward is started here rather than at the background runner's next drain.
        if ($woken->isSuccess() && $woken->getValue() > 0) {
            $this->startWaitingRuns();
        }

        return $launched;
    }

    /**
     * Brings the start of each run of the task that waits in the queue forward to `$notBefore`, as
     * {@see TaskQueueRepository::wakeWaitingRuns()} does, and announces each run it changed with
     * `$line`, because a run that waits for its start time has no card or count on any page until
     * its start comes, and a run brought forward to now shows them at once, even when it then
     * waits behind another run. Starting the runs is the caller's part.
     *
     * @param string $notBefore The instant the runs start, as canonical naive-UTC text.
     * @return Result<int> How many runs start sooner.
     */
    public function wakeWaitingRuns(string $taskKey, string $notBefore, string $line): Result
    {
        $woken = $this->taskQueueRepository->wakeWaitingRuns($taskKey, $notBefore, $line);
        if ($woken->isFailure()) {
            return $woken;
        }
        foreach ($woken->getValue() as $jobId) {
            $this->mercurePublisher->publishJobQueued($jobId, $taskKey, JobLifecycle::Queued->value, 0, DisplayUtils::stripColor($line))
                ->log($this->resultHandler, __METHOD__);
        }

        return Result::successWithInt(count($woken->getValue()), 'Waiting runs brought forward.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Moves the start of each run Tabularr started by itself that still waits in the queue to the end of
     * the startup wait, `$seconds` from now, as {@see TaskQueueRepository::holdForStartupWait()} says, and
     * announces each, because a run whose start had come had a card and a count.
     *
     * @return Result<int> How many runs wait for it now.
     */
    public function holdForStartupWait(int $seconds): Result
    {
        $held = $this->taskQueueRepository->holdForStartupWait(DbClock::fromTimestamp(time() + max(0, $seconds)));
        if ($held->isFailure()) {
            return $held;
        }
        foreach ($held->getValue() as $jobId => $taskKey) {
            $this->announceLaterStart($jobId, $taskKey);
        }

        return Result::successWithInt(count($held->getValue()), 'Waiting runs held for the startup wait.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Lets each run start now that the startup wait alone still holds, once the wait has ended, and starts
     * those the queue allows. The wait ends by the monotonic clock and a run's start is a time of day, so
     * the two differ only after a change of the clock.
     *
     * @return Result<int> How many runs start sooner.
     */
    public function endStartupWait(): Result
    {
        $released = $this->taskQueueRepository->endStartupWait(DbClock::now());
        if ($released->isFailure()) {
            return $released;
        }
        foreach ($released->getValue() as $jobId => $taskKey) {
            $this->mercurePublisher->publishJobQueued($jobId, $taskKey, JobLifecycle::Queued->value)->log($this->resultHandler, __METHOD__);
        }
        if ($released->getValue() !== []) {
            $this->startWaitingRuns();
        }

        return Result::successWithInt(count($released->getValue()), 'Runs the startup wait held released.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * {@see self::FILES_UNREAD} for a read that failed, with the read as its cause.
     *
     * @param Result<mixed> $read
     * @return Result<never>
     */
    private static function filesUnread(Result $read): Result
    {
        return Result::databaseFailure(self::FILES_UNREAD)
            ->withFailureReason(MessageAudience::Reader)
            ->withCategory(LogCategory::forClass(self::class))
            ->withCause($read);
    }

    /**
     * The sentence refusing a write into $folder, or null when the app may write there. The
     * policy reads the spelling, and the boundary then asks the disk for another name.
     */
    private function destinationRefusal(string $folder): ?string
    {
        $verdict = $this->writePolicy->verdictFor($folder);
        if ($verdict->isRefused()) {
            return $verdict->message;
        }

        return AppFileBoundary::diskRefusal($folder, $this->config);
    }

    /**
     * @param list<\App\Tasks\Execution\Models\TaskPreset> $presets
     * @return list<array<string, mixed>>
     */
    private function presetSnapshots(array $presets): array
    {
        $snapshots = [];
        foreach ($presets as $preset) {
            $snapshots[] = [
                'source_preset_id' => $preset->id,
                'preset_name' => $preset->presetName,
                'task_key' => $preset->taskKey,
                'options' => $preset->options,
            ];
        }
        return $snapshots;
    }

    /**
     * Resume any pending work after a boot or a crash. It reconciles the orphaned active
     * jobs first, because a reboot leaves jobs stuck in 'running' with a dead worker PID,
     * and flipping them terminal frees their path locks. It then drains the queue, so every
     * eligible queued job gets a worker spawned.
     *
     * Nothing else drains the queue without a trigger. {@see launch()} drains when a user
     * launches a task, a finishing worker chains through TaskWorkerService, and the
     * scheduler drains as a side effect of firing a due schedule. A box that reboots with
     * jobs already queued, or queued behind a job that was running when it went down, would
     * otherwise sit idle: the queued jobs never start and the killed job shows 'running'
     * forever. The scheduler calls this every tick, so pending tasks are picked up within
     * one tick of boot, with no web request and no schedule needing to be due. It reuses the
     * drain and eligibility path {@see launch()} uses, through {@see QueuedJobGate}, so the
     * two cannot diverge.
     */
    public function resumePendingJobs(): void
    {
        if (ProcessSwitch::Jobs->isOff()) {
            return;
        }

        $this->taskJobLifecycleRepository->reconcileOrphanedActiveJobs(true)
            ->log($this->resultHandler, __METHOD__);
        foreach ($this->queuedJobGate->postponeRunsWithoutMemory() as $jobId => $taskKey) {
            $this->announceLaterStart($jobId, $taskKey);
        }
        $this->drainQueuedJobs();
    }

    /**
     * Starts a worker for each queued job that can run now, without the sweep of orphaned runs
     * {@see resumePendingJobs()} runs first.
     *
     * A stop that ends a run's worker calls it, because a worker that is killed never chains
     * into the next run as a finishing worker does, so a run queued behind the stopped one, such
     * as the real run Run for Real launches, would otherwise wait for the background runner's
     * next sweep. A server that runs no jobs starts nothing.
     */
    public function startWaitingRuns(): void
    {
        if (ProcessSwitch::Jobs->isOff()) {
            return;
        }

        $this->drainQueuedJobs();
    }

    /**
     * Claim and spawn a worker subprocess for each queued job eligible to run right now,
     * bounded by the global worker cap. Every eligibility rule, the parallel limit, the cap
     * and per-path exclusivity, lives in {@see QueuedJobGate}, shared with the in-process
     * worker drain so the two cannot diverge.
     */
    private function drainQueuedJobs(): void
    {
        $maxIterations = max(1, $this->config->maxParallelTasks());
        $taskKeys = $this->queuedJobGate->allTaskKeys();

        for ($i = 0; $i < $maxIterations; $i++) {
            // workerPid 0, because the real subprocess PID is written after launch. A job
            // sitting in 'starting' with pid 0 is protected by the reconcile grace window,
            // so it is never reaped before its worker registers a PID.
            $claimed = $this->queuedJobGate->claimNextEligible($taskKeys, 0);
            if ($claimed === null) {
                break;
            }
            $this->startClaimed($claimed);
        }
    }

    /**
     * Spawns a worker subprocess for a job {@see QueuedJobGate} has already claimed, and
     * answers whether one started. A failed spawn returns the job to the queue rather than
     * leaving it at 'starting' with no worker, and a later drain retries it. A task worker
     * that must not run the job itself, such as a script job, hands it here.
     */
    public function startClaimed(TaskJob $claimed): bool
    {
        $launcherResult = $this->taskWorkerLauncher->launch($claimed->id)->log($this->resultHandler, __METHOD__);
        if ($launcherResult->isFailure()) {
            $this->taskQueueRepository->requeueClaimedJob($claimed->id)->log($this->resultHandler, __METHOD__);
            $this->logger->warning('Failed to spawn the worker for queued task run #' . $claimed->id . '; returned to queue: ' . $launcherResult->getMessage(), LogCategory::forClass(self::class));
            return false;
        }

        // Read at once, while the worker that was just spawned still has the pid. The same write
        // says that this launcher's part is done. A spawn that reports no pid, as on Windows,
        // records no worker, so a worker that claimed the run and handed it over here is not
        // taken for the run's worker after it exits, and the new worker records itself.
        $worker = ProcessIdentity::of($launcherResult->getValue());
        $this->taskJobLifecycleRepository->recordStartedWorker($claimed->id, $worker)->log($this->resultHandler, __METHOD__);

        // Advance the UI from 'queued' to 'starting' immediately. The claim already set
        // 'starting', and this publishes the transition for live listeners.
        $this->mercurePublisher->publishJobQueued($claimed->id, $claimed->taskKey, 'starting')
            ->log($this->resultHandler, __METHOD__);

        return true;
    }

    /**
     * Tells the open pages that a run's start moved later. A run whose start had come while it
     * waited behind another run has a card in Active Now, a chip, and a place in the top bar's
     * count, which each page drops once it reads itself again, so the run is gone from them at
     * once rather than at the next read. A launch made while a page renders announces nothing,
     * because such a launch sends no live update at all.
     */
    private function announceLaterStart(int $jobId, string $taskKey): void
    {
        if ($this->deferDrainAndPublish) {
            return;
        }
        $this->mercurePublisher->publishJobStartMoved($jobId, $taskKey)->log($this->resultHandler, __METHOD__);
    }

    /**
     * Whether a queued job waits for a start that is still ahead, as a run Tabularr queued for after
     * the startup wait does. A person's or a schedule's launch joins no such job, because joining it
     * would hold their run until the job's start.
     */
    private static function stillWaits(TaskJob $queued): bool
    {
        $startsAt = $queued->notBefore === null ? null : DbClock::parse($queued->notBefore);

        return $startsAt !== null && $startsAt > time();
    }

    /** Whether a queued job can wait until this launch's files settle. Every job can for a launch with no wait. */
    private function waitsLongEnough(TaskJob $queued): bool
    {
        if ($this->notBefore === null) {
            return true;
        }
        $queuedAt = DbClock::parse($queued->queuedAt);
        if ($queued->notBefore === null || $queuedAt === null) {
            return false;
        }

        return $queued->notBefore >= $this->notBefore
            || DbClock::fromTimestamp($queuedAt + SettingsRegistry::WEBHOOK_DIRECTORY_SETTLE_CAP_SECONDS) >= $this->notBefore;
    }

    /**
     * Whether a launch folds into a job that waits. A delayed launch pushes the job's instant out
     * to cover its files too, and one whose caller finished writing makes the job vouch for them.
     * A person's scan takes the job over, so the bulk-deletion guard judges it as theirs. A launch
     * queues its own job where the job cannot take that, such as when it has just started.
     */
    private function foldsInto(int $jobId, string $taskKey, ?string $scanPreset, string $origin, bool $handsOver): bool
    {
        if ($this->notBefore !== null) {
            $extended = $this->taskQueueRepository
                ->deferQueuedJob($jobId, $this->notBefore, SettingsRegistry::WEBHOOK_DIRECTORY_SETTLE_CAP_SECONDS)
                ->log($this->resultHandler, __METHOD__);
            if ($extended->isFailure() || !$extended->getValue()->joins()) {
                return false;
            }
            if ($extended->getValue() === QueuedJobDeferral::Moved) {
                $this->announceLaterStart($jobId, $taskKey);
            }
        }
        if ($handsOver) {
            $renewed = $this->taskJobLifecycleRepository->renewHandover($jobId)->log($this->resultHandler, __METHOD__);
            if ($renewed->isFailure() || $renewed->getValue() === 0) {
                return false;
            }
        }
        if ($scanPreset === null || !TaskRunEventRecorder::isStartedByPerson($origin)) {
            return true;
        }
        $taken = $this->taskJobLifecycleRepository->takeOverQueuedJob($jobId, $origin)
            ->log($this->resultHandler, __METHOD__);

        return $taken->isSuccess() && $taken->getValue() > 0;
    }

    /**
     * A launch that a step stopped. A refusal is logged by whoever launched, at notice where a
     * person reads the answer, and any other failure is logged here.
     *
     * @template T
     * @param Result<T> $failure
     * @return Result<T>
     */
    private function refusedLaunch(Result $failure): Result
    {
        return $failure->isInvalidArgumentFailure() ? $failure : $failure->log($this->resultHandler, __METHOD__);
    }
}

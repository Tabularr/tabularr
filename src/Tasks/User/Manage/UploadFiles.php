<?php

declare(strict_types=1);

namespace App\Tasks\User\Manage;

use App\Config\Config;
use App\Config\LibraryPathSpelling;
use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionRunWatch;
use App\Core\Files\FileTransfer;
use App\Core\Files\ProgramFiles;
use App\Core\Files\TransferOptions;
use App\Core\Files\UploadStaging;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Access\LibraryPathGuard;
use App\Library\Cleanup\TrashFileMover;
use App\Library\Cleanup\TrashFolder;
use App\Library\Files\DeleteReason;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\TrashCopyRole;
use App\Library\Paths\TitlePathResolver;
use App\Library\Services\LiveFileRegistrar;
use App\Library\TitleTags\TitleTagPolicyService;
use App\MediaInfo\History\MediaInfoHistory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Contracts\ProvidesOwnFilesInterface;
use App\Tasks\Batch\Contracts\RunCompletionProcessorInterface;
use App\Tasks\Batch\Locking\FileMutationClaim;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Plans\FileOperationNamePlanner;
use App\Tasks\Plans\PlanDestinationsOfRun;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\Plans\UploadConflictPolicy;
use App\Tasks\Plans\UploadEntry;
use App\Tasks\Plans\UploadPlan;
use App\Tasks\Scripts\ScriptTaskMasterSwitch;

/**
 * Receives files a browser is uploading into one library folder, and registers each one
 * once it is in place. See docs/BROWSER_UPLOAD.md.
 *
 * The run starts when the upload does. {@see provideFiles()} waits for each file's staging
 * file to be complete, reporting the bytes that have arrived, and renames it onto its real
 * name. The files that made it in then go through the batch like discovered files, so each
 * is registered through `OutputKind::AddIndependent`, gains a history row and appears in
 * the Media Table. A file that never finished arriving is discarded and counted as
 * failed.
 *
 * While script tasks are off, a plan that names a program ({@see ProgramFiles}) installs
 * nothing, because the switch can go off between the launch and the run.
 *
 * A name already taken at install time is replaced only when the plan says
 * `UploadConflictPolicy::Replace`, and never when it is a folder. With `trash_replaced` the
 * file there goes to the trash first, and the upload of it is discarded when the trash
 * refuses it. Without it the upload overwrites the file. The replaced file's row is retired
 * as `DeleteReason::UPLOAD_REPLACED`, with its trash path when it has one, before the upload
 * registers, so the new bytes get their own row and the old one stays in the history.
 *
 * Replace claims the file it replaces through the run's {@see FileMutationClaim}, keyed on
 * that file's `media_file_id` as a mutating task's claim is. The upload therefore waits for
 * a conversion or remux that is changing the file. A file still held after
 * `tasks.file_lock_timeout_seconds` is left alone, and the upload of it is discarded.
 *
 * Canceling the task stops the worker outright, so the chunk endpoint and the cancel
 * endpoint delete what this run would have. A staging file nothing deletes is swept a day
 * later by {@see \App\Core\Files\OrphanedOutputTempSweeper}.
 *
 * It is declared `mutatesFiles: false` although Replace overwrites a file. The flag is per
 * task, so it would put every entry through the per-path launch checks, and most entries
 * are new names. The replaced files get their own checks instead. The claim above waits for
 * a task changing one, and {@see \App\Web\Services\UploadPlanBuilder} refuses one that a
 * title-tag safety policy protects before a byte is sent. The in-use check and the
 * processed memory are off, because the files are this run's own output.
 *
 * @return Result<ProcessOutcome>
 */
#[ReadsConnections(through: [ConnectionRunWatch::class])]
#[Task(
    key                       : 'b985d9d8',
    label                     : 'Upload Files',
    writesFiles               : true,
    schedulable               : Schedulable::NeedsAPlan,
    description               : 'Files uploaded from a browser are received in a library folder.',
    changeVerb                : 'uploaded',
    icon                      : 'fa-upload',
    category                  : 'manage',
    // A subtitle, an artwork file or a video are all uploads. The in-use probe would see
    // the file this run renamed into place, and the processed memory would skip a
    // file uploaded again under a name it had before.
    defaults                  : [
        'include_extensions' => [],
        // These files arrive from the browser and this run waits for each upload to finish.
        'check_file_use' => false,
        'skip_processed' => false,
        'run_time_limit_seconds' => 0,
    ],
    // Each upload waits on its own browser, so two tabs uploading at once must both run.
    allowDuplicateWhileRunning: true,
    parallelLimit             : 4,
    offersUndo              : false,
    mutatesFiles              : false,
    // A final path does not exist until the upload arrives. Resolving it as a stale target
    // would map it onto whatever file last lived under that name.
    resolvesStaleTargets      : false,
    planClass                 : UploadPlan::class,
    requiresPlan              : true,
    // The plan is the input, and only the upload dialog can author one. See MoveFiles.
    sharedOptions             : false,
)]
class UploadFiles extends AbstractBatchProcessor implements ProvidesOwnFilesInterface, RunCompletionProcessorInterface
{
    /** @var (callable(int): void)|null */
    private $sleeper;

    /**
     * The paths this run renamed into place. Reset by {@see provideFiles()}, which runs
     * once per run, because the processor is a long-lived singleton.
     *
     * @var list<string>
     */
    private array $installedPaths = [];

    /**
     * The installed paths that replaced a file, each with where the replaced file went in
     * the trash, or null when it was overwritten.
     *
     * @var array<string, string|null>
     */
    private array $replacedPaths = [];

    /** @var array<string, string> The trash path of each replaced file the library did not list, by the key of its path. */
    private array $unlistedReplaced = [];

    /** The plan's destinations grouped by folder, built once for the run's plan. */
    private ?PlanDestinationsOfRun $planDestinations = null;

    /** @param (callable(int): void)|null $sleeper Waits between checks, in microseconds. */
    public function __construct(
        Config                                    $config,
        LoggerInterface                           $logger,
        ResultHandler                             $resultHandler,
        private readonly TaskPlanRegistry         $taskPlanRegistry,
        private readonly LibraryPathGuard         $libraryPathGuard,
        private readonly LibraryRegistry          $libraryRegistry,
        private readonly LibraryChangeBroadcaster $libraryChangeBroadcaster,
        private readonly FileTransfer             $fileTransfer,
        private readonly UploadStaging            $uploadStaging,
        private readonly ProcessState             $processState,
        private readonly LiveFileRegistrar        $liveFileRegistrar,
        private readonly TitlePathResolver        $titlePathResolver,
        private readonly MediaFileRepository      $mediaFileRepository,
        private readonly MediaFileLifecycleRepository $mediaFileLifecycleRepository,
        private readonly TrashFileMover           $trashFileMover,
        private readonly TitleTagPolicyService    $titleTagPolicies,
        private readonly MonotonicClock           $clock,
        private readonly FileOperationNamePlanner $namePlanner,
        private readonly MediaInfoHistory         $mediaInfoHistory,
        private readonly ScriptTaskMasterSwitch   $scriptTasks,
        ?callable                                 $sleeper = null,
    ) {
        parent::__construct($config, $logger, $resultHandler);
        $this->sleeper = $sleeper;
    }

    /** Every provided path goes through the run, so none is settled here. */
    #[\Override]
    public function settledOutcome(string $path): ?ProcessOutcome
    {
        return null;
    }

    #[\Override]
    public function provideFiles(BatchProgressListener $listener, ?FileMutationClaim $claim): array
    {
        $this->installedPaths = [];
        $this->replacedPaths = [];
        $this->unlistedReplaced = [];

        $plan = $this->taskPlanRegistry->getPlan();
        if (!$plan instanceof UploadPlan) {
            $this->logger->error('The upload has no plan to receive files against.', LogCategory::forClass(self::class));
            return [];
        }

        if (!$this->libraryPathGuard->isWithin($plan->destinationDir, $this->libraryPathGuard->libraryRoots())) {
            // Re-checked because a library can leave settings between the launch and now.
            $this->logger->error('Upload refused: ' . LogText::path($plan->destinationDir) . ' is not inside a library.', LogCategory::forClass(self::class));
            $this->discardFrom($plan, 0);
            $this->countFailed(count($plan->entries()));
            return [];
        }

        $program = $this->scriptTasks->isOn() ? null : self::firstProgram($plan);
        if ($program !== null) {
            // Re-checked because the switch can go off between the launch and now.
            $this->logger->error('Upload refused: ' . sprintf(ScriptTaskMasterSwitch::OFF_PROGRAM_UPLOAD, $program), LogCategory::forClass(self::class));
            $this->discardFrom($plan, 0);
            $this->countFailed(count($plan->entries()));
            return [];
        }

        $entries = $plan->entries();
        $total = count($entries);
        $runSize = array_sum(array_map(static fn(UploadEntry $e): int => $e->size, $entries));
        $runBefore = 0;
        foreach ($entries as $position => $entry) {
            $arrived = $this->awaitEntry($plan, $entry, $listener, $runBefore, $runSize);
            $runBefore += $entry->size;
            if ($arrived === null) {
                $this->logger->error(sprintf(
                    'No bytes arrived for %d seconds, so %s that had not finished uploading %s discarded. '
                    . 'The browser tab was probably closed.',
                    SettingsRegistry::UPLOAD_IDLE_TIMEOUT_SECONDS,
                    CountFormatter::withNoun($total - $position, 'file', 'files'),
                    $total - $position === 1 ? 'was' : 'were',
                ), LogCategory::forClass(self::class));
                $this->discardFrom($plan, $position);
                $this->countFailed($total - $position);
                break;
            }
            if (!$arrived) {
                $this->logger->info('The upload was canceled.', LogCategory::forClass(self::class));
                $this->logger->debug('Canceled upload: ' . LogText::name($entry->name), LogCategory::forClass(self::class));
                $this->countFailed(1);
                continue;
            }

            $requestedPath = $entry->path;
            $fitted = $this->namePlanner->fit($requestedPath, ($this->planDestinations ??= new PlanDestinationsOfRun())->of($plan))->log($this->resultHandler, __METHOD__);
            if ($fitted->isFailure() || in_array($fitted->getValue(), $this->installedPaths, true)) {
                $this->logger->error($fitted->isFailure() ? $fitted->getMessage() : 'Two uploaded files have the same fitted name.', LogCategory::forClass(self::class));
                $this->uploadStaging->discard($plan->stagingPathFor($entry));
                $this->countFailed(1);
                continue;
            }
            if (!PathNormalizer::equalsOnDisk($requestedPath, $fitted->getValue()) && file_exists(WindowsLongPath::forPhp($fitted->getValue()))) {
                $this->logger->info('The fitted upload name is already in use, so the upload is skipped.', LogCategory::forClass(self::class));
                $this->logger->debug('Occupied upload destination: ' . $fitted->getValue(), LogCategory::forClass(self::class));
                $this->uploadStaging->discard($plan->stagingPathFor($entry));
                $this->countFailed(1);
                continue;
            }
            $entry = new UploadEntry($entry->index, basename($fitted->getValue()), $fitted->getValue(), $entry->size, $entry->mtime, $entry->keptBoth);
            $installed = $this->install($plan, $entry, $claim);
            if ($installed === null) {
                $this->countFailed(1);
                continue;
            }
            $this->taskPlanRegistry->recordDestination($requestedPath, $installed);
            $this->installedPaths[] = $installed;
        }

        $retired = $this->retireReplacedRows($this->replacedPaths)->log($this->resultHandler, __METHOD__);
        if ($retired->isFailure()) {
            $this->countFailed(count($this->installedPaths));
            return [];
        }

        return $this->registered($this->spelledForTheLibrary($this->installedPaths));
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $realPath = $taskRunFile->getRealPath();
        $entry = $this->taskPlanRegistry->entryForPath($realPath);
        if (!$entry instanceof UploadEntry) {
            $plan = $this->taskPlanRegistry->getPlan();
            foreach ($plan instanceof UploadPlan ? $plan->entries() : [] as $candidate) {
                if (PathNormalizer::equalsOnDisk($realPath, $this->taskPlanRegistry->destinationFor($candidate->path, $candidate->path))) {
                    $entry = $candidate;
                    break;
                }
            }
        }
        if (!$entry instanceof UploadEntry) {
            return Result::logicFailure("The upload has no entry for this file\n" . LogText::path($realPath))->withCategory(LogCategory::forClass(self::class));
        }

        $unlisted = $this->unlistedReplaced[PathNormalizer::onDiskKey($entry->path)] ?? null;
        if ($unlisted !== null) {
            $taskRunFile->addTrashFile(TrashCopyRole::REPLACED, $unlisted, originalPath: $entry->path);
        }

        // The row names the file, so the report says only what happened to it.
        $report = FileReport::summary('Uploaded');
        if (array_key_exists($realPath, $this->replacedPaths)) {
            $report = $report->withDetail(FileReportDetail::text('Replaced the file that was there'));
        } elseif ($entry->keptBoth) {
            $report = $report->withDetail(FileReportDetail::text('Kept both'));
        }

        $report = DestinationReport::withShortenedName($report, $entry->requestedName === null ? $entry->path : dirname($entry->path) . '/' . $entry->requestedName, $realPath);

        $this->logger->info(sprintf('Uploaded %s (%s bytes).', LogText::path($realPath), number_format($entry->size)), LogCategory::forClass(self::class));

        return Result::successWithObject(
            (new ProcessOutcomeBuilder())
                ->markChanged()
                ->report($report)
                ->withOutput(new OutputFile($realPath, OutputKind::AddIndependent))
                ->build(),
        );
    }

    #[\Override]
    public function afterRun(): void
    {
        $plan = $this->taskPlanRegistry->getPlan();
        if (!$plan instanceof UploadPlan || $this->installedPaths === []) {
            return;
        }

        // The two push choices come from the upload dialog, as they do for copy.
        $this->libraryChangeBroadcaster->afterCopy(
            $this->installedPaths,
            $plan->askConnections,
        );
    }

    /**
     * Wait until the entry's staging file is complete, reporting the bytes as they arrive.
     *
     * `$runBefore` is the size of every entry ahead of this one, so the run's share can be
     * reported without asking the disk about files that are already settled.
     *
     * @return bool|null True once it is complete, false when its staging file is gone, and
     *                   null when nothing arrived for the idle timeout.
     */
    private function awaitEntry(
        UploadPlan            $plan,
        UploadEntry           $entry,
        BatchProgressListener $listener,
        int                   $runBefore,
        int                   $runSize,
    ): ?bool {
        $stagingPath = $plan->stagingPathFor($entry);
        $lastReceived = -1;
        $lastActivity = $this->clock->now();

        while (true) {
            if ($this->uploadStaging->isComplete($stagingPath)) {
                return true;
            }

            $received = $this->uploadStaging->receivedBytes($stagingPath);
            if ($received === null) {
                return false;
            }

            if ($received !== $lastReceived) {
                $lastReceived = $received;
                $lastActivity = $this->clock->now();
                $listener->onBytesReceived($entry->path, $received, $entry->size, $runBefore + $received, $runSize);
            } elseif ($this->clock->now() - $lastActivity >= SettingsRegistry::UPLOAD_IDLE_TIMEOUT_SECONDS) {
                return null;
            }

            $this->sleep(SettingsRegistry::UPLOAD_POLL_INTERVAL_MICROS);
        }
    }

    /**
     * Rename a complete staging file onto its real name, and return that name, or null.
     *
     * A file the plan may replace is claimed first. A task changing it would otherwise
     * install its output over the upload when it finishes.
     */
    private function install(UploadPlan $plan, UploadEntry $entry, ?FileMutationClaim $claim): ?string
    {
        $stagingPath = $plan->stagingPathFor($entry);

        $received = $this->uploadStaging->receivedBytes($stagingPath);
        if ($received !== $entry->size) {
            $this->logger->error(sprintf(
                '%s arrived with %d of %d bytes and was discarded.',
                LogText::name($entry->name),
                $received ?? 0,
                $entry->size,
            ), LogCategory::forClass(self::class));
            $this->uploadStaging->discard($stagingPath);
            return null;
        }

        if ($claim === null || $plan->onConflict !== UploadConflictPolicy::Replace || !is_file(WindowsLongPath::forPhp($entry->path))) {
            return $this->moveIntoPlace($plan, $entry);
        }

        $claimPath = $this->spelledForTheLibrary([$entry->path])[0];
        // A row the database did not answer about is logged and the file is claimed by its path
        // alone, which serializes the replacement as well, so the upload is not thrown away.
        $row = $this->mediaFileRepository->findLiveFileByPath($claimPath)->log($this->resultHandler, __METHOD__);
        $mediaFileId = $row->isSuccess() ? RowCast::int($row->getValue()['media_file_id'] ?? null) : 0;
        $this->logger->debug('Claiming ' . LogText::path($entry->path) . ' before the upload replaces it.', LogCategory::forClass(self::class));
        $claimed = $claim->acquire($mediaFileId, $claimPath, $this->config->settingInt('tasks.file_lock_timeout_seconds'));
        $this->resultHandler->log($claimed, __METHOD__);
        if ($claimed->isFailure()) {
            $this->logger->error(sprintf(
                '%s was not replaced, because another task was still changing it: %s',
                LogText::path($entry->path),
                $claimed->getMessage(),
            ), LogCategory::forClass(self::class));
            $this->uploadStaging->discard($stagingPath);
            return null;
        }

        try {
            // The name is asked about again under the claim. The task that held the file may
            // have renamed it, and the upload then takes a free name.
            return $this->moveIntoPlace($plan, $entry);
        } finally {
            $claim->release($mediaFileId, $claimPath);
        }
    }

    /** Put a complete staging file under its real name, and return that name, or null. */
    private function moveIntoPlace(UploadPlan $plan, UploadEntry $entry): ?string
    {
        $stagingPath = $plan->stagingPathFor($entry);

        $replacing = file_exists(WindowsLongPath::forPhp($entry->path));
        if ($replacing && ($plan->onConflict !== UploadConflictPolicy::Replace || is_dir(WindowsLongPath::forPhp($entry->path)))) {
            // The name was free at the launch, or it holds a folder. Whatever took it is
            // not this run's file and is never replaced.
            $this->logger->error('A file named ' . LogText::path($entry->path) . ' appeared during the upload, so the upload was discarded.', LogCategory::forClass(self::class));
            $this->uploadStaging->discard($stagingPath);
            return null;
        }

        // The launch refused the files a safety policy protected then. This asks again, for a
        // policy added while the upload waited or transferred.
        if ($replacing) {
            $protection = $this->titleTagPolicies->protectionFromReplacement($this->spelledForTheLibrary([$entry->path])[0]);
            $this->resultHandler->log($protection, __METHOD__);
            $named = $protection->isFailure() ? null : $protection->getValue();
            if ($protection->isFailure() || $named !== null) {
                $this->logger->error($named === null
                    ? LogText::path($entry->path) . ' was not replaced, because the safety policies could not be read.'
                    : LogText::path($entry->path) . ' was not replaced, because the safety policy "' . LogText::name($named->policyName) . '" protects it.', LogCategory::forClass(self::class));
                $this->uploadStaging->discard($stagingPath);
                return null;
            }
        }

        // The sender's modification time, so the file reads as the one the user has rather
        // than as one made now.
        if ($entry->mtime !== null && !@touch(WindowsLongPath::forPhp($stagingPath), $entry->mtime)) {
            $this->logger->debug('Could not carry the modification time onto ' . LogText::name($entry->name), LogCategory::forClass(self::class));
        }

        $trashFile = null;
        if ($replacing && $plan->trashReplaced) {
            $trashFile = $this->moveReplacedToTrash($entry);
            if ($trashFile === null) {
                $this->uploadStaging->discard($stagingPath);
                return null;
            }
        }

        // A move rather than a rename when a file is there, because only a move can
        // overwrite. The staging file is beside the destination, so either is a same-device
        // rename.
        $renamed = $replacing && $trashFile === null
            ? $this->fileTransfer->move($stagingPath, $entry->path, new TransferOptions(overwrite: true, label: 'upload'))
            : $this->fileTransfer->rename($stagingPath, $entry->path);
        $this->resultHandler->log($renamed, __METHOD__);
        if ($renamed->isFailure()) {
            if ($trashFile !== null) {
                $this->restoreFromTrash($trashFile, $entry->path);
            }
            $this->uploadStaging->discard($stagingPath);
            return null;
        }

        // Clears the marker, and `.tmp/` when this was the last file in it.
        $this->uploadStaging->discard($stagingPath);

        if ($replacing) {
            $this->logger->info(
                'Replaced ' . LogText::path($entry->path) . ' with the uploaded file'
                . ($trashFile === null ? '.' : '; the replaced file is in the trash at ' . LogText::path($trashFile) . '.'),
                LogCategory::forClass(self::class),
            );
            $this->replacedPaths[$entry->path] = $trashFile;
        }

        return $entry->path;
    }

    /**
     * Move the file the upload replaces to the trash, and return where it went, or null
     * when the trash refused it and nothing moved.
     */
    private function moveReplacedToTrash(UploadEntry $entry): ?string
    {
        $target = $this->trashFileMover->resolveTarget($entry->path, TrashFolder::of(self::class));
        $this->resultHandler->log($target, __METHOD__);
        if ($target->isFailure()) {
            $this->logger->error(sprintf(
                '%s was not replaced, because it could not go to the trash: %s',
                LogText::path($entry->path),
                $target->getMessage(),
            ), LogCategory::forClass(self::class));
            return null;
        }

        $trashFile = $target->getValue();
        $moved = $this->trashFileMover->moveToTrash($entry->path, $trashFile);
        $this->resultHandler->log($moved, __METHOD__);
        if ($moved->isFailure()) {
            $this->logger->error(LogText::path($entry->path) . ' was not replaced: ' . $moved->getMessage(), LogCategory::forClass(self::class));
            return null;
        }

        return $trashFile;
    }

    /** Put a trashed file back when the upload could not take its place. */
    private function restoreFromTrash(string $trashFile, string $path): void
    {
        $restored = $this->fileTransfer->move($trashFile, $path, TransferOptions::labeled('restore'));
        $this->resultHandler->log($restored, __METHOD__);
        if ($restored->isFailure()) {
            $this->logger->error(sprintf(
                'The upload could not replace %s, and the file it would have replaced could not be put back. It is in the trash at %s.',
                LogText::path($path),
                LogText::path($trashFile),
            ), LogCategory::forClass(self::class));
        }
    }

    /** The first name in `$plan` that is a program, by the name it lands under or the one the browser sent. */
    private static function firstProgram(UploadPlan $plan): ?string
    {
        foreach ($plan->entries() as $entry) {
            foreach ([$entry->name, $entry->requestedName ?? ''] as $name) {
                if (ProgramFiles::isProgram($name)) {
                    return $name;
                }
            }
        }

        return null;
    }

    /** Discard the staging files of every entry from `$position` on. */
    private function discardFrom(UploadPlan $plan, int $position): void
    {
        foreach (array_slice($plan->entries(), $position) as $entry) {
            $this->uploadStaging->discard($plan->stagingPathFor($entry));
        }
    }

    private function countFailed(int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->processState->incrementTotalFailed();
        }
    }

    /**
     * The paths in the spelling the library stores, which is what a discovered file
     * carries.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    private function spelledForTheLibrary(array $paths): array
    {
        $libraries = $this->libraryRegistry->getLibraries();
        $spelled = [];
        foreach ($paths as $path) {
            $canonical = LibraryPathSpelling::canonicalize($libraries, $path);
            $spelled[] = $canonical === false ? $path : $canonical;
        }

        return $spelled;
    }

    /**
     * Soft-delete the row of each file an upload replaced, recording its trash path when it
     * went to the trash, so Settings → Trash lists it and a restore can find it.
     *
     * Without this the registration below finds the old row live at the same path and
     * hands the new bytes its stale size, mtime and edge hash.
     *
     * @param array<string, string|null> $replaced
     * @return Result<null>
     */
    private function retireReplacedRows(array $replaced): Result
    {
        foreach ($replaced as $path => $trashFile) {
            $row = $this->mediaFileRepository->findLiveFileByPath($this->spelledForTheLibrary([$path])[0])->log($this->resultHandler, __METHOD__);
            if ($row->isFailure()) {
                return Result::databaseFailure('Could not record the replaced upload')->withCause($row);
            }
            $id = RowCast::int($row->getValue()['media_file_id'] ?? null);
            if ($id > 0) {
                $deleted = $this->mediaFileLifecycleRepository->softDeleteFile($id, DbClock::now(), DeleteReason::UPLOAD_REPLACED, $trashFile);
                $this->resultHandler->log($deleted, __METHOD__);
                if ($deleted->isFailure()) {
                    return Result::databaseFailure('Could not record the replaced upload')->withCause($deleted);
                }
                // The replaced version keeps its MediaInfo for a compare, because the next scan
                // of its folder deletes the MediaInfo of every retired version there.
                $this->mediaInfoHistory->keepReplaced($id)->log($this->resultHandler, __METHOD__);
            } elseif ($trashFile !== null) {
                $this->unlistedReplaced[PathNormalizer::onDiskKey($path)] = $trashFile;
            }
        }
        return Result::success();
    }

    /**
     * Register each installed file before the run discovers it.
     *
     * Discovery records a file with no row by its path, and processing then registers it
     * under an id, so the task monitor would list every upload twice. Registered here, the
     * file enters the run like any file a scan already knows. The reconciler's
     * `AddIndependent` then finds this row rather than making another.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    private function registered(array $paths): array
    {
        foreach ($paths as $path) {
            if ($this->liveFileRegistrar->register($path, $this->titlePathResolver->getTitlePath($path)) === null) {
                $this->logger->warning('Could not register ' . LogText::path($path) . ' before processing it.', LogCategory::forClass(self::class));
            }
        }

        return $paths;
    }

    private function sleep(int $micros): void
    {
        if ($this->sleeper !== null) {
            ($this->sleeper)($micros);
            return;
        }

        usleep($micros);
    }
}

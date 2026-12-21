<?php

declare(strict_types=1);

namespace App\Tasks\User\Manage;

use App\Config\Config;
use App\Connections\Registry\ConnectionRunWatch;
use App\Core\Files\AppFileBoundary;
use App\Core\Files\FileTransfer;
use App\Core\Files\OutputRoom;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\MediaManager\FileRecords\KeptFileRecords;
use App\MediaManager\FileRecords\RenamedFilePlace;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Contracts\RecordsMovesForUndoInterface;
use App\Tasks\Batch\Contracts\RestoresPlannedSourcesInterface;
use App\Tasks\Batch\Contracts\RunCompletionProcessorInterface;
use App\Tasks\Batch\Contracts\WritesMovesAheadInterface;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Plans\FileOperationNamePlanner;
use App\Tasks\Plans\ImportEntry;
use App\Tasks\Plans\ImportPlan;
use App\Tasks\Plans\PlanDestinationsOfRun;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\User\Rename\RenameMoveList;

/**
 * Brings files from outside the library in. It is the server half of the desktop shell's
 * drag-in, covered by docs/DESKTOP.md "Drop in". A source is an
 * arbitrary on-disk path. Every destination lands inside a library root and is registered
 * the way a scan registers a file it discovered.
 *
 * It is not Copy Files with a looser guard. Move and copy are authored from the media
 * table, so `FileOpEntry` requires a `media_file_id` and `PlanValidation` rejects an entry
 * without one. That guard is worth keeping for those three tasks, and an import has no id
 * to give, because the point is that the file is not in the library yet. Hence
 * {@see ImportEntry} and {@see ImportPlan}, and hence the destination check reversing
 * direction: Copy Files treats being inside a library as the condition for tracking the
 * result, while an import treats it as a precondition and refuses otherwise.
 *
 * It declares `mutatesFiles: true` even though a copy touches nothing. The flag is static
 * per task and the plan decides the mode at run time, so it is declared for the destructive
 * case, where a move unlinks the user's original. Declaring `false` would let an import run
 * in parallel with a mutating job over the same paths, which is what the path locks exist
 * to prevent.
 *
 * Registration is `OutputKind::AddIndependent`, the same declaration Copy Files makes, so
 * `OutputFileReconciler` resolves the new file's own episode-aware identity through
 * `LiveFileRegistrar`. That is the one path that turns a path into a `media_files` row.
 * Importing N files therefore costs one resolution per file and never a library walk. See
 * docs/LIBRARY_SCAN_CONTRACT.md for why that matters.
 *
 * A drop is one launch, so the run has no next cycle to leave a busy file for. A source the
 * file-in-use check defers is queued again by {@see ImportLauncher}, which also holds the
 * first launch back while a source is still being written.
 *
 * A moving import writes each move down for Undo with the folders it made, and its Undo is a
 * Move Files run that takes each file back to the folder it was dropped from, see
 * {@see \App\Tasks\User\Rename\RenameUndoLauncher}. A copying import moves nothing, so it writes
 * nothing down and offers no Undo.
 *
 * @return Result<ProcessOutcome>
 */
#[ReadsConnections(through: [ConnectionRunWatch::class])]
#[Task(
    key                  : '70f261a3',
    label                : 'Import Files',
    writesFiles          : true,
    schedulable          : Schedulable::NeedsAPlan,
    description          : 'Files are moved or copied from outside the library into it.',
    changeVerb           : 'imported',
    icon                 : 'fa-file-import',
    category             : 'manage',
    // Accept every extension. A dropped folder carries sidecars, artwork and subtitles that
    // belong with the media, and dropping a season folder must not leave the .srt files
    // behind on the user's desktop without a word.
    // A file imported before is imported again after it left the library, whatever Skip Processed Files says.
    defaults             : ['include_extensions' => [], 'skip_processed' => false],
    offersUndo         : true,
    mutatesFiles         : true,
    planClass            : ImportPlan::class,
    requiresPlan         : true,
    // The plan is the input, and the generic Run Task modal cannot author one. See
    // MoveFiles.
    sharedOptions        : false,
    // The same reasoning as copy-files. The filter knobs are meaningless against a validated
    // plan, but whether another program is writing this file is not: importing a download
    // that is still being written is the accident this prevents.
    //
    // The two push options are listed for a different reason. `afterRun()` reads them off
    // RunOptions, so the declaration has to match. With the master section off,
    // `LaunchOptionSanitizer` drops every master key a task does not accept, so
    // without these two entries a webhook or API launch that posted them for an import
    // would be discarded without a word, and the flags would answer from tier 2 no matter
    // what the caller asked for. Listing them keeps the per-run tier reachable. They stay
    // owned by MasterOptions, so the task declares no default for either.
    acceptedSharedOptions: ['check_file_use', 'ask_connections_to_rescan'],
    // A source outside the library is the whole point, so the
    // launch-time containment check TaskHandler runs for every other task would refuse
    // every import. The guard that matters here runs the other way and is below: every
    // destination must land inside a library root.
    acceptsOutsideLibraryPaths: true,
    movesFiles: true,
)]
class ImportFiles extends AbstractBatchProcessor implements RunCompletionProcessorInterface, RestoresPlannedSourcesInterface, RecordsMovesForUndoInterface, WritesMovesAheadInterface
{
    #[SkipReason(when: 'The run\'s import list has no entry for the file, as when it was moved or renamed after the run was queued.', blocked: true)]
    private const string NO_PLAN_ENTRY = 'No plan entry for this file';

    #[SkipReason(when: 'The file is already at the path the import would give it.')]
    private const string ALREADY_THERE = 'File is already in the destination folder';

    #[SkipReason(when: 'The file was deleted or moved after the run was queued.', blocked: true)]
    private const string SOURCE_MISSING = 'Source file is missing on disk';

    #[SkipReason(when: 'The library folder already holds a file of the name the import would take. Nothing is overwritten.', blocked: true)]
    private const string NAME_TAKEN = 'A file with the same name already exists at the destination';

    /** The plan's files that move with each file, which the read-only check asks about too. */
    private readonly MoveGroupPartners $moveGroupPartners;

    /** The plan's destinations grouped by folder, built once for the run's plan. */
    private ?PlanDestinationsOfRun $planDestinations = null;

    public function __construct(
        Config                            $config,
        LoggerInterface                   $logger,
        ResultHandler                     $resultHandler,
        private readonly TaskPlanRegistry $taskPlanRegistry,
        private readonly LibraryPathGuard $libraryPathGuard,
        private readonly LibraryChangeBroadcaster $libraryChangeBroadcaster,
        private readonly FileTransfer      $fileTransfer,
        private readonly FileOperationNamePlanner $namePlanner,
        private readonly ProcessState     $processState,
        private readonly ImportLauncher   $importLauncher,
        private readonly TaskDeadline     $deadline,
        private readonly KeptFileRecords $fileRecords,
    ) {
        parent::__construct($config, $logger, $resultHandler);
        $this->moveGroupPartners = new MoveGroupPartners();
    }

    #[\Override]
    public function afterRun(): void
    {
        $plan = $this->taskPlanRegistry->getPlan();
        if (!$plan instanceof ImportPlan || $this->runOptions->isDryRun()) {
            return;
        }

        $this->queueDeferredEntries($plan);

        $destinations = [];
        foreach ($plan->entries() as $entry) {
            $path = $this->taskPlanRegistry->destinationFor($entry->path, $entry->newPath);
            if (is_file(WindowsLongPath::forPhp($path))) {
                $destinations[] = $path;
            }
        }
        if ($destinations !== []) {
            // Both flags come from the run rather than from the drop dialog. This task's
            // launch surface is a drag-and-drop confirm that already spends its two buttons
            // on "Copy Here" and "Move Here", so it is not where a pair of push toggles
            // belongs. An import therefore resolves both as every other batch task does,
            // from the master options, and each connection's Scan Requests choice then
            // decides. A hard-coded `true, true` here once pushed to Sonarr and Plex on every
            // dropped file whatever the connection said.
            $this->libraryChangeBroadcaster->afterCopy(
                $destinations,
                $this->runOptions->isAskConnectionsToRescan(),
            );
        }
    }

    /**
     * Queues again every entry this run deferred because its source was still being
     * written. A drop is one launch, so without this a deferred file would never be
     * imported. {@see ImportLauncher::queueDeferred()} owns the wait and when it stops. A run
     * that Stop ended queues nothing.
     */
    private function queueDeferredEntries(ImportPlan $plan): void
    {
        // A run that Stop ended between two files still reaches its closing steps, and a person
        // who stopped the import does not expect it to start again by itself.
        if ($this->deadline->stopAsked()) {
            $this->logger->info('The import was stopped, so the files that are still being written are not queued again.', LogCategory::forClass(self::class));

            return;
        }
        $deferred = [];
        foreach ($this->processState->getDeferredPaths() as $path) {
            $entry = $this->taskPlanRegistry->entryForPath($path);
            if ($entry instanceof ImportEntry) {
                $deferred[] = $entry;
            }
        }
        if ($deferred === []) {
            return;
        }

        $queued = $this->importLauncher->queueDeferred($plan, $deferred, [
            'check_file_use' => $this->runOptions->isCheckFileUse(),
            'ask_connections_to_rescan' => $this->runOptions->isAskConnectionsToRescan(),
        ])->log($this->resultHandler, __METHOD__);
        if ($queued->isSuccess()) {
            $this->logger->info(sprintf(
                'Waiting for %s that are still being written. The import starts again after %s.',
                CountFormatter::withNoun(count($deferred), 'file', 'files'),
                $queued->getValue()['starts_after'],
            ), LogCategory::forClass(self::class));
        }
    }

    /**
     * Gives each file of a moving import its name back when an earlier run of the plan ended while
     * it finished a stopped move and left the file under its finishing name. The run drops a file
     * that is not at its path, so this is the only place such a file is found again. A copying
     * import renames nothing.
     */
    #[\Override]
    public function restorePlannedSources(\App\Tasks\Plans\PlanInterface $plan): void
    {
        if (!$plan instanceof ImportPlan || !$plan->isMove() || $this->runOptions->isDryRun()) {
            return;
        }
        foreach ($plan->targetPaths() as $path) {
            $this->fileTransfer->putBackSetAsideSource($path, $this->transferOptions('import-move', $path, preserveMtime: true))
                ->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * Where each file of a moving import goes, by its plan entry with the name fitted as its step fits it,
     * for the moves a batch writes down before its first file moves. A copying import moves nothing. A link,
     * a file not on the disk, and one whose destination holds a file, as a stopped move's copy, are left to
     * their own step, which writes what it moves as it moves it, and a move the step does not make leaves
     * the list again.
     */
    #[\Override]
    protected function movesAheadOf(array $paths): array
    {
        $plan = $this->taskPlanRegistry->getPlan();
        if (!$plan instanceof ImportPlan || !$plan->isMove()) {
            return [];
        }
        $destinations = ($this->planDestinations ??= new PlanDestinationsOfRun())->of($plan);
        $moves = [];
        foreach ($paths as $path) {
            $entry = $this->taskPlanRegistry->entryForPath($path);
            if (!$entry instanceof ImportEntry || PathNormalizer::equalsOnDisk($path, $entry->newPath)) {
                continue;
            }
            $fitted = $this->namePlanner->fit($entry->newPath, $destinations, $path);
            if ($fitted->isFailure() || is_link(WindowsLongPath::forPhp($path)) || !is_file(WindowsLongPath::forPhp($path)) || file_exists(WindowsLongPath::forPhp($fitted->getValue()))) {
                continue;
            }
            $moves[$path] = $fitted->getValue();
        }

        return $moves;
    }

    /** A file that comes from another library keeps what its media manager records for it, as its own step writes it. */
    #[\Override]
    protected function keepRecordsAhead(array $moves): ?Result
    {
        return $this->fileRecords->keep($moves, RenamedFilePlace::Held);
    }

    #[\Override]
    protected function announceMovesAhead(array $moves): void
    {
        $this->fileTransfer->announceMovesAhead($moves);
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $realPath = $taskRunFile->getRealPath();

        $entry = $this->taskPlanRegistry->entryForPath($realPath);
        if (!$entry instanceof ImportEntry) {
            $this->logger->warning('No plan entry for ' . LogText::path($realPath) . '; skipping.', LogCategory::forClass(self::class));
            return ItemResult::skippedReason(TaskSkip::of(self::NO_PLAN_ENTRY))->withCategory(LogCategory::forClass(self::class));
        }

        $plan = $this->taskPlanRegistry->getPlan();
        if (!$plan instanceof ImportPlan) {
            return Result::invalidArgumentFailure('Plan is missing or of the wrong type', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }

        $newPath = $entry->newPath;
        if (PathNormalizer::equalsOnDisk($realPath, $newPath)) {
            return ItemResult::skippedReason(TaskSkip::of(self::ALREADY_THERE))->withCategory(LogCategory::forClass(self::class));
        }
        $requestedPath = $newPath;
        $fitted = $this->namePlanner->fit($newPath, ($this->planDestinations ??= new PlanDestinationsOfRun())->of($plan), $realPath)->log($this->resultHandler, __METHOD__);
        if ($fitted->isFailure()) {
            return Result::fileSystemFailure('The destination name cannot be written')->withCause($fitted);
        }
        $newPath = $fitted->getValue();

        $refusal = $this->refuseUnlessSafe($realPath, $newPath, $plan);
        if ($refusal instanceof Result) {
            return $refusal;
        }

        $destinationDir = dirname($newPath);
        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject((new ProcessOutcomeBuilder())->markWouldChange()
                ->report(DestinationReport::of('Would import', $newPath, $this->libraryPathGuard->configuredLibraryRoots(), requestedPath: $requestedPath)
                    ->withDetail(FileReportDetail::text($plan->isMove() ? 'Would move' : 'Would copy')))->build());
        }

        // Windows does not delete a file with the read-only attribute after its copy to another
        // drive, so a move import asks the file and the plan's other files of its group, such as
        // a video's subtitles, before any of them moves, and one such file keeps the whole group
        // where it is. A move that stopped after its copy is finished as it is.
        if ($plan->isMove() && !file_exists(WindowsLongPath::forPhp($newPath))) {
            $readOnly = $this->fileTransfer->readOnlyGroupRefusal(
                [[$realPath, $newPath], ...$this->moveGroupPartners->movesAlong($realPath, $destinationDir, $plan)],
                $this->transferOptions('import-move', $realPath, preserveMtime: true),
            );
            if ($readOnly !== null) {
                $this->resultHandler->log($readOnly, __METHOD__);

                return Result::fileSystemFailure('Could not import the file')->withCause($readOnly);
            }
        }

        // A copy, and a move to another drive, which is a copy, ask the library's disk for the room
        // of the file first, as every output asks for its room. A move on one drive is a rename,
        // and a move that stopped after its copy has its copy there already.
        if (!file_exists(WindowsLongPath::forPhp($newPath))) {
            $room = ($plan->isMove()
                ? $this->fileTransfer->roomToMove([$realPath], $newPath, OutputRoom::copyOf($realPath))
                : $this->fileTransfer->roomToCopy($realPath, $newPath, OutputRoom::copyOf($realPath)))->log($this->resultHandler, __METHOD__);
            if ($room->isFailure()) {
                return Result::fileSystemFailure('Could not import the file')->withCause($room)->withCategory(LogCategory::forClass(self::class));
            }
        }

        $folder = $this->fileTransfer->createDirectory($destinationDir)->log($this->resultHandler, __METHOD__);
        if ($folder->isFailure()) {
            return Result::fileSystemFailure("Could not create the destination folder\n" . LogText::path($destinationDir))
                ->withCause($folder)->withCategory(LogCategory::forClass(self::class));
        }

        // The import happens from here, so the file is claimed now rather than during the
        // checks above.
        //
        // It is claimed for the copy case too, even though a copy leaves the source
        // untouched. Copy Files is declared file-safe and does not claim. This task
        // cannot be, because the same class performs the move, as the class docblock says
        // about `mutatesFiles`. The claim is a no-op on a dry run and on a job-less
        // invocation either way.
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            // The folders made for this file go with it, so the next file that goes there makes
            // them and a moving import writes them down for Undo.
            $this->fileTransfer->removeCreatedFolders($folder->getValue());

            return $claim;
        }

        // A file that comes from another library keeps what its media manager records for it.
        $kept = null;
        if ($plan->isMove()) {
            $noted = $this->writeMovesForUndo([$realPath => $newPath])->log($this->resultHandler, __METHOD__);
            $kept = $noted->isFailure() ? $noted : $this->fileRecords->keep([$realPath => $newPath], RenamedFilePlace::Held)->log($this->resultHandler, __METHOD__);
        }
        if ($kept?->isFailure() === true) {
            $this->fileTransfer->removeCreatedFolders($folder->getValue());

            return Result::fileSystemFailure('Could not import the file')->withCause($kept);
        }

        // An import crosses volumes often enough, with a download on C: and a library on a
        // NAS, that the cross-device path is the ordinary one here rather than the exotic
        // one. The engine owns the ordering, and its own tests reach it with a device
        // stand-in rather than through a seam carved into production code.
        $options = $this->transferOptions($plan->isMove() ? 'import-move' : 'import-copy', $realPath, preserveMtime: true);
        $performed = match (true) {
            !$plan->isMove() => $this->fileTransfer->copy($realPath, $newPath, $options),
            file_exists(WindowsLongPath::forPhp($newPath)) => $this->fileTransfer->finishStoppedMove($realPath, $newPath, $options),
            default => $this->fileTransfer->move($realPath, $newPath, $options),
        };
        $this->resultHandler->log($performed, __METHOD__);
        if ($performed->isFailure()) {
            // The folders made for this file go with it, so a refused move leaves nothing behind.
            $this->fileTransfer->removeCreatedFolders($folder->getValue());

            return Result::fileSystemFailure('Could not import the file')->withCause($performed);
        }

        $this->taskPlanRegistry->recordDestination($realPath, $newPath);
        if ($plan->isMove()) {
            RenameMoveList::recordMadeFolders($this->getResultRecorder(), $folder->getValue());
        }

        $this->logger->info(sprintf(
            '%s %s to %s',
            $plan->isMove() ? 'Moved' : 'Copied',
            LogText::path($realPath),
            LogText::path($newPath),
        ), LogCategory::forClass(self::class));

        return Result::successWithObject(
            (new ProcessOutcomeBuilder())
                ->markChanged()
                ->report(DestinationReport::of('Imported', $newPath, $this->libraryPathGuard->configuredLibraryRoots(), requestedPath: $requestedPath)
                    ->withDetail(FileReportDetail::text($plan->isMove() ? 'Moved' : 'Copied')))
                ->withOutput(new OutputFile($newPath, OutputKind::AddIndependent))
                ->build(),
        );
    }

    /**
     * Every reason not to touch this file, checked before anything is created on disk.
     *
     * The destination is re-validated here even though the endpoint already did it. A plan
     * is persisted to `job_inputs.plan_json` and re-hydrated by a worker that may run minutes or a
     * reboot later, so what the endpoint checked is a statement about the past. A library
     * root can be removed from settings in between, and a queued job would otherwise write
     * into a directory that is no longer part of the library, creating files nothing will
     * ever index. The endpoint's copy fails fast with a message on screen. This one is the
     * guard.
     *
     * @return Result<ProcessOutcome>|null Null when the import may proceed.
     */
    private function refuseUnlessSafe(string $realPath, string $newPath, ImportPlan $plan): ?Result
    {
        // A move import that ended while it finished a stopped move left the source under another
        // name beside its old one, and it takes its name back here. A copy import renames nothing.
        if ($plan->isMove() && !$this->runOptions->isDryRun()) {
            $putBack = $this->fileTransfer->putBackSetAsideSource($realPath, $this->transferOptions('import-move', $realPath, preserveMtime: true));
            $this->resultHandler->log($putBack, __METHOD__);
            if ($putBack->isFailure()) {
                return Result::fileSystemFailure('Could not import the file')->withCause($putBack);
            }
        }

        if (!is_file(WindowsLongPath::forPhp($realPath))) {
            $this->logger->warning('Source not found on disk: ' . LogText::path($realPath), LogCategory::forClass(self::class));
            return ItemResult::skippedReason(TaskSkip::of(self::SOURCE_MISSING))->withCategory(LogCategory::forClass(self::class));
        }

        // The preview asked this already. A retry runs the stored plan without a preview, and
        // a source can become a link to a private folder after it, so the read is asked again.
        $private = AppFileBoundary::importReadRefusal($realPath);
        if ($private !== null) {
            return Result::invalidArgumentFailure(NameMark::fromStars("The source is in a folder *Import Files* never reads\n") . $private, LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        // The two checks use different tools, and swapping them breaks both.
        //
        // `LibraryPathGuard::isWithinOnceMade()` realpath()s the nearest folder of
        // `destinationDir` that exists and requires the names below it to hold no `..`, which is
        // what makes it safe against traversal and links. A script that imports a new series
        // names the series folder before it is made, so the folder itself need not exist, and
        // the import makes it. It is asked about `destinationDir` and not `$newPath`, whose file
        // is not there yet either way.
        //
        // The entry-inside-destination check therefore compares strings, through
        // `isAncestorOrEqualOnDisk()`, which is case-folded per filesystem and touches no
        // disk. That is sound here because the first check already anchored
        // `destinationDir` to a realpath'd library root, so a traversal in `$newPath` cannot
        // escape a prefix it has to match.
        if (!$this->libraryPathGuard->isWithinOnceMade($plan->destinationDir, $this->libraryPathGuard->libraryRoots())) {
            // This is not a skip. The user asked for an import and the destination cannot
            // receive one. Reporting it as skipped would let a whole run finish green
            // having imported nothing.
            return Result::invalidArgumentFailure(
                "The destination folder is outside every library\n" . LogText::path($plan->destinationDir),
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        if (!PathNormalizer::isAncestorOrEqualOnDisk($plan->destinationDir, $newPath)) {
            // A plan whose entries wander outside their own declared destination is a plan
            // somebody edited, or a defect in whatever authored it. Either way the persisted
            // destination_dir is what a person reviewing the job row read.
            return Result::invalidArgumentFailure(
                "Entry lands outside the plan's destination folder\n" . LogText::path($newPath),
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        if (PathNormalizer::equalsOnDisk($realPath, $newPath)) {
            return ItemResult::skippedReason(TaskSkip::of(self::ALREADY_THERE))->withCategory(LogCategory::forClass(self::class));
        }

        // A move that ended between its copy and the delete of the source left the same bytes
        // under the new name, and this run finishes it.
        if (file_exists(WindowsLongPath::forPhp($newPath)) && !($plan->isMove() && $this->fileTransfer->isStoppedMove($realPath, $newPath))) {
            $this->logger->info('The destination already contains this file name, so the file is skipped.', LogCategory::forClass(self::class));
            $this->logger->debug('Destination: ' . LogText::path($newPath), LogCategory::forClass(self::class));
            return ItemResult::skippedReason(TaskSkip::of(self::NAME_TAKEN))->withCategory(LogCategory::forClass(self::class));
        }

        return null;
    }
}

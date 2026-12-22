<?php

declare(strict_types=1);

namespace App\Tasks\User\Manage;

use App\Config\Cli\RunEnvironment;
use App\Config\Config;
use App\Config\Registry\LibraryRegistry;
use App\Connections\Registry\ConnectionRunWatch;
use App\Core\Files\FilesystemLink;
use App\Core\Files\FileTransfer;
use App\Core\Files\FolderListing;
use App\Core\Files\OutputRoom;
use App\Core\Files\PhpErrorMessage;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\Paths\LinkedFolderTargets;
use App\Library\Rename\SidecarMove;
use App\Library\Scanner\FollowedLinkRecord;
use App\Library\Services\ReturningFiles;
use App\MediaManager\FileRecords\KeptFileRecords;
use App\MediaManager\FileRecords\RenamedFilePlace;
use App\MediaManager\PathChanges;
use App\MediaManager\TitleMoveWatch;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\MediaServer\Plexmatch\PlexmatchCarry;
use App\MediaServer\Plexmatch\PlexmatchFolderMove;
use App\Tasks\Batch\Contracts\ReadsItsPlanAtRunStartInterface;
use App\Tasks\Batch\Contracts\RecordsMovesForUndoInterface;
use App\Tasks\Batch\Contracts\RelocatesSourcesInterface;
use App\Tasks\Batch\Contracts\RestoresPlannedSourcesInterface;
use App\Tasks\Batch\Contracts\RunCompletionProcessorInterface;
use App\Tasks\Batch\Contracts\TakesFilesBackInterface;
use App\Tasks\Batch\Contracts\WritesMovesAheadInterface;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Processors\OutputFileReconciler;
use App\Tasks\Batch\Results\FileReportTagTone;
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
use App\Tasks\Plans\FileOpEntry;
use App\Tasks\Plans\FileOperationNamePlanner;
use App\Tasks\Plans\FoldersHoldingPath;
use App\Tasks\Plans\MovedWholeFolders;
use App\Tasks\Plans\MovePlan;
use App\Tasks\Plans\PlanDestinations;
use App\Tasks\Plans\PlanEntriesInMemory;
use App\Tasks\Plans\PlanEntryIndex;
use App\Tasks\Plans\PlanInterface;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\Results\TaskResultRecorder;
use App\Tasks\System\StoppedMoveTitles;
use App\Tasks\User\Rename\MoveBackPlan;
use App\Tasks\User\Rename\RenameMoveList;

/**
 * Moves selected files into one destination directory, keeping each file's basename.
 *
 * It is plan-driven and hidden from the Task Picker, because the plan carries both the
 * destination and the set of files. A move changes the path rather than the content, so it
 * declares an {@see OutputKind::Move} output and lets the reconciler do the database
 * lineage and the mediainfo relink. Once every batch has reconciled, the run completion
 * hook updates the title-folder identity and, when asked, Sonarr and Radarr. Before the first
 * batch, a run that updates them waits out a scheduled refresh pass that would undo a title
 * folder move. This task never touches the database directly.
 *
 * Each move is written down for Undo with the folders the run made and the folders it moved whole,
 * and the Undo is a Move Files run of its own whose plan names the run it undoes, see
 * {@see \App\Tasks\User\Rename\RenameUndoLauncher}. It says each file moved back, and removes
 * only the folders the undone run made once they are empty. A file the undone run moved out of every
 * library comes back under the record it had there, once its bytes are found to be the same, see
 * {@see ReturningFiles}.
 *
 * @return Result<ProcessOutcome>
 */
#[ReadsConnections(through: [ConnectionRunWatch::class])]
#[Task(
    key                : '61183c70',
    label              : 'Move Files',
    writesFiles        : true,
    schedulable        : Schedulable::NeedsAPlan,
    description        : 'Selected files are moved into a destination folder.',
    changeVerb         : 'moved',
    icon               : 'fa-scissors',
    category           : 'manage',
    // An empty include_extensions accepts every extension. A plan may target a .srt or .nfo
    // sidecar rather than only video, and nothing in a plan may be filtered out.
    // A file moved before is moved again when a person asks, also one that left every library and
    // came back, which keeps its record, so Skip Processed Files has no say here.
    defaults           : ['include_extensions' => [], 'skip_processed' => false],
    offersUndo       : true,
    mutatesFiles       : true,
    planClass          : MovePlan::class,
    requiresPlan       : true,
    // The plan is the input. Offering the master filters here would contradict the line
    // above, because a plan's entries are moved rather than filtered.
    sharedOptions      : false,
    // The filter knobs are meaningless against a validated plan, but the in-use check is
    // not: acting on a file another program is mid-write is the accident it prevents, and
    // the dialog's checkbox needs a per-run way through. It is accepted as a master key,
    // not redeclared in optionsSchema and given no `defaults` entry, so it keeps resolving
    // through the normal option chain and the user's tasks.default_check_file_use stays the
    // authority when no checkbox value is sent.
    acceptedSharedOptions: ['check_file_use'],
    movesFiles: true,
)]
class MoveFiles extends AbstractBatchProcessor implements RunCompletionProcessorInterface, RelocatesSourcesInterface, RestoresPlannedSourcesInterface, RecordsMovesForUndoInterface, TakesFilesBackInterface, ReadsItsPlanAtRunStartInterface, WritesMovesAheadInterface
{
    #[SkipReason(when: 'The run\'s move list has no entry for the file, as when it was moved or renamed after the run was queued.', blocked: true)]
    private const string NO_PLAN_ENTRY = 'No plan entry for this file';

    #[SkipReason(when: 'The destination folder is the folder the file is in.')]
    private const string ALREADY_THERE = 'File is already in the destination folder';

    #[SkipReason(when: 'The file was deleted or moved after the run was queued.', blocked: true)]
    private const string SOURCE_MISSING = 'Source file is missing on disk';

    #[SkipReason(when: 'The destination folder already holds a file or link of the name the move would take. Nothing is overwritten.', blocked: true)]
    private const string NAME_TAKEN = 'A file with the same name already exists at the destination';

    #[SkipReason(when: 'Undo finds another file under the name the run gave the file, or the file was changed since, so it stays where it is.', blocked: true)]
    private const string NOT_THE_MOVED_FILE = 'This is not the file that was moved, or it was changed since';

    /** The plan {@see $titleMoveWatch} was taken for, so a reused instance never carries one over. */
    private ?MovePlan $watchedPlan = null;

    private TitleMoveWatch $titleMoveWatch;

    /** The plan {@see $wholeRenames} was read from, so a reused instance never carries them over. */
    private ?MovePlan $wholeRenamesPlan = null;

    /** @var array<string, string> Each folder the plan renames whole, mapped to its new path. */
    private array $wholeRenames = [];

    /** @var array<string, string> Each folder this run has renamed whole, mapped to its new path. */
    private array $renamedWhole = [];

    /** The plan {@see $plexmatchMoves} was read from, so a reused instance never carries them over. */
    private ?MovePlan $plexmatchPlan = null;

    /** @var array<string, PlexmatchFolderMove> The series folders whose `.plexmatch` goes along, by the old folder. */
    private array $plexmatchMoves = [];

    /** @var array<string, list<string>> The folders made for each one that was put in its new folder, by the old folder. */
    private array $plexmatchBegun = [];

    /** The title folders of {@see $plexmatchMoves}. */
    private ?FoldersHoldingPath $plexmatchFolders = null;

    /** The plan {@see $entries} answers for, so a reused instance never carries it over. */
    private ?MovePlan $entriesPlan = null;

    /** The entries of a plan held whole, for a run whose registry was not seeded with it. */
    private ?PlanEntryIndex $entries = null;

    /** The folder {@see $heldInFolder} names the plan's files of, by its on-disk key. */
    private ?string $heldFolder = null;

    /** @var list<string> The plan's files in {@see $heldFolder}, which no video takes along as its sidecar. */
    private array $heldInFolder = [];

    /** The plan's files that move with each file, which the read-only check asks about too. */
    private readonly MoveGroupPartners $moveGroupPartners;

    /**
     * The run's list of moves for Undo, kept from its batches for {@see afterRun()}, which writes
     * down the folders the run moved whole once every move is done, after the last batch ended.
     */
    private ?TaskResultRecorder $undoRecorder = null;

    /** The plan {@see $undoRecorder} was kept for, so a reused instance never carries it over. */
    private ?MovePlan $undoRecorderPlan = null;

    /** The folder {@see $destinations} holds the planned names of, by its on-disk key. */
    private ?string $destinationsFolder = null;

    /** The names the plan gives files in {@see $destinationsFolder}. */
    private ?PlanDestinations $destinations = null;

    public function __construct(
        Config                            $config,
        LoggerInterface                   $logger,
        ResultHandler                     $resultHandler,
        private readonly TaskPlanRegistry $taskPlanRegistry,
        private readonly LibraryChangeBroadcaster $libraryChangeBroadcaster,
        private readonly FileTransfer      $fileTransfer,
        private readonly LibraryPathGuard $libraryPathGuard,
        private readonly FileOperationNamePlanner $namePlanner,
        private readonly LibraryRegistry $libraryRegistry,
        private readonly FollowedLinkRecord $followedLinkRecord,
        private readonly FollowingSidecars $followingSidecars,
        private readonly PlexmatchCarry $plexmatchCarry,
        private readonly ReturningFiles $returningFiles,
        private readonly KeptFileRecords $fileRecords,
        private readonly StoppedMoveTitles $stoppedMoves,
        /** Optional for the tests that build the task without it, and the container names it. */
        private readonly ?MoveBackPlan $moveBack = null,
    ) {
        parent::__construct($config, $logger, $resultHandler);
        $this->titleMoveWatch = TitleMoveWatch::none();
        $this->moveGroupPartners = new MoveGroupPartners();
    }

    /** Whether the plan is an undo plan whose entries this run reads from the undone run's moves. */
    #[\Override]
    public function readsPlanAtRunStart(array $plan): bool
    {
        return MovePlan::readsMovesAtStart($plan);
    }

    /** The undo plan with an entry for each file the undone run moved, read a page of moves at a time. */
    #[\Override]
    public function readPlanAtRunStart(array $plan, int $jobId): Result
    {
        if ($this->moveBack === null) {
            return Result::dependencyFailure('The undo cannot read the moves of the run it undoes.')->withCategory(LogCategory::forClass(self::class));
        }

        return $this->moveBack->plan($plan, $jobId);
    }

    /** Whether the file is one the undone run moved out of every library, which this run brings back. */
    #[\Override]
    public function takesFileOutsideLibraries(string $path): bool
    {
        $entry = $this->taskPlanRegistry->entryForPath($path);

        return $entry instanceof FileOpEntry && $entry->returning;
    }

    /**
     * Gives each planned file its name back when an earlier run of the plan ended while it
     * finished a stopped move and left the file under its finishing name. The run drops a file
     * that is not at its path, so this is the only place such a file is found again.
     */
    #[\Override]
    public function restorePlannedSources(PlanInterface $plan): void
    {
        if ($this->runOptions->isDryRun()) {
            return;
        }
        foreach ($plan instanceof MovePlan ? $this->entriesOf($plan)->pages() : [$plan->entries()] as $entries) {
            foreach ($entries as $entry) {
                $path = $entry->targetPath();
                $this->fileTransfer->putBackSetAsideSource($path, $this->transferOptions('move-task', $path, preserveMtime: true))
                    ->log($this->resultHandler, __METHOD__);
            }
        }
    }

    /**
     * Before the plan's first batch, waits until Sonarr and Radarr can take the title folder
     * moves. A scheduled refresh pass running during a move rescans the old folder and drops
     * every file record.
     */
    #[\Override]
    protected function beforeBatch(BatchContext $batch): void
    {
        $plan = $this->taskPlanRegistry->getPlan();
        if (!$plan instanceof MovePlan || $this->watchedPlan === $plan || $this->runOptions->isDryRun()) {
            return;
        }
        $this->watchedPlan = $plan;
        // A run that is stopped before its end still has its titles that moved whole told, see StoppedMoveTitles.
        if ($plan->pruneRoots !== [] && RunEnvironment::jobId() > 0) {
            $this->stoppedMoves->open(RunEnvironment::jobId())->log($this->resultHandler, __METHOD__);
        }
        $this->titleMoveWatch = $this->libraryChangeBroadcaster->beforeTitleFolderMove(
            array_values($plan->pruneRoots),
            $plan->askConnections,
        );
    }

    /**
     * Where each file of the plan goes, by the entry the plan holds for it, for the moves a batch writes down
     * before its first file moves. A file in a folder the plan renames whole, a link, a file not on the disk,
     * and one whose place is taken are left to their own step, which writes what it moves as it moves it.
     */
    #[\Override]
    protected function movesAheadOf(array $paths): array
    {
        $plan = $this->taskPlanRegistry->getPlan();
        if (!$plan instanceof MovePlan) {
            return [];
        }
        $wholeRenames = array_keys($this->wholeRenamesOf($plan));
        $moves = [];
        foreach ($paths as $path) {
            $entry = $this->taskPlanRegistry->entryForPath($path);
            if (!$entry instanceof FileOpEntry) {
                continue;
            }
            $newPath = $entry->newPath ?? PathNormalizer::join($plan->destinationDir, basename($path));
            $normalized = PathNormalizer::normalize($path);
            if (PathNormalizer::equalsOnDisk($path, $newPath) || array_any($wholeRenames, static fn(string $folder): bool => PathNormalizer::isAncestorOrEqualOnDisk($folder, $normalized))) {
                continue;
            }
            if (is_link(WindowsLongPath::forPhp($path)) || !is_file(WindowsLongPath::forPhp($path)) || file_exists(WindowsLongPath::forPhp($newPath))) {
                continue;
            }
            $moves[$path] = $newPath;
        }

        return $moves;
    }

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
        if (!$entry instanceof FileOpEntry) {
            $this->logger->warning('No plan entry for ' . LogText::path($realPath) . '; skipping.', LogCategory::forClass(self::class));
            return ItemResult::skippedReason(TaskSkip::of(self::NO_PLAN_ENTRY))->withCategory(LogCategory::forClass(self::class));
        }

        $plan = $this->taskPlanRegistry->getPlan();
        if (!$plan instanceof MovePlan) {
            return Result::invalidArgumentFailure('Plan is missing or of the wrong type', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }

        // The destination is the entry's explicit new_path for a folder-expanded move, or
        // the envelope's destination_dir joined to the file's basename for a plain file
        // move.
        $newPath = $entry->newPath ?? PathNormalizer::join($plan->destinationDir, basename($realPath));
        // Ahead of the check below, because a folder renamed in letter case alone is the folder the
        // file is in already on a disk that ignores letter case.
        foreach ($this->wholeRenamesOf($plan) as $folder => $newFolder) {
            if (PathNormalizer::isAncestorOrEqualOnDisk($folder, PathNormalizer::normalize($realPath))) {
                return $this->renameWholeFolder($taskRunFile, $plan, $realPath, $newPath, $folder, $newFolder);
            }
        }
        if (PathNormalizer::equalsOnDisk($realPath, $newPath)) {
            return ItemResult::skippedReason(TaskSkip::of(self::ALREADY_THERE))->withCategory(LogCategory::forClass(self::class));
        }
        $requestedPath = $newPath;
        $fitted = $this->namePlanner->fit($newPath, $this->destinationsIn(dirname($newPath), $plan), $realPath)->log($this->resultHandler, __METHOD__);
        if ($fitted->isFailure()) {
            return Result::fileSystemFailure('The destination name cannot be written')->withCause($fitted);
        }
        $newPath = $fitted->getValue();
        $destinationDir = dirname($newPath);

        // A run that ended while it finished a stopped move left the source under another name
        // beside its old one. It takes its name back here, so the checks below find the file and
        // the move is finished or made from the start.
        if (!$this->runOptions->isDryRun()) {
            $putBack = $this->fileTransfer->putBackSetAsideSource($realPath, $this->transferOptions('move-task', $realPath, preserveMtime: true));
            $this->resultHandler->log($putBack, __METHOD__);
            if ($putBack->isFailure()) {
                return Result::fileSystemFailure('Could not move the file')->withCause($putBack);
            }
            $this->fileTransfer->forgetFormerName($realPath, $newPath);
        }

        if ($entry->returning && (is_file(WindowsLongPath::forPhp($realPath)) || is_link(WindowsLongPath::forPhp($realPath)))) {
            $held = $this->returningFiles->heldMtime($realPath, $newPath)->log($this->resultHandler, __METHOD__);
            if ($held->isFailure()) {
                return Result::databaseFailure('Could not move the file')->withCause($held);
            }
            if ($held->getValue() === null) {
                return ItemResult::skippedReason(TaskSkip::of(self::NOT_THE_MOVED_FILE))->withCategory(LogCategory::forClass(self::class));
            }
            $taskRunFile->setItemDataValue(OutputFileReconciler::TAKEN_BACK_ITEM, $held->getValue());
        }

        if (is_link(WindowsLongPath::forPhp($realPath))) {
            return $this->moveLink($taskRunFile, $realPath, $newPath, $plan, $requestedPath);
        }
        if (!is_file(WindowsLongPath::forPhp($realPath))) {
            $this->logger->warning('Source not found on disk: ' . LogText::path($realPath), LogCategory::forClass(self::class));
            return ItemResult::skippedReason(TaskSkip::of(self::SOURCE_MISSING))->withCategory(LogCategory::forClass(self::class));
        }
        if (PathNormalizer::equalsOnDisk($realPath, $newPath)) {
            return ItemResult::skippedReason(TaskSkip::of(self::ALREADY_THERE))->withCategory(LogCategory::forClass(self::class));
        }
        // A run that ended between its copy and the delete of the source left the same bytes
        // under the new name, and this run finishes that move.
        $stopped = file_exists(WindowsLongPath::forPhp($newPath)) && $this->fileTransfer->isStoppedMove($realPath, $newPath);
        if (!$stopped && file_exists(WindowsLongPath::forPhp($newPath))) {
            $this->logger->info('The destination already contains this file name, so the file is skipped.', LogCategory::forClass(self::class));
            $this->logger->debug('Destination: ' . LogText::path($newPath), LogCategory::forClass(self::class));
            return ItemResult::skippedReason(TaskSkip::of(self::NAME_TAKEN))->withCategory(LogCategory::forClass(self::class));
        }

        // A video's subtitles and other sidecars go with it, as Sonarr and Radarr move them.
        $sidecars = $plan->takeSidecars ? $this->followingSidecars->planHeld($realPath, $newPath, $this->heldIn(dirname($realPath), $plan), withFolders: true) : [];

        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject((new ProcessOutcomeBuilder())->markWouldChange()
                ->report(FollowingSidecars::reported(DestinationReport::of('Would move', $newPath, $this->libraryPathGuard->configuredLibraryRoots(), FileReportTagTone::Changed, $requestedPath), 'Sidecars', $sidecars))->build());
        }

        // Windows does not delete a file with the read-only attribute after its copy to another
        // drive, so a video, the sidecars that follow it, and the plan's other files of its group
        // are all asked before any of them moves, and one such file keeps the whole group where it is.
        $groupMoves = $stopped ? [] : [[$realPath, $newPath]];
        foreach ($sidecars as $sidecar) {
            if (!$sidecar->isFolder) {
                $groupMoves[] = [$sidecar->oldPath, $sidecar->newPath];
            }
        }
        $readOnly = $this->fileTransfer->readOnlyGroupRefusal(
            [...$groupMoves, ...$this->moveGroupPartners->movesAlong($realPath, $destinationDir, $plan, fn(string $folder): array => $this->heldIn($folder, $plan))],
            $this->transferOptions('move-task', $realPath, preserveMtime: true),
        );
        if ($readOnly !== null) {
            $this->resultHandler->log($readOnly, __METHOD__);

            return Result::fileSystemFailure('Could not move the file')->withCause($readOnly);
        }

        // A move to another drive is a copy, so it asks the destination's disk for the room of the
        // video and the sidecar files that follow it first, as every output asks for its room. A
        // move on one drive is a rename, and a stopped move has its copy there already.
        if (!$stopped) {
            $following = array_values(array_map(static fn(SidecarMove $move): string => $move->oldPath, array_filter($sidecars, static fn(SidecarMove $move): bool => !$move->isFolder)));
            $room = $this->fileTransfer->roomToMove([$realPath, ...$following], $newPath, OutputRoom::copyOf($realPath, count($following)))->log($this->resultHandler, __METHOD__);
            if ($room->isFailure()) {
                return Result::fileSystemFailure('Could not move the file')->withCause($room)->withCategory(LogCategory::forClass(self::class));
            }
        }

        $carried = $this->carryPlexmatch($plan, $realPath);
        if ($carried !== null) {
            return $carried;
        }
        $folder = $this->fileTransfer->createDirectory($destinationDir)->log($this->resultHandler, __METHOD__);
        if ($folder->isFailure()) {
            return Result::fileSystemFailure("Could not create the destination folder\n" . LogText::path($destinationDir))
                ->withCause($folder)->withCategory(LogCategory::forClass(self::class));
        }

        // The move happens from here, so the file is claimed now rather than during the
        // checks above, with every sidecar that goes with it.
        $claim = $this->claimFileForMutation($taskRunFile, MovedAlong::ofSidecars($sidecars));
        if ($claim->isFailureOrNoOp()) {
            // The folders made for this file go with it, so the next file that goes there makes
            // them and writes them down for Undo.
            $this->fileTransfer->removeCreatedFolders($folder->getValue());

            return $claim;
        }

        // The sidecars are written down before the video moves, so a run stopped in between
        // leaves them for the next run to move rather than in a folder the video left.
        $owed = $this->followingSidecars->writeDown($realPath, $newPath, $sidecars)->log($this->resultHandler, __METHOD__);
        if ($owed->isFailure()) {
            $this->fileTransfer->removeCreatedFolders($folder->getValue());

            return Result::fileSystemFailure('Could not move the file')->withCause($owed);
        }
        // The moves for Undo, the sidecars' with them, and what the media manager records for the file, so
        // it has it again at the new path.
        $noted = $this->writeMovesForUndo([$realPath => $newPath], $sidecars)->log($this->resultHandler, __METHOD__);
        $kept = $noted->isFailure() ? $noted : $this->fileRecords->keep([$realPath => $newPath], RenamedFilePlace::Held)->log($this->resultHandler, __METHOD__);
        if ($kept->isFailure()) {
            $this->followingSidecars->settle($owed->getValue());
            $this->fileTransfer->removeCreatedFolders($folder->getValue());

            return Result::fileSystemFailure('Could not move the file')->withCause($kept);
        }
        try {

            // A move task crosses drives often enough that the rename, copy, compare and unlink
            // ordering is worth owning in one place. The engine owns it.
            $options = $this->transferOptions('move-task', $realPath, preserveMtime: true);
            $moveResult = $stopped
                ? $this->fileTransfer->finishStoppedMove($realPath, $newPath, $options)
                : $this->fileTransfer->move($realPath, $newPath, $options);
            $this->resultHandler->log($moveResult, __METHOD__);
            if ($moveResult->isFailure()) {
                $this->followingSidecars->settle($owed->getValue());
                // The folders made for this file go with it, so a refused move leaves nothing behind.
                $this->fileTransfer->removeCreatedFolders($folder->getValue());

                return Result::fileSystemFailure('Could not move the file')->withCause($moveResult);
            }

            $this->recordFittedDestination($realPath, $newPath, $requestedPath);
            $this->recordMadeFolders($plan, $folder->getValue());

            $this->logger->info('Moved ' . LogText::path($realPath) . ' to ' . LogText::path($newPath), LogCategory::forClass(self::class));

            $moved = $this->followingSidecars->move($sidecars);
            $this->followingSidecars->followed($owed->getValue());
            $outcome = (new ProcessOutcomeBuilder())
                ->markChanged()
                ->report(FollowingSidecars::reported(DestinationReport::of($plan->undoOf > 0 ? 'Moved back' : 'Moved', $newPath, $this->libraryPathGuard->configuredLibraryRoots(), FileReportTagTone::Changed, $requestedPath), 'Sidecars', $moved))
                ->withOutput(new OutputFile($newPath, OutputKind::Move));
            foreach (OutputFile::movedSidecars($moved) as $output) {
                $outcome->withOutput($output);
            }

            return Result::successWithObject($outcome->build());
        } finally {
            // A step that threw leaves no row under this worker, which may go on to other jobs.
            $this->followingSidecars->release($owed->getValue());
        }
    }

    /**
     * Moves a tracked symbolic link as a link, so it keeps pointing at the same file, or says
     * why it stays.
     *
     * Its target text is kept, so the move goes ahead only when that text reaches, from the
     * new folder, the file it reached before, or that file's new place when this plan moves it
     * too. A link that names the moved folder by an absolute path stays where it is.
     *
     * @return Result<ProcessOutcome>
     */
    private function moveLink(TaskRunFile $taskRunFile, string $realPath, string $newPath, MovePlan $plan, string $requestedPath): Result
    {
        $target = @readlink(WindowsLongPath::forPhp($realPath));
        if ($target === false) {
            return Result::fileSystemFailure("Could not read where the link points, so it stays where it is\n" . LogText::path($realPath))
                ->withCategory(LogCategory::forClass(self::class));
        }
        $pointsTo = self::linkTarget(dirname($realPath), $target);
        $expected = $this->newPathOf($pointsTo, $plan) ?? $pointsTo;
        $after = self::linkTarget(dirname($newPath), $target);
        if (!PathNormalizer::equalsOnDisk($after, $expected)) {
            return Result::fileSystemFailure("The link would point to a different file, so it stays where it is\n" . sprintf(
                "%s points to %s as \"%s\", which from %s would reach %s instead",
                LogText::path($realPath),
                $pointsTo,
                $target,
                LogText::path(dirname($newPath)),
                $after,
            ))->withCategory(LogCategory::forClass(self::class));
        }
        if (file_exists(WindowsLongPath::forPhp($newPath)) || is_link(WindowsLongPath::forPhp($newPath))) {
            return ItemResult::skippedReason(TaskSkip::of(self::NAME_TAKEN))->withCategory(LogCategory::forClass(self::class));
        }
        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject((new ProcessOutcomeBuilder())->markWouldChange()
                ->report(DestinationReport::of('Would move the link', $newPath, $this->libraryPathGuard->configuredLibraryRoots(), FileReportTagTone::Changed, $requestedPath))->build());
        }

        $carried = $this->carryPlexmatch($plan, $realPath);
        if ($carried !== null) {
            return $carried;
        }
        $folder = $this->fileTransfer->createDirectory(dirname($newPath))->log($this->resultHandler, __METHOD__);
        if ($folder->isFailure()) {
            return Result::fileSystemFailure("Could not create the destination folder\n" . LogText::path(dirname($newPath)))
                ->withCause($folder)->withCategory(LogCategory::forClass(self::class));
        }
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            $this->fileTransfer->removeCreatedFolders($folder->getValue());

            return $claim;
        }
        $noted = $this->writeMovesForUndo([$realPath => $newPath])->log($this->resultHandler, __METHOD__);
        $kept = $noted->isFailure() ? $noted : $this->fileRecords->keep([$realPath => $newPath], RenamedFilePlace::Held)->log($this->resultHandler, __METHOD__);
        if ($kept->isFailure()) {
            $this->fileTransfer->removeCreatedFolders($folder->getValue());

            return Result::fileSystemFailure('Could not move the link')->withCause($kept)->withCategory(LogCategory::forClass(self::class));
        }
        $moved = $this->fileTransfer->moveLink($realPath, $newPath)->log($this->resultHandler, __METHOD__);
        if ($moved->isFailure()) {
            $this->fileTransfer->removeCreatedFolders($folder->getValue());

            return Result::fileSystemFailure('Could not move the link')->withCause($moved)->withCategory(LogCategory::forClass(self::class));
        }

        $this->recordFittedDestination($realPath, $newPath, $requestedPath);
        $this->recordMadeFolders($plan, $folder->getValue());

        $this->logger->info('Moved the link ' . LogText::path($realPath) . ' to ' . LogText::path($newPath) . ', still pointing to "' . $target . '"', LogCategory::forClass(self::class));

        return Result::successWithObject(
            (new ProcessOutcomeBuilder())
                ->markChanged()
                ->report(DestinationReport::of($plan->undoOf > 0 ? 'Moved the link back' : 'Moved the link', $newPath, $this->libraryPathGuard->configuredLibraryRoots(), FileReportTagTone::Changed, $requestedPath))
                ->withOutput(new OutputFile($newPath, OutputKind::Move))
                ->build(),
        );
    }

    /**
     * Puts the `.plexmatch` of a series this plan moves whole into the new folder, before the first
     * of its files goes there.
     *
     * @return Result<ProcessOutcome>|null why it could not be
     */
    private function carryPlexmatch(MovePlan $plan, string $realPath): ?Result
    {
        if ($this->plexmatchPlan !== $plan) {
            $this->plexmatchPlan = $plan;
            $this->plexmatchBegun = [];
            $links = array_map(strval(...), array_keys($this->wholeRenamesOf($plan)));
            // Only a series folder that holds Tabularr's file can take it along, so the moves are read
            // a folder of such a series at a time, and a plan of any size is never held whole here.
            $this->plexmatchMoves = [];
            foreach ($this->plexmatchCarry->recordFolders() as $folder) {
                $moves = [];
                foreach ($this->entriesOf($plan)->pagesBelow($folder) as $entries) {
                    foreach ($entries as $entry) {
                        if ($entry instanceof FileOpEntry) {
                            $moves[] = ['oldPath' => $entry->path, 'newPath' => $plan->newPathOf($entry)];
                        }
                    }
                }
                if ($moves !== []) {
                    $this->plexmatchMoves += $this->plexmatchCarry->planWithin($moves, $links);
                }
            }
            $this->plexmatchFolders = FoldersHoldingPath::of(array_map(strval(...), array_keys($this->plexmatchMoves)));
        }
        foreach ($this->plexmatchFolders?->holding($realPath) ?? [] as $from) {
            if (isset($this->plexmatchBegun[$from])) {
                continue;
            }
            $move = $this->plexmatchMoves[$from];
            $begun = $this->plexmatchCarry->begin($move)->log($this->resultHandler, __METHOD__);
            if ($begun->isFailure()) {
                return Result::fileSystemFailure('The .plexmatch of the series could not be put in its new folder')->withCause($begun)->withCategory(LogCategory::forClass(self::class));
            }
            $this->plexmatchBegun[$from] = $begun->getValue();
            $this->recordMadeFolders($plan, $begun->getValue());
        }

        return null;
    }

    /** A file below a folder this run renamed whole is at the same place below the new name. */
    #[\Override]
    public function relocatedSource(string $path): ?string
    {
        if ($this->renamedWhole === [] || $this->wholeRenamesPlan !== $this->taskPlanRegistry->getPlan()) {
            return null;
        }
        $normalized = PathNormalizer::normalize($path);
        foreach ($this->renamedWhole as $folder => $newFolder) {
            if ($normalized !== $folder && PathNormalizer::isAncestorOrEqualOnDisk($folder, $normalized)) {
                return $newFolder . substr($normalized, strlen($folder));
            }
        }

        return null;
    }

    /**
     * The folders this plan renames whole rather than file by file, each mapped to its new path.
     *
     * A folder renamed in letter case alone is one, where the disk ignores letter case. The new
     * spelling is the same folder there, so no file can move into it, and the folder's own name
     * is what changes. The others are linked folders, whose link is renamed.
     *
     * The rename dialog on a linked folder plans every file below it into a renamed sibling.
     * Renaming the link instead keeps the files on the target's device and renames no target,
     * as Sonarr and Radarr do. A configured root that is a link is moved file by file.
     *
     * A real folder the dialog renames can hold linked folders, such as a season on another
     * drive. Each topmost link below it moves as a link to its place under the new name, as a
     * rename of the whole folder would carry it. A link whose target text would reach another
     * folder from there is moved file by file.
     *
     * @return array<string, string>
     */
    private function wholeRenamesOf(MovePlan $plan): array
    {
        if ($this->wholeRenamesPlan === $plan) {
            return $this->wholeRenames;
        }
        $linkTargets = new LinkedFolderTargets($this->libraryRegistry->getLibrariesAndWorkFolders());
        $renames = [];
        foreach ($plan->pruneRoots as $root) {
            $root = PathNormalizer::normalize($root);
            if ($linkTargets->isConfiguredRoot($root)) {
                continue;
            }
            $newRoot = self::renamedSiblingOf($root, $this->entriesOf($plan)->pagesBelow($root));
            if ($newRoot === null) {
                continue;
            }
            if (FilesystemLink::isLink($root) || $this->fileTransfer->sameFileUnderAnotherCase($root, $newRoot)) {
                $renames[$root] = $newRoot;
                continue;
            }
            foreach (self::topmostLinksBelow($root, $this->entriesOf($plan)->pagesBelow($root)) as $link) {
                $newLink = $newRoot . substr($link, strlen($root));
                if (self::linkReachesTheSameFolderFrom($link, $newLink, $root)) {
                    $renames[$link] = $newLink;
                }
            }
        }
        $this->wholeRenamesPlan = $plan;
        $this->wholeRenames = $renames;
        $this->renamedWhole = [];

        return $renames;
    }

    /**
     * The entries of the plan as the run reads them: from the registry, which reads a plan of a run in
     * pages from the database, or from the plan itself when the registry holds another, as for a plan
     * that the run starts with before the registry is seeded.
     */
    private function entriesOf(MovePlan $plan): PlanEntryIndex
    {
        if ($this->taskPlanRegistry->getPlan() === $plan) {
            return $this->taskPlanRegistry->index();
        }
        if ($this->entriesPlan !== $plan || $this->entries === null) {
            $this->entriesPlan = $plan;
            $this->entries = new PlanEntriesInMemory($plan->entries(), $plan->folderOf(...));
        }

        return $this->entries;
    }

    /** The names the plan gives files in `$folder`, read once for each folder the run moves files into. */
    private function destinationsIn(string $folder, MovePlan $plan): PlanDestinations
    {
        $key = PathNormalizer::onDiskKey($folder);
        if ($this->destinations === null || $this->destinationsFolder !== $key || $this->entriesPlan !== $plan && $this->taskPlanRegistry->getPlan() !== $plan) {
            $this->destinationsFolder = $key;
            $this->destinations = PlanDestinations::of(array_values(array_map(
                static fn(\App\Tasks\Plans\PlanEntryInterface $entry): string => $entry instanceof FileOpEntry ? $plan->newPathOf($entry) : $entry->targetPath(),
                $this->entriesOf($plan)->into($folder),
            )));
        }

        return $this->destinations;
    }

    /**
     * The paths of the plan's files in `$folder`, which a video there never takes along as a sidecar,
     * because the plan moves each of them itself. Read once for each folder the run moves files out of.
     *
     * @return list<string>
     */
    private function heldIn(string $folder, MovePlan $plan): array
    {
        $key = PathNormalizer::onDiskKey($folder) . "\0" . spl_object_id($plan);
        if ($this->heldFolder !== $key) {
            $this->heldFolder = $key;
            $this->heldInFolder = $this->entriesOf($plan)->pathsIn($folder);
        }

        return $this->heldInFolder;
    }

    /**
     * Writes down where the run moved a file whose name was fitted, so what reads the file's place later
     * in the run finds it. A file at the place the plan gives it needs nothing written, because the plan
     * says where it is, so the run holds only the fitted names.
     */
    private function recordFittedDestination(string $realPath, string $newPath, string $requestedPath): void
    {
        if ($newPath !== $requestedPath) {
            $this->taskPlanRegistry->recordDestination($realPath, $newPath);
        }
    }

    /**
     * The topmost linked folders strictly below `$root` that hold one of the plan's files.
     *
     * @param iterable<list<\App\Tasks\Plans\PlanEntryInterface>> $pages The plan's entries below `$root`, a page at a time.
     * @return list<string>
     */
    private static function topmostLinksBelow(string $root, iterable $pages): array
    {
        /** @var array<string, bool> $isLink */
        $isLink = [];
        $links = [];
        foreach (self::flatten($pages) as $entry) {
            $path = PathNormalizer::normalize($entry->path);
            if (PathNormalizer::equalsOnDisk($path, $root)) {
                continue;
            }
            $folders = explode('/', substr($path, strlen($root) + 1));
            array_pop($folders);
            $folder = $root;
            foreach ($folders as $name) {
                $folder .= '/' . $name;
                $isLink[$folder] ??= FilesystemLink::isLink($folder);
                if ($isLink[$folder]) {
                    $links[$folder] = true;
                    break;
                }
            }
        }

        return array_keys($links);
    }

    /**
     * Whether `$link`, moved to `$newLink` while `$root` is renamed, still reaches the folder it
     * reaches now. Its target text is kept, so a relative target must climb out of `$root`, and
     * no target may lie inside `$root`, which the rename moves.
     */
    private static function linkReachesTheSameFolderFrom(string $link, string $newLink, string $root): bool
    {
        $target = @readlink(WindowsLongPath::forPhp($link));
        if ($target === false) {
            return false;
        }
        $reaches = self::linkTarget(dirname($link), $target);

        return !PathNormalizer::isAncestorOrEqualOnDisk($root, PathNormalizer::normalize($reaches))
            && PathNormalizer::equalsOnDisk($reaches, self::linkTarget(dirname($newLink), $target));
    }

    /**
     * The files of `$plan` below `$link` other than `$path`, which renaming the link moves too.
     *
     * @return list<string>
     */
    private function otherFilesBelow(string $link, string $path, MovePlan $plan): array
    {
        $files = [];
        foreach (self::flatten($this->entriesOf($plan)->pagesBelow($link)) as $entry) {
            $other = PathNormalizer::normalize($entry->path);
            if (!PathNormalizer::equalsOnDisk($other, $path)
                && PathNormalizer::isAncestorOrEqualOnDisk($link, $other)
                && is_file(WindowsLongPath::forPhp($other))) {
                $files[] = $other;
            }
        }

        return $files;
    }

    /**
     * The entries of pages one after another.
     *
     * @param iterable<list<\App\Tasks\Plans\PlanEntryInterface>> $pages
     * @return \Generator<int, FileOpEntry>
     */
    private static function flatten(iterable $pages): \Generator
    {
        foreach ($pages as $entries) {
            foreach ($entries as $entry) {
                if ($entry instanceof FileOpEntry) {
                    yield $entry;
                }
            }
        }
    }

    /**
     * The sibling folder every entry below `$root` keeps its place under, or null when the plan
     * moves any of them elsewhere.
     *
     * @param iterable<list<\App\Tasks\Plans\PlanEntryInterface>> $pages The plan's entries below `$root`, a page at a time.
     */
    private static function renamedSiblingOf(string $root, iterable $pages): ?string
    {
        $newRoot = null;
        foreach (self::flatten($pages) as $entry) {
            $oldPath = PathNormalizer::normalize($entry->path);
            $suffix = substr($oldPath, strlen($root));
            if ($entry->newPath === null || $suffix === '' || !str_ends_with(PathNormalizer::normalize($entry->newPath), $suffix)) {
                return null;
            }
            $candidate = substr(PathNormalizer::normalize($entry->newPath), 0, -strlen($suffix));
            if ($newRoot !== null && $candidate !== $newRoot) {
                return null;
            }
            $newRoot = $candidate;
        }
        if ($newRoot === null
            || $newRoot === $root
            || !PathNormalizer::equalsOnDisk(dirname($newRoot), dirname($root))) {
            return null;
        }

        return $newRoot;
    }

    /**
     * Moves one file of a folder this plan renames whole. The first file renames the folder, or the
     * link that stands for it, and every file is then already at its new path, so its bytes never
     * move. Each file is claimed, and {@see relocatedSource()} tells the claim where a later file
     * is now.
     *
     * The rename moves every file below the folder at once, so the claim before it holds each of
     * them and asks whether any is in use, and the folder is asked about for a safety policy.
     * Either one leaves the folder, so no file moves while its row stays behind.
     *
     * @return Result<ProcessOutcome>
     */
    private function renameWholeFolder(TaskRunFile $taskRunFile, MovePlan $plan, string $realPath, string $newPath, string $oldFolder, string $newFolder): Result
    {
        $roots = $this->libraryPathGuard->configuredLibraryRoots();
        $isLink = FilesystemLink::isLink($oldFolder) || FilesystemLink::isLink($newFolder);
        $folderNoun = $isLink ? 'the folder link' : 'the folder';
        // A link below a renamed folder keeps its name and moves under the new one.
        $moved = !PathNormalizer::equalsOnDisk(dirname($oldFolder), dirname($newFolder));
        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject((new ProcessOutcomeBuilder())->markWouldChange()
                ->report(DestinationReport::of(($moved ? 'Would move ' : 'Would rename ') . $folderNoun, $newPath, $roots, FileReportTagTone::Changed))->build());
        }

        // A disk that ignores letter case answers both spellings from the one folder, so only the
        // listing of the folder around it says whether the new one is there yet.
        $caseOnly = FileTransfer::isCaseOnlyRename($oldFolder, $newFolder);
        $isHere = $caseOnly
            ? !isset($this->renamedWhole[$oldFolder]) && !self::isListed($newFolder)
            : FilesystemLink::isLink($oldFolder);
        if (!$isHere && !is_dir(WindowsLongPath::forPhp($newFolder)) && !FilesystemLink::isLink($newFolder)) {
            return Result::fileSystemFailure("The folder is gone, so the file stays where it is\n" . LogText::path($oldFolder))
                ->withCategory(LogCategory::forClass(self::class));
        }
        // The rename moves every file below the folder, the ones outside the plan too.
        $movesWithIt = $isHere
            ? [...$this->otherFilesBelow($oldFolder, PathNormalizer::normalize($realPath), $plan), ...MovedAlong::filesBelow($oldFolder)]
            : [];
        $claim = $this->claimFileForMutation($taskRunFile, $movesWithIt);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }
        if ($isHere) {
            $refusal = $this->folderRefusal($oldFolder);
            if ($refusal->isFailure()) {
                return Result::databaseFailure('Could not read the safety policies')->withCause($refusal)->withCategory(LogCategory::forClass(self::class));
            }
            $protected = $refusal->getValue();
            if ($protected !== null) {
                return Result::successWithObject($protected);
            }
            $carried = $this->carryPlexmatch($plan, $realPath);
            if ($carried !== null) {
                return $carried;
            }
            $folder = $this->fileTransfer->createDirectory(dirname($newFolder))->log($this->resultHandler, __METHOD__);
            if ($folder->isFailure()) {
                return Result::fileSystemFailure("Could not create the destination folder\n" . LogText::path(dirname($newFolder)))
                    ->withCause($folder)->withCategory(LogCategory::forClass(self::class));
            }
            $moves = [];
            foreach ([PathNormalizer::normalize($realPath), ...$this->otherFilesBelow($oldFolder, PathNormalizer::normalize($realPath), $plan)] as $path) {
                $moves[$path] = PathNormalizer::normalize($newFolder) . substr($path, strlen(PathNormalizer::normalize($oldFolder)));
            }
            $noted = $this->writeMovesForUndo($moves)->log($this->resultHandler, __METHOD__);
            $kept = $noted->isFailure() ? $noted : $this->fileRecords->keepFolder($oldFolder, $newFolder)->log($this->resultHandler, __METHOD__);
            if ($kept->isFailure()) {
                $this->fileTransfer->removeCreatedFolders($folder->getValue());

                return Result::fileSystemFailure("Could not rename the folder\n" . LogText::path($oldFolder))
                    ->withCause($kept)->withCategory(LogCategory::forClass(self::class));
            }
            $renamed = ($isLink
                ? $this->fileTransfer->moveLink($oldFolder, $newFolder)
                : $this->fileTransfer->renameFolder($oldFolder, $newFolder))->log($this->resultHandler, __METHOD__);
            if ($renamed->isFailure()) {
                return Result::fileSystemFailure("Could not rename the folder\n" . LogText::path($oldFolder))
                    ->withCause($renamed)->withCategory(LogCategory::forClass(self::class));
            }
            $this->renamedWhole[$oldFolder] = $newFolder;
            $this->recordMadeFolders($plan, $folder->getValue());
            if ($isLink) {
                // The watcher watches the new name at its next read of the record.
                $this->followedLinkRecord->renameLink($oldFolder, $newFolder)->log($this->resultHandler, __METHOD__);
            }
            $this->logger->info(($moved ? 'Moved ' : 'Renamed ') . $folderNoun . ' ' . LogText::path($oldFolder) . ' to ' . LogText::path($newFolder) . ($isLink ? ', still pointing to the same folder' : ''), LogCategory::forClass(self::class));
        } elseif ($caseOnly) {
            // A run that stopped after the rename left the rest of its files to this one.
            $this->renamedWhole[$oldFolder] = $newFolder;
        }
        if (!is_file(WindowsLongPath::forPhp($newPath))) {
            $this->logger->warning('Source not found on disk: ' . LogText::path($realPath), LogCategory::forClass(self::class));
            return ItemResult::skippedReason(TaskSkip::of(self::SOURCE_MISSING))->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithObject(
            (new ProcessOutcomeBuilder())
                ->markChanged()
                ->report(DestinationReport::of(($moved ? 'Moved ' : 'Renamed ') . $folderNoun, $newPath, $roots, FileReportTagTone::Changed))
                ->withOutput(new OutputFile($newPath, OutputKind::Move))
                ->build(),
        );
    }

    /** Whether the folder around `$path` lists this exact spelling of its name. */
    private static function isListed(string $path): bool
    {
        clearstatcache(true, WindowsLongPath::forPhp($path));

        return in_array(basename($path), @FolderListing::scan(WindowsLongPath::forPhp(dirname($path))) ?: [], true);
    }

    /** Where a link's target text leads from `$folder`, read without the disk. */
    private static function linkTarget(string $folder, string $target): string
    {
        $joined = PathNormalizer::isAbsolute(PathNormalizer::normalize($target)) ? $target : $folder . '/' . $target;

        return PathNormalizer::collapseTraversal($joined);
    }

    /** The new path this plan gives the file at `$path`, or null when the plan does not move it. */
    private function newPathOf(string $path, MovePlan $plan): ?string
    {
        foreach ($this->entriesOf($plan)->at($path) as $entry) {
            if (!$entry instanceof FileOpEntry) {
                continue;
            }
            $requested = $plan->newPathOf($entry);
            $moved = $this->taskPlanRegistry->destinationFor($entry->path, '');
            if ($moved !== '') {
                return PathNormalizer::normalize($moved);
            }
            // Not moved yet, or moved to the place the plan gives it, which is the name fitted as its own
            // move fits it, because only a fitted name is written down.
            $fitted = $this->namePlanner->fit($requested, $this->destinationsIn(dirname($requested), $plan), $entry->path)->log($this->resultHandler, __METHOD__);
            return $fitted->isFailure() ? null : PathNormalizer::normalize($fitted->getValue());
        }

        return null;
    }

    /**
     * Prune the emptied source folders, then reconcile title-folder identity and optional
     * Servarr updates once every per-file move and database-lineage write has completed.
     */
    #[\Override]
    public function afterRun(): void
    {
        $plan = $this->taskPlanRegistry->getPlan();
        if (!$plan instanceof MovePlan || $this->runOptions->isDryRun()) {
            return;
        }

        [$changes, $changedFiles] = $this->completedPathChanges($plan);
        $recorder = $this->undoRecorderPlan === $plan ? $this->undoRecorder : null;
        $this->undoRecorder = null;
        $this->undoRecorderPlan = null;
        foreach ($changes->folders() as $change) {
            RenameMoveList::recordMovedFolder($recorder, $change['oldPath'], $change['newPath']);
        }
        foreach ($this->plexmatchPlan === $plan ? $this->plexmatchBegun : [] as $from => $made) {
            $this->plexmatchCarry->finish($this->plexmatchMoves[$from], $this->completedBelow((string) $from, $plan), $made);
        }
        $this->plexmatchPlan = null;
        $this->pruneSourceFolders($plan);

        $watch = $this->watchedPlan === $plan ? $this->titleMoveWatch : null;
        $this->watchedPlan = null;
        $this->titleMoveWatch = TitleMoveWatch::none();

        // Once the run told Sonarr and Radarr of its titles itself, a stop of it has nothing left to
        // tell them, also while the media servers' requests still wait for their gap.
        $told = function () use ($plan): void {
            if ($plan->pruneRoots !== [] && RunEnvironment::jobId() > 0) {
                $this->stoppedMoves->close(RunEnvironment::jobId())->log($this->resultHandler, __METHOD__);
            }
        };
        if (!$changes->isEmpty()) {
            $this->libraryChangeBroadcaster->afterMoveOrRename(
                $changes,
                $plan->askConnections,
                $changedFiles,
                $watch,
                $told,
            );
        } else {
            $told();
        }
    }

    /**
     * Remove the source folders a folder-expanded move emptied, deepest first, and warn once
     * per folder that still holds files no plan entry names, such as a cover, a .nfo or a
     * sample. A tracked file whose move failed is reported by its own row, not here.
     */
    private function pruneSourceFolders(MovePlan $plan): void
    {
        if ($plan->madeFolders !== null) {
            $this->removeMadeFolders($plan->madeFolders);
        }
        $linkTargets = new LinkedFolderTargets($this->libraryRegistry->getLibrariesAndWorkFolders());
        foreach ($plan->pruneRoots as $root) {
            if (isset($this->renamedWhole[PathNormalizer::normalize($root)])) {
                continue;
            }
            if ($plan->madeFolders === null) {
                $this->pruneEmptyDirs($root);
            }
            if (!FilesystemLink::isLink($root) && !is_dir(WindowsLongPath::forPhp($root))) {
                continue;
            }
            $visited = [];
            $leftover = $this->countUntrackedFiles($root, $plan, $visited, $linkTargets);
            if ($leftover === 0) {
                continue;
            }
            $this->logger->warning(sprintf(
                'Source folder not fully cleared: %s still holds %s '
                . '(covers/.nfo/samples are not part of a tracked-file move). Move or remove %s manually.',
                $root,
                CountFormatter::withNoun($leftover, 'untracked file', 'untracked files'),
                $leftover === 1 ? 'it' : 'them',
            ), LogCategory::forClass(self::class));
        }
    }

    /**
     * Build one folder-level change for each fully completed folder move, then give the file-level
     * changes that those folders do not cover a page at a time, as the plan's entries are read, and the
     * changed files at their new paths the same way, so a move of 200,000 files that leaves many folders
     * in part never holds its changes whole. Whether a file came with the move is asked of the plan's
     * entries that go into its folder.
     *
     * @return array{PathChanges, \Closure(): \Generator<int, list<string>>}
     */
    private function completedPathChanges(MovePlan $plan): array
    {
        $completed = $this->completedMove($plan);
        $folders = [];
        $wholeRoots = [];
        foreach (MovedWholeFolders::of($plan, $this->entriesOf($plan), $completed) as $folderChange) {
            $folders[] = $folderChange['change'];
            $wholeRoots[] = $folderChange['root'];
        }
        $covered = FoldersHoldingPath::of($wholeRoots);
        $filePages = function () use ($plan, $completed, $covered): \Generator {
            foreach ($this->entriesOf($plan)->pages() as $entries) {
                $page = [];
                foreach ($entries as $entry) {
                    $change = $entry instanceof FileOpEntry && $covered->holding($entry->path) === [] ? $completed($entry) : null;
                    if ($change !== null) {
                        $page[] = ['kind' => 'file', 'oldPath' => $change['oldPath'], 'newPath' => $change['newPath']];
                    }
                }
                yield $page;
            }
        };
        // The media servers ask about the files of a title folder folder by folder, so the moves done into
        // the last folder asked about are kept, and a folder asked about again is read again.
        $lastFolder = null;
        /** @var array<string, true> $broughtInto the new paths of the moves done into the last folder asked about */
        $broughtInto = [];
        $brought = function (string $path) use ($plan, $completed, &$lastFolder, &$broughtInto): bool {
            $folder = PathNormalizer::onDiskKey(dirname($path));
            if ($folder !== $lastFolder) {
                $lastFolder = $folder;
                $broughtInto = [];
                foreach ($this->entriesOf($plan)->into(dirname($path)) as $entry) {
                    $change = $entry instanceof FileOpEntry ? $completed($entry) : null;
                    if ($change !== null) {
                        $broughtInto[PathNormalizer::onDiskKey($change['newPath'])] = true;
                    }
                }
            }

            return isset($broughtInto[PathNormalizer::onDiskKey($path)]);
        };
        $changedFiles = function () use ($plan, $completed): \Generator {
            foreach ($this->entriesOf($plan)->pages() as $entries) {
                $page = [];
                foreach ($entries as $entry) {
                    $change = $entry instanceof FileOpEntry ? $completed($entry) : null;
                    if ($change !== null) {
                        $page[] = $change['newPath'];
                    }
                }
                if ($page !== []) {
                    yield $page;
                }
            }
        };

        return [PathChanges::inPages($folders, $filePages, $brought), $changedFiles];
    }

    /**
     * The moves of the plan's files below `$folder` that are done.
     *
     * @return list<array{oldPath: string, newPath: string}>
     */
    private function completedBelow(string $folder, MovePlan $plan): array
    {
        $completed = $this->completedMove($plan);
        $moves = [];
        foreach (self::flatten($this->entriesOf($plan)->pagesBelow($folder)) as $entry) {
            $change = $completed($entry);
            if ($change !== null) {
                $moves[] = $change;
            }
        }

        return $moves;
    }

    /**
     * Whether the move of an entry is done: its file left its old path and is at its new one, which is
     * the name the run fitted where it wrote one down. It gives the move, or null.
     *
     * @return \Closure(FileOpEntry): (array{oldPath: string, newPath: string}|null)
     */
    private function completedMove(MovePlan $plan): \Closure
    {
        return function (FileOpEntry $entry) use ($plan): ?array {
            $oldPath = PathNormalizer::normalize($entry->path);
            $newPath = $this->taskPlanRegistry->destinationFor($entry->path, PathNormalizer::normalize($plan->newPathOf($entry)));
            // The old spelling of a folder renamed in letter case alone still answers.
            $leftTheOldPath = $this->relocatedSource($oldPath) !== null || !file_exists(WindowsLongPath::forPhp($oldPath));

            return $leftTheOldPath && is_file(WindowsLongPath::forPhp($newPath)) ? ['oldPath' => $oldPath, 'newPath' => $newPath] : null;
        };
    }

    /**
     * The files under a directory, at any depth, that the plan does not move. A linked folder
     * whose target a library holds is left out, because its files belong to that library.
     *
     * Each folder's files are looked up in the plan together, so the plan is never held whole.
     *
     * @param array<string, true> $visited Target identities already counted.
     */
    private function countUntrackedFiles(string $dir, MovePlan $plan, array &$visited, LinkedFolderTargets $linkTargets): int
    {
        clearstatcache(false, WindowsLongPath::forPhp($dir));
        $stat = @stat(WindowsLongPath::forPhp($dir));
        $resolved = PathNormalizer::realpathAnyLength($dir);
        $key = $stat !== false && $stat['ino'] !== 0 ? $stat['dev'] . ':' . $stat['ino'] : ($resolved === false ? null : PathNormalizer::onDiskKey($resolved));
        if ($key !== null) {
            if (isset($visited[$key])) {
                return 0;
            }
            $visited[$key] = true;
        }
        $count = 0;
        $files = [];
        foreach (@FolderListing::scan(WindowsLongPath::forPhp($dir)) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $child = PathNormalizer::join($dir, $entry);
            // Asked before the link test, because a junction answers is_dir() false after an lstat().
            $isDirectory = is_dir(WindowsLongPath::forPhp($child));
            if (FilesystemLink::isLink($child) && !is_file(WindowsLongPath::forPhp($child))) {
                if (self::linksIntoALibrary($linkTargets, $child)) {
                    continue;
                }
                $isDirectory = true;
            }
            if ($isDirectory) {
                $count += $this->countUntrackedFiles($child, $plan, $visited, $linkTargets);
            } else {
                $files[] = PathNormalizer::normalize($child);
            }
        }

        return $count + count($files) - count($this->entriesOf($plan)->planned($files));
    }

    /** Whether the linked folder `$link` leads into a library or work folder. */
    private static function linksIntoALibrary(LinkedFolderTargets $linkTargets, string $link): bool
    {
        $target = PathNormalizer::realpathAnyLength($link);

        return $target !== false
            && !LinkedFolderTargets::isUnresolved($link, $target)
            && $linkTargets->libraryPathOf($target) !== null;
    }

    /** A move asks connections to rescan as its plan says, which the dialog or the Undo set. */
    #[\Override]
    protected function askedConnectionsForUndo(): bool
    {
        $plan = $this->taskPlanRegistry->getPlan();

        return $plan instanceof MovePlan && $plan->askConnections;
    }

    /**
     * Writes down, for Undo, the folders the run made for a move, when the run has a job, and keeps
     * the run's list for {@see afterRun()}. An Undo makes folders too, the ones its files come back
     * to, so the Undo of the Undo removes them.
     *
     * @param list<string> $folders the folders {@see FileTransfer::createDirectory()} made, parents first
     */
    private function recordMadeFolders(MovePlan $plan, array $folders): void
    {
        $recorder = $this->getResultRecorder();
        if ($recorder === null) {
            return;
        }
        $this->undoRecorder = $recorder;
        $this->undoRecorderPlan = $plan;
        RenameMoveList::recordMadeFolders($recorder, $folders);
    }

    /**
     * Removes the folders an undone run made, deepest first, each only once it is empty, so a folder
     * the run found there stays though the Undo leaves it empty. A linked folder stays untouched.
     *
     * @param list<string> $folders
     */
    private function removeMadeFolders(array $folders): void
    {
        usort($folders, static fn(string $left, string $right): int => strlen(PathNormalizer::normalize($right)) <=> strlen(PathNormalizer::normalize($left)));
        foreach ($folders as $folder) {
            if (FilesystemLink::isLink($folder) || !is_dir(WindowsLongPath::forPhp($folder))) {
                continue;
            }
            // rmdir succeeds only on an empty directory, so a folder that holds files stays.
            if (@rmdir(WindowsLongPath::forPhp($folder))) {
                $this->logger->debug('Removed a folder the undone run made: ' . LogText::path($folder), LogCategory::forClass(self::class));
            }
        }
    }

    /**
     * Recursively remove the empty subdirectories under $dir, then $dir itself when it ends
     * up empty. Linked folders stay untouched, and pruning is best-effort.
     */
    private function pruneEmptyDirs(string $dir): void
    {
        if (FilesystemLink::isLink($dir) || !is_dir(WindowsLongPath::forPhp($dir))) {
            return;
        }
        error_clear_last();
        $entries = @FolderListing::scan(WindowsLongPath::forPhp($dir));
        if ($entries === false) {
            $this->logger->verbose('Left a source folder that could not be listed: ' . LogText::path($dir) . ': ' . PhpErrorMessage::last('the system gave no reason'), LogCategory::forClass(self::class));

            return;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $child = PathNormalizer::join($dir, $entry);
            if (is_dir(WindowsLongPath::forPhp($child))) {
                $this->pruneEmptyDirs($child);
            }
        }
        // rmdir succeeds only on an empty directory, so a folder still holding untracked
        // files is left untouched.
        if (@rmdir(WindowsLongPath::forPhp($dir))) {
            $this->logger->debug('Pruned empty source folder: ' . LogText::path($dir), LogCategory::forClass(self::class));
        }
    }
}

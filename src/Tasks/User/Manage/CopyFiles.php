<?php

declare(strict_types=1);

namespace App\Tasks\User\Manage;

use App\Config\Config;
use App\Connections\Registry\ConnectionRunWatch;
use App\Core\Files\FileTransfer;
use App\Core\Files\OutputRoom;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\Rename\SidecarMove;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Contracts\RunCompletionProcessorInterface;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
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
use App\Tasks\Plans\CopyPlan;
use App\Tasks\Plans\FileOpEntry;
use App\Tasks\Plans\FileOperationNamePlanner;
use App\Tasks\Plans\PlanDestinations;
use App\Tasks\Plans\PlanEntryInterface;
use App\Tasks\Plans\TaskPlanRegistry;

/**
 * Copies selected files into one destination directory, keeping each file's basename. The
 * source is never touched, so this task is file-safe, declaring `mutatesFiles: false`, and
 * runs in parallel with mutating jobs by design.
 *
 * The destination decides the identity. A copy landing inside a library path is declared
 * {@see OutputKind::AddIndependent}, so the reconciler resolves its own episode-aware
 * identity from the filename. A copy outside every library is performed and logged with no
 * declared output, because there is nothing to track.
 *
 * @return Result<ProcessOutcome>
 */
#[ReadsConnections(through: [ConnectionRunWatch::class])]
#[Task(
    key                : '24498c2a',
    label              : 'Copy Files',
    writesFiles        : true,
    schedulable        : Schedulable::NeedsAPlan,
    description        : 'Selected files are copied into a destination folder.',
    changeVerb         : 'copied',
    icon               : 'fa-copy',
    category           : 'manage',
    // Accept every extension. A plan may target a .srt or .nfo sidecar rather than only
    // video.
    // A file copied before is copied again to another folder when a person asks.
    defaults           : ['include_extensions' => [], 'skip_processed' => false],
    offersUndo       : false,
    mutatesFiles       : false,
    planClass          : CopyPlan::class,
    requiresPlan       : true,
    // The plan is the input. See MoveFiles.
    sharedOptions      : false,
    // The filter knobs are meaningless against a validated plan, but the in-use check is
    // not: acting on a file another program is mid-write is the accident it prevents, and
    // the dialog's checkbox needs a per-run way through. It is accepted as a master key,
    // not redeclared in optionsSchema and given no `defaults` entry, so it keeps resolving
    // through the normal option chain and the user's tasks.default_check_file_use stays the
    // authority when no checkbox value is sent.
    acceptedSharedOptions: ['check_file_use'],
)]
class CopyFiles extends AbstractBatchProcessor implements RunCompletionProcessorInterface
{
    #[SkipReason(when: 'The run\'s copy list has no entry for the file, as when it was moved or renamed after the run was queued.', blocked: true)]
    private const string NO_PLAN_ENTRY = 'No plan entry for this file';

    #[SkipReason(when: 'The destination folder is the folder the file is in.')]
    private const string ALREADY_THERE = 'File is already in the destination folder';

    #[SkipReason(when: 'The file was deleted or moved after the run was queued.', blocked: true)]
    private const string SOURCE_MISSING = 'Source file is missing on disk';

    #[SkipReason(when: 'The destination folder already holds a file of the name the copy would take. Nothing is overwritten.', blocked: true)]
    private const string NAME_TAKEN = 'A file with the same name already exists at the destination';

    /** The plan's destinations grouped by folder, built once for the run's plan. */
    /** The names the plan gives files in the folder {@see destinationsIn()} read last, and its key. */
    private ?PlanDestinations $destinations = null;
    private string $destinationsFolder = '';

    /** @var list<string> The paths of the plan's files in the folder {@see heldIn()} read last. */
    private array $heldInFolder = [];
    private string $heldFolder = '';

    public function __construct(
        Config                            $config,
        LoggerInterface                   $logger,
        ResultHandler                     $resultHandler,
        private readonly TaskPlanRegistry $taskPlanRegistry,
        private readonly LibraryPathGuard $libraryPathGuard,
        private readonly LibraryChangeBroadcaster $libraryChangeBroadcaster,
        private readonly FileTransfer      $fileTransfer,
        private readonly FileOperationNamePlanner $namePlanner,
        private readonly FollowingSidecars $followingSidecars,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /**
     * Notify for the destinations that exist once the reconciler has completed, a page of the plan at a
     * time, so a run whose plan is read in pages never holds every copy it made. The run's broadcaster
     * asks each server about a folder once, however many pages name it.
     */
    #[\Override]
    public function afterRun(): void
    {
        $plan = $this->taskPlanRegistry->getPlan();
        $this->destinations = null;
        $this->destinationsFolder = '';
        $this->heldInFolder = [];
        $this->heldFolder = '';
        if (!$plan instanceof CopyPlan || $this->runOptions->isDryRun()) {
            return;
        }

        foreach ($this->taskPlanRegistry->index()->pages() as $entries) {
            $destinations = [];
            foreach ($entries as $entry) {
                if (!$entry instanceof FileOpEntry) {
                    continue;
                }
                $path = $this->taskPlanRegistry->destinationFor($entry->path, $plan->newPathOf($entry));
                if (is_file(WindowsLongPath::forPhp($path))) {
                    $destinations[] = $path;
                }
            }
            if ($destinations !== []) {
                $this->libraryChangeBroadcaster->afterCopy(
                    $destinations,
                    $plan->askConnections,
                );
            }
        }
    }

    /**
     * The names the plan gives files in `$folder`, read once for each folder the run copies files into,
     * from the plan's entries that go there, so a plan read in pages is never held whole.
     */
    private function destinationsIn(string $folder, CopyPlan $plan): PlanDestinations
    {
        $key = PathNormalizer::onDiskKey($folder) . "\0" . spl_object_id($plan);
        if ($this->destinations === null || $this->destinationsFolder !== $key) {
            $this->destinationsFolder = $key;
            $this->destinations = PlanDestinations::of(array_values(array_map(
                static fn(PlanEntryInterface $entry): string => $entry instanceof FileOpEntry ? $plan->newPathOf($entry) : $entry->targetPath(),
                $this->taskPlanRegistry->index()->into($folder),
            )));
        }

        return $this->destinations;
    }

    /**
     * The paths of the plan's files in `$folder`, which a video there never takes along as a sidecar,
     * because the plan copies each of them itself. Read once for each folder the run copies files from.
     *
     * @return list<string>
     */
    private function heldIn(string $folder, CopyPlan $plan): array
    {
        $key = PathNormalizer::onDiskKey($folder) . "\0" . spl_object_id($plan);
        if ($this->heldFolder !== $key) {
            $this->heldFolder = $key;
            $this->heldInFolder = $this->taskPlanRegistry->index()->pathsIn($folder);
        }

        return $this->heldInFolder;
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
        if (!$plan instanceof CopyPlan) {
            return Result::invalidArgumentFailure('Plan is missing or of the wrong type', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }

        // The destination is the entry's explicit new_path for a folder-expanded copy, or
        // the envelope's destination_dir joined to the file's basename for a plain file
        // copy.
        $newPath = $entry->newPath ?? PathNormalizer::join($plan->destinationDir, basename($realPath));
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

        if (!is_file(WindowsLongPath::forPhp($realPath))) {
            $this->logger->warning('Source not found on disk: ' . LogText::path($realPath), LogCategory::forClass(self::class));
            return ItemResult::skippedReason(TaskSkip::of(self::SOURCE_MISSING))->withCategory(LogCategory::forClass(self::class));
        }
        if (PathNormalizer::equalsOnDisk($realPath, $newPath)) {
            return ItemResult::skippedReason(TaskSkip::of(self::ALREADY_THERE))->withCategory(LogCategory::forClass(self::class));
        }
        if (file_exists(WindowsLongPath::forPhp($newPath))) {
            $this->logger->info('The destination already contains this file name, so the file is skipped.', LogCategory::forClass(self::class));
            $this->logger->debug('Destination: ' . LogText::path($newPath), LogCategory::forClass(self::class));
            return ItemResult::skippedReason(TaskSkip::of(self::NAME_TAKEN))->withCategory(LogCategory::forClass(self::class));
        }

        // A video's subtitles and other sidecars are copied with it.
        $sidecars = $plan->takeSidecars ? $this->followingSidecars->planHeld($realPath, $newPath, $this->heldIn(dirname($realPath), $plan)) : [];

        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject((new ProcessOutcomeBuilder())->markWouldChange()
                ->report(FollowingSidecars::reported(DestinationReport::of('Would copy', $newPath, $this->libraryPathGuard->configuredLibraryRoots(), requestedPath: $requestedPath), 'Sidecars', $sidecars))->build());
        }

        // The video and the sidecars that go with it ask the destination's disk for their room
        // together, as every output asks for its room, so a full disk copies none of them.
        $sidecarSources = array_values(array_map(static fn(SidecarMove $move): string => $move->oldPath, $sidecars));
        $room = $this->fileTransfer->roomToCopyAll([$realPath, ...$sidecarSources], $newPath, OutputRoom::copyOf($realPath, count($sidecarSources)))
            ->log($this->resultHandler, __METHOD__);
        if ($room->isFailure()) {
            return Result::fileSystemFailure('Could not copy the file')->withCause($room)->withCategory(LogCategory::forClass(self::class));
        }

        $folder = $this->fileTransfer->createDirectory($destinationDir)->log($this->resultHandler, __METHOD__);
        if ($folder->isFailure()) {
            return Result::fileSystemFailure("Could not create the destination folder\n" . LogText::path($destinationDir))
                ->withCause($folder)->withCategory(LogCategory::forClass(self::class));
        }

        // The engine's copy stages into the destination folder's own temp directory and
        // renames the finished file into place. A copy that dies part way through therefore
        // leaves no plausible-looking partial under a real name for the scanner to index as
        // a library file.
        $copied = $this->fileTransfer->copy($realPath, $newPath, $this->transferOptions('copy-task', $realPath, preserveMtime: true))
            ->log($this->resultHandler, __METHOD__);
        if ($copied->isFailure()) {
            return Result::fileSystemFailure('Could not copy the file')->withCause($copied)->withCategory(LogCategory::forClass(self::class));
        }

        $this->taskPlanRegistry->recordDestination($realPath, $newPath);

        $this->logger->info('Copied ' . LogText::path($realPath) . ' to ' . LogText::path($newPath), LogCategory::forClass(self::class));
        $copied = $this->followingSidecars->copy($sidecars);
        $report = FollowingSidecars::reported(DestinationReport::of('Copied', $newPath, $this->libraryPathGuard->configuredLibraryRoots(), requestedPath: $requestedPath), 'Sidecars', $copied);

        // A copy inside a library gets its own durable identity, through an episode-aware
        // find-or-create. A copy outside every library is untracked.
        $inLibrary = $this->libraryPathGuard->isWithin($destinationDir, $this->libraryPathGuard->libraryRoots());
        if (!$inLibrary) {
            // The effect is declared rather than left implicit. A bare markChanged() here
            // is the shape the effect contract rejects, so the reconciler errors the item
            // and a copy that verified perfectly ends the run completed_with_errors. The
            // copy is the effect and it is outside every library, which is what
            // AddUntracked says.
            $outcome = (new ProcessOutcomeBuilder())->markChanged()->report($report)
                ->withOutput(new OutputFile($newPath, OutputKind::AddUntracked));
            foreach ($copied as $sidecar) {
                $outcome->withOutput(new OutputFile($sidecar->newPath, OutputKind::AddUntracked));
            }

            return Result::successWithObject($outcome->build());
        }

        // Each copied sidecar is a file of its own in the library, as the copied video is.
        $outcome = (new ProcessOutcomeBuilder())->markChanged()->report($report)
            ->withOutput(new OutputFile($newPath, OutputKind::AddIndependent));
        foreach ($copied as $sidecar) {
            $outcome->withOutput(new OutputFile($sidecar->newPath, OutputKind::AddIndependent));
        }

        return Result::successWithObject($outcome->build());
    }
}

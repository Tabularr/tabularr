<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Config\Config;
use App\Connections\Registry\ConnectionRunWatch;
use App\Core\Files\FileTransfer;
use App\Core\Files\LongNamePolicy;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\DbClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Cleanup\TrashFileMover;
use App\Library\Cleanup\TrashFolder;
use App\Library\Files\DeleteReason;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\TrashCopyRole;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser;
use App\MediaProcessing\Subtitles\Naming\SubtitleFileNamer;
use App\MediaProcessing\Subtitles\Naming\SubtitleNameConflict;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Contracts\RecordsMovesForUndoInterface;
use App\Tasks\Batch\Contracts\RunCompletionProcessorInterface;
use App\Tasks\Batch\Contracts\WritesMovesAheadInterface;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Plans\SubtitleFileEntry;
use App\Tasks\Plans\SubtitleFilePlan;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\SubtitleApply\RefusesPlannedLineChoices;
use App\Tasks\SubtitleApply\SkipsFilesOffThePlan;
use App\Tasks\SubtitleApply\SubtitleFilePlanAdmission;

/**
 * Renames external subtitle files to the names Edit Subtitles previewed, for Name and
 * language.
 *
 * It runs only from a {@see SubtitleFilePlan} whose entries carry `new_name`, so it is
 * hidden from the Task Picker. An entry whose file changed since the preview is skipped, as
 * in the other subtitle tasks. A name that is taken when the task runs follows the entry's
 * choice: Skip leaves the file, Keep Both adds the first free counter before the tags, and
 * Replace moves the file holding the name to the trash first. A renamed file the library
 * records moves its row; one it does not record is registered under its new name, so every
 * renamed file has a history row.
 *
 * @return Result<ProcessOutcome>
 */
#[ReadsConnections(through: [ConnectionRunWatch::class])]
#[Task(
    key                  : '007417ad',
    label                : 'Rename Subtitle Files',
    writesFiles          : true,
    schedulable          : Schedulable::NeedsAPlan,
    renamesOnly          : true,
    description          : 'Subtitle files are renamed to the names and languages chosen in ' . NameMark::OPEN . 'Edit Subtitles' . NameMark::CLOSE . '.',
    changeVerb           : 'renamed',
    icon                 : 'fa-file-pen',
    category             : 'subtitles',
    defaults             : ['include_extensions' => [], 'skip_processed' => false],
    mutatesFiles         : true,
    offersUndo           : true,
    leavesDiscTreesWhole : true,
    planClass            : SubtitleFilePlan::class,
    requiresPlan         : true,
    sharedOptions        : false,
    acceptedSharedOptions: ['check_file_use', 'ask_connections_to_rescan'],
)]
class RenameSubtitles extends AbstractBatchProcessor implements RunCompletionProcessorInterface, RecordsMovesForUndoInterface, WritesMovesAheadInterface
{
    use SkipsFilesOffThePlan;
    use RefusesPlannedLineChoices;

    private const string CATEGORY = self::class;

    #[SkipReason(when: 'The *Edit Subtitles* plan holds the file but gives it no new name.')]
    private const string NO_NEW_NAME = 'The plan gives this file no new name';

    #[SkipReason(when: 'Another file holds the new name, and the choice for a taken name in *Edit Subtitles* is *Skip*.')]
    private const string NAME_TAKEN = 'A file named {name} exists';

    /**
     * The plan the renames below belong to, held as a reference, because this processor is
     * a singleton and a later job must never announce an earlier job's renames.
     */
    private ?SubtitleFilePlan $renamedPlan = null;

    /** @var list<array{kind: string, oldPath: string, newPath: string}> */
    private array $renamed = [];

    public function __construct(
        Config                                        $config,
        LoggerInterface                               $logger,
        ResultHandler                                 $resultHandler,
        private readonly TaskPlanRegistry             $taskPlanRegistry,
        private readonly SubtitleFilePlanAdmission    $planAdmission,
        private readonly SubtitleNameParser           $nameParser,
        private readonly FileTransfer                 $fileTransfer,
        private readonly TrashFileMover               $trashFileMover,
        private readonly MediaFileRepository          $mediaFileRepository,
        private readonly MediaFileLifecycleRepository $lifecycleRepository,
        private readonly LibraryChangeBroadcaster     $broadcaster,
        private readonly LongNamePolicy               $longNamePolicy,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /**
     * The new path of each file the plan gives a new name, for the renames a batch writes down before its
     * first file is renamed. A file whose new name is taken, a link, a file not on the disk, and one the plan
     * keeps line choices for are left to their own step, which writes what it renames as it renames it, and
     * a rename the step does not make leaves the list again.
     */
    #[\Override]
    protected function movesAheadOf(array $paths): array
    {
        if (!$this->taskPlanRegistry->getPlan() instanceof SubtitleFilePlan) {
            return [];
        }
        $moves = [];
        foreach ($paths as $path) {
            $entry = $this->taskPlanRegistry->entryForPath($path);
            if (!$entry instanceof SubtitleFileEntry || $entry->newName === '' || $entry->newName === basename($path) || $this->planAdmission->carriesLineChoices($path)) {
                continue;
            }
            $newPath = dirname($path) . '/' . $entry->newName;
            if (is_link(WindowsLongPath::forPhp($path)) || !is_file(WindowsLongPath::forPhp($path)) || $this->holdsAnotherFile($path, $newPath)) {
                continue;
            }
            $moves[$path] = $newPath;
        }

        return $moves;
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
        $refusal = $this->planAdmission->refusal($realPath);
        if ($refusal !== null) {
            return $this->planSkip($refusal, $realPath, LogCategory::forClass(self::CATEGORY));
        }
        if ($this->planAdmission->carriesLineChoices($realPath)) {
            return $this->lineChoiceSkip($realPath, LogCategory::forClass(self::CATEGORY));
        }
        $entry = $this->taskPlanRegistry->entryForPath($realPath);
        if (!$entry instanceof SubtitleFileEntry || $entry->newName === '') {
            return $this->skippedItem(TaskSkip::of(self::NO_NEW_NAME), LogCategory::forClass(self::CATEGORY));
        }

        $newPath = dirname($realPath) . '/' . $entry->newName;
        // Bytes rather than equalsOnDisk(), which case-folds on Windows. A name that differs
        // only in letter case is a rename on every filesystem, as the preview shows it.
        if ($entry->newName === basename($realPath)) {
            return Result::successWithObject(
                (new ProcessOutcomeBuilder())->markEvaluated()->report(FileReport::summary('Already named ' . $entry->newName))->build(),
                'No change: the new name equals the current name.',
                LogLevel::Debug,
            )->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $replacing = false;
        if ($this->holdsAnotherFile($realPath, $newPath)) {
            if ($entry->onConflict === SubtitleNameConflict::Skip) {
                return $this->skippedItem(TaskSkip::of(self::NAME_TAKEN, name: $entry->newName), LogCategory::forClass(self::CATEGORY));
            }
            if ($entry->onConflict === SubtitleNameConflict::KeepBoth) {
                $newPath = $this->keepBothPath($newPath);
            } else {
                $replacing = true;
            }
        }

        $refusal = $this->replacementRefusal($replacing ? [$newPath] : []);
        if ($refusal->isFailure()) {
            return Result::databaseFailure('Could not read the safety policies')->withCause($refusal);
        }
        $protected = $refusal->getValue();
        if ($protected !== null) {
            return Result::successWithObject($protected);
        }

        // A subtitle pairs with its video by name, so a name past the Long Name Handling limit is
        // refused rather than cut, and the batch processor skips the file with the refusal
        // it finds in the cause.
        $fits = $this->longNamePolicy->fit($newPath, pairedSidecar: true)->log($this->resultHandler, __METHOD__);
        if ($fits->isFailure()) {
            return Result::fileSystemFailure('Could not rename the subtitle')->withCause($fits);
        }

        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject(
                (new ProcessOutcomeBuilder())->markWouldChange()->report($this->report(basename($newPath), $replacing, true))->build(),
                'Dry run: would rename to ' . LogText::name(basename($newPath)),
                LogLevel::Verbose,
            )->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        // The file it replaces is claimed with the file it renames, all or none, because a run
        // that held one of them while it waited for the other could wait for a run that moves the
        // whole folder, which waits for the first.
        $claim = $this->claimFileForMutation($taskRunFile, $replacing ? [$newPath] : []);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }
        if ($replacing) {
            // The destination may have disappeared while another task held it.
            clearstatcache(true, $newPath);
            $replacing = $this->holdsAnotherFile($realPath, $newPath);
        }
        if ($replacing) {
            $replaced = $this->moveReplacedToTrash($taskRunFile, $newPath);
            // The trash move words its own cause, so the failure goes up as it is.
            if ($replaced->isFailure()) {
                return $replaced;
            }
        }

        // The new name sits in the file's own folder, so this is a rename, and a
        // cross-device answer is a defect to report rather than a copy to fall back on.
        $noted = $this->writeMovesForUndo([$realPath => $newPath])->log($this->resultHandler, __METHOD__);
        $renamed = $noted->isFailure() ? $noted : $this->fileTransfer->rename($realPath, $newPath)->log($this->resultHandler, __METHOD__);
        if ($renamed->isFailure()) {
            return Result::fileSystemFailure('Could not rename the subtitle')->withCause($renamed)
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $this->logger->info('Renamed ' . LogText::path($realPath) . ' to ' . LogText::name(basename($newPath)), LogCategory::forClass(self::CATEGORY));
        $this->rememberRename($realPath, $newPath);

        // A file the library records moves its row. One it does not record is registered
        // under the new name, as Upload Subtitles registers the files it writes.
        $kind = $taskRunFile->getMediaFileId() !== null ? OutputKind::Move : OutputKind::AddIndependent;

        return Result::successWithObject(
            (new ProcessOutcomeBuilder())
                ->markChanged()
                ->withOutput(new OutputFile($newPath, $kind))
                ->report($this->report(basename($newPath), $replacing, false))
                ->build(),
        );
    }

    /** Tells the media manager and the media servers about the renames, once the run's rows are written. */
    #[\Override]
    public function afterRun(): void
    {
        $plan = $this->taskPlanRegistry->getPlan();
        $renamed = $plan instanceof SubtitleFilePlan && $plan === $this->renamedPlan ? $this->renamed : [];
        $this->renamedPlan = null;
        $this->renamed = [];
        if ($renamed === [] || $this->runOptions->isDryRun()) {
            return;
        }

        $this->broadcaster->afterMoveOrRename(
            $renamed,
            $this->runOptions->isAskConnectionsToRescan(),
            array_column($renamed, 'newPath'),
        );
    }

    private function rememberRename(string $oldPath, string $newPath): void
    {
        $plan = $this->taskPlanRegistry->getPlan();
        if (!$plan instanceof SubtitleFilePlan) {
            return;
        }
        if ($this->renamedPlan !== $plan) {
            $this->renamedPlan = $plan;
            $this->renamed = [];
        }
        $this->renamed[] = ['kind' => 'file', 'oldPath' => $oldPath, 'newPath' => $newPath];
    }

    /**
     * Whether the new name is taken by a file other than the one being renamed.
     *
     * A case-insensitive filesystem answers the new spelling of a case-only rename from the
     * source itself. That answer is never a conflict, because Replace would trash the file
     * being renamed and Keep Both would number a name nothing else holds.
     */
    private function holdsAnotherFile(string $realPath, string $newPath): bool
    {
        return (file_exists(WindowsLongPath::forPhp($newPath)) || is_link(WindowsLongPath::forPhp($newPath)))
            && !$this->fileTransfer->sameFileUnderAnotherCase($realPath, $newPath);
    }

    /** The first free Keep Both name for a taken path. */
    private function keepBothPath(string $takenPath): string
    {
        $name = basename($takenPath);
        $stem = $this->nameParser->titlePart($name);
        for ($counter = 1; ; $counter++) {
            $candidate = dirname($takenPath) . '/' . SubtitleFileNamer::numbered($name, $stem, $counter);
            if (!file_exists(WindowsLongPath::forPhp($candidate)) && !is_link(WindowsLongPath::forPhp($candidate))) {
                return $candidate;
            }
        }
    }

    /**
     * Moves the file holding the new name to the trash, and marks its row trashed when the
     * library records it. The item records the copy of a file the library does not list.
     *
     * @return Result<ProcessOutcome|null>
     */
    private function moveReplacedToTrash(TaskRunFile $taskRunFile, string $path): Result
    {
        // The row is read before the file moves, because a file in the trash whose row stays
        // live would be listed at the name the rename takes.
        $replaced = $this->mediaFileRepository->findLiveFileByPath($path)->log($this->resultHandler, __METHOD__);
        if ($replaced->isFailure()) {
            return self::destinationUnanswered($replaced);
        }
        $target = $this->trashFileMover->resolveTarget($path, TrashFolder::of(self::class))->log($this->resultHandler, __METHOD__);
        if ($target->isFailure()) {
            return Result::fileSystemFailure('Could not move the replaced subtitle to the trash')->withCause($target)
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $trashPath = $target->getValue();
        $moved = $this->trashFileMover->moveToTrash($path, $trashPath)->log($this->resultHandler, __METHOD__);
        if ($moved->isFailure()) {
            return Result::fileSystemFailure('Could not move the replaced subtitle to the trash')->withCause($moved)
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $replacedId = RowCast::int($replaced->getValue()['media_file_id'] ?? null);
        if ($replacedId > 0) {
            $deleted = $this->lifecycleRepository->softDeleteFile($replacedId, DbClock::now(), DeleteReason::TRASHED, $trashPath)->log($this->resultHandler, __METHOD__);
            if ($deleted->isFailure()) {
                return Result::databaseFailure('Could not record the replaced subtitle in the trash')->withCause($deleted);
            }
        } else {
            $taskRunFile->addTrashFile(TrashCopyRole::REPLACED, $trashPath, originalPath: $path);
        }
        $this->logger->info('Moved ' . LogText::path($path) . ' to the trash to take its name.', LogCategory::forClass(self::CATEGORY));

        return Result::success('Replaced file moved to the trash.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The failure of a rename whose new name the database did not answer about.
     *
     * @param Result<mixed> $read
     * @return Result<never>
     */
    private static function destinationUnanswered(Result $read): Result
    {
        return Result::databaseFailure('The database did not answer about the file at the new name, so the subtitle was not renamed.')
            ->withFailureReason(MessageAudience::Reader)->withCause($read)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    private function report(string $newName, bool $replaced, bool $dryRun): FileReport
    {
        $report = FileReport::summary(($dryRun ? 'Would rename to ' : 'Renamed to ') . $newName);

        return $replaced
            ? $report->withDetail(FileReportDetail::tags($dryRun ? 'Would replace' : 'Replaced', [['text' => $newName, 'title' => 'The file that held this name went to the trash']], FileReportTagTone::Removed))
            : $report;
    }

    /**
     * A run a person starts on Automatic reads its files from the library database, as the other
     * subtitle tasks do, rather than walk the disk before it starts. A folder outside every
     * library is still walked, and a run that Bazarr or another trigger starts walks as before.
     */
    #[\Override]
    public function getDefaultSearchMode(): string
    {
        return SearchMode::DATABASE;
    }
}

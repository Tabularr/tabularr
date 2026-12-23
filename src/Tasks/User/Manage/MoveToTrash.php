<?php

declare(strict_types=1);

namespace App\Tasks\User\Manage;

use App\Config\Config;
use App\Connections\Registry\ConnectionRunWatch;
use App\Core\Files\NfoWriteGate;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Cleanup\TrashFileMover;
use App\Library\Cleanup\TrashFolder;
use App\Library\Cleanup\VideoNfoFiles;
use App\Library\Files\TrashCopyRole;
use App\Library\Files\TrashRecordHint;
use App\Library\Paths\TitlePathResolver;
use App\Library\Rename\SidecarFiles;
use App\MediaManager\TrashUnmonitorCoordinator;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Processors\OutputFileReconciler;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\TaskRunOptions;

/**
 * Moves files to the trash, and when the run asks, unmonitors them in Sonarr, Radarr or
 * Lidarr first so they are not downloaded again.
 *
 * The unmonitor runs in {@see beforeBatch()} for each title, before any of its files moves,
 * and only for files the trash would take. A file whose unmonitor is refused or fails stays
 * where it is, and its result says why. A file unmonitored and then not moved is monitored
 * again in {@see afterBatch()}, unless another trashed file still names the same item.
 *
 * @return Result<null>
 */
#[ReadsConnections(through: [ConnectionRunWatch::class])]
#[Task(
    key          : 'cb0081ea',
    label        : 'Move to Trash',
    writesFiles  : true,
    schedulable  : Schedulable::RemovesPickedFiles,
    description  : 'Files are moved to the trash folder inside their library, or to the ' . NameMark::OPEN . 'Trash Folder' . NameMark::CLOSE . ' set on the ' . NameMark::OPEN . SettingsPath::Trash->value . NameMark::CLOSE . ' page.',
    changeVerb   : 'trashed',
    icon         : 'fa-trash',
    category     : 'manage',
    defaults     : [
        'unmonitor_in_media_manager' => self::DEFAULT_UNMONITOR_IN_MEDIA_MANAGER,
        'skip_processed' => false,
    ],
    optionsSchema: [
        [
            'key'         => 'unmonitor_in_media_manager',
            'type'        => 'checkbox',
            'label'       => 'Unmonitor in Media Manager',
            'description' => 'Trashed episodes are unmonitored in Sonarr, movies in Radarr, and whole albums in Lidarr, so they are not downloaded again, and a restore monitors them again. A file that cannot be unmonitored, such as some tracks of an album, is not trashed.',
        ],
    ],
    mutatesFiles : true,
    hiddenSharedOptions: ['update_version_tag'],
    removesFiles : true,
    removesFilesTitle : 'Moves the files to the trash, and nothing takes their place.',
    showInTaskPicker: false,
    notice: [
        'message' => 'The title stays in its media manager, which may download the files again unless ' . NameMark::OPEN . 'Unmonitor in Media Manager' . NameMark::CLOSE . ' is on.',
        'type' => 'warning',
    ],
    searchTerms: ['delete', 'remove'],
)]
class MoveToTrash extends AbstractBatchProcessor
{
    /** Off by default. Unmonitoring says the user does not want the item back, which is a choice per trash. */
    public const bool DEFAULT_UNMONITOR_IN_MEDIA_MANAGER = false;

    #[SkipReason(when: 'An NFO file waited to go to the trash with its video, and the run stopped before it reached the video.')]
    private const string STAYED = 'Stayed in its folder, because the run stopped before it reached {video}';

    #[SkipReason(when: 'In a dry run, an NFO file waited to go to the trash with its video, and the run stopped before it reached the video.')]
    private const string WOULD_STAY = 'Would stay in its folder, because the run stopped before it reached {video}';

    #[SkipReason(when: 'An NFO file waited to go to the trash with its video, and the video moved to another folder before the run reached it.')]
    private const string VIDEO_MOVED = 'Stayed in its folder, because {video} moved away before the run reached it';

    /** @var array<string, string> */
    private array $deletedDirectories = [];

    /**
     * Why a file of this batch must stay in place, by `spl_object_id()` of its TaskRunFile.
     * Per-run state on a memoized singleton, so {@see beforeBatch()} clears it.
     *
     * @var array<int, string>
     */
    private array $refusals = [];

    /**
     * The `media_files` id of each file whose unmonitor this batch recorded, by
     * `spl_object_id()` of its TaskRunFile, and the files that reached the trash. Per-run
     * state on a memoized singleton, so {@see beforeBatch()} clears both.
     *
     * @var array<int, int>
     */
    private array $unmonitoredFileIds = [];

    /** @var array<int, string> The path each trashed file had, by `spl_object_id()`. */
    private array $trashed = [];

    /**
     * The video each NFO item of this batch goes to the trash with, by the `spl_object_id()` of the
     * NFO item, as {@see VideoNfoFiles::ownerIn()} chooses it among the batch's videos. A library
     * that lists NFO files hands the run each one as an item of its own, as the Delete dialog's
     * Folders mode does. Per-run state, cleared in {@see beforeBatch()}.
     *
     * @var array<int, TaskRunFile>
     */
    private array $nfoOwners = [];

    /** @var array<int, true> The items this batch has begun, by `spl_object_id()`. */
    private array $begun = [];

    /**
     * Where each NFO file that went to the trash with its video landed, by the
     * {@see PathNormalizer::onDiskKey()} of the place it left, so the NFO file's own item says it
     * went with the video. Per-run state, cleared in {@see beforeBatch()}.
     *
     * @var array<string, string>
     */
    private array $movedAlong = [];

    /** @var array<int, true> The videos a dry run would move to the trash, by `spl_object_id()`. */
    private array $wouldTrash = [];

    /**
     * The NFO items that wait for their video, by the `spl_object_id()` of the video, until the
     * video goes to the trash and takes them along, or stays, which {@see afterItem()} and
     * {@see afterBatch()} settle. Per-run state, cleared in {@see beforeBatch()}.
     *
     * @var array<int, list<TaskRunFile>>
     */
    private array $waiting = [];

    /**
     * The videos whose claim holds the NFO files that waited for them, by `spl_object_id()`, so
     * those may go to the trash on their own should the video stay. Per-run state.
     *
     * @var array<int, true>
     */
    private array $heldAlong = [];

    public function __construct(
        Config                          $config,
        LoggerInterface                 $logger,
        ResultHandler                   $resultHandler,
        private readonly TrashFileMover $trashFileMover,
        private readonly LibraryChangeBroadcaster $libraryChangeBroadcaster,
        private readonly TitlePathResolver $titlePathResolver,
        private readonly TrashUnmonitorCoordinator $unmonitor,
        private readonly TaskRunOptions $taskRunOptions,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /** One batch per title, so a title's files are unmonitored together before any of them moves. */
    #[\Override]
    public function getDefaultBatchMode(): string
    {
        return BatchMode::TITLE;
    }

    /**
     * Unmonitors what this batch trashes, title by title, before any file moves.
     *
     * The run's batch mode can differ from the default, so the files are grouped by title
     * here rather than trusting the batch to hold one. A dry run reads the media manager and
     * reports, and changes nothing.
     */
    #[\Override]
    protected function beforeBatch(BatchContext $batch): void
    {
        $this->deletedDirectories = [];
        $this->refusals = [];
        $this->unmonitoredFileIds = [];
        $this->trashed = [];
        $this->nfoOwners = [];
        $this->begun = [];
        $this->waiting = [];
        $this->heldAlong = [];
        $this->movedAlong = [];
        $this->wouldTrash = [];

        if ((bool) $this->taskRunOptions->get('unmonitor_in_media_manager', self::DEFAULT_UNMONITOR_IN_MEDIA_MANAGER)) {
            $this->unmonitorBatch($batch);
        }
        $this->nfoOwners = $this->nfoOwnersOf($batch->getTaskRunFiles());
    }

    /** Groups the batch's files by title and unmonitors each title's files the trash would take. */
    private function unmonitorBatch(BatchContext $batch): void
    {
        /** @var array<string, array{titlePath: string, files: array<int, TaskRunFile>}> $byTitle */
        $byTitle = [];
        foreach ($batch->getTaskRunFiles() as $taskRunFile) {
            // A file the trash refuses is never unmonitored, because it stays where it is.
            $trashRefusal = $this->trashFileMover->refusalBeforeMove($taskRunFile->getRealPath());
            if ($trashRefusal !== '') {
                $this->refusals[spl_object_id($taskRunFile)] = $trashRefusal;
                continue;
            }
            $titlePath = $this->titlePathFor($taskRunFile);
            if ($titlePath === '') {
                $this->refusals[spl_object_id($taskRunFile)] = 'Could not tell which title this file belongs to, so it cannot be unmonitored.';
                continue;
            }
            $key = PathNormalizer::onDiskKey($titlePath);
            $byTitle[$key]['titlePath'] = $titlePath;
            $byTitle[$key]['files'][spl_object_id($taskRunFile)] = $taskRunFile;
        }

        foreach ($byTitle as $group) {
            $this->unmonitorTitle($group['titlePath'], $group['files']);
        }
    }

    #[\Override]
    protected function afterBatch(BatchContext $batch): void
    {
        // A video the run never reached, because it stopped or ran out of time first, or because it
        // moved away before its turn, leaves the NFO files that waited for it in their folder.
        $stopped = ($batch->getDeadline()?->stopAsked() ?? false) || ($batch->getDeadline()?->runLimitApplied() ?? false);
        foreach ($this->waiting as $nfos) {
            foreach ($nfos as $nfo) {
                $this->leftBehind($nfo, $batch, $stopped);
            }
        }
        $this->waiting = [];
        $removed = array_values($this->trashed);
        $this->monitorAgainWhatStayed();
        $directories = array_values($this->deletedDirectories);
        $this->deletedDirectories = [];
        if ($directories !== []) {
            // Both halves are the run's master options, read live. The Delete dialog's two
            // checkboxes post them, and each connection's Scan Requests choice then decides.
            // A media manager rescan only marks the trashed files missing. The title stays
            // managed there and may be downloaded again.
            $this->libraryChangeBroadcaster->afterDelete(
                $directories,
                $this->runOptions->isAskConnectionsToRescan(),
                $this->runOptions->isAskConnectionsToRescan(),
                $removed,
            );
        }
    }

    /**
     * Settles the NFO files that waited for this video. When the video went to the trash, or a dry
     * run would move it there, each one's row says it went with the video, and one that could not
     * go with it goes on its own, as when the video stays.
     *
     * When the video did not go to the trash and its claim held them, the video failed after a
     * safety policy, another run, and the file's use let it go ahead, so they go to the trash on their own, as an NFO file whose video the
     * trash refuses does, unless a stop was asked, which starts no other file. A video that another
     * app deleted before its turn was found gone after its claim passed the safety policies and
     * locked them with it, and nothing is left to keep them with, so they go on their own too. When
     * the claim held them back, the same reason holds them, so they take the video's result, and a
     * video that moved to another folder before its turn leaves them in their folder.
     */
    #[\Override]
    protected function afterItem(TaskRunFile $taskRunFile, BatchContext $batch): void
    {
        $nfos = $this->waiting[spl_object_id($taskRunFile)] ?? [];
        unset($this->waiting[spl_object_id($taskRunFile)]);
        $outcome = $batch->getOutcome($taskRunFile);
        if ($nfos === []) {
            return;
        }
        if (isset($this->trashed[spl_object_id($taskRunFile)]) || $outcome?->wouldChange === true) {
            foreach ($nfos as $nfo) {
                $batch->setOutcome($nfo, $this->wentAlong($nfo, $taskRunFile) ?? $this->trashAlone($nfo));
                if ($batch->getOutcome($nfo)?->changed === true) {
                    $batch->reconcileItem($nfo);
                }
            }
            return;
        }
        foreach ($nfos as $nfo) {
            if ($batch->getDeadline()?->stopAsked() ?? false) {
                $this->leftBehind($nfo, $batch, true);
            } elseif (isset($this->heldAlong[spl_object_id($taskRunFile)]) || $outcome?->report?->summary === FileReport::REASON_GONE_BEFORE_CHANGE) {
                $batch->setOutcome($nfo, $this->trashAlone($nfo));
                if ($batch->getOutcome($nfo)?->changed === true) {
                    $batch->reconcileItem($nfo);
                }
            } elseif ($outcome !== null) {
                $batch->setOutcome($nfo, $outcome);
            } else {
                $this->leftBehind($nfo, $batch, false);
            }
        }
    }

    /**
     * The row of an NFO file that stays, because the run stopped before it reached the video it
     * waited for, or because the video moved away before its turn.
     */
    private function leftBehind(TaskRunFile $nfo, BatchContext $batch, bool $stopped): void
    {
        $video = $this->nfoOwners[spl_object_id($nfo)] ?? null;
        $name = $video?->getBaseName() ?? 'its video';
        $batch->setOutcome($nfo, ProcessOutcome::skipped()->withReport(match (true) {
            !$stopped                     => TaskSkip::of(self::VIDEO_MOVED, video: $name),
            $this->runOptions->isDryRun() => TaskSkip::of(self::WOULD_STAY, video: $name),
            default                       => TaskSkip::of(self::STAYED, video: $name),
        }));
    }

    /**
     * Moves an NFO file whose video stayed to the trash on its own, as a file of its own, so
     * restoring it puts it back. The video's claim holds it, see {@see processItem()}.
     */
    private function trashAlone(TaskRunFile $nfo): ProcessOutcome
    {
        $realPath = $nfo->getRealPath();
        $target = $this->trashFileMover->resolveTarget($realPath, TrashFolder::of(self::class))->log($this->resultHandler, __METHOD__);
        if ($target->isFailure()) {
            return ProcessOutcome::failed()->withReport(FileReport::failure(Result::fileSystemFailure('Could not choose the trash destination')->withCause($target)));
        }
        if ($this->runOptions->isDryRun()) {
            return (new ProcessOutcomeBuilder())->markWouldChange()->report($this->trashReport($nfo))->build();
        }
        $this->libraryChangeBroadcaster->removingFile($realPath, $this->runOptions->isAskConnectionsToRescan());
        $moved = $this->trashFileMover->moveToTrash($realPath, $target->getValue(), $this->transferOptions('trash', $realPath), new TrashRecordHint(mediaFileId: $nfo->getMediaFileId() ?? 0))
            ->log($this->resultHandler, __METHOD__);
        if ($moved->isFailure()) {
            $this->libraryChangeBroadcaster->filePutBack($realPath);

            return ProcessOutcome::failed()->withReport(FileReport::failure(Result::fileSystemFailure('Could not move the file to the trash')->withCause($moved)));
        }
        $this->logger->info(LogText::path($realPath) . ' went to the trash on its own, because its video did not go there.', LogCategory::forClass(self::class));
        $this->trashed[spl_object_id($nfo)] = $realPath;
        $directory = dirname($realPath);
        $this->deletedDirectories[$directory] = $directory;

        return (new ProcessOutcomeBuilder())
            ->markChanged()
            ->report($this->trashReport($nfo))
            ->withOutput(new OutputFile($target->getValue(), OutputKind::Trash))
            ->build();
    }

    /**
     * Each trashed file is recorded in the library as it moves, so a run ended in the middle of
     * a title leaves no file in the trash that the library still lists as live.
     */
    #[\Override]
    protected function afterItemSuccess(TaskRunFile $taskRunFile, BatchContext $batch): void
    {
        if ($batch->getOutcome($taskRunFile)->changed ?? false) {
            $batch->reconcileItem($taskRunFile);
        }
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $realPath = $taskRunFile->getRealPath();
        $this->logger->debug('processItem: ' . LogText::path($realPath), LogCategory::forClass(self::class));

        $this->begun[spl_object_id($taskRunFile)] = true;
        $refusal = $this->refusals[spl_object_id($taskRunFile)] ?? null;
        if ($refusal !== null) {
            return Result::runtimeFailure("Could not prepare the file for the trash\n" . $refusal);
        }

        // An NFO file whose video comes later in the run waits for it, and the video takes it to
        // the trash as trashed with it, so restoring the video puts it back. A video that stays
        // sends it on its own, and one the run never reaches leaves it, as afterItem() and
        // afterBatch() decide. One whose video came first went with it already, and its row says
        // so, unless it could not go, when it goes on its own below.
        $owner = $this->nfoOwners[spl_object_id($taskRunFile)] ?? null;
        $along = $owner !== null && isset($this->begun[spl_object_id($owner)]) ? $this->wentAlong($taskRunFile, $owner) : null;
        if ($along !== null) {
            return Result::successWithObject($along);
        }
        if ($owner !== null && !isset($this->begun[spl_object_id($owner)])) {
            $this->waiting[spl_object_id($owner)][] = $taskRunFile;
            $summary = ($this->runOptions->isDryRun() ? 'Would go to the trash with ' : 'Goes to the trash with ')
                . $owner->getBaseName() . ' later in this run';

            return Result::successWithObject((new ProcessOutcomeBuilder())->markEvaluated()->report(FileReport::summary($summary))->build());
        }

        // A video that NFO files wait for claims them with itself, before anything that can fail,
        // so a safety policy, another run, or a use that holds one holds the video too, and they
        // may go to the trash on their own should the video then fail.
        $waiting = $this->waiting[spl_object_id($taskRunFile)] ?? [];
        if ($waiting !== []) {
            $claim = $this->claimFileForMutation($taskRunFile, array_map(static fn(TaskRunFile $nfo): string => $nfo->getRealPath(), $waiting));
            if ($claim->isFailureOrNoOp()) {
                return $claim;
            }
            $this->heldAlong[spl_object_id($taskRunFile)] = true;
        }

        $targetResult = $this->trashFileMover->resolveTarget($realPath, TrashFolder::of(self::class));
        if ($targetResult->isFailure()) {
            return Result::fileSystemFailure('Could not choose the trash destination')->withCause($targetResult);
        }
        $trashFile = $targetResult->getValue();

        if ($this->runOptions->isDryRun()) {
            $this->wouldTrash[spl_object_id($taskRunFile)] = true;

            return Result::successWithObject((new ProcessOutcomeBuilder())->markWouldChange()->report($this->trashReport($taskRunFile))->build());
        }

        // The trash move happens from here, so the file is claimed now rather than during
        // the checks above, with the NFO files it takes to the trash, so no other run changes
        // one of them while it moves.
        $nfoFiles = VideoNfoFiles::besideVideo($realPath)->log($this->resultHandler, __METHOD__);
        $claim = $this->claimFileForMutation($taskRunFile, $nfoFiles->isSuccess() ? $nfoFiles->getValue() : []);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        $this->libraryChangeBroadcaster->removingFile($realPath, $this->runOptions->isAskConnectionsToRescan());
        $moved = $this->trashFileMover->moveToTrash(
            $realPath,
            $trashFile,
            $this->transferOptions('trash', $realPath),
            new TrashRecordHint(mediaFileId: $taskRunFile->getMediaFileId() ?? 0),
        );
        if ($moved->isFailure()) {
            $this->libraryChangeBroadcaster->filePutBack($realPath);
            return Result::fileSystemFailure('Could not move the file to the trash')->withCause($moved);
        }

        $this->logger->verbose('The task succeeds.');
        $this->trashed[spl_object_id($taskRunFile)] = $realPath;
        $this->trashNfoFilesOf($realPath, $taskRunFile->getMediaFileId() ?? 0);
        $directory = dirname($realPath);
        $this->deletedDirectories[$directory] = $directory;

        return Result::successWithObject(
            (new ProcessOutcomeBuilder())
                ->markChanged()
                ->report($this->trashReport($taskRunFile))
                ->withOutput(new OutputFile($trashFile, OutputKind::Trash))
                ->build(),
        );
    }

    /**
     * Moves the NFO files that belong to the video just trashed from `$videoPath` to the trash
     * with it, as {@see VideoNfoFiles} decides, each recorded as a copy of the video, so restoring
     * the video puts them back. An NFO file that cannot move stays, and the video's move stands.
     */
    private function trashNfoFilesOf(string $videoPath, int $mediaFileId): void
    {
        $found = VideoNfoFiles::besideMovedVideo($videoPath)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return;
        }
        foreach ($found->getValue() as $nfoPath) {
            $target = $this->trashFileMover->resolveTarget($nfoPath, TrashFolder::of(self::class))->log($this->resultHandler, __METHOD__);
            $moved = $target->isFailure()
                ? $target
                : $this->trashFileMover->moveToTrash($nfoPath, $target->getValue(), $this->transferOptions('trash', $nfoPath), new TrashRecordHint(role: TrashCopyRole::TRASHED_WITH, mediaFileId: $mediaFileId, originalPath: $nfoPath))
                    ->log($this->resultHandler, __METHOD__);
            if ($moved->isFailure()) {
                $this->logger->warning(LogText::path($nfoPath) . ' stays where it is, because it could not go to the trash with its video. ' . $moved->getMessage(), LogCategory::forClass(self::class));
                continue;
            }
            $this->movedAlong[PathNormalizer::onDiskKey(PathNormalizer::normalize($nfoPath))] = $target->getValue();
        }
    }

    /**
     * The outcome of an NFO item that went to the trash with `$video`, or that a dry run would
     * move there with it, or null when it did not go with the video. A real run marks the item
     * as trashed with the video, so its own row takes no trash entry, because the video's restore
     * puts it back, as Delete Title marks such a file.
     */
    private function wentAlong(TaskRunFile $nfo, TaskRunFile $video): ?ProcessOutcome
    {
        if ($this->runOptions->isDryRun()) {
            return isset($this->wouldTrash[spl_object_id($video)])
                ? (new ProcessOutcomeBuilder())->markWouldChange()->report(FileReport::summary('Would move to the trash with ' . $video->getBaseName()))->build()
                : null;
        }
        $target = $this->movedAlong[PathNormalizer::onDiskKey(PathNormalizer::normalize($nfo->getRealPath()))] ?? null;
        if ($target === null || !isset($this->trashed[spl_object_id($video)])) {
            return null;
        }
        $videoId = $video->getMediaFileId() ?? 0;
        if ($videoId > 0) {
            $nfo->setItemDataValue(OutputFileReconciler::TRASHED_WITH_ITEM, $videoId);
        }

        return (new ProcessOutcomeBuilder())
            ->markChanged()
            ->report(FileReport::movedToTheTrashWith($video->getBaseName()))
            ->withOutput(new OutputFile($target, OutputKind::Trash))
            ->build();
    }

    /**
     * The video each NFO item goes to the trash with, among the batch's videos in its folder that
     * the trash does not refuse, by the NFO item's `spl_object_id()`, as {@see VideoNfoFiles}
     * takes NFO files with each video as it leaves in the run's order. Each folder is listed once,
     * and an NFO item in a folder that cannot be listed goes on its own.
     *
     * @param array<array-key, TaskRunFile> $taskRunFiles
     * @return array<int, TaskRunFile>
     */
    private function nfoOwnersOf(array $taskRunFiles): array
    {
        /** @var array<string, array{folder: string, files: list<TaskRunFile>}> $byFolder */
        $byFolder = [];
        foreach ($taskRunFiles as $file) {
            if (isset($this->refusals[spl_object_id($file)])) {
                continue;
            }
            $folder = dirname(PathNormalizer::normalize($file->getRealPath()));
            $key = PathNormalizer::onDiskKey($folder);
            $byFolder[$key]['folder'] = $folder;
            $byFolder[$key]['files'][] = $file;
        }
        $owners = [];
        foreach ($byFolder as ['folder' => $folder, 'files' => $files]) {
            $nfos = array_values(array_filter($files, static fn(TaskRunFile $file): bool => NfoWriteGate::names($file->getBaseName())));
            $names = $nfos === [] ? null : VideoNfoFiles::namesIn($folder);
            if ($names === null) {
                continue;
            }
            $videos = [];
            foreach ($files as $file) {
                if (!NfoWriteGate::names($file->getBaseName())) {
                    $videos[$file->getBaseName()] ??= $file;
                }
            }
            $ignoreCase = SidecarFiles::ignoresCase($folder, $names);
            foreach ($nfos as $nfo) {
                $owner = VideoNfoFiles::ownerIn($nfo->getBaseName(), array_map('strval', array_keys($videos)), $names, $ignoreCase);
                if ($owner !== null) {
                    $owners[spl_object_id($nfo)] = $videos[$owner];
                }
            }
        }

        return $owners;
    }

    /** The trash move and the unmonitor this batch completed for the file. */
    private function trashReport(TaskRunFile $file): FileReport
    {
        $report = FileReport::summary($this->runOptions->isDryRun() ? 'Would move to the trash' : 'Moved to the trash');
        if (isset($this->unmonitoredFileIds[spl_object_id($file)])) {
            $report = $report->withDetail(FileReportDetail::text('Unmonitored in the media manager'));
        }
        return $report;
    }

    /**
     * Plans and applies one title's unmonitor, and refuses the files it could not cover.
     *
     * @param array<int, TaskRunFile> $files By `spl_object_id()`.
     */
    private function unmonitorTitle(string $titlePath, array $files): void
    {
        $plan = $this->unmonitor->plan($titlePath, array_map(
            static fn(TaskRunFile $file): array => ['mediaFileId' => $file->getMediaFileId(), 'path' => $file->getRealPath()],
            $files,
        ));
        foreach ($plan->notes as $note) {
            $this->logger->verbose($note);
        }
        foreach ($plan->refusals as $key => $reason) {
            $this->refusals[$key] = $reason;
        }

        if ($this->runOptions->isDryRun()) {
            if ($plan->unmonitor !== [] && $plan->target !== null) {
                $this->logger->verbose('Dry run: would unmonitor ' . $plan->target->value . ' ' . implode(', ', $plan->unmonitor) . '.');
            }
            return;
        }

        $applied = $this->unmonitor->apply($plan)->log($this->resultHandler, __METHOD__);
        if ($applied->isFailure()) {
            foreach (array_keys($files) as $key) {
                $this->refusals[$key] ??= $applied->getMessage();
            }
            return;
        }
        if (!$applied->isSuccess()) {
            return;
        }
        foreach ($plan->itemsByKey as $key => $items) {
            $mediaFileId = $plan->mediaFileIds[$key] ?? null;
            if ($items !== [] && $mediaFileId !== null && $mediaFileId > 0) {
                $this->unmonitoredFileIds[$key] = $mediaFileId;
            }
        }
    }

    /**
     * Forgets the unmonitor of each file that stayed in place, and monitors its items again.
     *
     * A file can pass every check and still stay, as when its move fails or another run holds
     * it. Its unmonitor record would otherwise outlive it, because only a restore releases one.
     */
    private function monitorAgainWhatStayed(): void
    {
        $stayed = array_diff_key($this->unmonitoredFileIds, $this->trashed);
        $this->unmonitoredFileIds = [];
        $this->trashed = [];
        foreach ($stayed as $mediaFileId) {
            $undone = $this->unmonitor->afterRestore($mediaFileId, null)->log($this->resultHandler, __METHOD__);
            if ($undone->isFailure()) {
                continue;
            }
            $this->logger->info('Media file ' . $mediaFileId . ' stayed in place, so its unmonitor was undone. ' . $undone->getMessage());
        }
    }

    /**
     * The file's durable title path, or the one the library layout implies for a file the
     * app has not recorded yet.
     */
    private function titlePathFor(TaskRunFile $taskRunFile): string
    {
        $titlePath = trim((string) $taskRunFile->getTitlePath());
        if ($titlePath !== '') {
            return $titlePath;
        }

        return trim($this->titlePathResolver->getTitlePath($taskRunFile->getRealPath()));
    }
}

<?php

declare(strict_types=1);

namespace App\Tasks\User\Manage;

use App\Config\Config;
use App\Connections\Registry\ConnectionRunWatch;
use App\Core\Files\FilesystemLink;
use App\Core\Files\NfoWriteGate;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TitleNfoFiles;
use App\Library\Cleanup\TrashFileMover;
use App\Library\Cleanup\TrashFolder;
use App\Library\Files\TrashCopyRole;
use App\Library\Files\TrashMoveRecords;
use App\Library\Files\TrashRecordHint;
use App\Library\Paths\TitlePathResolver;
use App\MediaManager\MediaManagerPathRouter;
use App\MediaManager\MediaManagerTitleRemovers;
use App\MediaManager\Models\MediaManagerTitleRemoval;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Models\ReportUnit;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Processors\OutputFileReconciler;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\TaskRunOptions;

/**
 * Deletes a whole title. Every file under it goes to the trash with the NFO files of its folders,
 * and when the option is on the series, movie or album is removed from Sonarr, Radarr or Lidarr. An import-list
 * exclusion is a separate, off-by-default subsetting of that removal.
 *
 * This does not delete identity. `media_titles`, `media_volumes`, `media_entries` and
 * `media_items` are durable and survive their files by design. That is what lets a restore
 * from the trash, or a later re-download, reconnect to the same `media_item_id` and keep
 * one continuous history. The only sanctioned path that removes identity rows is the
 * user-confirmed Purge Scanned Data, {@see \App\Library\Cleanup\LibraryDataPurger},
 * and this task is deliberately not a second one. Once every file is trashed, the title
 * stops appearing in the file-driven views on its own. See docs/MEDIA_IDENTITY.md.
 *
 * Order matters. {@see beforeBatch()} checks every file against the trash and resolves each
 * title's removal before anything changes, and a refusal there moves nothing. The files move
 * next, and {@see afterBatch()} removes a title only once all of its files are in the trash.
 * A file that stays, or a removal the media manager refuses, puts the title's trashed files
 * back, so a title is never removed while its files are on disk, and a delete that cannot
 * finish leaves the title as it was. This task never asks a media manager to rescan, so the
 * media manager does not see the files go before the removal reaches it.
 *
 * @return Result<ProcessOutcome>
 */
#[ReadsConnections(through: [ConnectionRunWatch::class])]
#[Task(
    key          : 'b03d51b3',
    label        : 'Delete Title',
    writesFiles  : true,
    schedulable  : Schedulable::RemovesPickedFiles,
    description  : 'Every file the library holds of a title goes to the trash with the NFO files of its folders, and the folders left empty are removed. The series, movie, or album can also be removed from its media manager so it is not downloaded again.',
    changeVerb   : 'deleted',
    icon         : 'fa-folder-minus',
    category     : 'manage',
    defaults     : [
        'remove_from_media_manager' => self::DEFAULT_REMOVE_FROM_MEDIA_MANAGER,
        'add_list_exclusion'        => self::DEFAULT_ADD_LIST_EXCLUSION,
        'skip_processed'            => false,
    ],
    optionsSchema: [
        [
            'key'         => 'remove_from_media_manager',
            'type'        => 'checkbox',
            'label'       => 'Remove from Media Manager',
            'description' => 'The series, movie, or album is deleted from its owning media manager with its download history, blocklist, and settings there, and a restore brings none of those back. The title can be added to the media manager again later. Lidarr removes only the album, never the artist. The files move to Tabularr\'s trash either way.',
        ],
        [
            'key'         => 'add_list_exclusion',
            'type'        => 'checkbox',
            'label'       => 'Add Import List Exclusion',
            'description' => 'The owning media manager adds an import-list exclusion as it removes the title, so its import lists do not add it back. Lidarr exclusions cover albums only and are verified after deletion.',
        ],
    ],
    mutatesFiles : true,
    removesFiles : true,
    removesFilesTitle : 'Moves every file of the title to the trash and removes the folders left empty. Nothing takes their place.',
    // The media manager half of this task is the "Also remove from media manager" option
    // above, performed as a deletion once the files are in the trash. `afterBatch()`
    // therefore asks the media servers alone, and a "Rename in Media Managers" checkbox would be
    // a control that does nothing.
    hiddenSharedOptions: ['rename_in_media_manager', 'update_version_tag'],
    showInTaskPicker: false,
    notice: [
        'message' => 'Removing a title from its media manager affects the whole series, movie, or album, even when only some files are selected.',
        'type' => 'danger',
    ],
    reportUnit: ReportUnit::Title,
)]
class DeleteTitle extends AbstractBatchProcessor
{
    /**
     * Off by default, because the media manager loses the title's download history, blocklist
     * and settings, and nothing restores them. The Delete dialog asks for Confirm Removal too.
     */
    public const bool DEFAULT_REMOVE_FROM_MEDIA_MANAGER = false;

    /**
     * Off by default. Removing the series, movie or album from the Servarr application is
     * the delete, and an import-list exclusion is a further block that stops an auto-add
     * tool putting it back. The dialog nests it under Remove so it reads as a subsetting.
     * Check it for the block, and leave it off when the title should stay addable.
     */
    public const bool DEFAULT_ADD_LIST_EXCLUSION = false;

    /**
     * The directories each trashed file's removal may have emptied, by `spl_object_id()` of
     * its TaskRunFile, then by on-disk key.
     *
     * It is collected in {@see processItem()} at the moment of the move rather than read
     * back in {@see afterBatch()}. Once a file is trashed its `TaskRunFile` may carry the
     * trash location, and the directory that needs pruning is the one it came from. A file
     * put back drops its entry, so its folder is neither pruned nor announced.
     *
     * This is per-run state on a memoized singleton, so {@see beforeBatch()} clears it
     * before every batch, because one worker drains many jobs.
     *
     * @var array<int, array<string, string>>
     */
    private array $emptiedDirectories = [];

    /**
     * Each title of this batch with its files by `spl_object_id()`, kept only when the run
     * removes titles. Per-run state, cleared with the rest in {@see beforeBatch()}.
     *
     * @var array<string, array{titlePath: string, files: array<int, TaskRunFile>}>
     */
    private array $titles = [];

    /** @var array<string, MediaManagerTitleRemoval> The removal each title sends once its files are in the trash. */
    private array $removals = [];

    /**
     * Each file this batch moved, by `spl_object_id()`, with the trash folders its move created,
     * its row, and its title's folder.
     *
     * @var array<int, array{realPath: string, trashFile: string, folders: list<string>, mediaFileId: int, titlePath: string}>
     */
    private array $trashed = [];

    /**
     * The file each NFO file of this batch goes to the trash with, by the `spl_object_id()` of the
     * NFO file's TaskRunFile, always a file with a `media_file_id`. A library that lists NFO files
     * hands the run each one as a file of its own. Per-run state, cleared in {@see beforeBatch()}.
     *
     * @var array<int, TaskRunFile>
     */
    private array $nfoOwners = [];

    public function __construct(
        Config                                       $config,
        LoggerInterface                              $logger,
        ResultHandler                                $resultHandler,
        private readonly TrashFileMover               $trashFileMover,
        private readonly TitlePathResolver            $titlePathResolver,
        private readonly MediaManagerPathRouter       $router,
        private readonly MediaManagerTitleRemovers    $removers,
        private readonly TaskRunOptions               $taskRunOptions,
        private readonly LibraryChangeBroadcaster     $libraryChangeBroadcaster,
        private readonly TrashMoveRecords             $trashMoves,
        private readonly ProcessState                 $processState,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    #[\Override]
    public function getDefaultBatchMode(): string
    {
        return BatchMode::TITLE;
    }

    /**
     * Checks every file against the trash and plans each title's removal, before a single
     * file moves.
     *
     * A refusal here stops the batch and marks every item failed rather than leaving the
     * run looking clean. The files are still on disk, and the user needs to see why in the
     * task history.
     *
     * It covers every distinct title rather than the first alone.
     * {@see getDefaultBatchMode()} is only a default, because
     * {@see \App\Tasks\Batch\Processors\BatchProcessor} lets the run's own batch mode win
     * through CLI `--batch-mode`, so this can legitimately be handed a batch spanning several
     * titles.
     */
    #[\Override]
    public function beforeBatch(BatchContext $batch): void
    {
        // This comes before any early return, because it is per-run state on a memoized
        // singleton.
        $this->emptiedDirectories = [];
        $this->titles = [];
        $this->removals = [];
        $this->trashed = [];
        $this->nfoOwners = [];

        $taskRunFiles = $batch->getTaskRunFiles();
        if ($taskRunFiles === []) {
            return;
        }
        $this->nfoOwners = $this->nfoOwnersOf($taskRunFiles);

        // A title goes to the trash whole or not at all, so one file the trash refuses keeps
        // every file of the batch where it is, before a media manager hears anything.
        $refusals = [];
        foreach ($taskRunFiles as $taskRunFile) {
            $refusal = $this->trashFileMover->refusalBeforeMove($taskRunFile->getRealPath());
            if ($refusal !== '') {
                $refusals[spl_object_id($taskRunFile)] = $refusal;
            }
        }
        if ($refusals !== []) {
            $this->failBatch(
                $batch,
                $taskRunFiles,
                "A file of this title cannot go to the trash\n" . reset($refusals),
                $refusals,
            );
            return;
        }

        if (!$this->removeFromMediaManagerRequested()) {
            $this->logger->verbose('Only the files go to the trash. Sonarr/Radarr/Lidarr stay unchanged because the option is off.');
            return;
        }

        $titles = $this->groupByTitle($taskRunFiles);
        if ($titles === null) {
            // This is not a warning that continues. The option promises to stop the title
            // coming back, and there is no way to keep that promise without knowing which
            // title to remove, so this stops the batch as a refused delete does.
            $this->failBatch(
                $batch,
                $taskRunFiles,
                'Could not determine the title path for every file in this batch',
            );
            return;
        }

        // A file a safety policy protects never reaches this batch, so the title would lose its
        // place in the media manager while that file stays on disk.
        foreach ($titles as $title) {
            $refusal = $this->folderRefusal($title['titlePath'])->log($this->resultHandler, __METHOD__);
            if ($refusal->isFailure()) {
                $this->failBatch($batch, $taskRunFiles, "Could not read the safety policies\n" . $refusal->getMessage());
                return;
            }
            $protected = $refusal->getValue();
            if ($protected !== null) {
                foreach ($taskRunFiles as $taskRunFile) {
                    $batch->setOutcome($taskRunFile, $protected);
                }
                $batch->stopBatch();
                return;
            }
        }

        $addExclusion = $this->addListExclusionRequested();

        // Asking an external service to change state is never something a dry run does.
        if ($this->runOptions->isDryRun()) {
            foreach ($titles as $title) {
                if ($this->router->serviceFor($this->removers, $title['titlePath']) === null) {
                    continue;
                }
                $this->logger->info(
                    'Dry run: would remove "' . LogText::path($title['titlePath']) . '" from ' . $this->router->connectionName($title['titlePath'])
                    . ($addExclusion ? ' with an import-list exclusion' : '')
                    . '.',
                );
            }
            return;
        }

        foreach ($titles as $key => $title) {
            $remover = $this->router->serviceFor($this->removers, $title['titlePath']);
            if ($remover === null) {
                $this->logger->info('No media manager covers ' . LogText::path($title['titlePath']));
                continue;
            }
            $plan = $remover->plan($title['titlePath'], $addExclusion)->log($this->resultHandler, __METHOD__);
            if ($plan->isFailure()) {
                $this->failBatch($batch, $taskRunFiles, "Could not plan the title removal\n" . $plan->getMessage());
                return;
            }

            // A no-op is a legitimate answer, covering no connection, a title never synced,
            // and an artist root that cannot safely be represented as an album removal. It
            // must not stop the delete, because the user asked for the files to go.
            if (!$plan->isSuccess()) {
                $this->logger->info($plan->getMessage());
                continue;
            }
            $this->removals[$key] = $plan->getValue();
        }
        $this->titles = $titles;
    }

    /**
     * Removes each title whose files all reached the trash, and puts back the files of any
     * other title the run was asked to remove. Then removes the directories the remaining
     * files emptied.
     *
     * A title whose files are all in the trash leaves its folder skeleton behind, such as
     * `Show (2020)/Season 01/` with nothing in it, which keeps showing up in folder views
     * and in Servarr's own scans as a title that still exists. Pruning is bounded three
     * ways, and each bound alone would be enough. Only a directory at or under a resolved
     * title path is considered. Anything at or above a configured directory is skipped.
     * Linked directories stay untouched. `rmdir()` refuses a real directory that is not empty,
     * so a folder still holding `poster.jpg` survives with the files this app never tracked.
     *
     * Restoring from the trash re-creates whatever is missing, because
     * {@see \App\Library\Restore\FileRestoreService} builds the parent through
     * {@see \App\Core\Utils\DirectoryMaker}, so this does not make a delete less
     * reversible.
     */
    #[\Override]
    public function afterBatch(BatchContext $batch): void
    {
        $removals = $this->removals;
        $titles = $this->titles;
        $this->removals = [];
        $this->titles = [];

        if (!$this->runOptions->isDryRun()) {
            foreach ($removals as $key => $plan) {
                $this->finishRemoval($batch, $plan, $titles[$key]['files'] ?? [], $titles[$key]['titlePath'] ?? $plan->titlePath());
            }
        }
        if (!$this->runOptions->isDryRun()) {
            $this->trashNfoFiles();
        }
        $removed = array_column($this->trashed, 'realPath');
        $this->trashed = [];

        $directories = array_merge([], ...array_values($this->emptiedDirectories));
        $this->emptiedDirectories = [];

        if ($directories === [] || $this->runOptions->isDryRun()) {
            return;
        }

        // Deepest first, because a parent cannot be empty until its children are gone.
        uasort(
            $directories,
            static fn(string $a, string $b): int => substr_count($b, '/') <=> substr_count($a, '/'),
        );

        foreach ($directories as $directory) {
            foreach ($this->runOptions->getDirectories() as $dir) {
                if ($dir === '' || $dir === null) {
                    continue;
                }
                // The directory is the same as, or above, a directory this run was pointed
                // at, so it is never this task's to remove.
                if (PathNormalizer::isAncestorOrEqualOnDisk($directory, $dir)) {
                    continue 2;
                }
            }

            if (FilesystemLink::isLink($directory) || !is_dir(WindowsLongPath::forPhp($directory))) {
                continue;
            }

            if (@rmdir(WindowsLongPath::forPhp($directory))) {
                $this->logger->info('Removed the emptied folder: ' . LogText::path($directory));
            }
        }

        // The `false` for Servarr is not a forgotten gate. The Servarr half of this task is
        // the "Remove from Sonarr/Radarr/Lidarr" option, which already ran as a deletion,
        // and asking the same application to rescan a folder it was just told to forget
        // would be nonsense.
        //
        // The media-server half is the run's master `ask_connections_to_rescan` option, read
        // live. The Delete dialog's checkbox posts it, and a run launched without
        // that dialog takes the engine baseline, which is on. Each media server's Scan
        // requests choice then decides whether it is asked. A hard-coded `true` here told
        // Plex about every delete whether or not anybody asked.
        $this->libraryChangeBroadcaster->afterDelete(
            array_values($directories),
            false,
            $this->runOptions->isAskConnectionsToRescan(),
            $removed,
        );
    }

    /**
     * Sends one title's removal when every file of the title is in the trash, and puts the
     * trashed files back when one stayed or the media manager refused.
     *
     * @param array<int, TaskRunFile> $files The title's files, by `spl_object_id()`.
     * @param string $titlePath The title's path as its files' records hold it.
     */
    private function finishRemoval(BatchContext $batch, MediaManagerTitleRemoval $plan, array $files, string $titlePath): void
    {
        $stayed = array_diff_key($files, $this->trashed);
        if ($stayed !== []) {
            $this->putBack($batch, $files, sprintf(
                '%s of the %s files of "%s" did not go to the trash, so it stays in %s and nothing of it was deleted.',
                CountFormatter::format(count($stayed)),
                CountFormatter::format(count($files)),
                $plan->titlePath(),
                $plan->serviceName(),
            ));
            return;
        }

        $remover = $this->removers->forType($plan->type());
        $removal = ($remover === null
            ? Result::runtimeFailure("The media manager cannot remove this title\n" . LogText::path($plan->titlePath()))
            : $remover->remove($plan))->log($this->resultHandler, __METHOD__);
        if ($removal->isFailure()) {
            $this->putBack($batch, $files, $removal->getMessage() . ' Its files were put back, so nothing of "' . $plan->titlePath() . '" was deleted.');
            return;
        }
        // The removal went out, so the files stay in the trash however the run ends from here.
        $this->releaseHeldFiles($titlePath);
        if ($removal->isSuccess() && $removal->getValue()) {
            $first = reset($files);
            if ($first !== false) {
                $this->reportUnit($first, FileReport::summary('Removed the title from ' . $this->router->connectionName($plan->titlePath())));
            }
            foreach ($files as $file) {
                $outcome = $batch->getOutcome($file);
                if ($outcome !== null) {
                    $batch->setOutcome($file, $outcome->withReport(FileReport::summary('Moved to the trash')->withDetail(FileReportDetail::text('Removed the title from ' . $this->router->connectionName($plan->titlePath())))));
                }
            }
            return;
        }

        // The title is gone from the media manager, so its files stay in the trash, and each
        // one says which promise did not hold.
        $report = $removal->getMessage() . ' The files stay in the trash.';
        foreach ($files as $file) {
            $outcome = $batch->getOutcome($file);
            if ($outcome !== null) {
                $batch->setOutcome($file, $outcome->withReport(FileReport::summary('Moved to the trash')->withDetail(FileReportDetail::text($report))));
            }
        }
    }

    /**
     * Moves the NFO files each title's folders hold to the trash, after its files went and stayed
     * there, as {@see TitleNfoFiles} decides: every NFO file of a folder in which no video stays,
     * and in a folder that holds another title's files only the NFO files named for a video this
     * batch moved. Each is recorded as a copy of the video it goes with, so restoring that video
     * puts it back. A title whose files were put back keeps its NFO files, and an NFO file that
     * cannot move stays while the title's delete stands. An NFO file the run deferred, because it
     * may still be written, stays too, so its row waits for Retry Deferred rather than read as
     * deferred for a file already in the trash. The folders it empties are removed with the rest
     * afterwards.
     */
    private function trashNfoFiles(): void
    {
        $deferred = [];
        foreach ($this->processState->getDeferredPaths() as $path) {
            $deferred[PathNormalizer::onDiskKey($path)] = true;
        }
        $titles = [];
        foreach ($this->trashed as $key => $entry) {
            if ($entry['titlePath'] !== '') {
                $titles[PathNormalizer::onDiskKey($entry['titlePath'])][$key] = $entry;
            }
        }
        foreach ($titles as $entries) {
            $videos = [];
            $ids = [];
            $folders = [];
            foreach ($entries as $key => $entry) {
                $videos[] = $entry['realPath'];
                $ids[PathNormalizer::onDiskKey($entry['realPath'])] = $entry['mediaFileId'];
                array_push($folders, ...array_values($this->emptiedDirectories[$key] ?? []));
            }
            foreach (TitleNfoFiles::leftBy($videos, $folders) as [$nfoPath, $videoPath]) {
                if (isset($deferred[PathNormalizer::onDiskKey($nfoPath)])) {
                    $this->logger->info(LogText::path($nfoPath) . ' stays where it is for Retry Deferred, because the run deferred it.', LogCategory::forClass(self::class));
                    continue;
                }
                $this->trashNfoFile($nfoPath, $ids[PathNormalizer::onDiskKey($videoPath)] ?? 0);
            }
        }
    }

    /** Moves one NFO file of a deleted title to the trash as a copy of the file `$mediaFileId`. */
    private function trashNfoFile(string $nfoPath, int $mediaFileId): void
    {
        $target = $this->trashFileMover->resolveTarget($nfoPath, TrashFolder::of(self::class))->log($this->resultHandler, __METHOD__);
        $moved = $target->isFailure()
            ? $target
            : $this->trashFileMover->moveToTrash($nfoPath, $target->getValue(), $this->transferOptions('trash', $nfoPath), new TrashRecordHint(role: TrashCopyRole::TRASHED_WITH, mediaFileId: $mediaFileId, originalPath: $nfoPath))
                ->log($this->resultHandler, __METHOD__);
        if ($moved->isFailure()) {
            $this->logger->warning(LogText::path($nfoPath) . ' stays where it is, because it could not go to the trash with its title. ' . $moved->getMessage(), LogCategory::forClass(self::class));
        }
    }

    /**
     * The file each NFO file of the batch goes to the trash with, among the batch's files of the
     * same title, as {@see TitleNfoFiles::ownerAmong()} chooses it, by the NFO file's
     * `spl_object_id()`. An NFO file with no such file, or whose file has no row, goes on its own.
     *
     * @param array<array-key, TaskRunFile> $taskRunFiles
     * @return array<int, TaskRunFile>
     */
    private function nfoOwnersOf(array $taskRunFiles): array
    {
        $byTitle = [];
        foreach ($taskRunFiles as $file) {
            $titlePath = $this->titlePathFor($file);
            if ($titlePath !== '' && TitleNfoFiles::isMedia($file->getBaseName())) {
                $byTitle[PathNormalizer::onDiskKey($titlePath)][PathNormalizer::onDiskKey($file->getRealPath())] = $file;
            }
        }
        $owners = [];
        foreach ($taskRunFiles as $file) {
            if (!NfoWriteGate::names($file->getBaseName())) {
                continue;
            }
            $titlePath = $this->titlePathFor($file);
            $media = $titlePath === '' ? [] : ($byTitle[PathNormalizer::onDiskKey($titlePath)] ?? []);
            $owner = TitleNfoFiles::ownerAmong($file->getRealPath(), array_values(array_map(static fn(TaskRunFile $video): string => $video->getRealPath(), $media)));
            $video = $owner === null ? null : ($media[PathNormalizer::onDiskKey($owner)] ?? null);
            if (($video?->getMediaFileId() ?? 0) > 0) {
                $owners[spl_object_id($file)] = $video;
            }
        }

        return $owners;
    }

    /** Lets the files held for a title stay in the trash once its removal went out. */
    private function releaseHeldFiles(string $titlePath): void
    {
        $this->trashMoves->releaseTitle(max(0, (int) getenv('TASK_JOB_ID')), $titlePath)->log($this->resultHandler, __METHOD__);
    }

    /**
     * Moves each of these files that this batch trashed back to where it was, and fails it
     * with `$reason`. A file that cannot go back keeps its trash outcome and says why.
     *
     * Then it removes the trash folders this batch created for them that hold nothing now.
     *
     * @param array<int, TaskRunFile> $files By `spl_object_id()`.
     */
    private function putBack(BatchContext $batch, array $files, string $reason): void
    {
        $this->logger->error($reason);
        $folders = [];
        foreach (array_keys($files) as $key) {
            array_push($folders, ...($this->trashed[$key]['folders'] ?? []));
        }
        foreach ($files as $key => $file) {
            $trashed = $this->trashed[$key] ?? null;
            if ($trashed === null) {
                continue;
            }

            $back = $this->trashFileMover->putBack($trashed['trashFile'], $trashed['realPath'])->log($this->resultHandler, __METHOD__);
            if ($back->isFailure()) {
                $outcome = $batch->getOutcome($file);
                if ($outcome !== null) {
                    $batch->setOutcome($file, $outcome->withReport(FileReport::summary('Could not put the file back after the title removal stopped')->withDetail(FileReportDetail::output($reason . "\n" . $back->getMessage()))));
                }
                continue;
            }

            unset($this->trashed[$key], $this->emptiedDirectories[$key]);
            $this->libraryChangeBroadcaster->filePutBack($trashed['realPath']);
            $batch->setOutcome($file, ProcessOutcome::failed()->withReport(FileReport::summary('The title was not removed, so its files were put back')->withDetail(FileReportDetail::output($reason))));
        }
        $this->trashFileMover->removeFolders($folders);
    }

    /**
     * Stop before anything moves, and make every file say why.
     *
     * Marking the items failed matters as much as stopping. A batch that merely halts
     * reports as a clean run over zero files, leaving the user believing the title was
     * deleted while every file is still on disk and still monitored. A file with a reason of
     * its own in `$reasons` reports that one.
     *
     * @param TaskRunFile[] $taskRunFiles
     * @param array<int, string> $reasons By `spl_object_id()`.
     */
    private function failBatch(BatchContext $batch, array $taskRunFiles, string $message, array $reasons = []): void
    {
        $this->logger->error($message);
        foreach ($taskRunFiles as $taskRunFile) {
            $reason = $reasons[spl_object_id($taskRunFile)] ?? $message;
            $report = FileReport::summary($message);
            if ($reason !== $message) {
                $report = $report->withDetail(FileReportDetail::output($reason));
            }
            $batch->setOutcome($taskRunFile, ProcessOutcome::failed()->withReport($report));
        }
        $batch->stopBatch();
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $realPath = $taskRunFile->getRealPath();
        $this->logger->debug('processItem: ' . LogText::path($realPath), LogCategory::forClass(self::class));

        $targetResult = $this->trashFileMover->resolveTarget($realPath, TrashFolder::of(self::class));
        if ($targetResult->isFailure()) {
            return Result::fileSystemFailure('Could not choose the trash destination')->withCause($targetResult);
        }
        $trashFile = $targetResult->getValue();

        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject((new ProcessOutcomeBuilder())->markWouldChange()->report($this->trashReport($taskRunFile))->build());
        }

        // The trash move happens from here, so the file is claimed now rather than during
        // the checks above.
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        $this->libraryChangeBroadcaster->removingFile($realPath, $this->runOptions->isAskConnectionsToRescan());
        // A file of a title whose removal waits for all its files is held for that title, so
        // a run ended before the removal puts it back rather than leave the title half deleted.
        $titlePath = $this->titlePathFor($taskRunFile);
        $held = $titlePath !== '' && isset($this->removals[PathNormalizer::onDiskKey($titlePath)]) ? $titlePath : null;
        // An NFO file the library lists goes as trashed with its video, so restoring the video
        // puts it back, as it does an NFO file the library does not list.
        $owner = ($this->nfoOwners[spl_object_id($taskRunFile)] ?? null)?->getMediaFileId() ?? 0;
        $hint = $owner > 0
            ? new TrashRecordHint(role: TrashCopyRole::TRASHED_WITH, mediaFileId: $owner, originalPath: $realPath, heldTitlePath: $held)
            : new TrashRecordHint(mediaFileId: $taskRunFile->getMediaFileId() ?? 0, heldTitlePath: $held);
        $moved = $this->trashFileMover->moveToTrash($realPath, $trashFile, $this->transferOptions('trash', $realPath), $hint);
        if ($moved->isFailure()) {
            $this->libraryChangeBroadcaster->filePutBack($realPath);
            return Result::fileSystemFailure('Could not move the file to the trash')->withCause($moved);
        }

        if ($owner > 0) {
            $taskRunFile->setItemDataValue(OutputFileReconciler::TRASHED_WITH_ITEM, $owner);
        }

        // Recorded here, while $realPath still holds the original location.
        $this->trashed[spl_object_id($taskRunFile)] = [
            'realPath'    => $realPath,
            'trashFile'   => $trashFile,
            'folders'     => $moved->getValue(),
            'mediaFileId' => $taskRunFile->getMediaFileId() ?? 0,
            'titlePath'   => $titlePath,
        ];
        $this->rememberEmptiedDirectories($taskRunFile, $realPath);

        return Result::successWithObject(
            (new ProcessOutcomeBuilder())
                ->markChanged()
                ->report($this->trashReport($taskRunFile))
                ->withOutput(new OutputFile($trashFile, OutputKind::Trash))
                ->build(),
        );
    }

    /**
     * The trash move, with the video an NFO file goes with and the removal projected until the
     * title's files all arrive.
     */
    private function trashReport(TaskRunFile $file): FileReport
    {
        $dry = $this->runOptions->isDryRun();
        $name = $this->router->connectionName($this->titlePathFor($file));
        $summary = $dry ? 'Would move to the trash' : 'Moved to the trash';
        $video = $this->nfoOwners[spl_object_id($file)] ?? null;
        if ($video !== null && !$dry) {
            return FileReport::movedToTheTrashWith($video->getBaseName());
        }
        if ($video !== null) {
            $summary .= ' with ' . $video->getBaseName();
        }
        if ($dry && $this->removeFromMediaManagerRequested()
            && $this->router->serviceFor($this->removers, $this->titlePathFor($file)) !== null) {
            $summary .= ', and remove the title from ' . $name . ' if it is held there at this folder';
        }
        return FileReport::summary($summary);
    }

    /**
     * Read live and never latched in the constructor. This object is a memoized singleton
     * and one worker drains many jobs, so a constructor read would freeze the first job's
     * answer for every job after it.
     */
    private function removeFromMediaManagerRequested(): bool
    {
        return (bool) $this->taskRunOptions->get('remove_from_media_manager', self::DEFAULT_REMOVE_FROM_MEDIA_MANAGER);
    }

    /**
     * Meaningful only when {@see removeFromMediaManagerRequested()} is on. The exclusion is a
     * query parameter on that DELETE rather than a separate call.
     */
    private function addListExclusionRequested(): bool
    {
        return (bool) $this->taskRunOptions->get('add_list_exclusion', self::DEFAULT_ADD_LIST_EXCLUSION);
    }

    /**
     * Every distinct title in this batch with its files, or null if any item has no title.
     *
     * It returns null rather than the subset that resolved. An unresolvable item is a file
     * that would be trashed with no removal sent for it, which is the failure the option
     * exists to prevent. The caller turns that into a stopped batch.
     *
     * @param TaskRunFile[] $taskRunFiles
     * @return array<string, array{titlePath: string, files: array<int, TaskRunFile>}>|null
     */
    private function groupByTitle(array $taskRunFiles): ?array
    {
        $titles = [];
        foreach ($taskRunFiles as $taskRunFile) {
            $titlePath = $this->titlePathFor($taskRunFile);
            if ($titlePath === '') {
                return null;
            }
            $key = PathNormalizer::onDiskKey($titlePath);
            $titles[$key]['titlePath'] ??= $titlePath;
            $titles[$key]['files'][spl_object_id($taskRunFile)] = $taskRunFile;
        }

        return $titles;
    }

    /**
     * One item's title path, from two sources in order.
     *
     * `TaskRunFile::getTitlePath()` is the durable `media_titles` path and is authoritative
     * when present. It is populated from the file's database identity row, so an item built
     * straight from a path, such as a CLI target or a file the scanner has not reached,
     * carries nothing there. {@see TitlePathResolver} derives the same path from the
     * library layout and covers that case. The fallback is what keeps the Servarr removal
     * from being skipped, without a word, for the files whose identity the app has
     * not recorded yet.
     */
    private function titlePathFor(TaskRunFile $taskRunFile): string
    {
        $titlePath = trim((string) $taskRunFile->getTitlePath());
        if ($titlePath !== '') {
            return $titlePath;
        }

        return trim($this->titlePathResolver->getTitlePath($taskRunFile->getRealPath()));
    }

    /**
     * Note the directory chain this file's removal may have emptied: its own folder, then
     * each parent up to and including the title directory.
     *
     * The title directory is a hard ceiling. A path that walks past it, meaning an item
     * whose title path does not contain it, contributes nothing rather than climbing into
     * the library root. {@see afterBatch()} does the removing.
     */
    private function rememberEmptiedDirectories(TaskRunFile $taskRunFile, string $realPath): void
    {
        $titlePath = $this->titlePathFor($taskRunFile);
        if ($titlePath === '') {
            return;
        }

        $ceiling = PathNormalizer::onDiskKey($titlePath);
        $current = PathNormalizer::normalize(dirname($realPath));
        $fileKey = spl_object_id($taskRunFile);

        while (true) {
            $key = PathNormalizer::onDiskKey($current);
            if ($key !== $ceiling && !str_starts_with($key, $ceiling . '/')) {
                return;
            }

            $this->emptiedDirectories[$fileKey][$key] = $current;

            if ($key === $ceiling) {
                return;
            }

            $parent = PathNormalizer::normalize(dirname($current));
            if (PathNormalizer::onDiskKey($parent) === $key) {
                // dirname() is a fixed point at the filesystem root.
                return;
            }
            $current = $parent;
        }
    }
}

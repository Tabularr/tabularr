<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Core\Files\FileTransfer;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\OwedRenameRun;
use App\Library\Rename\OwedRenameRunRepository;
use App\Library\Rename\SidecarFiles;
use App\Library\Rename\SidecarMove;
use App\Library\Rename\StoppedRename;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\User\Rename\MovedTitleFolder;
use App\Tasks\User\Rename\RenameMoveList;

/**
 * Has the library list the files of a stopped run by the names the run gave them, from the run's list for
 * Undo, because a run that is stopped after a rename reached the disk and before the run changed the
 * library rows leaves rows of no file at the old names and no row at the new ones.
 *
 * Every task that writes an Undo list writes its moves down before it makes them, see {@see RenameMoveList},
 * and holds a row of the owed work ledger from before its first file until it ends whole, see
 * {@see begin()} and {@see end()}. A row whose process is gone names a run that was stopped. Its list is
 * read then, and the library row of each file that the disk shows renamed follows it, see
 * {@see StoppedMoveLibraryRows::followToAFreePath()}: the folder lists the file by its new name and no
 * longer by its old one. The subtitles and other files beside a renamed video follow it too, also those
 * the run renamed with the video and stopped before it wrote them down, which go into its list then, so
 * Undo puts them back with the video. A rename the disk does not show made leaves its rows as they are,
 * and so does a file that trades names with others, whose row a trade has follow it, see
 * {@see StoppedNameTrades}. Nothing is moved, and no row is deleted.
 *
 * A row waits while the library folder of its files does not answer or is not there, and is tried again
 * later, as every row of a stopped rename is.
 */
class StoppedRunLists
{
    /** The row of the run this process is in, or 0 for none. */
    private int $held = 0;

    /** @var array<string, list<string>|null> The names in each folder this pass listed, null for one that is not there or could not be listed. */
    private array $listed = [];

    public function __construct(
        private readonly OwedRenameRunRepository $runs,
        private readonly TaskResultRepository    $results,
        private readonly StoppedMoveLibraryRows  $libraryRows,
        private readonly StoppedRunRecord        $runRecord,
        private readonly StoppedRenameFolders    $folders,
        private readonly SidecarFiles            $sidecarFiles,
        private readonly MovedTitleFolder        $titleFolders,
        private readonly ResultHandler           $resultHandler,
        private readonly LoggerInterface         $logger,
        private readonly FileTransfer            $fileTransfer,
    ) {}

    /**
     * Writes down the run of job `$jobId` of the task `$taskClass`, before its first file, when the task
     * writes an Undo list, so a stop of the run leaves the record of it. The record keeps the volume of each
     * library folder, so a library folder that is the empty mount point of a share at the stop is told
     * from the library folder itself.
     *
     * @param class-string $taskClass
     */
    public function begin(int $jobId, string $taskClass): void
    {
        $this->held = 0;
        if ($jobId < 1 || !in_array($taskClass, RenameMoveList::TASK_CLASSES, true)) {
            return;
        }
        $written = $this->runs->write($jobId, ProcessIdentity::current(), time(), $this->folders->libraryFolders())->log($this->resultHandler, __METHOD__);
        $this->held = $written->isSuccess() ? $written->getValue() : 0;
    }

    /**
     * Ends the record {@see begin()} wrote: a run that ended whole, whose library rows follow every file it
     * renamed, deletes it, and a run that threw hands it to Finish Stopped Renames, because its worker
     * may go on to other runs for a long time.
     */
    public function end(bool $isWhole): void
    {
        $held = $this->held;
        $this->held = 0;
        if ($held > 0) {
            ($isWhole ? $this->runs->rows->delete($held) : $this->runs->handOver($held))->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * Reads the list of each run that was stopped, whose row is due, and has the library rows follow the
     * renames the disk shows made. A file of `$inTrades`, which a trade that is still written down holds,
     * is the trade's to finish.
     *
     * @param list<string> $inTrades
     * @param \Closure(ProcessIdentity): bool $isGone Whether the process that wrote a row has ended.
     */
    public function finish(StoppedRenamePass $pass, array $inTrades, \Closure $isGone): void
    {
        $this->listed = [];
        $self = null;
        $rows = $this->runs->all()->log($this->resultHandler, __METHOD__);
        foreach ($rows->isSuccess() ? $rows->getValue() : [] as $run) {
            if (!$isGone($run->writer) || ($pass->dueOnly && !$run->note->isDue($pass->now))) {
                continue;
            }
            $self ??= ProcessIdentity::current();
            $taken = $this->runs->rows->takeOver($run->id, $run->writer, $self)->log($this->resultHandler, __METHOD__);
            if ($taken->isFailure() || !$taken->getValue()) {
                continue;
            }
            $why = $this->follow($pass, $run, $inTrades);
            if ($why === null) {
                $pass->ends[] = function () use ($run): void {
                    $this->runs->rows->delete($run->id)->log($this->resultHandler, __METHOD__);
                };
                continue;
            }
            $isNews = $why !== $run->note->why;
            $pass->renames[] = new StoppedRename($run->note->jobId, [], 0, $why, $isNews, false, [], true);
            if ($isNews) {
                $this->logger->info('The library still lists the files run #' . $run->note->jobId . ' renamed by their old file names, because ' . $why . '. Tabularr tries again by itself.', LogCategory::forClass(self::class));
            }
            // The row goes back to the process that wrote it, which has ended, so the next attempt takes it over again.
            $this->runs->rows->waits($run->id, $run->note, $why, $pass->now)->log($this->resultHandler, __METHOD__);
            $this->runs->rows->takeOver($run->id, $self, $run->writer)->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * Gives each file and title folder that a stopped run left at the temporary name of a case-only rename
     * the new name its list gives it. On a share that tells no letter case apart such a rename goes through
     * a temporary name in the same folder, see {@see FileTransfer::caseRenameWaypointAmong()}, and a stop
     * between its two renames leaves the file there, where the folder lists it by neither its old name nor
     * its new one. It runs before the sidecars of a stopped run and its library rows are finished, so they
     * find the video at its new name. A file a trade holds is the trade's to finish, and a folder that does
     * not answer is left for the next attempt.
     *
     * @param list<string> $inTrades
     * @param \Closure(ProcessIdentity): bool $isGone Whether the process that wrote a row has ended.
     */
    public function finishCaseRenames(StoppedRenamePass $pass, array $inTrades, \Closure $isGone): void
    {
        $this->listed = [];
        $trading = array_fill_keys(array_map(PathNormalizer::normalize(...), $inTrades), true);
        $rows = $this->runs->all()->log($this->resultHandler, __METHOD__);
        foreach ($rows->isSuccess() ? $rows->getValue() : [] as $run) {
            if ($run->note->jobId < 1 || !$isGone($run->writer) || ($pass->dueOnly && !$run->note->isDue($pass->now))) {
                continue;
            }
            $values = $this->results->findGroupValues($run->note->jobId, RenameMoveList::GROUP_KEY)->log($this->resultHandler, __METHOD__);
            if ($values->isFailure()) {
                continue;
            }
            $moves = [
                ...array_map(static fn(array $move): array => [$move['old_path'], $move['new_path'], false], RenameMoveList::fromGroupValues($values->getValue())),
                ...array_map(static fn(array $folder): array => [$folder['old_path'], $folder['new_path'], true], RenameMoveList::foldersFromGroupValues($values->getValue())),
            ];
            foreach ($moves as [$oldPath, $newPath, $isFolder]) {
                if ($oldPath === $newPath || dirname($oldPath) !== dirname($newPath) || isset($trading[$oldPath]) || isset($trading[$newPath])) {
                    continue;
                }
                $names = $this->names(dirname($newPath));
                if ($names === null || in_array(basename($oldPath), $names, true) || in_array(basename($newPath), $names, true)) {
                    continue;
                }
                $waypoint = FileTransfer::caseRenameWaypointAmong(basename($newPath), $names);
                if ($waypoint === null) {
                    continue;
                }
                $from = dirname($newPath) . '/' . $waypoint;
                $renamed = ($isFolder ? $this->fileTransfer->renameFolder($from, $newPath) : $this->fileTransfer->rename($from, $newPath))->log($this->resultHandler, __METHOD__);
                unset($this->listed[dirname($newPath)]);
                if ($renamed->isSuccess()) {
                    $this->logger->info(sprintf(
                        'Run #%d was stopped in the middle of a rename that changes only the letter case, so Tabularr gave %s its new name %s.',
                        $run->note->jobId,
                        LogText::name(basename($oldPath)),
                        LogText::name(basename($newPath)),
                    ), LogCategory::forClass(self::class));
                }
            }
        }
        $this->listed = [];
    }

    /**
     * Has the rows of the run's renames follow them, and gives why the row waits, or null when it is done.
     *
     * @param list<string> $inTrades
     */
    private function follow(StoppedRenamePass $pass, OwedRenameRun $run, array $inTrades): ?string
    {
        $jobId = $run->note->jobId;
        if ($jobId < 1) {
            return null;
        }
        $values = $this->results->findGroupValues($jobId, RenameMoveList::GROUP_KEY)->log($this->resultHandler, __METHOD__);
        if ($values->isFailure()) {
            return 'the data folder did not give back the list of what the run renamed';
        }
        $trading = array_fill_keys(array_map(PathNormalizer::normalize(...), $inTrades), true);
        $listed = array_values(array_filter(
            RenameMoveList::fromGroupValues($values->getValue()),
            static fn(array $move): bool => $move['old_path'] !== $move['new_path'] && !isset($trading[$move['old_path']]) && !isset($trading[$move['new_path']]),
        ));
        $titleFolders = array_values(array_filter(RenameMoveList::foldersFromGroupValues($values->getValue()), static fn(array $folder): bool => $folder['old_path'] !== $folder['new_path']));
        if ($listed === [] && $titleFolders === []) {
            return null;
        }
        $paths = array_values(array_unique([...array_column($listed, 'old_path'), ...array_column($listed, 'new_path'), ...array_column($titleFolders, 'old_path'), ...array_column($titleFolders, 'new_path')]));
        $away = $this->folders->whyLibraryAway(array_values(array_unique(array_map(dirname(...), $paths))), $run->note, $paths);
        if ($away !== null) {
            return $away;
        }
        $folders = $this->followTitleFolders($jobId, $titleFolders);
        if ($folders === null) {
            return 'the database did not answer';
        }
        [$movedFolders, $followedFolders] = $folders;
        $moves = [];
        foreach (RenameMoveList::followingFolders($listed, $movedFolders) as $move) {
            $moves[$move['old_path']] = $move['new_path'];
        }
        $made = [];
        foreach ($moves as $oldPath => $newPath) {
            $oldPath = (string) $oldPath;
            if ($this->isMade($oldPath, $newPath)) {
                $made[$oldPath] = $newPath;
            }
        }
        /** @var array<string, array<string, string>> $besideVideo The files beside each video the list does not name, by the video's old path. */
        $besideVideo = [];
        foreach ($made as $oldPath => $newPath) {
            $besideVideo[(string) $oldPath] = $this->sidecarsBeside((string) $oldPath, $newPath, $moves);
        }
        $followed = [];
        foreach ([$made, ...array_values($besideVideo)] as $files) {
            foreach ($files as $oldPath => $newPath) {
                $fact = $this->libraryRows->followToAFreePath((string) $oldPath, $newPath);
                if ($fact !== null) {
                    $pass->facts[] = $fact;
                    $followed[(string) $oldPath] = $newPath;
                }
            }
        }
        // A file beside a video that the run renamed and did not write down yet goes into the run's list, so
        // Undo puts it back with the video. Only one whose library row followed it, which shows that it is
        // the file that had the old name.
        foreach ($besideVideo as $videoPath => $files) {
            $written = array_map(static fn(string $newPath, string|int $oldPath): SidecarMove => new SidecarMove((string) $oldPath, $newPath), $files, array_keys($files));
            $written = array_values(array_filter($written, static fn(SidecarMove $move): bool => isset($followed[$move->oldPath])));
            if ($written !== []) {
                $this->runRecord->writeBesideForUndo($jobId, $run->note, [$videoPath => $made[$videoPath]], [$videoPath => $written]);
            }
        }
        if ($followed !== [] || $followedFolders !== []) {
            $pass->renames[] = new StoppedRename($jobId, $followed, 0, null, true, false, [], true, $followedFolders);
            $this->logger->info(sprintf(
                'Run #%d was stopped before the library listed %s by the names the run gave them, so the library lists them by those now.',
                $jobId,
                implode(' and ', array_filter([
                    $followedFolders === [] ? '' : CountFormatter::withNoun(count($followedFolders), 'renamed title folder', 'renamed title folders'),
                    $followed === [] ? '' : CountFormatter::withNoun(count($followed), 'renamed file', 'renamed files'),
                ])),
            ), LogCategory::forClass(self::class));
        }

        return null;
    }

    /**
     * Has the library follow each title folder of the run's list that the disk shows moved, as the run
     * would have once the folder moved: the title and every file under the folder keep their rows at the
     * new folder. A folder move the run wrote down and the disk does not show made, because the run was
     * stopped before the folder moved, is taken back out of the list, so Undo looks for the files in the
     * folder they are in.
     *
     * @param list<array{old_path: string, new_path: string}> $titleFolders
     * @return array{list<array{old_path: string, new_path: string}>, array<string, string>}|null The folder moves the
     *         disk shows made, and the new folder of each whose library rows followed it now, by its old one, or
     *         null where the database did not take one, which leaves the list for the next attempt.
     */
    private function followTitleFolders(int $jobId, array $titleFolders): ?array
    {
        $moved = [];
        $followed = [];
        foreach ($titleFolders as $folder) {
            $made = RenameMoveList::folderMoveOnDisk($folder);
            if ($made === true) {
                $moved[] = $folder;
                $follows = $this->titleFolders->follow($folder['old_path'], $folder['new_path']);
                if ($follows->isFailure()) {
                    return null;
                }
                if ($follows->getValue()) {
                    $followed[$folder['old_path']] = $folder['new_path'];
                }
            } elseif ($made === false) {
                $this->runRecord->takeBackFolder($jobId, $folder['old_path'], $folder['new_path']);
            }
        }

        return [$moved, $followed];
    }

    /**
     * Whether the disk shows the rename made: the folder lists the file by exactly its new name and does not
     * list it by its old one, so a name another letter case of it answers for does not count.
     */
    private function isMade(string $oldPath, string $newPath): bool
    {
        $newNames = $this->names(dirname($newPath));
        if ($newNames === null || !in_array(basename($newPath), $newNames, true)) {
            return false;
        }
        $oldNames = $this->names(dirname($oldPath));

        return $oldNames === null ? !is_dir(WindowsLongPath::forPhp(dirname($oldPath))) : !in_array(basename($oldPath), $oldNames, true);
    }

    /**
     * The subtitles and other files beside the video now at `$newPath` that have its new name and are gone
     * from the name they had beside it at `$oldPath`, by that path, in its folder and in its `Subs` folder.
     * A run renames them with the video and may be stopped before it writes them down. A file the list
     * names already is left out, because the list says where it went.
     *
     * @param array<string, string> $moves
     * @return array<string, string>
     */
    private function sidecarsBeside(string $oldPath, string $newPath, array $moves): array
    {
        if (!SidecarFiles::isVideo(basename($newPath))) {
            return [];
        }
        $oldFolder = dirname($oldPath);
        $newFolder = dirname($newPath);
        $folders = [[$oldFolder, $newFolder]];
        $subs = SidecarFiles::subsFolder($newFolder);
        if ($subs !== null) {
            $folders[] = [$oldFolder . '/' . (SidecarFiles::subsFolder($oldFolder) ?? $subs), $newFolder . '/' . $subs];
        }
        $beside = [];
        foreach ($folders as [$from, $to]) {
            $names = $this->names($to) ?? [];
            foreach (SidecarFiles::sidecarNames(basename($newPath), $names, SidecarFiles::ignoresCase($to, $names)) as $name) {
                $before = $from . '/' . SidecarFiles::stem(basename($oldPath)) . SidecarFiles::remainder($name, basename($newPath));
                $now = $to . '/' . $name;
                if ($before !== $now && !isset($moves[$before]) && !in_array($now, $moves, true) && $this->isMade($before, $now)) {
                    $beside[$before] = $now;
                }
            }
        }

        return $beside;
    }

    /** @return list<string>|null */
    private function names(string $folder): ?array
    {
        if (!array_key_exists($folder, $this->listed)) {
            $names = is_dir(WindowsLongPath::forPhp($folder)) ? $this->sidecarFiles->folderNames($folder)->log($this->resultHandler, __METHOD__) : null;
            $this->listed[$folder] = $names !== null && $names->isSuccess() ? $names->getValue() : null;
        }

        return $this->listed[$folder];
    }
}

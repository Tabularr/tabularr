<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\OwedRenameNote;
use App\Library\Rename\SidecarMove;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\User\Rename\RenameMoveList;

/**
 * Writes what Tabularr finished of a stopped run into that run's own records: its list for Undo, which
 * then puts back what happened rather than what was planned, and the files its Run Info names as
 * finished after it stopped.
 *
 * A run whose record was pruned has nothing to write to.
 */
class StoppedRunRecord
{
    /** The group of a run's results that names what was finished after it stopped. */
    public const string GROUP_KEY = 'finished_after_stop';

    /** The list of its files and folders, each with the path it had before the run and the one it has. */
    public const string LIST_KEY = 'files';

    public function __construct(
        private readonly TaskResultRepository $results,
        private readonly TaskJobRepository    $jobs,
        private readonly TaskRegistry         $tasks,
        private readonly ResultHandler        $resultHandler,
    ) {}

    /**
     * @param array<string, string> $videos The path each video has now, by the path it had before the run.
     * @param array<string, list<SidecarMove>> $beside What went along with each video, by the same path.
     * @param bool $isTrade Whether the videos were finished too, rather than only what is beside them.
     */
    public function write(int $jobId, OwedRenameNote $note, array $videos, array $beside, bool $isTrade): void
    {
        $job = $jobId < 1 ? null : $this->jobs->getById($jobId);
        if ($job === null || $job->isFailure()) {
            return;
        }
        if (in_array($this->tasks->get($job->getValue()->taskKey)?->getClassName(), RenameMoveList::TASK_CLASSES, true)) {
            $this->writeForUndo($jobId, $note, $videos, $beside);
        }
        $listed = $this->results->findGroupValues($jobId, self::GROUP_KEY)->log($this->resultHandler, __METHOD__);
        $known = $listed->isSuccess() && is_array($listed->getValue()[self::LIST_KEY] ?? null) ? $listed->getValue()[self::LIST_KEY] : [];
        $finished = $isTrade ? $videos : [];
        foreach ($beside as $moves) {
            foreach ($moves as $move) {
                $finished[$move->oldPath] = $move->newPath;
            }
        }
        foreach ($finished as $before => $now) {
            $file = ['old_path' => (string) $before, 'new_path' => $now];
            if (!in_array($file, $known, true)) {
                $this->results->appendToGroupList($jobId, self::GROUP_KEY, self::LIST_KEY, $file)->log($this->resultHandler, __METHOD__);
            }
        }
    }

    /**
     * Writes into the stopped run's list for Undo what went along with each video, which the run moved and
     * did not write down yet, so Undo puts it back with the video. Nothing goes into its Run Info, because
     * the run itself made those moves.
     *
     * @param array<string, string> $videos The path each video has now, by the path it had before the run.
     * @param array<string, list<SidecarMove>> $beside What went along with each video, by the same path.
     */
    public function writeBesideForUndo(int $jobId, OwedRenameNote $note, array $videos, array $beside): void
    {
        $job = $jobId < 1 ? null : $this->jobs->getById($jobId);
        if ($job !== null && $job->isSuccess() && in_array($this->tasks->get($job->getValue()->taskKey)?->getClassName(), RenameMoveList::TASK_CLASSES, true)) {
            $this->writeForUndo($jobId, $note, $videos, $beside);
        }
    }

    /**
     * Takes the move of a title folder from `$oldFolder` to `$newFolder` out of the list for Undo of the run
     * of job `$jobId`, which wrote it down before the folder moved and was stopped before the folder moved,
     * so Undo looks for the files in the folder they are in.
     */
    public function takeBackFolder(int $jobId, string $oldFolder, string $newFolder): void
    {
        $written = $this->results->groupListItemsStartingWith(RenameMoveList::GROUP_KEY, RenameMoveList::FOLDERS_KEY, 'old_path', $oldFolder)->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return;
        }
        $row = array_find(array_reverse($written->getValue()), static fn(array $row): bool => $row['job_id'] === $jobId
            && PathNormalizer::normalize(Cast::toString($row['item']['old_path'] ?? '')) === $oldFolder
            && PathNormalizer::normalize(Cast::toString($row['item']['new_path'] ?? '')) === $newFolder);
        if ($row !== null) {
            $this->results->rewriteGroupListItem($jobId, RenameMoveList::GROUP_KEY, RenameMoveList::FOLDERS_KEY, $row['index'], null)->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * @param array<string, string> $videos
     * @param array<string, list<SidecarMove>> $beside
     */
    private function writeForUndo(int $jobId, OwedRenameNote $note, array $videos, array $beside): void
    {
        $list = $this->results->findGroupValues($jobId, RenameMoveList::GROUP_KEY)->log($this->resultHandler, __METHOD__);
        if ($list->isSuccess() && RenameMoveList::askedConnectionsFromGroupValues($list->getValue()) === null) {
            $this->results->appendToGroupList($jobId, RenameMoveList::GROUP_KEY, RenameMoveList::ASKED_CONNECTIONS_KEY, ['asked' => $note->asks])->log($this->resultHandler, __METHOD__);
        }
        foreach ($videos as $before => $now) {
            $this->writeMove($jobId, (string) $before, $now, null);
            foreach ($beside[$before] ?? [] as $move) {
                $this->writeMove($jobId, $move->oldPath, $move->newPath, $now);
            }
        }
    }

    /**
     * Has the run's list say that the file went from `$oldPath` to `$newPath`: it corrects what the run
     * wrote before the file moved, takes it away when the file has its old path again, and adds what the
     * run did not write yet.
     */
    private function writeMove(int $jobId, string $oldPath, string $newPath, ?string $sidecarOf): void
    {
        $written = $this->results->groupListItemsStartingWith(RenameMoveList::GROUP_KEY, RenameMoveList::LIST_KEY, 'old_path', $oldPath)->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return;
        }
        $row = array_find(array_reverse($written->getValue()), static fn(array $row): bool => $row['job_id'] === $jobId && Cast::toString($row['item']['old_path'] ?? '') === $oldPath);
        $change = match (true) {
            $row !== null && $oldPath === $newPath => $this->results->rewriteGroupListItem($jobId, RenameMoveList::GROUP_KEY, RenameMoveList::LIST_KEY, $row['index'], null),
            $row !== null => Cast::toString($row['item']['new_path'] ?? '') === $newPath
                ? Result::noOp()
                : $this->results->rewriteGroupListItem($jobId, RenameMoveList::GROUP_KEY, RenameMoveList::LIST_KEY, $row['index'], ['new_path' => $newPath] + $row['item']),
            $oldPath === $newPath => Result::noOp(),
            default => $this->results->appendToGroupList($jobId, RenameMoveList::GROUP_KEY, RenameMoveList::LIST_KEY, ['old_path' => $oldPath, 'new_path' => $newPath] + ($sidecarOf === null ? [] : [RenameMoveList::SIDECAR_OF_KEY => $sidecarOf])),
        };
        $change->log($this->resultHandler, __METHOD__);
    }
}

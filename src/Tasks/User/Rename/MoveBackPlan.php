<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Core\Files\LongNamePolicy;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Tasks\Batch\Processors\StoppedMoveLibraryRows;
use App\Tasks\Batch\Progress\TaskRowMutationDispatcher;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Plans\MovePlan;
use App\Tasks\Results\TaskResultRepository;

/**
 * The plan of the Undo of a Move Files or Import Files run, read from that run's list of moves a page
 * at a time, so neither the request that starts the undo nor the run grows with a list it holds whole.
 *
 * {@see facts()} answers what the start of the undo asks before it launches: how many files are not
 * back yet, whether an earlier name is past the name limit, and the folders the files are in now,
 * which the launch holds so no other run starts on them. It reads no library record. {@see plan()}
 * is what the run asks when it starts: it looks each file up in the library, newest move first, and
 * makes the plan's entry of each, as {@see RenameUndoLauncher} did inside the request before.
 *
 * A file that an earlier undo brought back needs no move. Where that undo was stopped before it wrote
 * the file's library row, the file gets it here, see {@see StoppedMoveLibraryRows::follow()}. A move
 * that was stopped after it moved a file and before it wrote that down left the file's row open at its
 * old place, so the row follows the file first, as the finished move would have had it, and the file
 * comes back under that row. A file the run moved out of every library comes back as the file it was,
 * under the record the library closed at its old place, see {@see \App\Library\Services\ReturningFiles}.
 */
class MoveBackPlan
{
    /** How many moves one page reads. */
    private const int PAGE_MOVES = 2000;

    public function __construct(
        private readonly TaskResultRepository $taskResultRepository,
        private readonly MediaFileRepository $mediaFileRepository,
        private readonly StoppedMoveLibraryRows $stoppedMoveLibraryRows,
        private readonly TaskRowMutationDispatcher $rowMutations,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly TaskJobRepository $taskJobRepository,
    ) {}

    /**
     * The values of the run's group of moves other than the moves themselves: the folders it made, the
     * folders it moved whole, the title folders it renamed, and whether it asked connections to rescan.
     *
     * @return Result<array{madeFolders: list<string>|null, movedFolders: list<array{old_path: string, new_path: string}>, folders: list<array{old_path: string, new_path: string}>, asked: bool|null}>
     */
    public function groupOf(int $jobId): Result
    {
        $values = $this->taskResultRepository->findGroupValuesExceptList($jobId, RenameMoveList::GROUP_KEY, RenameMoveList::LIST_KEY)
            ->log($this->resultHandler, __METHOD__);
        if ($values->isFailure()) {
            return $values;
        }
        $values = $values->getValue();

        return Result::successWithArray([
            'madeFolders' => RenameMoveList::madeFoldersFromGroupValues($values),
            'movedFolders' => RenameMoveList::movedFoldersFromGroupValues($values),
            'folders' => RenameMoveList::foldersMadeFromGroupValues($values),
            'asked' => RenameMoveList::askedConnectionsFromGroupValues($values),
        ], 'The values of the run\'s moves read.', LogLevel::Debug);
    }

    /**
     * What the start of the undo of run `$jobId` asks, read a page at a time without a library record:
     * `moves` counts the moves written down, `back` the videos and other tracked files the undo moves
     * back, those whose file is not at its earlier path already, `overlong` is the refusal of the first
     * earlier name past the name limit or '', `destination` the folder of the newest move's earlier path,
     * and `folders` each folder a file the undo moves back is in now.
     *
     * @param list<array{old_path: string, new_path: string}> $titleFolders the title folders the run renamed afterwards
     * @return Result<array{moves: int, back: int, overlong: string, destination: string, folders: list<string>}>
     */
    public function facts(int $jobId, array $titleFolders): Result
    {
        $moves = 0;
        $back = 0;
        $overlong = '';
        $destination = '';
        /** @var array<string, string> $folders */
        $folders = [];
        foreach ($this->pages($jobId, $titleFolders) as $page) {
            if ($page instanceof Result) {
                return $page;
            }
            foreach ($page as $move) {
                $moves++;
                $overlong = $overlong !== '' ? $overlong : LongNamePolicy::exactNameRefusal($move['old_path']);
                if (isset($move['sidecar_of']) || self::neverHappened($move['old_path'], $move['new_path'])) {
                    continue;
                }
                $back++;
                $destination = $destination !== '' ? $destination : dirname($move['old_path']);
                $folder = dirname($move['new_path']);
                $folders[PathNormalizer::onDiskKey($folder)] ??= $folder;
            }
        }

        return Result::successWithArray(
            ['moves' => $moves, 'back' => $back, 'overlong' => $overlong, 'destination' => $destination, 'folders' => array_values($folders)],
            'The undo\'s moves counted.',
            LogLevel::Debug,
        );
    }

    /**
     * Gives the library row back to each file an earlier undo of run `$jobId` brought back after it was
     * stopped, as {@see plan()} does, for an undo that has no file left to move.
     *
     * @param list<array{old_path: string, new_path: string}> $titleFolders the title folders the run renamed afterwards
     */
    public function followFilesBack(int $jobId, array $titleFolders): void
    {
        foreach ($this->pages($jobId, $titleFolders) as $page) {
            if ($page instanceof Result) {
                return;
            }
            $followed = [];
            foreach ($page as $move) {
                if (self::neverHappened($move['old_path'], $move['new_path'])) {
                    $fact = $this->stoppedMoveLibraryRows->follow($move['new_path'], $move['old_path']);
                    if ($fact !== null) {
                        $followed[] = $fact;
                    }
                }
            }
            if ($followed !== []) {
                $this->rowMutations->dispatch($jobId, $followed);
            }
        }
    }

    /**
     * The plan of an undo whose launch left its entries to the start of the run, as
     * {@see MovePlan::READS_MOVES_AT_START} marks it, or the refusal that names why no file can be moved
     * back. Each entry is a file to move back, newest move first.
     *
     * For run `$runJobId` the entries are written as the run's rows a page of moves at a time, and the
     * plan given back holds none, because the run reads them in pages, see
     * {@see \App\Tasks\Plans\PlanReadInPagesInterface}, so neither the plan nor the run ever holds every
     * entry. The plan is written down as the run's plan, so what reads it later, such as the titles a
     * stopped run moved whole, reads every entry. Without a run, the plan holds its entries.
     *
     * @param array<string, mixed> $plan
     * @return Result<array<string, mixed>>
     */
    public function plan(array $plan, int $runJobId = 0): Result
    {
        $jobId = Cast::toInt($plan['undo_of'] ?? 0);
        $group = $this->groupOf($jobId);
        if ($group->isFailure()) {
            return Result::databaseFailure('Task #' . $jobId . ' cannot be undone, because the database did not answer about its moves.')
                ->withCause($group)->withCategory(LogCategory::forClass(self::class));
        }
        $rows = $runJobId > 0 ? $this->taskJobRepository->planEntries() : null;
        // An earlier start of the same run may have written some of them.
        if ($rows !== null && $rows->deleteEntries($runJobId)->log($this->resultHandler, __METHOD__)->isFailure()) {
            return Result::databaseFailure('Task #' . $jobId . ' cannot be undone, because the database did not answer about its moves.')->withCategory(LogCategory::forClass(self::class));
        }
        $entries = [];
        $count = 0;
        $firstNewPath = '';
        $unrecorded = 0;
        foreach ($this->pages($jobId, $group->getValue()['folders']) as $page) {
            if ($page instanceof Result) {
                return Result::databaseFailure('Task #' . $jobId . ' cannot be undone, because the database did not answer about its moves.')
                    ->withCause($page)->withCategory(LogCategory::forClass(self::class));
            }
            $entered = $this->entriesOf($jobId, $page, $unrecorded);
            if ($entered instanceof Result) {
                return $entered;
            }
            if ($entered === []) {
                continue;
            }
            $firstNewPath = $firstNewPath !== '' ? $firstNewPath : $entered[0]['new_path'];
            if ($rows !== null) {
                $written = $rows->insertEntries($runJobId, $entered, $count, static fn(array $entry): ?string => MovePlan::folderOfEntry($plan, $entry))->log($this->resultHandler, __METHOD__);
                if ($written->isFailure()) {
                    return Result::databaseFailure('Task #' . $jobId . ' cannot be undone, because the database did not answer about its moves.')
                        ->withCause($written)->withCategory(LogCategory::forClass(self::class));
                }
            } else {
                array_push($entries, ...$entered);
            }
            $count += count($entered);
        }
        if ($count === 0) {
            return Result::invalidArgumentFailure(
                $unrecorded === 0
                    ? 'The files that task #' . $jobId . ' moved are already back where they were.'
                    : 'Tabularr no longer has a record of the files that task #' . $jobId . ' moved, so it cannot move them back.',
                LogLevel::Notice,
            )->withCategory(LogCategory::forClass(self::class));
        }
        unset($plan[MovePlan::READS_MOVES_AT_START]);
        $plan['destination_dir'] = dirname($firstNewPath);
        if ($runJobId > 0) {
            unset($plan['entries']);
            // The run's rows hold the entries, so the plan written down and given back holds none.
            $this->taskJobRepository->replacePlan($runJobId, $plan)->log($this->resultHandler, __METHOD__);
        } else {
            $plan['entries'] = $entries;
        }

        return Result::successWithArray($plan, 'Moving ' . $count . ' files of task #' . $jobId . ' back.')
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The entries of one page of moves, newest first, or the failure of a library read, which stops
     * the whole undo, because moving the other files back alone would leave the run half undone.
     *
     * @param list<array{old_path: string, new_path: string, sidecar_of?: string, item_id?: int, plexmatch?: array<string, string>}> $page
     * @return list<array{media_file_id: int, path: string, new_path: string, returning?: true}>|Result<mixed>
     */
    private function entriesOf(int $jobId, array $page, int &$unrecorded): array|Result
    {
        $entries = [];
        $followed = [];
        foreach ($page as $move) {
            if (self::neverHappened($move['old_path'], $move['new_path'])) {
                // An undo that was stopped after it moved the file wrote down no library row for it.
                $fact = $this->stoppedMoveLibraryRows->follow($move['new_path'], $move['old_path']);
                if ($fact !== null) {
                    $followed[] = $fact;
                }
                $this->logger->info('Undo of task #' . $jobId . ' finds ' . LogText::path($move['old_path']) . ' where it was, because the run ended before its move or it went back since.', LogCategory::forClass(self::class));
                continue;
            }
            if (isset($move['sidecar_of'])) {
                continue;
            }
            $identity = $this->mediaFileRepository->findMediaFileIdentityByPath($move['new_path']);
            if ($identity->isFailure()) {
                return self::unanswered($jobId, $move['new_path'], $identity);
            }
            $identity = $identity->getValue();
            if ($identity === null) {
                // A move that was stopped after it moved the file and before it wrote that down left the
                // file's row open at its old place. The row follows the file first, as the finished move
                // would have had it, and the file comes back under that row.
                $fact = $this->stoppedMoveLibraryRows->follow($move['old_path'], $move['new_path']);
                if ($fact !== null) {
                    $followed[] = $fact;
                    $identity = $this->mediaFileRepository->findMediaFileIdentityByPath($move['new_path']);
                    if ($identity->isFailure()) {
                        return self::unanswered($jobId, $move['new_path'], $identity);
                    }
                    $identity = $identity->getValue();
                }
            }
            $entry = ['media_file_id' => $identity['id'] ?? 0, 'path' => $move['new_path'], 'new_path' => $move['old_path']];
            if (($identity['deleted_at'] ?? null) !== null || $identity === null) {
                // The file went to a folder no library holds, so its record is the one the library
                // closed at its old place, and the run brings it back once its bytes are the same.
                $closed = $this->mediaFileRepository->findIdOfMovedFile($move['old_path']);
                if ($closed->isFailure()) {
                    return self::unanswered($jobId, $move['old_path'], $closed);
                }
                if ($closed->getValue() !== null) {
                    $entry = ['media_file_id' => Cast::toInt($closed->getValue()), 'returning' => true] + $entry;
                } elseif ($identity === null) {
                    $this->logger->warning('Undo of task #' . $jobId . ' finds no library record for ' . LogText::path($move['new_path']) . '.', LogCategory::forClass(self::class));
                    $unrecorded++;
                    continue;
                }
            }
            $entries[] = $entry;
        }
        if ($followed !== []) {
            $this->rowMutations->dispatch($jobId, $followed);
        }

        return $entries;
    }

    /**
     * The run's moves a page at a time, newest first, each in the names its title folder has now, or
     * the failure of a page's read, after which no page follows.
     *
     * @param list<array{old_path: string, new_path: string}> $titleFolders
     * @return \Generator<int, list<array{old_path: string, new_path: string, sidecar_of?: string, item_id?: int, plexmatch?: array<string, string>}>|Result<mixed>>
     */
    private function pages(int $jobId, array $titleFolders): \Generator
    {
        $before = null;
        do {
            $read = $this->taskResultRepository->groupListPageOfJob($jobId, RenameMoveList::GROUP_KEY, RenameMoveList::LIST_KEY, $before, self::PAGE_MOVES)
                ->log($this->resultHandler, __METHOD__);
            if ($read->isFailure()) {
                yield $read;

                return;
            }
            $rows = $read->getValue();
            if ($rows === []) {
                return;
            }
            $before = $rows[count($rows) - 1]['position'];
            yield RenameMoveList::followingFolders(RenameMoveList::fromGroupValues([RenameMoveList::LIST_KEY => array_column($rows, 'item')]), $titleFolders);
        } while (count($rows) >= self::PAGE_MOVES);
    }

    /** Whether a move that was written down was not made, so the file is at its earlier path alone. */
    public static function neverHappened(string $oldPath, string $newPath): bool
    {
        return is_file(WindowsLongPath::forPhp($oldPath)) && !file_exists(WindowsLongPath::forPhp($newPath)) && !is_link(WindowsLongPath::forPhp($newPath));
    }

    /**
     * @param Result<mixed> $cause
     * @return Result<mixed>
     */
    private static function unanswered(int $jobId, string $path, Result $cause): Result
    {
        return Result::databaseFailure('Task #' . $jobId . ' cannot be undone, because the database did not answer about ' . LogText::path($path) . '.')
            ->withCause($cause)->withCategory(LogCategory::forClass(self::class));
    }
}

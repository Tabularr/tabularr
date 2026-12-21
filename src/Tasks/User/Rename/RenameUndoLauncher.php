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
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Tasks\Batch\Contracts\RecordsMovesForUndoInterface;
use App\Tasks\Batch\Processors\StoppedMoveLibraryRows;
use App\Tasks\Batch\Progress\TaskRowMutationDispatcher;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Plans\RenamePlan;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\User\Manage\MoveFiles;
use App\Tasks\User\Manage\RenameFiles;

/**
 * Launches the undo of a finished rename job as an explicit Rename Files run.
 *
 * Each recorded move becomes an entry that renames the file at its new path back to its
 * old name, newest move first, so a name one file gave up for another is free again when
 * that file goes back. The run keeps the job's media manager and media server choices, and
 * the rename task's own checks skip a file that moved on and an old name that is taken.
 * A sidecar's move rides on the entry of the video it followed, so it goes back with that
 * video, tracked or not, and so does a sidecar that a later run carried from the video's old name to
 * its new one, see {@see RenameMoveList::carriedOnto()}, because the video comes back to the name the
 * sidecar left. A file that moved to another folder goes back to the one it left. A file whose title
 * folder the run renamed afterwards gets its name back in the renamed folder, which keeps its name. The
 * undo of a rename to an episode order also has watch history follow the files back. The undo of a task
 * whose moves the batch writes down, such as Move Episodes into Season Folders, names the folders the run
 * made, so it removes only those when it leaves them empty. The undo of Move Files and of Import Files,
 * which move files into another title folder or library, is a Move Files run instead, see
 * {@see launchMoveBack()}.
 */
final readonly class RenameUndoLauncher
{
    public function __construct(
        private TaskJobRepository    $taskJobRepository,
        private TaskResultRepository $taskResultRepository,
        private MediaFileRepository  $mediaFileRepository,
        private TaskHandler          $taskHandler,
        private ResultHandler        $resultHandler,
        private LoggerInterface      $logger,
        private TaskRegistry         $taskRegistry,
        private StoppedMoveLibraryRows $stoppedMoveLibraryRows,
        private TaskRowMutationDispatcher   $rowMutations,
    ) {}

    /**
     * The moves job `$jobId` recorded, oldest first, and the folders it made for them, or null when it
     * wrote none down.
     *
     * @return Result<array{moves: list<array{old_path: string, new_path: string, sidecar_of?: string, item_id?: int, plexmatch?: array<string, string>}>, madeFolders: list<string>|null, movedFolders: list<array{old_path: string, new_path: string}>, asked: bool|null}>
     */
    private function moves(int $jobId): Result
    {
        $values = $this->taskResultRepository->findGroupValues($jobId, RenameMoveList::GROUP_KEY)
            ->log($this->resultHandler, __METHOD__);
        if ($values->isFailure()) {
            return $values;
        }

        return Result::successWithArray(
            [
                'moves' => RenameMoveList::followingFolders(RenameMoveList::fromGroupValues($values->getValue()), RenameMoveList::foldersFromGroupValues($values->getValue())),
                'madeFolders' => RenameMoveList::madeFoldersFromGroupValues($values->getValue()),
                'movedFolders' => RenameMoveList::movedFoldersFromGroupValues($values->getValue()),
                'asked' => RenameMoveList::askedConnectionsFromGroupValues($values->getValue()),
            ],
            'Rename moves loaded.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Launches the undo of job `$jobId` and returns the launch payload with `undone_files`.
     *
     * @return Result<array<mixed>>
     */
    public function launch(int $jobId): Result
    {
        $jobResult = $this->taskJobRepository->getById($jobId)->log($this->resultHandler, __METHOD__);
        if ($jobResult->isFailure()) {
            return Result::fileNotFoundFailure('Task not found: #' . $jobId, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        $job = $jobResult->getValue();
        if (!in_array($this->taskRegistry->get($job->taskKey)?->getClassName(), RenameMoveList::TASK_CLASSES, true)) {
            return Result::invalidArgumentFailure('Task #' . $jobId . ' is not a rename.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        if (JobLifecycle::isUnfinishedStatus($job->status)) {
            return Result::invalidArgumentFailure('Task #' . $jobId . ' is still running.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $movesResult = $this->moves($jobId);
        if ($movesResult->isFailure()) {
            return $movesResult;
        }
        ['moves' => $moves, 'madeFolders' => $madeFolders, 'movedFolders' => $movedFolders, 'asked' => $asked] = $movesResult->getValue();
        // A task whose moves the batch writes down says which folders it made, none when it made
        // none, so its undo removes only those. A rename task's run says nothing of folders.
        if ($madeFolders === null && is_a(Cast::toString($this->taskRegistry->get($job->taskKey)->getClassName()), RecordsMovesForUndoInterface::class, true)) {
            $madeFolders = [];
        }
        if ($moves === []) {
            return Result::invalidArgumentFailure(
                'Task #' . $jobId . ' has no renames to undo. Undo lasts as long as the task history.',
                LogLevel::Notice,
            )->withCategory(LogCategory::forClass(self::class));
        }

        if (in_array($this->taskRegistry->get($job->taskKey)->getClassName(), RenameMoveList::UNDONE_BY_A_MOVE, true)) {
            return $this->launchMoveBack($job, $moves, $madeFolders ?? [], $movedFolders, $asked);
        }

        // The sidecars later runs carried onto a video this job moved go back with it too, because
        // they left the video's old name, and that name is the one the video comes back to.
        $carried = RenameMoveList::carriedOnto($this->taskResultRepository, $jobId, $moves)->log($this->resultHandler, __METHOD__);
        if ($carried->isFailure()) {
            return Result::databaseFailure('Task #' . $jobId . ' cannot be undone, because the database did not answer about the subtitles later renames carried on.')
                ->withCause($carried)->withCategory(LogCategory::forClass(self::class));
        }
        $sidecarMoves = array_values(array_filter($moves, static fn(array $move): bool => isset($move['sidecar_of'])));
        foreach ($carried->getValue() as $video => $sidecars) {
            foreach ($sidecars as $sidecar) {
                $sidecarMoves[] = $sidecar + ['sidecar_of' => $video];
            }
        }

        /** @var array<string, list<array{path: string, new_name: string, subfolder?: string}>> $sidecarsByVideo */
        $sidecarsByVideo = [];
        $videosBefore = array_column($moves, 'old_path', 'new_path');
        foreach ($sidecarMoves as $move) {
            $beside = RenameMoveList::besideVideo($move['old_path'], $move['new_path'], $move['sidecar_of']);
            $sidecarsByVideo[$move['sidecar_of']][$beside['new_path']] = RenameMoveList::undoSidecar($beside['old_path'], $beside['new_path'], dirname(Cast::toString($videosBefore[$move['sidecar_of']] ?? '')));
        }

        // An undo puts back the exact earlier names, so the name limit is its only check. The undo
        // of a shortening puts back every name the limit allows and skips each other file on its
        // own row, because its earlier names are the long ones.
        $shortening = $this->taskRegistry->get($job->taskKey)?->getClassName() === ShortenFilenames::class;
        foreach ($shortening ? [] : $moves as $move) {
            $overlong = LongNamePolicy::exactNameRefusal($move['old_path']);
            if ($overlong !== '') {
                return Result::invalidArgumentFailure('Task #' . $jobId . ' cannot be undone. ' . $overlong, LogLevel::Notice)
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        $entries = [];
        foreach (array_reverse($moves) as $move) {
            // A file that only moved with a title folder the run had moved keeps the place the
            // folder gave it, so its move, read in the folder's new name, changes nothing.
            if (isset($move['sidecar_of']) || $move['old_path'] === $move['new_path']) {
                continue;
            }
            if (self::neverHappened($move['old_path'], $move['new_path'])) {
                $this->logger->info('Undo of task #' . $jobId . ' finds ' . LogText::path($move['old_path']) . ' where it was, because the run ended before its rename.', LogCategory::forClass(self::class));
                continue;
            }
            // A record the database did not answer about refuses the whole undo before it
            // launches, because skipping the file would put back the other names alone.
            $identity = $this->mediaFileRepository->findMediaFileIdentityByPath($move['new_path']);
            if ($identity->isSuccess() && $identity->getValue() === null) {
                $identity = $this->mediaFileRepository->findMediaFileIdentityByPath($move['old_path']);
            }
            if ($identity->isFailure()) {
                return Result::databaseFailure('Task #' . $jobId . ' cannot be undone, because the database did not answer about ' . LogText::path($move['new_path']) . '.')
                    ->withCause($identity)->withCategory(LogCategory::forClass(self::class));
            }
            $identity = $identity->getValue();
            if ($identity === null) {
                $this->logger->warning('Undo of task #' . $jobId . ' finds no library record for ' . LogText::path($move['new_path']) . '.', LogCategory::forClass(self::class));
                continue;
            }
            if (isset($move[RenameMoveList::ITEM_KEY]) && $identity['media_item_id'] !== $move[RenameMoveList::ITEM_KEY]) {
                $this->logger->warning('Undo of task #' . $jobId . ' finds another file at ' . LogText::path($move['new_path']) . '.', LogCategory::forClass(self::class));
                continue;
            }
            $entry = [
                'media_file_id' => $identity['id'],
                'path'          => $move['new_path'],
                'new_name'      => basename($move['old_path']),
            ];
            if (isset($sidecarsByVideo[$move['new_path']])) {
                $entry['sidecars'] = array_values($sidecarsByVideo[$move['new_path']]);
            }
            if (dirname($move['old_path']) !== dirname($move['new_path'])) {
                $entry['new_folder'] = dirname($move['old_path']);
            }
            if (isset($move['plexmatch'])) {
                $entry['plexmatch'] = $move['plexmatch'];
            }
            $entries[] = $entry;
        }
        if ($entries === []) {
            return Result::invalidArgumentFailure('No file task #' . $jobId . ' renamed is in the library.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $launch = $this->taskHandler->launch([
            'task_key'        => $this->taskRegistry->keyFor(RenameFiles::class),
            'plan'           => [
                'version'                => 1,
                'mode'                   => RenamePlan::MODE_EXPLICIT,
                'undo_of'                => $jobId,
                'preserve_subtitle_tags' => false,
                'entries'                => $entries,
            ] + ($madeFolders === null ? [] : [RenameMoveList::MADE_FOLDERS_KEY => $madeFolders]) + $this->choices($job, $asked),
            'trigger_source' => 'manual',
        ])->log($this->resultHandler, __METHOD__);
        if ($launch->isFailureOrNoOp()) {
            return $launch;
        }

        $payload = $launch->getValue();
        $payload = is_array($payload) ? $payload : [];
        $payload['undone_files'] = count($entries);

        return Result::successWithArray($payload, 'Undoing ' . count($entries) . ' renames of task #' . $jobId . '.')
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Launches the undo of a Move Files or Import Files run as a Move Files run that moves each file
     * back to the folder it came from, newest move first, in another title folder or library, or
     * outside the library for a file an import brought in. A file the run moved out of every library
     * comes back as the file it was, see {@see \App\Library\Services\ReturningFiles}. The run takes
     * every check a move takes, each video's subtitles follow it back by their names as they followed
     * it there, a folder the run moved whole goes back whole, so Sonarr, Radarr, and Lidarr follow it,
     * and only the folders the run made are removed once they are empty.
     *
     * A file that an earlier undo brought back needs no move. Where that undo was stopped before it
     * wrote the file's library row, the file gets it here, see {@see StoppedMoveLibraryRows::follow()}.
     *
     * @param list<array{old_path: string, new_path: string, sidecar_of?: string, item_id?: int, plexmatch?: array<string, string>}> $moves
     * @param list<string> $madeFolders
     * @param list<array{old_path: string, new_path: string}> $movedFolders
     * @param ?bool $asked whether the run asked connections to rescan, or null when it wrote down nothing
     * @return Result<array<mixed>>
     */
    private function launchMoveBack(TaskJob $job, array $moves, array $madeFolders, array $movedFolders, ?bool $asked): Result
    {
        // An undo puts back the exact earlier names, so the name limit is its only check here, and
        // the run itself asks every other question a move asks.
        foreach ($moves as $move) {
            $overlong = LongNamePolicy::exactNameRefusal($move['old_path']);
            if ($overlong !== '') {
                return Result::invalidArgumentFailure('Task #' . $job->id . ' cannot be undone. ' . $overlong, LogLevel::Notice)
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }
        $entries = [];
        $unrecorded = 0;
        $followed = [];
        foreach (array_reverse($moves) as $move) {
            if (self::neverHappened($move['old_path'], $move['new_path'])) {
                // An undo that was stopped after it moved the file wrote down no library row for it.
                $fact = $this->stoppedMoveLibraryRows->follow($move['new_path'], $move['old_path']);
                if ($fact !== null) {
                    $followed[] = $fact;
                }
                $this->logger->info('Undo of task #' . $job->id . ' finds ' . LogText::path($move['old_path']) . ' where it was, because the run ended before its move or it went back since.', LogCategory::forClass(self::class));
                continue;
            }
            if (isset($move['sidecar_of'])) {
                continue;
            }
            $identity = $this->mediaFileRepository->findMediaFileIdentityByPath($move['new_path']);
            if ($identity->isFailure()) {
                return Result::databaseFailure('Task #' . $job->id . ' cannot be undone, because the database did not answer about ' . LogText::path($move['new_path']) . '.')
                    ->withCause($identity)->withCategory(LogCategory::forClass(self::class));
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
                        return Result::databaseFailure('Task #' . $job->id . ' cannot be undone, because the database did not answer about ' . LogText::path($move['new_path']) . '.')
                            ->withCause($identity)->withCategory(LogCategory::forClass(self::class));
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
                    return Result::databaseFailure('Task #' . $job->id . ' cannot be undone, because the database did not answer about ' . LogText::path($move['old_path']) . '.')
                        ->withCause($closed)->withCategory(LogCategory::forClass(self::class));
                }
                if ($closed->getValue() !== null) {
                    $entry = ['media_file_id' => $closed->getValue(), 'returning' => true] + $entry;
                } elseif ($identity === null) {
                    $this->logger->warning('Undo of task #' . $job->id . ' finds no library record for ' . LogText::path($move['new_path']) . '.', LogCategory::forClass(self::class));
                    $unrecorded++;
                    continue;
                }
            }
            $entries[] = $entry;
        }
        if ($followed !== []) {
            $this->rowMutations->dispatch($job->id, $followed);
        }
        if ($entries === []) {
            return Result::invalidArgumentFailure(
                $unrecorded === 0
                    ? 'The files that task #' . $job->id . ' moved are already back where they were.'
                    : 'Tabularr no longer has a record of the files that task #' . $job->id . ' moved, so it cannot move them back.',
                LogLevel::Notice,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $launch = $this->taskHandler->launch([
            'task_key'       => $this->taskRegistry->keyFor(MoveFiles::class),
            'plan'           => [
                'version'                   => 1,
                'destination_dir'           => dirname($entries[0]['new_path']),
                'ask_connections_to_rescan' => $this->choices($job, $asked)['ask_connections_to_rescan'],
                'take_sidecars'             => true,
                'entries'                   => $entries,
                'prune_roots'               => array_column($movedFolders, 'new_path'),
                'undo_of'                   => $job->id,
                'made_folders'              => $madeFolders,
            ],
            'trigger_source' => 'manual',
        ])->log($this->resultHandler, __METHOD__);
        if ($launch->isFailureOrNoOp()) {
            return $launch;
        }
        $payload = $launch->getValue();
        $payload = is_array($payload) ? $payload : [];
        $payload['undone_files'] = count($entries);

        return Result::successWithArray($payload, 'Moving ' . count($entries) . ' files of task #' . $job->id . ' back.')
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** Whether a rename that was written down was not made, so the file still has its old name alone. */
    private static function neverHappened(string $oldPath, string $newPath): bool
    {
        return is_file(WindowsLongPath::forPhp($oldPath)) && !file_exists(WindowsLongPath::forPhp($newPath)) && !is_link(WindowsLongPath::forPhp($newPath));
    }

    /**
     * What the undo takes over from the run it undoes. The undo of an undo carries what that one did.
     *
     * @return array<string, bool>
     */
    private function choices(TaskJob $job, ?bool $asked = null): array
    {
        if ($job->taskKey === $this->taskRegistry->keyFor(RenameToEpisodeOrder::class)) {
            return [
                'ask_connections_to_rescan' => $asked ?? Cast::toBool($job->options['ask_connections_to_rescan'] ?? false),
                'renumbers'                 => true,
                'put_watch_history_back'    => Cast::toBool($job->options[RenameToEpisodeOrder::SAVE_WATCH_HISTORY] ?? true),
            ];
        }
        // A run that wrote down whether it asked connections is followed, because a run that took the
        // choice from its option tiers stores it nowhere else. An older run of Rename Files carries
        // the choice in its plan, and of any other task in its options.
        $choices = ['ask_connections_to_rescan' => $asked ?? Cast::toBool($job->planChoices()['ask_connections_to_rescan'] ?? $job->options['ask_connections_to_rescan'] ?? false)];
        // Names that were made from the episode Sonarr has each file on go back without a file changing its episode.
        if (($job->planChoices()['mode'] ?? '') === RenamePlan::MODE_TEMPLATE || Cast::toBool($job->planChoices()['keeps_episodes'] ?? false)
            || in_array($job->taskKey, array_map($this->taskRegistry->keyFor(...), [RenameFromTemplate::class, RenameFilesInMediaManager::class]), true)) {
            $choices['keeps_episodes'] = true;
        }

        return Cast::toBool($job->planChoices()['renumbers'] ?? false)
            ? $choices + ['renumbers' => true, 'put_watch_history_back' => Cast::toBool($job->planChoices()['put_watch_history_back'] ?? false)]
            : $choices;
    }
}

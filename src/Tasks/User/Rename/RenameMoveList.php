<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Core\Files\FolderListing;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Library\Rename\SidecarFiles;
use App\Library\Rename\SidecarMove;
use App\Tasks\Results\TaskResultRecorder;
use App\Tasks\Results\TaskResultRepository;

/**
 * The moves a rename job completed, kept as one list in the job's `rename-moves` group in
 * `runtime.job_data_groups`.
 *
 * Each item is `{"old_path": …, "new_path": …}` in the order the moves happened, and Undo
 * replays the list backwards. A sidecar's item adds `sidecar_of`, the new path of the video
 * it followed, so Undo moves it back with that video. The list lives as long as the job's
 * task history, because the history prune deletes the group with the job's other run data.
 */
final class RenameMoveList
{
    public const string GROUP_KEY = 'rename-moves';

    public const string LIST_KEY = 'moves';

    /** The key a sidecar's item holds, naming the new path of the video it followed. */
    public const string SIDECAR_OF_KEY = 'sidecar_of';

    /**
     * The list of the title folders a rename of files moved, kept apart from the file moves so Undo's
     * count of files leaves them out.
     */
    public const string FOLDERS_KEY = 'folders';

    /** The key of the library's item of the file, which a rename to an episode order records. */
    public const string ITEM_KEY = 'item_id';

    /** The key of what the app's `.plexmatch` said of files the move gave other numbers, as `season:number` by path. */
    public const string LINES_KEY = 'plexmatch';

    /**
     * The list of the folders a run made for its moves, kept apart from the moves, so an undo that
     * leaves a folder empty removes it only when the run made it.
     */
    public const string MADE_FOLDERS_KEY = 'made_folders';

    /**
     * The classes of the tasks whose moves are recorded here, which a Rename Files plan undoes. The
     * rename tasks write their own moves, and the batch writes the moves of every task that takes
     * {@see \App\Tasks\Batch\Contracts\RecordsMovesForUndoInterface}.
     */
    public const array TASK_CLASSES = [
        \App\Tasks\User\Manage\RenameFiles::class,
        RenameFromTemplate::class,
        RenameToEpisodeOrder::class,
        RenameFromMediaInfo::class,
        RenameFilesInMediaManager::class,
        StripSpecialCharacters::class,
        \App\Tasks\User\Manage\MoveEpisodesIntoSeasonFolders::class,
        \App\Tasks\User\Subtitles\RenameSubtitles::class,
        \App\Tasks\User\Subtitles\SetLanguagesOfUndeterminedSubtitleFiles::class,
        \App\Tasks\User\Manage\MoveFiles::class,
        \App\Tasks\User\Manage\ImportFiles::class,
        ShortenFilenames::class,
    ];

    /** The tasks of {@see TASK_CLASSES} whose moves change a file's folder and keep its name, whose Undo moves files back rather than renaming them. */
    public const array MOVING_TASK_CLASSES = [
        \App\Tasks\User\Manage\MoveEpisodesIntoSeasonFolders::class,
        \App\Tasks\User\Manage\MoveFiles::class,
        \App\Tasks\User\Manage\ImportFiles::class,
    ];

    /**
     * The tasks of {@see MOVING_TASK_CLASSES} that move files into another title folder or library,
     * or into the library from outside it, whose Undo is a Move Files run of its own, because only a
     * move takes a file back across title folders and libraries with the checks a move takes.
     */
    public const array UNDONE_BY_A_MOVE = [
        \App\Tasks\User\Manage\MoveFiles::class,
        \App\Tasks\User\Manage\ImportFiles::class,
    ];

    /**
     * The list of the folders a Move Files run moved whole, each from the folder it left to the folder
     * it became, so its Undo moves each one back whole, and Sonarr, Radarr, and Lidarr follow it back.
     */
    public const string MOVED_FOLDERS_KEY = 'moved_folders';

    /**
     * The list holding whether the run asked connections to rescan, written once, because a run that
     * resolved the choice from its option tiers stores it nowhere else and its Undo asks as it did.
     */
    public const string ASKED_CONNECTIONS_KEY = 'asked_connections';

    /**
     * Records one move on the disk before it is made, when the run has a job, and says
     * whether the list took it. A caller leaves the file where it is when the answer is false,
     * because Undo could not find a rename the list does not name. A run without a job has no
     * list to write, so its answer is true.
     *
     * @param int $itemId The library's item of the file, where a later rename may give its name to another file.
     * @param array<string, string> $lines What the app's `.plexmatch` said before of files this move gives other numbers.
     * @param bool $isSynced Whether the move must be on the disk now, which takes every one written before it along.
     */
    public static function record(?TaskResultRecorder $recorder, string $oldPath, string $newPath, int $itemId = 0, array $lines = [], bool $isSynced = true): bool
    {
        return $recorder === null || $recorder->appendToGroupList(self::GROUP_KEY, self::LIST_KEY, ['old_path' => $oldPath, 'new_path' => $newPath] + ($itemId > 0 ? [self::ITEM_KEY => $itemId] : []) + ($lines !== [] ? [self::LINES_KEY => $lines] : []), $isSynced);
    }

    /** Takes one recorded move back, whatever was recorded after it, because it was not made. */
    public static function takeBack(?TaskResultRecorder $recorder, string $oldPath, string $newPath): void
    {
        $recorder?->removeFromGroupList(self::GROUP_KEY, self::LIST_KEY, ['old_path' => $oldPath, 'new_path' => $newPath], 'old_path');
    }

    /** Takes the move recorded last back, because it was not made. */
    public static function dropLast(?TaskResultRecorder $recorder): void
    {
        $recorder?->dropLastOfGroupList(self::GROUP_KEY, self::LIST_KEY);
    }

    /**
     * Takes the move recorded last back after the step that makes it threw, when nothing stands at
     * the new path, and says whether it did. A throw does not say whether the file moved, so a
     * file at its new name keeps its entry, because the undo has to find that rename, and an entry
     * for a case-only rename the filesystem answers from the old file stays too, which the undo
     * skips as a rename that never happened.
     */
    public static function dropLastUnlessMade(?TaskResultRecorder $recorder, string $newPath): bool
    {
        clearstatcache(true, WindowsLongPath::forPhp($newPath));
        if (file_exists(WindowsLongPath::forPhp($newPath))) {
            return false;
        }
        self::dropLast($recorder);

        return true;
    }

    /**
     * Records that the run renames a title folder, when the run has a job, before the folder moves,
     * as each file's move is recorded before the file moves. Undo looks for each file the run renamed
     * in the folder before the move in the folder's new name, gives the files their names back there,
     * and leaves the folder's name. A run that is stopped after the folder moved leaves the move here,
     * so Finish Stopped Renames has the library follow the folder, see
     * {@see \App\Tasks\Batch\Processors\StoppedRunLists}.
     */
    public static function recordFolder(?TaskResultRecorder $recorder, string $oldFolder, string $newFolder): void
    {
        $recorder?->appendToGroupList(self::GROUP_KEY, self::FOLDERS_KEY, ['old_path' => $oldFolder, 'new_path' => $newFolder], isSynced: true);
    }

    /** Takes a title folder's move that {@see recordFolder()} recorded back, because the folder did not move. */
    public static function takeBackFolder(?TaskResultRecorder $recorder, string $oldFolder, string $newFolder): void
    {
        $recorder?->removeFromGroupList(self::GROUP_KEY, self::FOLDERS_KEY, ['old_path' => $oldFolder, 'new_path' => $newFolder], 'old_path');
    }

    /**
     * The moves with each path under a title folder the run moved afterwards rewritten to where that
     * folder put it, so an undo finds every file where it is now and gives it its name back there.
     * A file the run renamed after the folder moved is written down in the folder's new name, which
     * no rewrite reaches.
     *
     * @param list<array{old_path: string, new_path: string, sidecar_of?: string, item_id?: int, plexmatch?: array<string, string>}> $moves
     * @param list<array{old_path: string, new_path: string}> $folders
     * @return list<array{old_path: string, new_path: string, sidecar_of?: string, item_id?: int, plexmatch?: array<string, string>}>
     */
    public static function followingFolders(array $moves, array $folders): array
    {
        foreach ($moves as $index => $move) {
            foreach ($folders as $folder) {
                foreach (['old_path', 'new_path', self::SIDECAR_OF_KEY] as $key) {
                    if (isset($move[$key]) && str_starts_with($move[$key], $folder['old_path'] . '/')) {
                        $move[$key] = $folder['new_path'] . substr($move[$key], strlen($folder['old_path']));
                    }
                }
            }
            $moves[$index] = $move;
        }

        return $moves;
    }

    /**
     * The title folder moves in a group's decoded values that the disk shows made, oldest first, which Undo
     * follows. A run writes a folder's move down before the folder moves, so a run killed in between leaves a
     * move that was not made in the list until Finish Stopped Renames takes it back, and an Undo launched
     * before then looks for the files in the folder they are in.
     *
     * @param array<string, mixed> $groupValues
     * @return list<array{old_path: string, new_path: string}>
     */
    public static function foldersMadeFromGroupValues(array $groupValues): array
    {
        return array_values(array_filter(self::foldersFromGroupValues($groupValues), static fn(array $folder): bool => self::folderMoveOnDisk($folder) === true));
    }

    /**
     * Whether the disk shows a title folder's move made: true when the folder above lists the new folder by
     * exactly its name and no longer the old one, false when it lists the old one and not the new one, so
     * the move was not made, and null when it lists both or neither. A name another letter case of a folder
     * answers for does not count, so a move that changed only the letter case is read too. Finish Stopped
     * Renames and Undo both read a folder's move through this.
     *
     * @param array{old_path: string, new_path: string} $folder
     */
    public static function folderMoveOnDisk(array $folder): ?bool
    {
        $isThere = self::isFolderListed($folder['new_path']);
        $hasLeft = !self::isFolderListed($folder['old_path']);

        return match (true) {
            $isThere && $hasLeft => true,
            !$isThere && !$hasLeft => false,
            default => null,
        };
    }

    /** Whether the folder above `$folder` lists a folder by exactly its name. */
    private static function isFolderListed(string $folder): bool
    {
        $entries = is_dir(WindowsLongPath::forPhp($folder)) ? @FolderListing::scan(WindowsLongPath::forPhp(dirname($folder))) : false;

        return $entries !== false && in_array(basename($folder), $entries, true);
    }

    /**
     * The title folder moves in a group's decoded values, oldest first.
     *
     * @param array<string, mixed> $groupValues
     * @return list<array{old_path: string, new_path: string}>
     */
    public static function foldersFromGroupValues(array $groupValues): array
    {
        $folders = [];
        foreach (is_array($groupValues[self::FOLDERS_KEY] ?? null) ? $groupValues[self::FOLDERS_KEY] : [] as $item) {
            $old = is_array($item) ? PathNormalizer::normalize(Cast::toString($item['old_path'] ?? '')) : '';
            $new = is_array($item) ? PathNormalizer::normalize(Cast::toString($item['new_path'] ?? '')) : '';
            if ($old !== '' && $new !== '') {
                $folders[] = ['old_path' => $old, 'new_path' => $new];
            }
        }

        return $folders;
    }

    /**
     * Records the folders a run made for a move, when the run has a job, so its undo removes each
     * one it leaves empty, and leaves every other folder.
     *
     * @param list<string> $folders the folders {@see \App\Core\Files\FileTransfer::createDirectory()} made, parents first
     */
    public static function recordMadeFolders(?TaskResultRecorder $recorder, array $folders): void
    {
        foreach ($folders as $folder) {
            $recorder?->appendToGroupList(self::GROUP_KEY, self::MADE_FOLDERS_KEY, ['path' => $folder]);
        }
    }

    /**
     * The folders a run made in a group's decoded values, or null when the run wrote none down, as a
     * run that made none or a run of a task that keeps no such list.
     *
     * @param array<string, mixed> $groupValues
     * @return list<string>|null
     */
    public static function madeFoldersFromGroupValues(array $groupValues): ?array
    {
        if (!is_array($groupValues[self::MADE_FOLDERS_KEY] ?? null)) {
            return null;
        }

        return array_values(array_filter(
            array_map(static fn(mixed $item): string => is_array($item) ? PathNormalizer::normalize(Cast::toString($item['path'] ?? '')) : '', $groupValues[self::MADE_FOLDERS_KEY]),
            static fn(string $folder): bool => $folder !== '',
        ));
    }

    /** Records whether the run asked connections to rescan, when the run has a job, so its Undo asks as it did. */
    public static function recordAskedConnections(?TaskResultRecorder $recorder, bool $asked): void
    {
        $recorder?->appendToGroupList(self::GROUP_KEY, self::ASKED_CONNECTIONS_KEY, ['asked' => $asked]);
    }

    /**
     * Whether the run asked connections to rescan, from a group's decoded values, or null when the
     * run wrote it down nowhere.
     *
     * @param array<string, mixed> $groupValues
     */
    public static function askedConnectionsFromGroupValues(array $groupValues): ?bool
    {
        $first = is_array($groupValues[self::ASKED_CONNECTIONS_KEY] ?? null) ? ($groupValues[self::ASKED_CONNECTIONS_KEY][0] ?? null) : null;

        return is_array($first) && is_bool($first['asked'] ?? null) ? $first['asked'] : null;
    }

    /** Records that the run moved a whole folder, when the run has a job, so its Undo moves it back whole. */
    public static function recordMovedFolder(?TaskResultRecorder $recorder, string $oldFolder, string $newFolder): void
    {
        $recorder?->appendToGroupList(self::GROUP_KEY, self::MOVED_FOLDERS_KEY, ['old_path' => $oldFolder, 'new_path' => $newFolder], isSynced: true);
    }

    /**
     * The folders a run moved whole in a group's decoded values, oldest first.
     *
     * @param array<string, mixed> $groupValues
     * @return list<array{old_path: string, new_path: string}>
     */
    public static function movedFoldersFromGroupValues(array $groupValues): array
    {
        return self::foldersFromGroupValues([self::FOLDERS_KEY => $groupValues[self::MOVED_FOLDERS_KEY] ?? null]);
    }

    /**
     * Records a sidecar move that follows the video at `$videoPath`, when the run has a job. A move written
     * before the video moves is on the disk with the synced write of the video's move after it, or is synced
     * itself where the video's move was written down earlier.
     */
    public static function recordSidecar(?TaskResultRecorder $recorder, string $oldPath, string $newPath, string $videoPath, bool $isSynced = false): bool
    {
        return $recorder === null || $recorder->appendToGroupList(self::GROUP_KEY, self::LIST_KEY, ['old_path' => $oldPath, 'new_path' => $newPath, self::SIDECAR_OF_KEY => $videoPath], $isSynced);
    }

    /**
     * Records the move of a file with the sidecars that follow it, before the file moves: each sidecar
     * first and the file's move last and synced, which takes them along, so a run stopped right after the
     * file moved leaves Undo knowing the sidecars too. Answers whether the list took them all, and takes
     * back what it wrote when it did not, because the caller then makes no move.
     *
     * @param list<SidecarMove> $sidecars
     * @param array<string, string> $lines What the app's `.plexmatch` said before of files this move gives other numbers.
     */
    public static function recordWithSidecars(?TaskResultRecorder $recorder, string $oldPath, string $newPath, array $sidecars, int $itemId = 0, array $lines = []): bool
    {
        $written = [];
        foreach ($sidecars as $sidecar) {
            if (!self::recordSidecar($recorder, $sidecar->oldPath, $sidecar->newPath, $newPath)) {
                self::settleSidecars($recorder, $written, [], $newPath);

                return false;
            }
            $written[] = $sidecar;
        }
        if (self::record($recorder, $oldPath, $newPath, $itemId, $lines)) {
            return true;
        }
        self::settleSidecars($recorder, $written, [], $newPath);

        return false;
    }

    /**
     * Takes each sidecar move of `$written`, which {@see recordWithSidecars()} or {@see recordSidecarsAhead()}
     * wrote down before it was made, out of the list again when it was not made: one that is not among
     * `$landed` and whose file is still at its old path or is not at its new one. Gives the moves of
     * `$landed` that `$written` does not hold, which the caller writes down as they were made.
     *
     * @param list<SidecarMove> $written
     * @param list<SidecarMove> $landed
     * @return list<SidecarMove>
     */
    public static function settleSidecars(?TaskResultRecorder $recorder, array $written, array $landed, string $videoPath): array
    {
        $pair = static fn(SidecarMove $move): string => PathNormalizer::normalize($move->oldPath) . "\0" . PathNormalizer::normalize($move->newPath);
        $made = array_fill_keys(array_map($pair, $landed), true);
        $known = array_fill_keys(array_map($pair, $written), true);
        clearstatcache();
        foreach ($written as $move) {
            if (!isset($made[$pair($move)]) && (file_exists(WindowsLongPath::forPhp($move->oldPath)) || !file_exists(WindowsLongPath::forPhp($move->newPath)))) {
                self::takeBackSidecar($recorder, $move->oldPath, $move->newPath, $videoPath);
            }
        }

        return array_values(array_filter($landed, static fn(SidecarMove $move): bool => !isset($known[$pair($move)])));
    }

    /**
     * Records the moves of sidecars that follow a video already at `$videoPath` before they are made, the
     * last of them synced, so a run stopped while they move leaves Undo knowing each one. Answers whether
     * the list took them all, and takes back what it wrote when it did not.
     *
     * @param list<SidecarMove> $sidecars
     */
    public static function recordSidecarsAhead(?TaskResultRecorder $recorder, array $sidecars, string $videoPath): bool
    {
        $written = [];
        $last = array_key_last($sidecars);
        foreach ($sidecars as $index => $sidecar) {
            if (!self::recordSidecar($recorder, $sidecar->oldPath, $sidecar->newPath, $videoPath, isSynced: $index === $last)) {
                self::settleSidecars($recorder, $written, [], $videoPath);

                return false;
            }
            $written[] = $sidecar;
        }

        return true;
    }

    /** Takes one recorded sidecar move back, because it was not made. */
    public static function takeBackSidecar(?TaskResultRecorder $recorder, string $oldPath, string $newPath, string $videoPath): void
    {
        $recorder?->removeFromGroupList(self::GROUP_KEY, self::LIST_KEY, ['old_path' => $oldPath, 'new_path' => $newPath, self::SIDECAR_OF_KEY => $videoPath], 'old_path');
    }

    /**
     * The video a rename task moved away from a name of this stem last, as the moves the rename
     * tasks wrote down show it: its path then, its path now after every later move of it, and its
     * library item, which is 0 when no move named one. Null when no written move left that name.
     *
     * `$path` names the folder and the stem, so `Show S01E02.mkv` asks about every video that was
     * called `Show S01E02` in that folder. `since` is when the run that moved it away began writing
     * its moves, as a Unix time, so every file of that name that was there when it left is older,
     * or null when the run's list does not say.
     *
     * @return array{old_path: string, now: string, item_id: int, since: ?int}|null
     */
    public static function videoThatLeft(?TaskResultRecorder $recorder, string $path): ?array
    {
        if ($recorder === null) {
            return null;
        }
        $folder = dirname($path);
        $stem = SidecarFiles::stem(basename($path));
        $left = array_values(array_filter(
            $recorder->groupListItemsStartingWith(self::GROUP_KEY, self::LIST_KEY, 'old_path', $folder . '/' . $stem . '.'),
            static function (array $row) use ($folder, $stem): bool {
                $oldPath = Cast::toString($row['item']['old_path'] ?? '');

                return !isset($row['item'][self::SIDECAR_OF_KEY]) && dirname($oldPath) === $folder
                    && SidecarFiles::isVideo(basename($oldPath)) && SidecarFiles::stem(basename($oldPath)) === $stem;
            },
        ));
        $last = $left[count($left) - 1] ?? null;
        if ($last === null) {
            return null;
        }
        $now = Cast::toString($last['item']['new_path'] ?? '');
        $at = [$last['job_id'], $last['index']];
        // A later rename of the same video carries on from where this one left it. Each step is a
        // move written after the one before, so the walk ends with the list, though a video went
        // back and forth.
        while (true) {
            $later = array_find(
                $recorder->groupListItemsStartingWith(self::GROUP_KEY, self::LIST_KEY, 'old_path', $now),
                static fn(array $row): bool => !isset($row['item'][self::SIDECAR_OF_KEY]) && Cast::toString($row['item']['old_path'] ?? '') === $now && [$row['job_id'], $row['index']] > $at,
            );
            $next = $later === null ? '' : Cast::toString($later['item']['new_path'] ?? '');
            if ($later === null || $next === '') {
                break;
            }
            $now = $next;
            $at = [$later['job_id'], $later['index']];
        }

        return ['old_path' => Cast::toString($last['item']['old_path'] ?? ''), 'now' => $now, 'item_id' => Cast::toInt($last['item'][self::ITEM_KEY] ?? 0), 'since' => $last['since'] ?? null];
    }

    /**
     * The sidecars that runs after job `$jobId` carried onto the videos it moved, by the video's path
     * after the move, each with the path it was carried from and the path it was carried to.
     *
     * A later run moves a sidecar the earlier one left at a video's old name to the video's new name,
     * and writes the move down as a sidecar of the video at its new name, though the video did not
     * move in that run, see {@see RenameToEpisodeOrder}. Such a move is the one whose sidecar left the
     * old name of a video this job moved, in its folder or its `Subs` folder, and followed the video to
     * the name this job gave it. The undo of this job takes them back with the video, so no sidecar
     * stays at a name another file comes back to.
     *
     * @param list<array{old_path: string, new_path: string, sidecar_of?: string, item_id?: int, plexmatch?: array<string, string>}> $moves This job's moves.
     * @return Result<array<string, list<array{old_path: string, new_path: string}>>>
     */
    public static function carriedOnto(TaskResultRepository $repository, int $jobId, array $moves): Result
    {
        $videos = [];
        foreach ($moves as $move) {
            if (!isset($move[self::SIDECAR_OF_KEY])) {
                $videos[$move['new_path']] = $move['old_path'];
            }
        }
        if ($videos === []) {
            return Result::successWithArray([], 'No video moved.', LogLevel::Debug);
        }
        $later = $repository->groupListItemsWithFieldAfter(self::GROUP_KEY, self::LIST_KEY, self::SIDECAR_OF_KEY, $jobId);
        if ($later->isFailure()) {
            return $later;
        }
        $carried = [];
        foreach ($later->getValue() as $row) {
            $video = PathNormalizer::normalize(Cast::toString($row['item'][self::SIDECAR_OF_KEY] ?? ''));
            $oldPath = PathNormalizer::normalize(Cast::toString($row['item']['old_path'] ?? ''));
            $newPath = PathNormalizer::normalize(Cast::toString($row['item']['new_path'] ?? ''));
            $videoBefore = $videos[$video] ?? null;
            if ($videoBefore === null || $oldPath === '' || $newPath === '') {
                continue;
            }
            $folder = dirname($oldPath);
            $inFolder = $folder === dirname($videoBefore) || (dirname($folder) === dirname($videoBefore) && strtolower(basename($folder)) === SidecarFiles::SUBS);
            if ($inFolder && SidecarFiles::sidecarNames(basename($videoBefore), [basename($oldPath)]) !== []) {
                $carried[$video][] = ['old_path' => $oldPath, 'new_path' => $newPath];
            }
        }

        return Result::successWithArray($carried, 'Sidecars later runs carried on read.', LogLevel::Debug);
    }

    /**
     * The sidecar moves job `$jobId` holds for the video it moved to `$videoPath`, oldest first, as
     * the run of the job's Undo reads them. A later run adds the moves of the sidecars a stopped run
     * of the job left at the video's old name to the job's list, see
     * {@see \App\Tasks\Batch\Processors\StoppedSidecarMoves}, and the run of an Undo does so itself
     * before it renames anything, which is after Undo read the list to launch it. None comes back
     * when the list cannot be read, which the recorder logs.
     *
     * @return list<array{old_path: string, new_path: string}>
     */
    public static function sidecarsOf(?TaskResultRecorder $recorder, int $jobId, string $videoPath): array
    {
        if ($recorder === null || $jobId < 1) {
            return [];
        }
        $sidecars = [];
        foreach ($recorder->groupListItemsStartingWith(self::GROUP_KEY, self::LIST_KEY, self::SIDECAR_OF_KEY, $videoPath) as $row) {
            $oldPath = Cast::toString($row['item']['old_path'] ?? '');
            $newPath = Cast::toString($row['item']['new_path'] ?? '');
            if ($row['job_id'] === $jobId && Cast::toString($row['item'][self::SIDECAR_OF_KEY] ?? '') === $videoPath && $oldPath !== '' && $newPath !== '') {
                $beside = self::besideVideo($oldPath, $newPath, $videoPath);
                $sidecars[$beside['new_path']] = $beside;
            }
        }

        return array_values($sidecars);
    }

    /**
     * The move of what is beside the video now at `$videoPath` that took a file from `$oldPath` to
     * `$newPath`: the file's own, or that of the folder beside the video the file is in, as a picture in a
     * `.trickplay` folder is. A run of some tasks writes down each file of such a folder, and the folder goes
     * back whole, because its own name is the only one that changed.
     *
     * @return array{old_path: string, new_path: string}
     */
    public static function besideVideo(string $oldPath, string $newPath, string $videoPath): array
    {
        $folder = dirname($videoPath);
        $old = $oldPath;
        $new = $newPath;
        while (str_starts_with($new, $folder . '/')) {
            $parent = dirname($new);
            if ($parent === $folder || (dirname($parent) === $folder && strtolower(basename($parent)) === SidecarFiles::SUBS)) {
                return ['old_path' => $old, 'new_path' => $new];
            }
            if (basename($old) !== basename($new)) {
                break;
            }
            $old = dirname($old);
            $new = $parent;
        }

        return ['old_path' => $oldPath, 'new_path' => $newPath];
    }

    /**
     * The sidecar of an Undo entry for a sidecar that moved from `$oldPath` to `$newPath` with a
     * video that was in `$videoFolder` before, which goes back to its old name. A sidecar that was in
     * the video's `Subs` folder names that folder, because the video may come back to another folder.
     *
     * @return array{path: string, new_name: string, subfolder?: string}
     */
    public static function undoSidecar(string $oldPath, string $newPath, string $videoFolder): array
    {
        $folder = dirname($oldPath);
        $inSubs = $folder !== $videoFolder && strtolower(basename($folder)) === SidecarFiles::SUBS;

        return ['path' => $newPath, 'new_name' => basename($oldPath)] + ($inSubs ? ['subfolder' => basename($folder)] : []);
    }

    /**
     * The moves in a group's decoded values, skipping any item without both paths. A
     * sidecar's move carries `sidecar_of`. Every path is in the form the library stores it in,
     * because an import on Windows wrote its paths down with backslashes, and the undo looks each
     * file up by its path.
     *
     * @param array<string, mixed> $groupValues
     * @return list<array{old_path: string, new_path: string, sidecar_of?: string, item_id?: int, plexmatch?: array<string, string>}>
     */
    public static function fromGroupValues(array $groupValues): array
    {
        $items = $groupValues[self::LIST_KEY] ?? [];
        if (!is_array($items)) {
            return [];
        }

        $moves = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $oldPath = PathNormalizer::normalize(Cast::toString($item['old_path'] ?? ''));
            $newPath = PathNormalizer::normalize(Cast::toString($item['new_path'] ?? ''));
            if ($oldPath === '' || $newPath === '') {
                continue;
            }
            $sidecarOf = PathNormalizer::normalize(Cast::toString($item[self::SIDECAR_OF_KEY] ?? ''));
            $itemId = Cast::toInt($item[self::ITEM_KEY] ?? 0);
            $lines = array_map(static fn(mixed $place): string => Cast::toString($place), Cast::toStringKeyedArray($item[self::LINES_KEY] ?? null));
            $moves[] = $sidecarOf === ''
                ? ['old_path' => $oldPath, 'new_path' => $newPath] + ($itemId > 0 ? [self::ITEM_KEY => $itemId] : []) + ($lines !== [] ? ['plexmatch' => $lines] : [])
                : ['old_path' => $oldPath, 'new_path' => $newPath, 'sidecar_of' => $sidecarOf];
        }

        return $moves;
    }
}

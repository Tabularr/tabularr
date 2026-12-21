<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\System\HeldFolderScans;
use App\Tasks\User\Rename\MediaManagerRenameLauncher;

/**
 * Tracks per-group completion for a single batch run and fires the completion callback,
 * such as a Servarr rescan, the moment every file in a group is done.
 *
 * Groups are keyed by type: single, title, season, directory, all, and the database-derived
 * library group. The title, season, directory and all totals are pre-computed from the file
 * paths in {@see buildGroupIndex()}. A single group is ephemeral, holds one file and is
 * created on the fly. A library group cannot be pre-computed, so it accumulates during the
 * run and is flushed at the end.
 *
 * It holds per-run mutable state, so it is created fresh per run through
 * {@see GroupCompletionTrackerFactory} and never shared across runs.
 */
class GroupCompletionTracker
{
    /** The single ALL-group always occupies ID 0. */
    private const int ALL_GROUP_ID = 0;

    // Path-to-synthetic-ID registries built once from the full file list.
    // Keys are path strings; values are dense integer IDs per group type.
    /** @var array<string, int> */
    private array $titlePathToGroupId = [];   // titlePath  => int
    /** @var array<string, int> */
    private array $seasonKeyToGroupId = [];   // "titlePath//seasonKey" => int
    /** @var array<string, int> */
    private array $directoryPathToGroupId = [];   // dirPath    => int

    // Per-type sequential counters so IDs are dense ints within each type.
    private int $nextSingleGroupId = 0;
    private int $nextSeasonGroupId = 0;
    private int $nextTitleGroupId = 0;
    private int $nextDirectoryGroupId = 0;

    // Completion accounting indexed as [type][groupId].
    /** @var array<string, array<int, int>> */
    private array $groupTotal = [];  // expected file count per group
    /** @var array<string, array<int, int>> */
    private array $groupDone = [];  // files finished so far per group
    /** @var array<string, array<int, bool>> */
    private array $groupNeedsRescan = [];  // whether any file in the group set needsUpdate
    /**
     * Each unfinished title group's folder, the one fact a completion callback reads, held by
     * itself rather than in an array for every group, which a run over a few hundred thousand
     * files pays for each of its season and folder groups.
     *
     * @var array<int, string>
     */
    private array $titlePathOf = [];
    /** @var array<int, list<string>> */
    private array $titleChangedFiles = [];  // title groupId => the changed files, at their paths after the change
    /** @var array<int, list<string>> */
    private array $titleReadFiles = [];  // title groupId => the files the media servers read again, outputs included

    // Library groups are DB-derived (libraryId), so totals cannot be pre-computed.
    // They are accumulated during processing and flushed once at end-of-run.
    /** @var array<int, bool> */
    private array $libraryGroupNeedsRescan = [];  // libraryId => bool

    /** @var array<string, string> Each file that moved while the run worked, by its new path, with the path the run listed. */
    private array $listedAs = [];

    /** @var array<int, array<string, true>> title groupId => the title folders its moved files are in now */
    private array $movedTo = [];

    /** Whether a run that hands its files a page at a time has handed the first, which counts the run's group. */
    private bool $pagesStarted = false;

    /** @var (\Closure(string): ?string)|null Where a folder the run moved is now, or null when the run moves no folder. */
    private ?\Closure $movedFolder = null;

    public function __construct(
        private readonly TitlePathResolver        $titlePathResolver,
        private readonly LibraryChangeBroadcaster $libraryChangeBroadcaster,
        private readonly RunOptions               $runOptions,
        private readonly MediaManagerRenameLauncher $renameLauncher,
        private readonly ResultHandler            $resultHandler,
        private readonly HeldFolderScans          $heldFolders,
    ) {}

    /**
     * Has a finished title asked about at the folder it is in now, which `$movedFolder` gives for
     * a folder an earlier item of the run moved, such as a title folder Shorten Long Paths for
     * Windows had Sonarr or Radarr rename. The media manager holds the title at that folder and
     * sends nothing for the one it left. The groups keep the paths the run listed, so the counts
     * still add up.
     *
     * @param \Closure(string): ?string $movedFolder
     */
    public function followMovedFolders(\Closure $movedFolder): void
    {
        $this->movedFolder = $movedFolder;
    }

    /**
     * Counts a file that moved from `$from` to `$to` while the run worked toward the groups the run
     * listed it in, so their totals still add up, and has its title asked about at its new folder.
     */
    public function follow(string $from, string $to): void
    {
        $this->listedAs[$to] = $this->listedAs[$from] ?? $from;
    }

    /**
     * Build the path-to-groupId registries and pre-allocate completion counters for every
     * group type whose totals derive from file paths alone: title, season, directory and
     * all. Called once after the full file list is known.
     *
     * A single group always holds one file, so it is created on the fly inside
     * stampGroupIds() rather than pre-allocated here.
     *
     * A library group requires a database identity hit and cannot be pre-computed. It
     * accumulates lazily in markGroupFileDone() and is flushed at the end of the run.
     *
     * @param string[] $files
     */
    public function buildGroupIndex(array $files): void
    {
        if ($files === []) {
            return;
        }

        // ALL: exactly one group covering every file in this run.
        $this->groupTotal['all'][self::ALL_GROUP_ID] = count($files);
        $this->groupDone['all'][self::ALL_GROUP_ID] = 0;

        foreach ($files as $file) {
            // --- TITLE ---
            $titlePath = $this->titlePathResolver->getTitlePath($file);
            if (!isset($this->titlePathToGroupId[$titlePath])) {
                $id = $this->nextTitleGroupId++;
                $this->titlePathToGroupId[$titlePath] = $id;
                $this->groupTotal['title'][$id] = 0;
                $this->groupDone['title'][$id] = 0;
                $this->titlePathOf[$id] = $titlePath;
            }
            $this->groupTotal['title'][$this->titlePathToGroupId[$titlePath]]++;

            // --- SEASON ---
            $season = $this->titlePathResolver->extractSeasonFolder($file);
            $seasonKey = $titlePath . '//' . ($season ?? '__noseason__');
            if (!isset($this->seasonKeyToGroupId[$seasonKey])) {
                $id = $this->nextSeasonGroupId++;
                $this->seasonKeyToGroupId[$seasonKey] = $id;
                $this->groupTotal['season'][$id] = 0;
                $this->groupDone['season'][$id] = 0;
            }
            $this->groupTotal['season'][$this->seasonKeyToGroupId[$seasonKey]]++;

            // --- DIRECTORY ---
            $dir = dirname($file);
            if (!isset($this->directoryPathToGroupId[$dir])) {
                $id = $this->nextDirectoryGroupId++;
                $this->directoryPathToGroupId[$dir] = $id;
                $this->groupTotal['directory'][$id] = 0;
                $this->groupDone['directory'][$id] = 0;
            }
            $this->groupTotal['directory'][$this->directoryPathToGroupId[$dir]]++;
        }
    }

    /**
     * Adds the files of the next page of a run that works a page of titles at a time, in place
     * of {@see buildGroupIndex()} over the whole run. A title takes its count from `$titleTotals`,
     * the files the run listed in it wherever they are in its order, so a title whose files come
     * apart in the run's order still completes once, after its last file. The season and folder
     * groups count the page's files, which nothing reads at their completion, and the run's group
     * counts `$runTotal`. The groups that ended are forgotten, so the index holds the titles in
     * work.
     *
     * @param list<string> $files
     * @param array<string, int> $titleTotals Each title folder's count of files in the run.
     */
    public function addPage(array $files, array $titleTotals, int $runTotal): void
    {
        if (!$this->pagesStarted) {
            $this->pagesStarted = true;
            $this->groupTotal['all'][self::ALL_GROUP_ID] = $runTotal;
            $this->groupDone['all'][self::ALL_GROUP_ID] = 0;
        }
        foreach ($this->titlePathToGroupId as $titlePath => $id) {
            if (!isset($this->groupTotal['title'][$id])) {
                unset($this->titlePathToGroupId[$titlePath]);
            }
        }
        foreach ($this->seasonKeyToGroupId as $seasonKey => $id) {
            if (!isset($this->groupTotal['season'][$id])) {
                unset($this->seasonKeyToGroupId[$seasonKey]);
            }
        }
        foreach ($this->directoryPathToGroupId as $directory => $id) {
            if (!isset($this->groupTotal['directory'][$id])) {
                unset($this->directoryPathToGroupId[$directory]);
            }
        }
        foreach ($files as $file) {
            $titlePath = $this->titlePathResolver->getTitlePath($file);
            if (!isset($this->titlePathToGroupId[$titlePath])) {
                $id = $this->nextTitleGroupId++;
                $this->titlePathToGroupId[$titlePath] = $id;
                $this->groupTotal['title'][$id] = $titleTotals[$titlePath] ?? 0;
                $this->groupDone['title'][$id] = 0;
                $this->titlePathOf[$id] = $titlePath;
            }
            $season = $this->titlePathResolver->extractSeasonFolder($file);
            $seasonKey = $titlePath . '//' . ($season ?? '__noseason__');
            if (!isset($this->seasonKeyToGroupId[$seasonKey])) {
                $id = $this->nextSeasonGroupId++;
                $this->seasonKeyToGroupId[$seasonKey] = $id;
                $this->groupTotal['season'][$id] = 0;
                $this->groupDone['season'][$id] = 0;
            }
            $this->groupTotal['season'][$this->seasonKeyToGroupId[$seasonKey]]++;
            $dir = dirname($file);
            if (!isset($this->directoryPathToGroupId[$dir])) {
                $id = $this->nextDirectoryGroupId++;
                $this->directoryPathToGroupId[$dir] = $id;
                $this->groupTotal['directory'][$id] = 0;
                $this->groupDone['directory'][$id] = 0;
            }
            $this->groupTotal['directory'][$this->directoryPathToGroupId[$dir]]++;
        }
    }

    /**
     * Stamp every group id onto a TaskRunFile right after it is created. A single group,
     * which always holds one file, is created here on the fly.
     */
    public function stampGroupIds(TaskRunFile $taskRunFile, string $filePath): void
    {
        // Single: unique per file, created on the fly, and complete the moment it is
        // marked done.
        $singleId = $this->nextSingleGroupId++;
        $taskRunFile->setSingleGroupId($singleId);
        $this->groupTotal['single'][$singleId] = 1;
        $this->groupDone['single'][$singleId] = 0;
        $filePath = $this->listedAs[$filePath] ?? $filePath;

        // TITLE
        $titlePath = $this->titlePathResolver->getTitlePath($filePath);
        $taskRunFile->setTitleGroupId($this->titlePathToGroupId[$titlePath] ?? null);

        // SEASON
        $season = $this->titlePathResolver->extractSeasonFolder($filePath);
        $seasonKey = $titlePath . '//' . ($season ?? '__noseason__');
        $taskRunFile->setSeasonGroupId($this->seasonKeyToGroupId[$seasonKey] ?? null);

        // DIRECTORY
        $taskRunFile->setDirectoryGroupId($this->directoryPathToGroupId[dirname($filePath)] ?? null);

        // ALL
        $taskRunFile->setAllGroupId(self::ALL_GROUP_ID);

        // Library: resolved lazily from database identity, and stamped inside
        // markGroupFileDone().
    }

    /**
     * Mark the item done in each group it belongs to. When a group's done count reaches its
     * total, onGroupComplete() fires immediately.
     *
     * Call it for a skipped or errored item with $needsRescan false, and for a fully
     * processed item once its final state, needsUpdate included, is established. The caller
     * supplies the item's final needsUpdate disposition.
     *
     * @param list<OutputFile> $outputs
     */
    public function markGroupFileDone(TaskRunFile $taskRunFile, bool $needsRescan, array $outputs): void
    {
        $titleGroupId = $taskRunFile->getTitleGroupId();
        if ($needsRescan && $titleGroupId !== null) {
            if (isset($this->listedAs[$taskRunFile->getRealPath()])) {
                $this->movedTo[$titleGroupId][$this->titlePathResolver->getTitlePath($taskRunFile->getEffectivePath())] = true;
            }
            // Written down once for each title, so a run stopped before it finishes the title has it asked about.
            if (!isset($this->titleChangedFiles[$titleGroupId])) {
                $this->libraryChangeBroadcaster->changingInPlace($taskRunFile->getEffectivePath());
            }
            // The rename takes the processed file, while the reads take what the task wrote.
            $this->titleChangedFiles[$titleGroupId][] = $taskRunFile->getEffectivePath();
            if ($outputs === [] || $taskRunFile->getReplacement() !== null) {
                $this->titleReadFiles[$titleGroupId][] = $taskRunFile->getEffectivePath();
            }
            foreach ($outputs as $output) {
                $this->titleReadFiles[$titleGroupId][] = $output->path;
            }
        }
        $this->processGroupDone('single', $taskRunFile->getSingleGroupId(), $needsRescan);
        $this->processGroupDone('title', $taskRunFile->getTitleGroupId(), $needsRescan);
        $this->processGroupDone('season', $taskRunFile->getSeasonGroupId(), $needsRescan);
        $this->processGroupDone('directory', $taskRunFile->getDirectoryGroupId(), $needsRescan);
        $this->processGroupDone('all', $taskRunFile->getAllGroupId(), $needsRescan);

        // Library: database-derived with no pre-computed total, so accumulate and flush at
        // the end of the run.
        $libraryId = $taskRunFile->getLibraryId();
        if ($libraryId !== null && $needsRescan) {
            $this->libraryGroupNeedsRescan[$libraryId] = true;
        }
    }

    /**
     * Fallback for when an exception prevented TaskRunFile creation. It derives the group ids
     * from the raw file path so the group totals stay accurate.
     */
    public function markGroupFileDoneByPath(string $filePath): void
    {
        $filePath = $this->listedAs[$filePath] ?? $filePath;
        $titlePath = $this->titlePathResolver->getTitlePath($filePath);
        $season = $this->titlePathResolver->extractSeasonFolder($filePath);

        $this->processGroupDone(
            'title',
            $this->titlePathToGroupId[$titlePath] ?? null,
            false,
        );
        $this->processGroupDone(
            'season',
            $this->seasonKeyToGroupId[$titlePath . '//' . ($season ?? '__noseason__')] ?? null,
            false,
        );
        $this->processGroupDone(
            'directory',
            $this->directoryPathToGroupId[dirname($filePath)] ?? null,
            false,
        );
        $this->processGroupDone('all', self::ALL_GROUP_ID, false);

        // Single: not pre-allocated, so there is nothing to mark done here.
        // Library: no TaskRunFile means no database identity, so the library group is
        // unaffected.
    }

    /**
     * Asks about each title whose files the run changed and whose group it did not finish, as a run that was
     * stopped between two seasons of a series leaves it, with the files it changed, as the title's completion
     * would have. A title the run changed nothing in is asked about nowhere. Called at the end of a run.
     */
    public function askAboutUnfinishedTitles(): void
    {
        foreach (array_keys($this->titleChangedFiles) as $groupId) {
            if (($this->groupNeedsRescan['title'][$groupId] ?? false) && isset($this->groupTotal['title'][$groupId])) {
                $this->onGroupComplete('title', $groupId);
            }
            unset($this->groupTotal['title'][$groupId], $this->groupDone['title'][$groupId], $this->groupNeedsRescan['title'][$groupId]);
            unset($this->titlePathOf[$groupId], $this->titleChangedFiles[$groupId], $this->titleReadFiles[$groupId], $this->movedTo[$groupId]);
        }
    }

    /**
     * Flush library-level group completions at the end of the run. Library totals are
     * database-derived and cannot be pre-computed, so their completions are batched and
     * emitted here rather than fired inline.
     */
    public function flushLibraryGroupCompletions(): void
    {
        foreach ($this->libraryGroupNeedsRescan as $libraryId => $needsRescan) {
            $this->onLibraryGroupComplete($libraryId, $needsRescan);
        }
        $this->libraryGroupNeedsRescan = [];
    }

    /**
     * Increment the done counter for one group type and id. It fires onGroupComplete() and
     * frees the tracking memory when the group is full.
     */
    private function processGroupDone(string $type, ?int $groupId, bool $needsRescan): void
    {
        if ($groupId === null) {
            return;
        }

        if ($needsRescan) {
            $this->groupNeedsRescan[$type][$groupId] = true;
        }

        $this->groupDone[$type][$groupId] = ($this->groupDone[$type][$groupId] ?? 0) + 1;

        $total = $this->groupTotal[$type][$groupId] ?? null;
        if ($total !== null && $this->groupDone[$type][$groupId] >= $total) {
            $this->onGroupComplete($type, $groupId);
            // Free per-group memory now that the group is finished.
            unset(
                $this->groupTotal[$type][$groupId],
                $this->groupDone[$type][$groupId],
                $this->groupNeedsRescan[$type][$groupId],
            );
            if ($type === 'title') {
                // After the callback above, because the rename it may queue works on the same folder.
                $this->heldFolders->titleFinished($this->titlePathOf[$groupId] ?? '');
                unset($this->titlePathOf[$groupId], $this->titleChangedFiles[$groupId], $this->titleReadFiles[$groupId], $this->movedTo[$groupId]);
            }
        }
    }

    /**
     * Called exactly once when every file in a group has been processed. Add callbacks for
     * further group types here.
     *
     * $this->groupNeedsRescan[$type][$groupId] and, for a title, $this->titlePathOf[$groupId] are
     * still set at this point. processGroupDone() unsets them immediately after this
     * returns.
     */
    protected function onGroupComplete(string $type, int $groupId): void
    {
        $needsRescan = $this->groupNeedsRescan[$type][$groupId] ?? false;

        if ($type === 'title' && $needsRescan) {
            $titlePath = $this->titlePathOf[$groupId] ?? null;
            if ($titlePath !== null && $this->movedFolder !== null) {
                $titlePath = ($this->movedFolder)($titlePath) ?? $titlePath;
            }
            $moved = array_map(strval(...), array_keys($this->movedTo[$groupId] ?? []));
            if ($titlePath !== null && $moved !== []) {
                foreach ($this->whereTheFilesAre($groupId, $titlePath, $moved) as $folder => [$changed, $read]) {
                    $this->askAboutTitle($folder, $changed, $read);
                }
            } elseif ($titlePath !== null) {
                $this->askAboutTitle($titlePath, $this->titleChangedFiles[$groupId] ?? [], $this->titleReadFiles[$groupId] ?? []);
            }
        }

        // The season, directory, single and all group types have no callback yet. Extend
        // here for season-level, directory-level, per-file or end-of-run post-processing.
    }

    /**
     * The changed files and the files to read again of a title some of whose files moved while the
     * run worked, by the title folder each is in now. A file changed before its whole title folder
     * was renamed is at the same place below the new folder.
     *
     * @param list<string> $moved The folders the moved files are in.
     * @return array<string, array{list<string>, list<string>}>
     */
    private function whereTheFilesAre(int $groupId, string $titlePath, array $moved): array
    {
        $renamedTo = count($moved) === 1 && !is_dir(WindowsLongPath::forPhp($titlePath)) ? $moved[0] : null;
        $places = [];
        foreach ([$this->titleChangedFiles[$groupId] ?? [], $this->titleReadFiles[$groupId] ?? []] as $which => $files) {
            foreach ($files as $file) {
                $file = $renamedTo !== null && str_starts_with($file, $titlePath . '/') ? $renamedTo . substr($file, strlen($titlePath)) : $file;
                $folder = $this->titlePathResolver->getTitlePath($file);
                $places[$folder] ??= [[], []];
                $places[$folder][$which][] = $file;
            }
        }
        unset($places['']);

        return $places;
    }

    /**
     * Asks the media manager and the media servers about a title the run changed, or queues its rename.
     *
     * @param list<string> $changedFiles
     * @param list<string> $readFiles
     */
    private function askAboutTitle(string $titlePath, array $changedFiles, array $readFiles): void
    {
        // Read from RunOptions rather than TaskRunOptions. Both keys are master
        // options, and only RunOptions carries the whole precedence chain: the
        // engine baseline, the `tasks.default_*` settings at tier 2, the task's own
        // defaults, the preset and the per-run checkbox. TaskRunOptions holds the
        // merged per-run map alone, so a read there sees a Run Task panel checkbox
        // but never the setting. A fabricated tier-3 default of `true` for a batch
        // task that declares neither key is an outbound push to Sonarr and Plex
        // nobody asked for. See docs/CONNECTIONS.md "Scan requests".
        //
        // A title queued for a rename is rescanned by the rename run, which waits for
        // the rescan, and its media servers are told after the new names exist, so
        // Plex never scans the old ones.
        $renameQueued = $this->queueRename($titlePath, $changedFiles);
        $this->libraryChangeBroadcaster->afterInPlaceChange(
            [$titlePath],
            $this->runOptions->isAskConnectionsToRescan() && !$renameQueued,
            $this->runOptions->isAskConnectionsToRescan() && !$renameQueued,
            $readFiles,
        );
    }

    /**
     * Queues the rename of a changed title when the run asked for it, and says whether it
     * did. The rename needs the rescan, because Sonarr and Radarr suggest names from it.
     * See docs/MEDIA_MANAGERS.md "Rescan and rename".
     *
     * @param list<string> $changedFiles
     */
    private function queueRename(string $titlePath, array $changedFiles): bool
    {
        if ($this->runOptions->isDryRun()
            || !$this->runOptions->isAskConnectionsToRescan()
            || !$this->runOptions->isRenameInMediaManager()) {
            return false;
        }

        return $this->renameLauncher
            ->launch($titlePath, $changedFiles)
            ->log($this->resultHandler, __METHOD__)
            ->isSuccess();
    }

    /**
     * Called once per library when the run ends and at least one file in that library was
     * processed. There is no callback yet; extend this method to add library-level
     * post-processing.
     */
    protected function onLibraryGroupComplete(int $libraryId, bool $needsRescan): void {}
}

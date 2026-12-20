<?php

declare(strict_types=1);

namespace App\Library\Models;

use App\Core\Utils\PathNormalizer;
use App\Library\ValueObjects\LeftFolder;
use App\Library\ValueObjects\LostRootReason;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\UnreachableDirectory;

class ScanStats
{
    /**
     * The most paths of files still being written that one scan keeps. A copy writes a few files
     * at a time, and the scan after the write reads each of their folders whole, so these name
     * every folder such a scan needs.
     */
    public const int STILL_WRITTEN_PATHS = 500;

    private int $totalScanned = 0;
    private int $fastPathHits = 0;
    private int $slowPathChecks = 0;
    private int $renamed = 0;
    private int $moved = 0;
    private int $newFiles = 0;
    private int $relinked = 0;
    /** Files that changed at their own path, each soft-deleted as changed and given a new row. */
    private int $changed = 0;
    private int $missing = 0;
    /**
     * Files the walk found and the pipeline refused, because no configured library owns their
     * path. See {@see \App\Library\Scanner\ScannedFilePipeline}.
     *
     * It is counted apart from every other bucket, because it is the one disposition meaning
     * the scan did nothing while there was something to do. Without it, a run that indexed
     * none of 942 walked files is arithmetically identical to a run of an already-current
     * library.
     */
    private int $unownedFiles = 0;
    /**
     * Files the walk enumerated and the classifier could not stat, so they never reached the
     * pipeline.
     *
     * It is another way to finish arithmetically identical to a healthy run while dropping
     * work. Nothing errors, the count of scanned files comes out lower than the count of files
     * on disk, and only a per-file warning in the log says otherwise. On a fresh Windows
     * install 37 of 942 files landed here.
     */
    private int $unreadableFiles = 0;
    /**
     * The subset of the above that are share paths of Windows' MAX_PATH or more.
     *
     * It is counted apart because it has a fix the user can act on, shorter names, and because
     * the app is certain of it: the path's own length against a platform constant rather than a
     * guess at why an open failed.
     */
    private int $pathTooLongFiles = 0;
    /**
     * The files new or changed on disk that were still being written, which the scan left as
     * they were, with the row a changed one had, for the scan after the write to read.
     */
    private int $stillWritten = 0;
    /**
     * The paths of those files, at most {@see STILL_WRITTEN_PATHS} of them, for the scan of their
     * folders once they stop changing.
     *
     * @var list<string>
     */
    private array $stillWrittenPaths = [];

    /** @var array<int, array<string, string>> Folders left to a running run, by the run. */
    private array $leftFolders = [];
    /**
     * Configured roots the pre-flight dropped because they are not on disk, such as an
     * offline mount or a path only another machine has.
     *
     * It holds the paths rather than a count, because the first useful thing to say about them
     * is which, and each carries why, worked out at the moment it was refused.
     *
     * Their indexed rows are left alone rather than reconciled as missing. See
     * {@see \App\Library\Scanner\ScanScopeResolver}. That is what makes an offline
     * mount safe, and it is also what leaves no trace: the run walks what is left, succeeds,
     * and reports numbers that look like a healthy scan of a smaller library. This field is
     * what lets the closing sentence say otherwise.
     *
     * @var list<UnreachableDirectory>
     */
    private array $skippedRoots = [];

    /**
     * The seconds the walk waited for each library path to answer, when a share stopped
     * answering while the walk was inside it. The walk waits in a kernel call and says nothing
     * then, so the closing sentence says how long it waited.
     *
     * @var array<string, float>
     */
    private array $walkWaits = [];

    /**
     * The seconds the scan waited for each library path to answer before it walked any, when a
     * share was silent as the scan began and answered within the limit.
     *
     * @var array<string, float>
     */
    private array $startWaits = [];
    /**
     * Scope directories that were gone from disk and were reconciled as deletions rather than
     * dropped, the other half of {@see $skippedRoots}.
     *
     * A scan of a folder that no longer exists walks nothing, so it finishes with `Scanned=0`
     * and every counter at zero, which is arithmetically identical to a scan that found
     * nothing to do, having just marked every file that folder held as missing. It is the one
     * case where a run's most consequential act leaves no trace in its own numbers.
     *
     * @var list<string>
     */
    private array $vanishedRoots = [];

    /** @var array<string, true> the folders of the indexed files the run found gone, by folder */
    private array $foldersFoundMissing = [];
    /**
     * Directories inside the walked scope that could not be opened, so their contents were
     * never seen.
     *
     * It is the counterpart of {@see $skippedRoots} one level down, and leaves no trace in the
     * same way. The pre-flight refuses a configured root that is offline, where a directory
     * the service account may not read is met mid-walk, stepped over by
     * {@see \App\Library\Scanner\FileSearch}, and costs the run nothing it counts. The scan then
     * reports a tidy figure over a library it only partly saw.
     *
     * It holds paths rather than a count, for {@see $skippedRoots}' reason: the first useful
     * thing to say about a folder nobody could read is which.
     *
     * @var list<string>
     */
    private array $unreadableDirectories = [];
    /**
     * The roots the walk visited this run.
     *
     * It is not the configured scope, and the difference decides what a consumer sees. A
     * run-all scan launched from `bin/library-scan.php` arrives with no explicit directories,
     * because {@see \App\Library\Scanner\ScanScopeResolver} leaves the scope empty and
     * {@see \App\Library\Scanner\FileSearch} expands the configured libraries inside the walk. A
     * consumer reading the scope instead of this sees nothing walked on the runs that walked
     * everything, which is how the unreadable-path record stays empty on that entry point
     * while the same scan prints the warning.
     *
     * @var list<string>
     */
    private array $walkedRoots = [];
    /**
     * Files whose media info could not be read this run.
     *
     * It is another way for a scan to be arithmetically perfect and still lose something. The
     * file is walked, indexed, given identity, and left with no format, duration, streams or
     * language, which are the columns the library is for. Without this field it reaches the
     * log as one error per file and nothing else, and 11 of them went unremarked across two
     * scans on the test root, because the closing sentence counted only the walk.
     */
    /**
     * Files this run would have marked missing and did not, because doing so would take more
     * of the library than one unattended pass may. See
     * {@see \App\Library\Cleanup\BulkDeletionAssessment}. Zero is the normal value and
     * means the question never arose rather than that it was answered.
     */
    private int $refusedMissing = 0;

    /** Live rows in the library when {@see $refusedMissing} was measured, its denominator. */
    private int $refusedMissingLiveTotal = 0;

    /** Files earlier automatic scans marked missing that {@see $refusedMissing} was judged with. */
    private int $refusedMissingEarlier = 0;

    /**
     * Titles this run's moves left holding nothing, meaning every file row on them is
     * soft-deleted as moved or renamed and none is live.
     *
     * Identity is durable, so a scan never removes them and never should: the user asked for
     * the files to be somewhere else, not for the name to go. What the counters cannot say is
     * that they are there, because a run that consolidates ten folders into one reports ten
     * moves and nothing else, and the ten names it left behind are only visible to someone who
     * goes looking at the library page. Zero is the normal value.
     */
    private int $titlesEmptiedByMoves = 0;

    /**
     * Titles that hold no file row at all because this run's relinks placed each of their files
     * in another title, as a side file of a film joins the film's title. They are not among the
     * titles above, which still hold the rows a move closed, and Remove Empty Titles takes both.
     * Zero is the normal value.
     */
    private int $titlesLeftWithoutFiles = 0;

    /**
     * Directory spellings a case-folding mount showed twice, mapped to the one that was
     * indexed. See {@see recordCollidedDirectories()}.
     *
     * @var array<string, string>
     */
    private array $collidedDirectories = [];

    /**
     * Directories macOS refused under its privacy controls. See
     * {@see recordPrivacyRefusedDirectories()}.
     *
     * @var list<string>
     */
    private array $privacyRefusedDirectories = [];

    /**
     * Directories whose path passes what Linux opens. See {@see recordPathTooLongDirectories()}.
     *
     * @var list<string>
     */
    private array $pathTooLongDirectories = [];

    /**
     * Walked roots that stopped holding files before the scan confirmed what vanished. See
     * {@see recordRootsLostDuringScan()}.
     *
     * @var list<string>
     */
    private array $rootsLostDuringScan = [];

    /**
     * Why each lost root's rows were kept, where something more than its silence says so.
     *
     * @var array<string, LostRootReason>
     */
    private array $lostRootReasons = [];

    /** Indexed files kept because their root went away during the scan. */
    private int $keptWithLostRoots = 0;

    private int $mediaInfoFailures = 0;

    /** Indexed files that were gone when the media info pass reached them. */
    private int $mediaInfoGone = 0;

    /** How many of those files this run walked the folders of again after they were counted. */
    private int $mediaInfoGoneRewalked = 0;

    /**
     * Album titles a media manager pass found no artist for, with no probe answer, keyed by
     * the media manager's short label. A later pass of the same run that synced one removes it.
     *
     * @var array<string, array<int, true>>
     */
    private array $unplacedAlbumTitleIds = [];

    /** The folders the watcher had queued that this run scanned in its own process. */
    private int $absorbedWatchFolders = 0;

    /**
     * Whether this run enriched without walking the filesystem, as every force-populate run
     * does. Its file counters stay zero and only {@see $enrichmentOutcomes} says what it did.
     */
    private bool $enrichmentOnly = false;

    /**
     * Whether this run rechecked every source but MediaInfo, as Deep Scan & Update does, so its
     * closing sentence says what each source checked and corrected.
     */
    private bool $recheck = false;

    /**
     * Whether a source of this run changed a title, a season, an episode, or a file row, which the
     * scan announces to open pages and {@see changedAnything()} reads.
     */
    private bool $rowsChanged = false;

    private ?int $nfoRead = null;

    /** The enabled connections that run could not ask for want of an API key, in words, or empty. */
    private string $missingApiKeys = '';

    /** @var array<string, EnrichmentOutcome> keyed by the phase's value */
    private array $enrichmentOutcomes = [];

    /** @var list<ScanPhase> the phases left out because their apps serve none of the scanned folders */
    private array $phasesLeftOut = [];

    public function incrementTotalScanned(): void
    {
        $this->totalScanned++;
    }

    public function incrementFastPathHits(): void
    {
        $this->fastPathHits++;
    }

    public function incrementSlowPathChecks(): void
    {
        $this->slowPathChecks++;
    }

    public function incrementRenamed(): void
    {
        $this->renamed++;
    }

    public function incrementMoved(): void
    {
        $this->moved++;
    }

    public function incrementNewFiles(): void
    {
        $this->newFiles++;
    }

    public function incrementRelinked(): void
    {
        $this->relinked++;
    }

    public function incrementChanged(): void
    {
        $this->changed++;
    }

    public function incrementUnownedFiles(): void
    {
        $this->unownedFiles++;
    }

    /** Notes a folder the scan left, because a running run takes files from it or puts files into it. */
    public function noteLeftFolder(LeftFolder $folder): void
    {
        $this->leftFolders[$folder->jobId][$folder->folder] = $folder->task;
    }

    /** @return array<int, array<string, string>> The folders the scan left by the run that holds them, with its task's name. */
    public function getLeftFolders(): array
    {
        return $this->leftFolders;
    }

    public function incrementStillWritten(string $path): void
    {
        $this->stillWritten++;
        if (count($this->stillWrittenPaths) < self::STILL_WRITTEN_PATHS) {
            $this->stillWrittenPaths[] = $path;
        }
    }

    public function getStillWritten(): int
    {
        return $this->stillWritten;
    }

    /** @return list<string> */
    public function getStillWrittenPaths(): array
    {
        return $this->stillWrittenPaths;
    }

    public function incrementUnreadableFiles(bool $pathTooLong = false): void
    {
        $this->unreadableFiles++;
        if ($pathTooLong) {
            $this->pathTooLongFiles++;
        }
    }

    /** @param list<UnreachableDirectory> $roots */
    public function recordSkippedRoots(array $roots): void
    {
        $this->skippedRoots = $roots;
    }

    /** @return list<UnreachableDirectory> */
    public function getSkippedRoots(): array
    {
        return $this->skippedRoots;
    }

    /** Records a missing-file reconcile that stopped rather than write. */
    public function recordRefusedMissing(int $paths, int $liveTotal, int $earlier = 0): void
    {
        $this->refusedMissing = $paths;
        $this->refusedMissingLiveTotal = $liveTotal;
        $this->refusedMissingEarlier = $earlier;
    }

    /** Sets rather than adds, because the count is measured once for the whole run. */
    public function recordTitlesEmptiedByMoves(int $titles): void
    {
        $this->titlesEmptiedByMoves = $titles;
    }

    public function getTitlesEmptiedByMoves(): int
    {
        return $this->titlesEmptiedByMoves;
    }

    /** Sets rather than adds, because the count is measured once for the whole run. */
    public function recordTitlesLeftWithoutFiles(int $titles): void
    {
        $this->titlesLeftWithoutFiles = $titles;
    }

    public function getTitlesLeftWithoutFiles(): int
    {
        return $this->titlesLeftWithoutFiles;
    }

    public function getRefusedMissing(): int
    {
        return $this->refusedMissing;
    }

    public function getRefusedMissingLiveTotal(): int
    {
        return $this->refusedMissingLiveTotal;
    }

    public function getRefusedMissingEarlier(): int
    {
        return $this->refusedMissingEarlier;
    }

    /**
     * Sets rather than adds, because the pipeline accumulates the whole run's set across
     * slices and hands it over once, so a second call would describe the same run twice.
     *
     * @param list<string> $directories
     */
    public function recordUnreadableDirectories(array $directories): void
    {
        $this->unreadableDirectories = $directories;
    }

    /** @return list<string> */
    public function getUnreadableDirectories(): array
    {
        return $this->unreadableDirectories;
    }

    /**
     * Directory spellings the walk read as one it had already seen, mapped to the spelling it
     * did index, from {@see \App\Library\Scanner\FileSearch::getCollidedDirectories()}.
     *
     * They are inside {@see $unreadableDirectories} as well, because the scope was not fully
     * seen either way and the same completed-with-warning applies. They are kept separately so
     * the closing sentence can give the real reason, which is a name rather than a permission.
     *
     * @param array<string, string> $directories
     */
    public function recordCollidedDirectories(array $directories): void
    {
        $this->collidedDirectories = $directories;
    }

    /** @return array<string, string> */
    public function getCollidedDirectories(): array
    {
        return $this->collidedDirectories;
    }

    /**
     * Unreadable directories macOS refused because the person has not allowed the app there
     * under Privacy & Security. They are inside {@see $unreadableDirectories} as well, and are
     * kept apart so the closing sentence names the switch rather than the mode bits.
     *
     * @param list<string> $directories
     */
    public function recordPrivacyRefusedDirectories(array $directories): void
    {
        $this->privacyRefusedDirectories = $directories;
    }

    /** @return list<string> */
    public function getPrivacyRefusedDirectories(): array
    {
        return $this->privacyRefusedDirectories;
    }

    /**
     * Unreadable directories whose path is longer than Linux opens. They are inside
     * {@see $unreadableDirectories} as well, and are kept apart so the closing sentence names the
     * length rather than the mode bits.
     *
     * @param list<string> $directories
     */
    public function recordPathTooLongDirectories(array $directories): void
    {
        $this->pathTooLongDirectories = $directories;
    }

    /** @return list<string> */
    public function getPathTooLongDirectories(): array
    {
        return $this->pathTooLongDirectories;
    }

    /**
     * Walked roots that were gone, empty or silent when the scan came to mark files missing,
     * and how many indexed files beneath them it kept. A share that drops mid-walk ends its
     * listing early with no error PHP reports, so the files after the cut look deleted.
     *
     * @param list<string> $roots
     * @param array<string, LostRootReason> $reasons Why each root's rows were kept. A root with
     *        none stopped answering or emptied.
     */
    public function recordRootsLostDuringScan(array $roots, int $keptFiles, array $reasons = []): void
    {
        $this->rootsLostDuringScan = $roots;
        $this->keptWithLostRoots = $keptFiles;
        $this->lostRootReasons = $reasons;
    }

    /**
     * Moves files the walk found and could not stat on a lost share from the unreadable count
     * to the kept count, and adds any share not yet among the lost roots. A share keeps the
     * reason it already has.
     *
     * @param list<string> $roots
     * @param array<string, LostRootReason> $reasons
     */
    public function keepUnreadOnLostRoots(array $roots, array $reasons, int $files): void
    {
        $files = min($files, $this->unreadableFiles);
        $this->unreadableFiles -= $files;
        $this->keptWithLostRoots += $files;
        foreach ($roots as $root) {
            if (!in_array($root, $this->rootsLostDuringScan, true)) {
                $this->rootsLostDuringScan[] = $root;
            }
        }
        $this->lostRootReasons += $reasons;
    }

    /** @return array<string, LostRootReason> */
    public function getLostRootReasons(): array
    {
        return $this->lostRootReasons;
    }

    /** @return list<string> */
    public function getRootsLostDuringScan(): array
    {
        return $this->rootsLostDuringScan;
    }

    public function getKeptWithLostRoots(): int
    {
        return $this->keptWithLostRoots;
    }

    /** @param list<string> $roots */
    public function recordWalkedRoots(array $roots): void
    {
        $this->walkedRoots = $roots;
    }

    /**
     * The seconds the walk waited for each library path to answer, as
     * {@see \App\Library\Scanner\FileSearch::takeWaits()} counts them.
     *
     * @param array<string, float> $waits
     */
    public function recordWalkWaits(array $waits): void
    {
        $this->walkWaits = $waits;
    }

    /** @return array<string, float> */
    public function getWalkWaits(): array
    {
        return $this->walkWaits;
    }

    /**
     * The seconds the scan waited for each library path to answer as it began, as
     * {@see \App\Library\Scanner\LibraryRootWait::awaitRoots()} counts them.
     *
     * @param array<string, float> $waits
     */
    public function recordStartWaits(array $waits): void
    {
        $this->startWaits = $waits;
    }

    /** @return array<string, float> */
    public function getStartWaits(): array
    {
        return $this->startWaits;
    }

    /** @return list<string> */
    public function getWalkedRoots(): array
    {
        return $this->walkedRoots;
    }

    /**
     * The roots the walk reached the end of: those it walked, less a root lost partway, gone
     * from disk, or skipped as unreachable. A first scan is finished on each library path at or
     * under one of them.
     *
     * @return list<string>
     */
    public function getFinishedWalkRoots(): array
    {
        return array_values(array_diff(
            $this->walkedRoots,
            $this->rootsLostDuringScan,
            $this->vanishedRoots,
            array_map(static fn(UnreachableDirectory $root): string => $root->path, $this->skippedRoots),
        ));
    }

    /**
     * The roots the walk finished, and those it could not open at its start or found gone from
     * disk. A path whose first scan started and has not finished holds back its library's first
     * media server fill until a walk finishes it, unless it lies at or under one of these, because
     * a folder that stays unreachable would otherwise hold that fill back for as long as it stays
     * so. A root lost partway through the walk is not one of them, because the next scan walks it,
     * and one that stays unreachable is a root that scan could not open.
     *
     * @return list<string>
     */
    public function getRootsThatReleaseTheFill(): array
    {
        return array_values(array_unique([
            ...$this->getFinishedWalkRoots(),
            ...array_map(static fn(UnreachableDirectory $root): string => $root->path, $this->skippedRoots),
            ...$this->vanishedRoots,
        ]));
    }

    /** @param list<string> $roots */
    public function recordVanishedRoots(array $roots): void
    {
        $this->vanishedRoots = $roots;
    }

    /** @return list<string> */
    public function getVanishedRoots(): array
    {
        return $this->vanishedRoots;
    }

    /**
     * Adds the folders of indexed files the run found gone.
     *
     * @param list<string> $folders
     */
    public function noteFoldersFoundMissing(array $folders): void
    {
        foreach ($folders as $folder) {
            $this->foldersFoundMissing[$folder] = true;
        }
    }

    /**
     * The scanned folders that are no longer on disk and held files the database indexed, which
     * the run found gone. A folder that held none, as the old folder of a title the library
     * already followed to its new folder, is left out, because the closing sentence says that the
     * files indexed under each folder it names were marked missing.
     *
     * @return list<string>
     */
    public function getVanishedRootsThatHeldFiles(): array
    {
        $folders = array_map('strval', array_keys($this->foldersFoundMissing));

        return array_values(array_filter(
            $this->vanishedRoots,
            static fn(string $root): bool => array_any($folders, static fn(string $folder): bool => PathNormalizer::isAncestorOrEqualOnDisk($root, $folder)),
        ));
    }

    /**
     * Adds rather than sets, because a scan can run several media-info passes, the parallel
     * lane, the sequential fallback and the force phase, and the sentence is about the whole
     * run.
     */
    public function addMediaInfoFailures(int $count): void
    {
        if ($count > 0) {
            $this->mediaInfoFailures += $count;
        }
    }

    public function getMediaInfoFailures(): int
    {
        return $this->mediaInfoFailures;
    }

    /** Adds files the media info pass found gone, replaced or removed after the walk indexed them. */
    public function addMediaInfoGone(int $count): void
    {
        if ($count > 0) {
            $this->mediaInfoGone += $count;
        }
    }

    /**
     * Moves files the walk listed and could not stat, whose folder then listed without them, from
     * the unreadable count to the gone count. They too were gone before their media info was read.
     * The `$unindexed` ones no row holds leave the files total, because they are not files now.
     */
    public function countUnreadableAsGone(int $files, int $unindexed = 0): void
    {
        $files = min($files, $this->unreadableFiles);
        if ($files > 0) {
            $this->unreadableFiles -= $files;
            $this->mediaInfoGone += $files;
            $this->totalScanned = max(0, $this->totalScanned - min($unindexed, $files));
        }
    }

    public function getMediaInfoGone(): int
    {
        return $this->mediaInfoGone;
    }

    /**
     * Records that this run walked again the folders of every file counted gone so far. A file
     * counted gone after that walk is not covered by it.
     */
    public function recordMediaInfoGoneRewalked(): void
    {
        $this->mediaInfoGoneRewalked = $this->mediaInfoGone;
    }

    /** Whether this run walked again the folders of every file it counted gone. */
    public function wereMediaInfoGoneRewalked(): bool
    {
        return $this->mediaInfoGone > 0 && $this->mediaInfoGoneRewalked >= $this->mediaInfoGone;
    }

    /**
     * Notes one media manager pass's unplaced albums and the titles it synced.
     *
     * @param list<int> $unplacedTitleIds
     * @param list<int> $syncedTitleIds
     */
    public function noteUnplacedAlbums(string $mediaManager, array $unplacedTitleIds, array $syncedTitleIds): void
    {
        foreach ($syncedTitleIds as $titleId) {
            unset($this->unplacedAlbumTitleIds[$mediaManager][$titleId]);
        }
        foreach ($unplacedTitleIds as $titleId) {
            $this->unplacedAlbumTitleIds[$mediaManager][$titleId] = true;
        }
        if (($this->unplacedAlbumTitleIds[$mediaManager] ?? null) === []) {
            unset($this->unplacedAlbumTitleIds[$mediaManager]);
        }
    }

    /** @return array<string, int> Unplaced album count by media manager label. */
    public function getUnplacedAlbumCounts(): array
    {
        return array_map(count(...), $this->unplacedAlbumTitleIds);
    }

    public function addAbsorbedWatchFolders(int $count): void
    {
        if ($count > 0) {
            $this->absorbedWatchFolders += $count;
        }
    }

    public function getAbsorbedWatchFolders(): int
    {
        return $this->absorbedWatchFolders;
    }

    /** Records how many NFO files this run read. */
    public function recordNfoRead(int $files): void
    {
        $this->nfoRead = $files;
    }

    /** The NFO files this run read, or null for a run with no pass for them. */
    public function getNfoRead(): ?int
    {
        return $this->nfoRead;
    }

    /** Records that a source of this run changed a row, which the scan announces. */
    public function recordRowsChanged(): void
    {
        $this->rowsChanged = true;
    }

    /**
     * Whether this run changed anything Tabularr holds: a file it found new, renamed, moved,
     * relinked, changed, or missing, an NFO file it read, MediaInfo it read, a title a source
     * changed or corrected, or a row a source changed. A run that answers false, such as a Scan &
     * Update of a library where nothing changed, leaves every column of the library as it was, so
     * the media table's hints of which columns hold a value need no new read.
     */
    public function changedAnything(): bool
    {
        if ($this->rowsChanged || ($this->nfoRead ?? 0) > 0
            || $this->newFiles + $this->renamed + $this->moved + $this->relinked + $this->changed + $this->missing > 0) {
            return true;
        }
        foreach ($this->enrichmentOutcomes as $outcome) {
            if (($outcome->changed ?? 0) > 0 || ($outcome->phase === ScanPhase::mediaInfo() && $outcome->refreshed > 0)) {
                return true;
            }
        }

        return false;
    }

    /** Records that this run rechecks every source but MediaInfo. */
    public function recordRecheck(): void
    {
        $this->recheck = true;
    }

    public function isRecheck(): bool
    {
        return $this->recheck;
    }

    /** Records that this run enriched without walking the filesystem, and whom it could not ask. */
    public function recordEnrichmentOnly(string $missingApiKeys = ''): void
    {
        $this->enrichmentOnly = true;
        $this->missingApiKeys = $missingApiKeys;
    }

    public function getMissingApiKeys(): string
    {
        return $this->missingApiKeys;
    }

    public function isEnrichmentOnly(): bool
    {
        return $this->enrichmentOnly;
    }

    /**
     * Adds one pass of an enrichment phase. A phase that ran and touched nothing is still
     * recorded, so the closing sentence can name it.
     */
    public function addEnrichmentOutcome(EnrichmentOutcome $outcome): void
    {
        $key = $outcome->phase->value;
        $this->enrichmentOutcomes[$key] = isset($this->enrichmentOutcomes[$key])
            ? $this->enrichmentOutcomes[$key]->plus($outcome)
            : $outcome;
    }

    /** Records a phase this scan left out because its app serves none of the scanned folders. */
    public function addPhaseLeftOut(ScanPhase $phase): void
    {
        $this->phasesLeftOut[] = $phase;
    }

    /** @return list<ScanPhase> in scan phase order */
    public function getPhasesLeftOut(): array
    {
        return array_values(array_filter(
            ScanPhase::ordered(),
            fn(ScanPhase $phase): bool => in_array($phase, $this->phasesLeftOut, true),
        ));
    }

    /** @return list<EnrichmentOutcome> in scan phase order */
    public function getEnrichmentOutcomes(): array
    {
        $ordered = [];
        foreach (ScanPhase::ordered() as $phase) {
            if (isset($this->enrichmentOutcomes[$phase->value])) {
                $ordered[] = $this->enrichmentOutcomes[$phase->value];
            }
        }

        return $ordered;
    }

    public function addMissing(int $count): void
    {
        $this->missing += $count;
    }

    /**
     * Adds what a walk of folders taken in during this scan changed: the file dispositions,
     * the files it could not stat and the files gone before it could.
     *
     * The walk counters stay as they are, because the folders were walked once already. The
     * files total counts files rather than events: it gains a file at a path no row held and
     * loses a row the walk marked missing, and a renamed, moved or relinked file was counted at
     * its old path. A row this scan added and the walk then marked missing counts as new and as
     * missing, because the summary counts every row the scan wrote and ended, while the total
     * counts only the file that replaced it. `$unreadableCounted` files were counted unreadable
     * already.
     */
    public function addChangesFrom(self $delta, int $unreadableCounted = 0): void
    {
        $this->totalScanned = max(0, $this->totalScanned + $delta->newFiles - $delta->missing);
        $this->renamed += $delta->renamed;
        $this->moved += $delta->moved;
        $this->newFiles += $delta->newFiles;
        $this->relinked += $delta->relinked;
        $this->changed += $delta->changed;
        $this->missing += $delta->missing;
        $this->unownedFiles += $delta->unownedFiles;
        $this->unreadableFiles += max(0, $delta->unreadableFiles - $unreadableCounted);
        $this->mediaInfoGone += $delta->mediaInfoGone;
        $this->stillWritten += $delta->stillWritten;
        $this->stillWrittenPaths = array_slice([...$this->stillWrittenPaths, ...$delta->stillWrittenPaths], 0, self::STILL_WRITTEN_PATHS);
        $this->pathTooLongFiles += $delta->pathTooLongFiles;
        $this->titlesEmptiedByMoves += $delta->titlesEmptiedByMoves;
        $this->titlesLeftWithoutFiles += $delta->titlesLeftWithoutFiles;
        // A walk taken in can be refused when the scan's own was not.
        if ($this->refusedMissing === 0) {
            $this->recordRefusedMissing($delta->refusedMissing, $delta->refusedMissingLiveTotal, $delta->refusedMissingEarlier);
        }
    }

    public function getTotalScanned(): int
    {
        return $this->totalScanned;
    }

    public function getFastPathHits(): int
    {
        return $this->fastPathHits;
    }

    public function getSlowPathChecks(): int
    {
        return $this->slowPathChecks;
    }

    public function getRenamed(): int
    {
        return $this->renamed;
    }

    public function getMoved(): int
    {
        return $this->moved;
    }

    public function getNewFiles(): int
    {
        return $this->newFiles;
    }

    public function getRelinked(): int
    {
        return $this->relinked;
    }

    public function getChanged(): int
    {
        return $this->changed;
    }

    public function getMissing(): int
    {
        return $this->missing;
    }

    public function getUnreadableFiles(): int
    {
        return $this->unreadableFiles;
    }

    public function getPathTooLongFiles(): int
    {
        return $this->pathTooLongFiles;
    }

    public function getUnownedFiles(): int
    {
        return $this->unownedFiles;
    }
}

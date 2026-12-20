<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Core\Files\FileTypeService;
use App\Core\Utils\DbClock;
use App\Library\Models\ScanStats;
use App\Library\ValueObjects\LostRootReason;
use App\Library\ValueObjects\TitleMetadata;
use App\Library\ValueObjects\UnreachableDirectory;

/**
 * The mutable pipeline accumulator for LibraryScanner::scan().
 *
 * It is a sanctioned mutable exception, under the "processing-pipeline state, and accumulators"
 * rule in the database row models section of docs/CODING_STANDARDS.md. It is not a final
 * readonly model, because it carries scan state that is built up across the per-file loop and
 * the post-loop phases and has to be writable by every phase.
 */
final class ScanState
{
    private readonly ScanStats $stats;

    /** @var array<string, int> file_path => media_file_id, the current slice's candidates */
    private array $missingPathMap;

    /**
     * @var array<string, int> file_path => media_file_id, the candidates carried over from
     *      slices already walked, awaiting the single end-of-scan finalization.
     */
    private array $deferredMissingPathMap = [];

    /**
     * The media_file ids this run soft-deleted as moved or renamed, as a set.
     *
     * A set rather than a list, because a slice can meet the same row once and the count it
     * feeds is a count of titles. It is small by construction: a scan that relocates nothing
     * leaves it empty, which is most scans.
     *
     * @var array<int, true>
     */
    private array $relocatedFileIds = [];

    /**
     * The items this run's relinks took a file row from, a set for the same reason as the one
     * above, whose titles may now hold no file row at all.
     *
     * @var array<int, true>
     */
    private array $relinkedFromItemIds = [];

    /** @var array<int, int> The row each file of a series has now, by the row it had before a rename to another item. */
    private array $renumberedFiles = [];

    /** @var array<string, array<int, array{new: int, signature: string}>> By title folder, and by the row a replaced file had. */
    private array $replacedFiles = [];

    /**
     * When the scan this state belongs to started, in the database's clock, so a relink writes
     * down which scan moved the file and the hand-over knows which titles that scan made. A walk
     * taken in during the scan carries the start of the scan it joins.
     */
    private readonly string $scanStartedAt;

    /** @var array<string, int> title_path => media_title_id, committed titles only */
    private array $titleIdByPath = [];

    /** @var array<string, TitleMetadata> title_path => parsed metadata */
    private array $titleMetadataByPath = [];

    /** @var array<int, bool> media_file_id => whether it is an audio file, which media info reads faster */
    private array $pendingMediaInfoMediaFileIds = [];

    /**
     * The videos a scan found new or changed past their library path's first scan, whose
     * subtitle tracks the New Subtitles page lists once MediaInfo has read them, as keys.
     *
     * @var array<int, true>
     */
    private array $subtitleTrackVideoIds = [];

    /** @var array<string, true> Title folders whose files were replaced or removed before their media info was read. */
    private array $goneFolders = [];

    /** @var array<string, true> title_path => true, titles whose file set this scan changed */
    private array $changedTitlePaths = [];

    /**
     * title_path => the file categories of the new or changed files that put it in the ledger, or
     * null for a title a change of no known file put there, which every source reads again.
     *
     * @var array<string, array<string, true>|null>
     */
    private array $changedTitleCategories = [];

    /** @var array<string, true> title_path => true, titles a walk taken in during this scan changed */
    private array $takenInTitlePaths = [];

    /** @var array<string, true> title_path => true, title folders this scan owed a media manager read of */
    private array $owedTitlePaths = [];

    /** @var array<string, true> */
    private array $returnedTitlePaths = [];

    /**
     * The media servers whose fill record of each library the walk opened, each before its
     * first write there, as connection ids by library id.
     *
     * @var array<int, array<int, true>>
     */
    private array $mediaServerOpenedFills = [];

    /** @var array<string, true> the library roots the walk has written under */
    private array $mediaServerFillRoots = [];

    /** @var array<string, string> title_path => the first folder with an id tag found inside it, for a title folder without one */
    private array $taggedSubfolders = [];

    /** @var array<string, array<string, int>> Title folders files left => the title folders they went to => the files that went. */
    private array $moveDestinations = [];

    /** @var array<int, true> The rows of the files this scan found moved in from another title folder, by their new id. */
    private array $movedInFileIds = [];

    /**
     * The indexed files this scan matched while their storage listed nothing, by id, each with
     * the title folder of the new file that matched it.
     *
     * @var array<int, string>
     */
    private array $awayMatches = [];

    /** @var array<string, bool> Title folders files left => whether a media file was among them. */
    private array $mediaLeft = [];

    /** @var array<int, true> */
    private array $rowsNeedingLiveUpdate = [];

    /** @var array<int, bool> media_file_id => whether it is a file this scan added, rows this scan inserted, restored, renamed or moved */
    private array $changedFileIds = [];

    /** @var array<string, string> The files this run walked and could not stat, each with why. */
    private array $unreadableFiles = [];

    /** @var array<string, true> The files this run could not stat that had no indexed row. */
    private array $unindexedUnreadableFiles = [];

    /** @var list<int> The rows this walk marked missing. */
    private array $markedMissingFileIds = [];

    /** @var list<string> The files of the rows this walk marked missing, by their paths. */
    private array $goneFiles = [];

    /** @var array<string, bool> The folders of move sources this scan asked about, by whether their storage answers. */
    private array $moveSourceStorage = [];

    /**
     * @param array<string, int> $initialMissingPathMap
     * @param ?string $scanStartedAt When the scan started, or now when it starts with this state.
     */
    public function __construct(array $initialMissingPathMap = [], ?string $scanStartedAt = null)
    {
        $this->stats = new ScanStats();
        $this->missingPathMap = $initialMissingPathMap;
        $this->scanStartedAt = $scanStartedAt ?? DbClock::now();
    }

    /** When the scan this state belongs to started, in the database's clock. */
    public function scanStartedAt(): string
    {
        return $this->scanStartedAt;
    }

    // Stats delegation.

    public function stats(): ScanStats
    {
        return $this->stats;
    }

    public function incrementScanned(string $filePath): void
    {
        $this->stats->incrementTotalScanned();
        unset($this->missingPathMap[$filePath], $this->deferredMissingPathMap[$filePath]);
    }

    public function getTotalScanned(): int
    {
        return $this->stats->getTotalScanned();
    }

    public function incrementFastPathHits(): void
    {
        $this->stats->incrementFastPathHits();
    }

    public function incrementSlowPathChecks(): void
    {
        $this->stats->incrementSlowPathChecks();
    }

    public function incrementRenamed(): void
    {
        $this->stats->incrementRenamed();
    }

    public function incrementMoved(): void
    {
        $this->stats->incrementMoved();
    }

    public function incrementNewFiles(): void
    {
        $this->stats->incrementNewFiles();
    }

    public function incrementRelinked(): void
    {
        $this->stats->incrementRelinked();
    }

    public function incrementChanged(): void
    {
        $this->stats->incrementChanged();
    }

    public function incrementUnownedFiles(): void
    {
        $this->stats->incrementUnownedFiles();
    }

    public function incrementUnreadableFiles(bool $pathTooLong = false): void
    {
        $this->stats->incrementUnreadableFiles($pathTooLong);
    }

    /** Counts a new or changed file the scan left because it is still being written. */
    public function incrementStillWritten(string $path): void
    {
        $this->stats->incrementStillWritten($path);
    }

    /**
     * Remembers a file this run could not stat and why, to report once the scan knows its lost
     * shares. `$indexed` says whether a live row holds the path.
     */
    public function noteUnreadableFile(string $filePath, string $reason = '', bool $indexed = true): void
    {
        $this->unreadableFiles[$filePath] = $reason;
        if (!$indexed) {
            $this->unindexedUnreadableFiles[$filePath] = true;
        }
    }

    /** Whether the walk could not stat `$filePath` and no live row holds it. */
    public function isUnindexedUnreadable(string $filePath): bool
    {
        return isset($this->unindexedUnreadableFiles[$filePath]);
    }

    /** Whether the storage of a move source in this folder answered, or null when not asked yet. */
    public function moveSourceStorageAnswered(string $folder): ?bool
    {
        return $this->moveSourceStorage[$folder] ?? null;
    }

    /** Remembers whether the storage of a move source in this folder answered, for the rest of the scan. */
    public function rememberMoveSourceStorage(string $folder, bool $answers): void
    {
        $this->moveSourceStorage[$folder] = $answers;
    }

    /**
     * Remembers a row this walk marked missing, so a scan taking the walk in can tell what it added,
     * and the file's path, which the media servers are told of. See
     * {@see \App\Library\Scanner\LibraryScanner::goneFiles()}.
     */
    public function noteMarkedMissing(int $mediaFileId, string $path): void
    {
        $this->markedMissingFileIds[] = $mediaFileId;
        $this->goneFiles[] = $path;
    }

    /**
     * The files of the rows this scan marked missing, a walk taken in included.
     *
     * @return list<string>
     */
    public function getGoneFiles(): array
    {
        return $this->goneFiles;
    }

    /**
     * The rows this scan marked missing, a walk taken in included, which a merge of the title a copy
     * then a delete left marks moved. See {@see \App\Library\Identity\TitleMerges}.
     *
     * @return list<int>
     */
    public function getMarkedMissingFileIds(): array
    {
        return $this->markedMissingFileIds;
    }

    /** @return list<string> The files this run could not stat. */
    public function getUnreadableFilePaths(): array
    {
        return array_map('strval', array_keys($this->unreadableFiles));
    }

    /** @return array<string, string> The files this run could not stat, each with why. */
    public function getUnreadableFileReasons(): array
    {
        return $this->unreadableFiles;
    }

    /**
     * Counts files the walk found and could not stat on a share that stopped answering as kept
     * on that share rather than unreadable, and adds the share to the lost roots.
     *
     * @param list<string> $roots
     * @param array<string, LostRootReason> $reasons
     */
    public function keepUnreadOnLostRoots(array $roots, array $reasons, int $files): void
    {
        $this->stats->keepUnreadOnLostRoots($roots, $reasons, $files);
    }

    // The mediainfo queue is below. Dropping ids leaves their files unread for the next scan.

    /** @param list<int> $mediaFileIds */
    public function dropPendingMediaInfo(array $mediaFileIds): void
    {
        foreach ($mediaFileIds as $mediaFileId) {
            unset($this->pendingMediaInfoMediaFileIds[$mediaFileId]);
        }
    }

    /** @param list<UnreachableDirectory> $roots */
    public function recordSkippedRoots(array $roots): void
    {
        $this->stats->recordSkippedRoots($roots);
    }

    /** Records a missing-file reconcile that stopped rather than wrote. */
    public function recordTitlesEmptiedByMoves(int $titles): void
    {
        $this->stats->recordTitlesEmptiedByMoves($titles);
    }

    /**
     * Notes the row a move or a rename soft-deleted, which is the one whose title may now be
     * holding nothing.
     *
     * The new row's title is noted separately by {@see noteChangedTitlePath()}, and it is the
     * wrong one to ask: the title that may have been emptied is the one the file left.
     */
    public function noteRelocatedFile(int $mediaFileId): void
    {
        if ($mediaFileId > 0) {
            $this->relocatedFileIds[$mediaFileId] = true;
        }
    }

    /**
     * Notes a file of a series whose new row a rename put on another item, so a person's choice of
     * its episode goes along once the walk ends.
     */
    public function noteRenumberedFile(int $oldFileId, int $newFileId): void
    {
        $this->renumberedFiles[$oldFileId] = $newFileId;
    }

    /**
     * Notes a file of a series that another file replaced at its own path, with the bytes that are
     * there now. Two files that swapped their names both look so, see {@see getRenumberedFiles()}.
     */
    public function noteReplacedFile(string $titlePath, int $oldFileId, int $newFileId, string $edgeHash, int $fileSize): void
    {
        $this->replacedFiles[$titlePath][$oldFileId] = ['new' => $newFileId, 'signature' => $fileSize . ':' . $edgeHash];
    }

    /** @return array<int, int> The row each renamed file has now, by the row it had before. */
    public function getRenumberedFiles(): array
    {
        return $this->renumberedFiles;
    }

    /** @return array<string, array<int, array{new: int, signature: string}>> By title folder, where more than one file was replaced, and by the row a file had before. */
    public function getReplacedTogether(): array
    {
        return array_filter($this->replacedFiles, static fn(array $files): bool => count($files) > 1);
    }

    /** @return list<int> */
    public function getRelocatedFileIds(): array
    {
        return array_keys($this->relocatedFileIds);
    }

    /**
     * Notes the item a relink took a file row from, because the title of that item is the one the
     * row left, and the relink moved the row so it no longer leads there.
     */
    public function noteRelinkedFromItem(int $mediaItemId): void
    {
        if ($mediaItemId > 0) {
            $this->relinkedFromItemIds[$mediaItemId] = true;
        }
    }

    /** @return list<int> */
    public function getRelinkedFromItemIds(): array
    {
        return array_keys($this->relinkedFromItemIds);
    }

    public function recordTitlesLeftWithoutFiles(int $titles): void
    {
        $this->stats->recordTitlesLeftWithoutFiles($titles);
    }

    public function recordRefusedMissing(int $paths, int $liveTotal, int $earlier = 0): void
    {
        $this->stats->recordRefusedMissing($paths, $liveTotal, $earlier);
    }

    /** @param array<string, string> $directories */
    public function recordCollidedDirectories(array $directories): void
    {
        $this->stats->recordCollidedDirectories($directories);
    }

    /** @param list<string> $directories */
    public function recordUnreadableDirectories(array $directories): void
    {
        $this->stats->recordUnreadableDirectories($directories);
    }

    /** @param list<string> $directories */
    public function recordPrivacyRefusedDirectories(array $directories): void
    {
        $this->stats->recordPrivacyRefusedDirectories($directories);
    }

    /** @param list<string> $directories */
    public function recordPathTooLongDirectories(array $directories): void
    {
        $this->stats->recordPathTooLongDirectories($directories);
    }

    /**
     * @param list<string> $roots
     * @param array<string, LostRootReason> $reasons
     */
    public function recordRootsLostDuringScan(array $roots, int $keptFiles, array $reasons = []): void
    {
        $this->stats->recordRootsLostDuringScan($roots, $keptFiles, $reasons);
    }

    /** @param list<string> $roots */
    public function recordWalkedRoots(array $roots): void
    {
        $this->stats->recordWalkedRoots($roots);
    }

    /** @param array<string, float> $waits */
    public function recordWalkWaits(array $waits): void
    {
        $this->stats->recordWalkWaits($waits);
    }

    /** @param array<string, float> $waits */
    public function recordStartWaits(array $waits): void
    {
        $this->stats->recordStartWaits($waits);
    }

    /**
     * Notes the folders of the indexed files this run found gone, which it marks missing unless the
     * Bulk Delete Guard stops it, so the closing sentence names a scanned folder that is no longer
     * on disk only where files indexed under it were found gone.
     *
     * @param list<string> $paths
     */
    public function noteFoundMissing(array $paths): void
    {
        $this->stats->noteFoldersFoundMissing(array_values(array_unique(array_map(dirname(...), $paths))));
    }

    /** @param list<string> $roots */
    public function recordVanishedRoots(array $roots): void
    {
        $this->stats->recordVanishedRoots($roots);
    }

    public function addMissing(int $count): void
    {
        $this->stats->addMissing($count);
    }

    // The missing-path map.
    //
    // A reconcile phase runs in one or more slices, planned by ScanSlicePlanner. Each slice
    // seeds this map from its own snapshot, walks its own scope, and defers whatever is left,
    // the paths that slice's walk never saw, into the cross-slice ledger below. The soft-delete
    // happens once, after the last slice.
    //
    // Deferring rather than finalizing per slice preserves a cross-slice move. A file moved out
    // of an early slice and into a later one is seen at its new path only after the old slice
    // has finished. Finalizing there would soft-delete the source row as missing first, and the
    // destination would then classify as new, re-extracting mediainfo from scratch, or as
    // restored, rather than as moved with its mediainfo relinked. That is not corrupting,
    // because media identity is durable and mediainfo is regenerable, but it is worse than an
    // unsliced scan and invisible in the results.
    //
    // Every signal that a path was found on disk therefore clears both maps. The deferred entry
    // is the earlier slice's claim that the path vanished, and a later slice seeing it revokes
    // that claim. Miss this and a moved file is soft-deleted at its source and inserted at its
    // destination.

    /**
     * Removes a path found on disk from the live-path candidates, both from the current slice's
     * map and from the deferred ledger an earlier slice may have written it into.
     */
    public function unseePath(string $filePath): void
    {
        unset($this->missingPathMap[$filePath], $this->deferredMissingPathMap[$filePath]);
    }

    /**
     * Seeds the current slice's candidates from its snapshot.
     *
     * Anything still outstanding from a previous slice is deferred first, so a slice never
     * inherits another's candidates and its map dies with it.
     *
     * @param array<string, int> $pathToMediaFileId
     */
    public function beginSlice(array $pathToMediaFileId): void
    {
        $this->deferOutstandingMissingPaths();
        $this->missingPathMap = $pathToMediaFileId;
    }

    /**
     * Carries the current slice's unseen paths into the cross-slice ledger and releases the
     * slice's own index.
     *
     * The ledger is sized by the files that vanished, which is near zero on a healthy scan,
     * where the slice map is sized by every live row in the slice's scope. Keeping the two
     * separate is what frees the snapshot's path strings when the slice ends.
     */
    public function deferOutstandingMissingPaths(): void
    {
        foreach ($this->missingPathMap as $path => $mediaFileId) {
            $this->deferredMissingPathMap[$path] = $mediaFileId;
        }
        $this->missingPathMap = [];
    }

    /**
     * @return array<string, int>
     */
    public function getMissingPathMap(): array
    {
        return $this->deferredMissingPathMap + $this->missingPathMap;
    }

    /**
     * @return list<string>
     */
    public function getMissingPaths(): array
    {
        return array_keys($this->getMissingPathMap());
    }

    /**
     * @return int  media_file_id, or 0 when the path is in neither map
     */
    public function getMissingMediaFileId(string $path): int
    {
        return (int) ($this->missingPathMap[$path] ?? $this->deferredMissingPathMap[$path] ?? 0);
    }

    /**
     * Releases the live-path indexes once missing-file finalization is done.
     */
    public function clearMissingPaths(): void
    {
        $this->missingPathMap = [];
        $this->deferredMissingPathMap = [];
    }

    // The per-scan title identity cache.
    //
    // A scan discovering many files under one show resolves the same title_path repeatedly.
    // Caching the committed media_title_id and the parsed metadata collapses those identical
    // lookups and parses to one per title. Only a found title id is cached, never one freshly
    // created inside a write transaction that may still roll back, so the cache can never hand
    // out an id that does not exist.

    public function getCachedTitleId(string $titlePath): ?int
    {
        return $this->titleIdByPath[$titlePath] ?? null;
    }

    public function rememberTitleId(string $titlePath, int $titleId): void
    {
        $this->titleIdByPath[$titlePath] = $titleId;
    }

    public function getCachedTitleMetadata(string $titlePath): ?TitleMetadata
    {
        return $this->titleMetadataByPath[$titlePath] ?? null;
    }

    public function rememberTitleMetadata(string $titlePath, TitleMetadata $metadata): void
    {
        $this->titleMetadataByPath[$titlePath] = $metadata;
    }

    // The mediainfo queue.

    /**
     * `$audio` says the file is audio, which sizes and earns its share of the progress bar. A
     * file already queued keeps the class it was queued with, because the gap fill queues the
     * walk's own files again without one.
     */
    public function queueMediaInfo(int $mediaFileId, bool $audio = false): void
    {
        $this->pendingMediaInfoMediaFileIds[$mediaFileId] ??= $audio;
    }

    /** Notes a video whose subtitle tracks the New Subtitles page lists once MediaInfo has read them. */
    public function noteVideoForSubtitleTracks(int $mediaFileId): void
    {
        $this->subtitleTrackVideoIds[$mediaFileId] = true;
    }

    /**
     * Takes the noted videos among these files, or every noted video when none is given, so
     * each is listed once.
     *
     * @param list<int>|null $mediaFileIds
     * @return list<int>
     */
    public function takeSubtitleTrackVideos(?array $mediaFileIds = null): array
    {
        $taken = [];
        foreach ($mediaFileIds ?? array_keys($this->subtitleTrackVideoIds) as $mediaFileId) {
            if (isset($this->subtitleTrackVideoIds[$mediaFileId])) {
                $taken[] = $mediaFileId;
                unset($this->subtitleTrackVideoIds[$mediaFileId]);
            }
        }

        return $taken;
    }

    public function queuesMediaInfo(int $mediaFileId): bool
    {
        return isset($this->pendingMediaInfoMediaFileIds[$mediaFileId]);
    }

    /**
     * @return list<int>
     */
    public function getPendingMediaInfoIds(): array
    {
        return array_keys($this->pendingMediaInfoMediaFileIds);
    }

    public function isAudioMediaInfo(int $mediaFileId): bool
    {
        return $this->pendingMediaInfoMediaFileIds[$mediaFileId] ?? false;
    }

    /**
     * How many of the given queued files are audio and how many are not.
     *
     * @param list<int> $mediaFileIds
     * @return array{int, int} [audio, other]
     */
    public function mediaInfoMix(array $mediaFileIds): array
    {
        $audio = 0;
        foreach ($mediaFileIds as $mediaFileId) {
            if ($this->isAudioMediaInfo($mediaFileId)) {
                $audio++;
            }
        }

        return [$audio, count($mediaFileIds) - $audio];
    }

    public function hasPendingMediaInfo(): bool
    {
        return $this->pendingMediaInfoMediaFileIds !== [];
    }

    /**
     * Notes the title folder of a file that was replaced or removed before its media info was
     * read, so the scan walks it again and indexes what replaced the file.
     */
    public function noteGoneFolder(string $folder): void
    {
        if ($folder !== '') {
            $this->goneFolders[$folder] = true;
        }
    }

    /**
     * The folders noted since the last call, which this call forgets.
     *
     * @return list<string>
     */
    public function takeGoneFolders(): array
    {
        $folders = array_keys($this->goneFolders);
        $this->goneFolders = [];

        return $folders;
    }

    // The changed-title ledger.
    //
    // It is the scope a plain scan's Servarr and Plex enrichment may touch: the titles whose
    // file set this scan changed, because a file was added, renamed, moved, relinked or restored.
    // A title that only loses files stays outside the ledger. A fast-path hit records nothing,
    // and it is the majority of files on a repeat scan, so a scan that found no change enriches
    // nothing.
    //
    // That keeps a plain scan proportional to what it discovered rather than to the size of the
    // library. Widening it to every title under the scanned directories reintroduces the
    // library-wide gap fill that belongs to Scan & Update. See
    // docs/LIBRARY_SCAN_CONTRACT.md.

    /**
     * Records a folder a file left and where it went, without widening the changed-title ledger.
     * `$fileCategory` is the file's category as {@see noteChangedTitlePath()} takes it, and null
     * counts the file as media. `$newMediaFileId` is the row the file has in its new place, which
     * {@see arrivedFileIds()} counts as arrived there.
     */
    public function noteTitleMove(string $sourceTitlePath, string $titlePath, ?string $fileCategory = null, int $newMediaFileId = 0): void
    {
        if ($sourceTitlePath !== '') {
            $this->moveDestinations[$sourceTitlePath][$titlePath] = ($this->moveDestinations[$sourceTitlePath][$titlePath] ?? 0) + 1;
            $this->mediaLeft[$sourceTitlePath] = ($this->mediaLeft[$sourceTitlePath] ?? false) || !self::isSidecarCategory($fileCategory);
            if ($newMediaFileId > 0) {
                $this->movedInFileIds[$newMediaFileId] = true;
            }
        }
    }

    /**
     * The rows of the files that arrived in their folders during this scan: the files it added and
     * the files it found moved in from another title folder. A row a scan renamed within its own
     * title folder, or found again where it was, is not among them, because its folder held it before.
     *
     * @return array<int, true>
     */
    public function arrivedFileIds(): array
    {
        return $this->movedInFileIds + array_map(static fn(): true => true, array_filter($this->changedFileIds));
    }

    /**
     * Notes that this scan indexed a file as new although it matches the indexed file
     * `$oldFileId`, because the storage holding that file listed nothing, and that the new file
     * lies in the title folder `$newTitlePath`. See
     * {@see \App\Library\Identity\TitleMerges}.
     *
     * The indexed file stays live while its storage is away, so every new file with its bytes
     * matches it again. Files in two title folders that match the one indexed file say nothing
     * about where its title went, as a placeholder file copied into every folder does, so that
     * file then names no folder at all, which the empty string records.
     */
    public function noteAwayMatch(int $oldFileId, string $newTitlePath): void
    {
        if ($oldFileId < 1 || $newTitlePath === '') {
            return;
        }
        $noted = $this->awayMatches[$oldFileId] ?? $newTitlePath;
        $this->awayMatches[$oldFileId] = $noted === $newTitlePath ? $newTitlePath : '';
    }

    /**
     * The indexed files this scan matched while their storage listed nothing, each with the
     * title folder of the new file that matched it. A file matched from two title folders is
     * left out.
     *
     * @return array<int, string>
     */
    public function getAwayMatches(): array
    {
        return array_filter($this->awayMatches, static fn(string $titlePath): bool => $titlePath !== '');
    }

    /** @return array<string, list<string>> title folders files left => the title folders they went to */
    public function getMoveDestinations(): array
    {
        return array_map(static fn(array $titles): array => array_map(strval(...), array_keys($titles)), $this->moveDestinations);
    }

    /**
     * How many files this scan moved from each title folder to each other one.
     *
     * @return array<string, array<string, int>>
     */
    public function getMovedFileCounts(): array
    {
        return $this->moveDestinations;
    }

    /**
     * Notes a folder carrying an id tag inside a title folder that carries none. A title
     * folder keeps the first one, because the warning needs one example per folder.
     */
    public function noteTaggedSubfolder(string $titlePath, string $subfolder): void
    {
        $this->taggedSubfolders[$titlePath] ??= $subfolder;
    }

    /**
     * The tagged subfolders this scan's slow path noted, one per title folder. See
     * {@see \App\Library\Libraries\TitleFolderEvidenceRepository}.
     *
     * @return list<string>
     */
    public function getTaggedSubfolders(): array
    {
        return array_values($this->taggedSubfolders);
    }

    /**
     * Claims a title folder this scan owes a media manager read of, and returns whether it was
     * not claimed before, so the walk writes one debt per folder.
     */
    public function claimOwedTitlePath(string $titlePath): bool
    {
        if ($titlePath === '' || isset($this->owedTitlePaths[$titlePath])) {
            return false;
        }
        $this->owedTitlePaths[$titlePath] = true;

        return true;
    }

    /**
     * Claims a title folder that restored files are in, and returns whether it was not claimed
     * before, so its title is asked about once and not for each file.
     */
    public function claimReturnedTitlePath(string $titlePath): bool
    {
        if ($titlePath === '' || isset($this->returnedTitlePaths[$titlePath])) {
            return false;
        }
        $this->returnedTitlePaths[$titlePath] = true;

        return true;
    }

    /**
     * Claims the library root a file the walk writes sits under, and returns whether it was not
     * claimed before, so the walk opens each library's media-server fill record once, at its
     * first write there. A file under no library root claims nothing and opens every time.
     */
    public function claimMediaServerFillRoot(?string $libraryRoot): bool
    {
        if ($libraryRoot === null) {
            return true;
        }
        if (isset($this->mediaServerFillRoots[$libraryRoot])) {
            return false;
        }
        $this->mediaServerFillRoots[$libraryRoot] = true;

        return true;
    }

    /**
     * Notes the media servers whose fill record of each library the walk opened.
     *
     * @param array<int, list<int>> $connectionIdsByLibrary
     */
    public function noteMediaServerFillsOpened(array $connectionIdsByLibrary): void
    {
        foreach ($connectionIdsByLibrary as $libraryId => $connectionIds) {
            foreach ($connectionIds as $connectionId) {
                $this->mediaServerOpenedFills[$libraryId][$connectionId] = true;
            }
        }
    }

    /** @return array<int, list<int>> the media servers whose fill record the walk opened, by library */
    public function getMediaServerOpenedFills(): array
    {
        return array_map(array_keys(...), $this->mediaServerOpenedFills);
    }

    /**
     * Enters a title in the changed-title ledger. `$fileCategory` is the `FileTypeService`
     * category of the new or changed file that changed it, and null says no one file did, so
     * every source reads the title again.
     */
    public function noteChangedTitlePath(string $titlePath, ?string $fileCategory = null): void
    {
        if ($titlePath === '') {
            return;
        }
        $this->changedTitlePaths[$titlePath] = true;
        if ($fileCategory === null) {
            $this->changedTitleCategories[$titlePath] = null;
        } elseif (!array_key_exists($titlePath, $this->changedTitleCategories) || $this->changedTitleCategories[$titlePath] !== null) {
            $this->changedTitleCategories[$titlePath][$fileCategory] = true;
        }
    }

    /**
     * The ledger's titles a source reads again: each one a file of a category in `$categories`
     * changed, or no known file. Null categories read every title. See
     * docs/LIBRARY_SCAN_CONTRACT.md "Which files make a title changed for a source".
     *
     * @param list<string>|null $categories
     * @return list<string>
     */
    public function changedTitlePathsReading(?array $categories): array
    {
        if ($categories === null) {
            return array_keys($this->changedTitlePaths);
        }
        $wanted = array_fill_keys($categories, true);
        $out = [];
        foreach (array_keys($this->changedTitlePaths) as $titlePath) {
            $changed = $this->changedTitleCategories[$titlePath] ?? null;
            if ($changed === null || array_intersect_key($changed, $wanted) !== []) {
                $out[] = $titlePath;
            }
        }

        return $out;
    }

    /**
     * The ledger's titles and the folders files left whose every changed file, and every file
     * that left, is an NFO file, other text, or an image. The media servers' notify cap leaves
     * them out of its count of changed media. A title no one file changed is not one, and
     * neither is a folder that a file of no known kind left.
     *
     * @return list<string>
     */
    public function sidecarOnlyTitlePaths(): array
    {
        $media = [FileTypeService::CATEGORY_VIDEO, FileTypeService::CATEGORY_AUDIO, FileTypeService::CATEGORY_SUBTITLE];
        $withMedia = array_fill_keys($this->changedTitlePathsReading($media), true) + array_filter($this->mediaLeft);

        return array_values(array_filter(
            array_map(strval(...), array_keys($this->changedTitlePaths + $this->mediaLeft)),
            static fn(string $path): bool => !isset($withMedia[$path]),
        ));
    }

    /** Whether a file of the category is an NFO file, other text, or an image, which {@see sidecarOnlyTitlePaths()} counts apart from media. */
    private static function isSidecarCategory(?string $fileCategory): bool
    {
        return in_array($fileCategory, [FileTypeService::CATEGORY_TEXT, FileTypeService::CATEGORY_IMAGE], true);
    }

    /**
     * @return list<string>
     */
    public function getChangedTitlePaths(): array
    {
        return array_keys($this->changedTitlePaths);
    }

    /**
     * The titles a walk taken in during this scan changed, whether or not the ledger held them
     * before. A title the walk replaced a file of was usually enriched before the walk, so the
     * passes after it read the title again for the new file.
     *
     * @return list<string>
     */
    public function getTakenInTitlePaths(): array
    {
        return array_keys($this->takenInTitlePaths);
    }

    /**
     * Every row this scan inserted, restored, renamed or moved, which are the rows queued for
     * a live insert. Unlike that queue it is never drained, because the media-server reads
     * after enrichment need the whole set. See
     * {@see \App\MediaServer\Sync\MediaServerOwedReads}.
     *
     * @return list<int>
     */
    public function getChangedFileIds(): array
    {
        return array_keys($this->changedFileIds);
    }

    /**
     * Takes in what a walk of folders taken in during this scan changed, so the rest of the
     * scan enriches, merges and announces it with its own.
     *
     * It returns the files the walk queued for media info that this state had not queued,
     * which the caller reads now, because this scan's media info pass is over.
     *
     * @return list<int>
     */
    public function takeInChangesFrom(self $delta): array
    {
        $newPending = [];
        foreach ($delta->pendingMediaInfoMediaFileIds as $mediaFileId => $audio) {
            if (!isset($this->pendingMediaInfoMediaFileIds[$mediaFileId])) {
                $this->pendingMediaInfoMediaFileIds[$mediaFileId] = $audio;
                $newPending[] = $mediaFileId;
            }
        }
        $this->changedTitlePaths += $delta->changedTitlePaths;
        $this->takenInTitlePaths += $delta->changedTitlePaths;
        foreach ($delta->changedTitlePaths as $titlePath => $unused) {
            $categories = $delta->changedTitleCategories[$titlePath] ?? null;
            foreach ($categories === null ? [null] : array_keys($categories) as $category) {
                $this->noteChangedTitlePath($titlePath, $category);
            }
        }
        foreach ($delta->moveDestinations as $source => $destinations) {
            foreach ($destinations as $destination => $count) {
                $this->moveDestinations[$source][$destination] = ($this->moveDestinations[$source][$destination] ?? 0) + $count;
            }
        }
        $this->movedInFileIds += $delta->movedInFileIds;
        foreach ($delta->mediaLeft as $source => $isMedia) {
            $this->mediaLeft[$source] = ($this->mediaLeft[$source] ?? false) || $isMedia;
        }
        $this->rowsNeedingLiveUpdate += $delta->rowsNeedingLiveUpdate;
        $this->relocatedFileIds += $delta->relocatedFileIds;
        $this->taggedSubfolders += $delta->taggedSubfolders;
        // A row this scan added and the walk then found gone counts as new and as missing,
        // because the scan wrote it and ended it, but an unreadable file the walk lists again is
        // counted already.
        $unreadableCounted = count(array_intersect_key($delta->unreadableFiles, $this->unreadableFiles));
        $this->markedMissingFileIds = [...$this->markedMissingFileIds, ...$delta->markedMissingFileIds];
        $this->goneFiles = [...$this->goneFiles, ...$delta->goneFiles];
        $this->changedFileIds += $delta->changedFileIds;
        $this->unreadableFiles += $delta->unreadableFiles;
        $this->stats->addChangesFrom($delta->stats, $unreadableCounted);

        return $newPending;
    }

    // The live-update queue for new rows.

    /** Queues a row for a live insert. `$added` says it is a file this scan added. */
    public function queueLiveInsert(int $mediaFileId, bool $added = false): void
    {
        $this->rowsNeedingLiveUpdate[$mediaFileId] = true;
        $this->changedFileIds[$mediaFileId] = $added || ($this->changedFileIds[$mediaFileId] ?? false);
    }

    /**
     * Takes the queued new-row ids and clears the queue.
     *
     * The queue is drained more than once per scan, because
     * {@see \App\Library\Scanner\LibraryScanner} publishes what reconcile discovered
     * before enrichment starts and again for anything enrichment adds, so the ids leave with the
     * caller. Reading without clearing would announce every reconcile row a second time at the
     * end of the run.
     *
     * @return list<int>
     */
    public function drainNewRowIds(): array
    {
        $ids = array_keys($this->rowsNeedingLiveUpdate);
        $this->rowsNeedingLiveUpdate = [];

        return $ids;
    }

    /** How many rows wait for a live insert, which the walk reads to announce them in steps. */
    public function queuedLiveInsertCount(): int
    {
        return count($this->rowsNeedingLiveUpdate);
    }
}

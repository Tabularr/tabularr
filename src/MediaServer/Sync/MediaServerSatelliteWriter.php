<?php

declare(strict_types=1);

namespace App\MediaServer\Sync;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Files\MediaWriteTransaction;
use App\MediaServer\EpisodeOrders\KeptOrderRepository;
use App\MediaServer\Repositories\MediaServerAnotherWorkRepository;
use App\MediaServer\Repositories\MediaServerEntryRepository;
use App\MediaServer\Repositories\MediaServerFileRepository;
use App\MediaServer\Repositories\MediaServerLeftFolderRepository;
use App\MediaServer\Repositories\MediaServerTargetRepository;
use App\MediaServer\Repositories\MediaServerTitleRepository;
use App\MediaServer\Repositories\MediaServerVolumeRepository;
use App\MediaServer\Support\MediaServerSyncStats;

/**
 * Writes the satellite rows an adapter's item mapper produced, matched-only: a remote item
 * whose file the app does not track writes no row. It also owns the page boundary every walk
 * shares, one transaction per fetched page, and the pagination loop around it.
 *
 * A file or title outside the run's {@see MediaServerServedPaths} writes no row either. A
 * server library can span a path that names the connection and one that does not, and the
 * overlap gate admits the whole library.
 *
 * The `upsert*` methods it calls write a row only when a value differs, stamping `updated_at`
 * with the run marker, and record every row they reach, written or unchanged, in
 * `MediaServerSeenRows` under the same marker. That is what lets the stale sweep tell a row
 * the server still has from one it dropped, also when another pass on the same connection
 * wrote the row again.
 *
 * A plain pass updates only the stored rows of a title in the run's
 * {@see MediaServerUpdateScope}. Every other stored row it lists is held as it is and recorded
 * as seen, and a new row is still inserted. A new title, season or episode row sends its title
 * to the merge.
 *
 * @phpstan-import-type MediaServerTitleData from MediaServerTitleRepository
 * @phpstan-import-type MediaServerVolumeData from MediaServerVolumeRepository
 * @phpstan-import-type MediaServerEntryData from MediaServerEntryRepository
 * @phpstan-import-type MediaServerFileData from MediaServerFileRepository
 * @phpstan-import-type MediaServerFileTarget from MediaServerTargetRepository
 */
final class MediaServerSatelliteWriter
{
    /**
     * How many times the page size a page of a listing with a sort key may grow to while a run of
     * items that share one key fills it, which holds a run of up to 15,999 items at pages of 500.
     */
    private const int TIED_PAGE_GROWTH = 32;

    /**
     * The wait before a failed page is asked for once more, as a seam a test makes instant.
     * It is an optional constructor parameter, because PHP-DI does not autowire optionals, so
     * production gets the real wait.
     *
     * @var \Closure(int): void
     */
    private readonly \Closure $sleeper;

    public function __construct(
        private readonly MediaServerTitleRepository  $titleRepository,
        private readonly MediaServerVolumeRepository $volumeRepository,
        private readonly MediaServerEntryRepository  $entryRepository,
        private readonly MediaServerFileRepository   $fileRepository,
        private readonly MediaServerTargetRepository $targetRepository,
        private readonly MediaServerAnotherWorkRepository $anotherWork,
        private readonly MediaWriteTransaction       $mediaWriteTransaction,
        private readonly ResultHandler               $resultHandler,
        private readonly LoggerInterface             $logger,
        private readonly KeptOrderRepository         $keptOrders,
        private readonly MediaServerLeftFolderRepository $leftFolders,
        private readonly MonotonicClock              $clock = new SystemMonotonicClock(),
        ?\Closure                                    $sleeper = null,
    ) {
        $this->sleeper = $sleeper ?? static function (int $seconds): void {
            sleep($seconds);
        };
    }


    /**
     * Upserts `mediaserver_files` for every remote file whose local path the app tracks
     * under a served path, and returns the canonical target of each in order. An untracked
     * file counts as unmatched, a file outside the served paths counts as outside, and
     * neither writes anything.
     *
     * @param list<array{path: string, data: MediaServerFileData}> $files
     * @return list<MediaServerFileTarget>
     */
    public function writeFiles(MediaServerSyncRun $run, array $files): array
    {
        $targets = [];
        foreach ($files as $file) {
            $mapped = $file['path'] === '' ? null : $run->pathMapper->localCandidatesOf($file['path'])->log($this->resultHandler, __METHOD__);
            if ($mapped !== null && $mapped->isFailure()) {
                $run->stats->incrementUnmatchedFiles();
                continue;
            }
            $candidates = $mapped?->getValue() ?? [];
            $served = array_values(array_filter($candidates, $run->servedPaths->holds(...)));
            if ($candidates !== [] && $served === []) {
                $run->stats->incrementFilesOutsidePaths();
                continue;
            }
            $target = $served === [] ? null : $this->targetRepository->resolveFileTargetAmong($served);
            if ($target === null) {
                $run->stats->incrementUnmatchedFiles();
                $this->noteLeftFolder($run, $served);
                continue;
            }
            // A file under a served path admits its title, so writeTitle() asks no query.
            $run->servedPaths->rememberTitle($target['media_title_id'], true);
            $this->forgetOutdatedKeptRead($run, $target['media_title_id'], $file['path']);
            $updates = $this->updatesTitle($run, $target['media_title_id']);
            $result = $this->fileRepository->upsertFile($run->connectionId, $run->service, $target['media_file_id'], $file['data'], $run->runNow, $updates);
            if (!$this->acceptWrite($run->stats, $result)) {
                continue;
            }
            if (self::changedARow($result)) {
                $run->stats->changedRows()->file($target['media_file_id']);
            }
            $run->stats->incrementFiles();
            $targets[] = $target;
        }

        return $targets;
    }

    /**
     * Notes that the server still lists a file at a folder a title left when Tabularr moved it whole,
     * so the background runner has the server drop that path.
     *
     * @param list<string> $paths the local paths of a file Tabularr does not track
     */
    private function noteLeftFolder(MediaServerSyncRun $run, array $paths): void
    {
        $folder = $run->leftFolders->folderOf($paths, function () use ($run): array {
            $folders = $this->leftFolders->unseen($run->connectionId)->log($this->resultHandler, __METHOD__);

            return $folders->isSuccess() ? $folders->getValue() : [];
        });
        if ($folder !== null) {
            $this->leftFolders->noteListed($run->connectionId, $folder)->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * Forgets the read Set Episode Order in Media Servers kept of the series on this server when
     * the server now holds a file of the series at a path that read does not hold, as after the
     * files were renamed, because that read names the files by their old names and would match none
     * of them. The next look at the series reads the server again.
     */
    private function forgetOutdatedKeptRead(MediaServerSyncRun $run, int $titleId, string $path): void
    {
        $read = function () use ($run): array {
            $paths = $this->keptOrders->keptPaths($run->connectionId)->log($this->resultHandler, __METHOD__);

            return $paths->isSuccess() ? $paths->getValue() : [];
        };
        if ($run->keptReads->outdates($titleId, $path, $read)) {
            $this->keptOrders->forget($run->connectionId, [$titleId])->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * Upserts the `mediaserver_titles` row of a matched canonical title and records the
     * title for the merge. A title outside the served paths, or a failed write, is refused
     * and writes nothing, so the caller writes no people or tags. A stored row outside a
     * plain pass's update scope is held as it is, and the caller fills nothing for it.
     *
     * @param MediaServerTitleData $data
     */
    public function writeTitle(MediaServerSyncRun $run, int $mediaTitleId, array $data): MediaServerTitleWrite
    {
        if (!$this->servesTitle($run, $mediaTitleId)) {
            return MediaServerTitleWrite::Refused;
        }
        $updates = $this->updatesTitle($run, $mediaTitleId);
        $result = $this->titleRepository->upsertTitle($run->connectionId, $run->service, $mediaTitleId, $data, $run->runNow, $updates);
        if (!$this->acceptWrite($run->stats, $result)) {
            return MediaServerTitleWrite::Refused;
        }
        $run->stats->incrementTitles();
        // Outside the scope only an insert writes, so a written row there is a new title.
        if (!$updates && $result->isSuccess() && $result->getValue() === 0) {
            return MediaServerTitleWrite::Held;
        }
        $run->stats->recordTouchedTitle($mediaTitleId);
        // A null list of labels keeps the stored one, as a Plex section listing does, so only a
        // row written with its labels is a read of the title's tags.
        if (!array_key_exists('labels', $data) || $data['labels'] !== null) {
            $run->stats->recordTagsRead($mediaTitleId);
        }
        if (self::changedARow($result)) {
            $run->stats->changedRows()->title($mediaTitleId);
        }

        return MediaServerTitleWrite::Filled;
    }

    /**
     * The title a stored row of this connection already links the server's item `$remoteId` to,
     * or null when no row does. A pass asks it for a movie, show, or album that the server lists
     * but that no tracked file names, which is the case after a library scan found the title's
     * files gone while the server still lists the title. The pass then writes the row again, so
     * the sweep of the rows a pass did not see keeps it, and the row goes only once the server no
     * longer lists the item. The request a library scan sends afterwards reads that row to know the
     * server holds the title. An item no row links to still gets no row, so the sync decorates the
     * library rather than mirroring the server.
     */
    public function storedTitleOf(MediaServerSyncRun $run, ?string $remoteId): ?int
    {
        $remoteId = trim((string) $remoteId);
        if ($remoteId === '' || $remoteId === '0') {
            return null;
        }
        $titleId = $this->titleRepository->resolveTitleIdsByRemoteIds($run->connectionId, $run->service, [$remoteId])[$remoteId] ?? null;

        return $titleId !== null && $titleId > 0 ? $titleId : null;
    }

    /**
     * Whether the connection holds a title row in the server library `$libraryId`, which a walk
     * whose files matched nothing asks before it passes over the library's titles. See
     * {@see storedTitleOf()}.
     */
    public function holdsTitlesIn(MediaServerSyncRun $run, string $libraryId): bool
    {
        return $libraryId !== '' && $this->titleRepository->holdsTitlesIn($run->connectionId, $libraryId);
    }

    /**
     * Whether this pass may update the stored rows of a title, which a plain pass may only
     * for a title under its scope paths. A title whose folder cannot be read is held.
     */
    public function updatesTitle(MediaServerSyncRun $run, int $mediaTitleId): bool
    {
        $known = $run->updateScope->titleAnswer($mediaTitleId);
        if ($known !== null) {
            return $known;
        }
        $titlePath = $this->targetRepository->titlePath($mediaTitleId);
        $updates = $titlePath !== null && $run->updateScope->holds($titlePath);
        $run->updateScope->rememberTitle($mediaTitleId, $updates);

        return $updates;
    }

    /**
     * Whether the item `$remoteId` of this run's connection is the one that wins the title, so
     * it feeds the title's people. Null when no used item holds the title. A failed read
     * answers false, so a pass writes no people it cannot place, and so does an item that repeats an
     * NFO file Tabularr wrote, whose people are the file's.
     */
    public function winsTitle(MediaServerSyncRun $run, int $mediaTitleId, string $remoteId): ?bool
    {
        $winner = $this->titleRepository->winningItem($run->service, $mediaTitleId)->log($this->resultHandler, __METHOD__);
        if ($winner->isFailure()) {
            return false;
        }
        $item = $winner->getValue();

        if ($item === []) {
            return null;
        }

        return !$item['echoes'] && $item['connection_id'] === $run->connectionId && $item['remote_id'] === $remoteId;
    }

    /**
     * Whether the item a sync just wrote with {@see writeTitle()} matched another work, which
     * the sync reads before it writes the item's people. A failed judgment answers no, and the
     * merge after the sync judges the item again.
     */
    public function matchedAnotherWork(MediaServerSyncRun $run, string $remoteId): bool
    {
        $judged = $this->anotherWork->judgeItem($run->connectionId, $remoteId)->log($this->resultHandler, __METHOD__);

        return $judged->isSuccess() && $judged->getValue();
    }

    /**
     * Whether a title's folder lies under a served path. A title reached through a served
     * file is admitted already, and one reached by guid or by a stored remote id is looked
     * up once per run. A title whose folder cannot be read is refused.
     */
    private function servesTitle(MediaServerSyncRun $run, int $mediaTitleId): bool
    {
        $known = $run->servedPaths->titleAnswer($mediaTitleId);
        if ($known !== null) {
            return $known;
        }
        $titlePath = $this->targetRepository->titlePath($mediaTitleId);
        $served = $titlePath !== null && $run->servedPaths->holds($titlePath);
        $run->servedPaths->rememberTitle($mediaTitleId, $served);

        return $served;
    }

    /**
     * Upserts the `mediaserver_entries` row of an episode or track whose files resolved to
     * `$targets`, and returns the canonical entry id, or null when no unique entry matched.
     * Every target's title in the update scope is recorded for the merge either way. `$isTrack`
     * records a renumbered song's album for the tag step; see {@see selectCanonicalEntry()}.
     *
     * @param list<MediaServerFileTarget> $targets
     * @param MediaServerEntryData $data
     */
    public function writeEntry(MediaServerSyncRun $run, array $targets, ?int $entryNumber, array $data, bool $isTrack = false): ?int
    {
        $entryId = null;
        $namedByNumber = false;
        $updates = false;
        $titleIds = [];
        foreach ($targets as $target) {
            if ($entryId === null) {
                [$entryId, $namedByNumber] = $this->chooseEntry($run, $target, $entryNumber, $data['remote_id'], $isTrack, $isTrack ? ($data['group_number'] ?? null) : null) ?? [null, false];
            }
            $titleIds[] = $target['media_title_id'];
            if ($this->updatesTitle($run, $target['media_title_id'])) {
                $updates = true;
                $run->stats->recordTouchedTitle($target['media_title_id']);
            }
        }
        // Matched-only: a leaf whose file the app does not track gets no entry row, even
        // when its show or album matched. Only a leaf whose file is here counts as unplaced.
        if ($entryId === null) {
            if ($targets !== []) {
                $run->stats->incrementEntriesUnplaced();
            }
            return null;
        }
        $result = $this->entryRepository->upsertEntry($run->connectionId, $run->service, $entryId, $data, $run->runNow, $updates);
        if (!$this->acceptWrite($run->stats, $result)) {
            return null;
        }
        if (!$updates && $result->isSuccess() && $result->getValue() > 0) {
            self::recordNewRowOfHeldTitles($run, $titleIds);
        }
        if (self::changedARow($result)) {
            $run->stats->changedRows()->entry($entryId);
        }
        // A leaf of another episode of the same file, which a server lists as two leaves, may
        // have taken this entry before this leaf named it by its number, so its row goes.
        if ($namedByNumber && !$isTrack) {
            $removed = $this->entryRepository->removeRowsNamingAnotherEpisode($run->connectionId, $entryId, $data['remote_id']);
            if ($this->acceptWrite($run->stats, $removed) && self::changedARow($removed)) {
                $run->stats->changedRows()->entry($entryId);
            }
        }
        $run->stats->incrementMembers();

        return $entryId;
    }

    /**
     * Upserts `mediaserver_volumes` for every season resolved to a canonical volume, in one
     * transaction, because a large show library resolves thousands and no request runs in
     * between. A season whose title is outside the update scope keeps its stored row.
     *
     * @param list<array{media_volume_id: int, data: MediaServerVolumeData}> $volumes
     */
    public function writeVolumes(MediaServerSyncRun $run, array $volumes): void
    {
        if ($volumes === []) {
            return;
        }
        $titleIds = $run->updateScope->coversEveryTitle()
            ? []
            : $this->targetRepository->titleIdsOfVolumes(array_column($volumes, 'media_volume_id'));
        $this->inPageTransaction($run->stats, function () use ($run, $volumes, $titleIds): void {
            foreach ($volumes as $volume) {
                $titleId = $titleIds[$volume['media_volume_id']] ?? null;
                $updates = $run->updateScope->coversEveryTitle() || ($titleId !== null && $this->updatesTitle($run, $titleId));
                $result = $this->volumeRepository->upsertVolume($run->connectionId, $run->service, $volume['media_volume_id'], $volume['data'], $run->runNow, $updates);
                if (!$this->acceptWrite($run->stats, $result)) {
                    return;
                }
                if (!$updates && $titleId !== null && $result->isSuccess() && $result->getValue() > 0) {
                    self::recordNewRowOfHeldTitles($run, [$titleId]);
                }
                if (self::changedARow($result)) {
                    $run->stats->changedRows()->volume($volume['media_volume_id']);
                }
                $run->stats->incrementGroups();
            }
        });
    }

    /**
     * Picks the canonical entry a leaf decorates, or null.
     *
     * A server decorates the entry its leaf's volume and entry numbers name when the file's
     * resolved item is linked to that entry, which a non-null target and a canonical volume and
     * entry under its title make possible. A server never creates or links identity.
     *
     * When the numbers name no entry of the item, the leaf still describes the item's file. If
     * the item sits on one entry that holds no other item, that entry is the episode or song the
     * server describes whatever number either side gives it, so the row attaches there and keeps
     * the server's own numbers, which an NFO file or an absolute order can make differ from the
     * file's name. An item on several entries, a file of two episodes, or an entry that holds a
     * second item, such as a split episode's other part, is skipped, because the row would name
     * one of them and another episode would carry its name. Falling back to the item's primary
     * entry would do the same, so it is not done, except for an episode the server gives no number
     * at all, as it gives none to a file named by its air date. Such a row names no other episode, so
     * a file of several episodes keeps it on the first, as it keeps a row the server numbers by the first.
     *
     * An episode's row taken that way gives way to a leaf whose number names the entry, because a
     * server such as Plex lists a file of two episodes, `S01E01E02`, as two leaves that share the
     * file, and the app may read that name as the first episode alone. The second leaf then takes
     * nothing while the entry holds a row of the first, and {@see writeEntry()} removes its row once
     * the first leaf names the entry, so the order the leaves arrive in decides nothing.
     *
     * A track's album is then recorded for
     * {@see \App\Library\Identity\MusicTagIdentityRefiner::refineTitles()}, which weighs those
     * numbers. A track's disc, `$volumeNumber`, counts as part of its number when the server
     * gives one. See docs/MEDIA_IDENTITY.md "A media server's numbers".
     *
     * @param MediaServerFileTarget $target
     */
    public function selectCanonicalEntry(MediaServerSyncRun $run, array $target, ?int $entryNumber, string $remoteId, bool $isTrack = false, ?int $volumeNumber = null): ?int
    {
        return $this->chooseEntry($run, $target, $entryNumber, $remoteId, $isTrack, $volumeNumber)[0] ?? null;
    }

    /**
     * {@see selectCanonicalEntry()} with whether the leaf's number named the entry, or null.
     *
     * @param MediaServerFileTarget $target
     * @return array{int, bool}|null
     */
    private function chooseEntry(MediaServerSyncRun $run, array $target, ?int $entryNumber, string $remoteId, bool $isTrack, ?int $volumeNumber): ?array
    {
        $volumeId = $target['media_volume_id'];
        if ($volumeId !== null && $entryNumber !== null) {
            $entryId = $this->targetRepository->findEntryIdByVolumeAndNumber($volumeId, $entryNumber, $volumeNumber);
            if ($entryId !== null && in_array($entryId, $target['media_entry_ids'], true)) {
                return [$entryId, true];
            }
        }
        if ($isTrack) {
            $run->stats->recordRenumberedAlbum($target['media_title_id']);
        }
        $ownEntryIds = $entryNumber === null && !$isTrack ? array_slice($target['media_entry_ids'], 0, 1) : $target['media_entry_ids'];
        if (count($ownEntryIds) === 1 && $this->targetRepository->countItemsOnEntry($ownEntryIds[0], !$isTrack) === 1) {
            // A read that failed answers null, which takes nothing, because the entry may belong
            // to another leaf of the same file.
            if ($isTrack || $this->targetRepository->entryHoldsARowNamingIt($run->connectionId, $ownEntryIds[0], $remoteId) === false) {
                return [$ownEntryIds[0], false];
            }
            $this->logger->verbose(sprintf(
                '%s item %s numbers no entry of its file, whose entry another item names by its number; skipping satellite attach.',
                LogText::name($run->service->label()),
                $remoteId,
            ), LogCategory::forClass(self::class));

            return null;
        }

        $this->logger->verbose(sprintf(
            'No unique canonical entry for %s item %s (volume_id=%s, entry_number=%s); skipping satellite attach.',
            LogText::name($run->service->label()),
            $remoteId,
            $volumeId === null ? 'null' : (string) $volumeId,
            $entryNumber === null ? 'null' : (string) $entryNumber,
        ), LogCategory::forClass(self::class));

        return null;
    }

    /**
     * Runs one fetched page's satellite writes inside a single transaction.
     *
     * A full music walk of 296k tracks writes one file row and one entry row per track, so
     * autocommitting each upsert costs about 600k separate commits and as many
     * fsync-bounded WAL frames. The fetch has completed by the time this is called, so the
     * writer lock is never held across the network.
     *
     * A failed satellite write or page transaction increments `pagesFailed`, like a failed
     * page fetch, because rows the server still has went unseen and the stale sweep must
     * not conclude they are gone.
     *
     * Only for work that does not open a transaction of its own. SQLite has no nested
     * BEGIN, and `BEGIN IMMEDIATE` inside an open transaction fails, which the inner runner
     * treats as a failed write and drops. The satellite upserts are plain statements and are
     * safe here. {@see \App\Library\Identity\PeopleRepository::replaceTitlePeople()}
     * opens its own transaction, so the passes that write people stay outside it.
     *
     * @param callable(): void $work must not open a transaction of its own
     */
    public function inPageTransaction(MediaServerSyncStats $stats, callable $work): void
    {
        $pagesFailedBefore = $stats->getPagesFailed();
        $committed = $this->mediaWriteTransaction->run(static function () use ($stats, $work): bool {
            $failuresBeforeAttempt = $stats->getPagesFailed();
            $work();
            return $stats->getPagesFailed() === $failuresBeforeAttempt;
        });

        if ($committed !== true) {
            // The Events page shows this line, and the page counts as failed, so the run removes
            // nothing and keeps the library's mark of what it read.
            $this->logger->warning('Tabularr could not save the items of a page it read from a media server, because the database did not take the write, so this read removes nothing it could not check, and the next run reads those items again.', LogCategory::forClass(self::class));
            if ($stats->getPagesFailed() === $pagesFailedBefore) {
                $stats->incrementPagesFailed();
            }
        }
    }

    /**
     * Records for the merge the titles of a season or episode row a plain pass inserted outside
     * its scope. The merge reads the new row, and judges the item that wrote it, which deletes
     * the row again when that item matched another work.
     *
     * @param list<int> $titleIds
     */
    private static function recordNewRowOfHeldTitles(MediaServerSyncRun $run, array $titleIds): void
    {
        foreach ($titleIds as $titleId) {
            $run->stats->recordTouchedTitle($titleId);
        }
    }

    /**
     * Whether an upsert wrote a row. One that found every value as it was stored writes none.
     *
     * @param Result<int> $result
     */
    private static function changedARow(Result $result): bool
    {
        return $result->isSuccess() && $result->getValue() > 0;
    }

    /**
     * Logs a satellite write and records a refusal before the run can sweep unseen rows.
     * @param Result<int> $result
     */
    private function acceptWrite(MediaServerSyncStats $stats, Result $result): bool
    {
        $this->resultHandler->log($result, __METHOD__);
        if ($result->isFailure()) {
            $stats->incrementPagesFailed();
            return false;
        }

        return true;
    }

    /**
     * Reads every item of one listing with {@see eachPage()}, and reads the
     * listing once more from its start when the server changed it during the read, so a caller
     * that reads one listing on its own needs no second read of its own.
     *
     * A listing that changes again during the second read is read on to its end from where the
     * change showed, so every item the read reaches is read, and counts as one failed page, which
     * keeps the run from removing the rows of items it did not list. The warning names
     * `$listing`, a noun phrase such as `Plex's list of episodes of the show "Scrubs"`. An item the
     * first read applied is applied again by the second, which every caller can bear, because
     * each write it makes finds the row it wrote the first time.
     *
     * @param callable(int): Result<array{items: list<array<array-key, mixed>>, total: int|null, offset?: int}> $fetchPage
     * @param callable(array<array-key, mixed>): void $onItem
     * @param callable(array<array-key, mixed>): ?string $itemKey
     * @param (callable(int, int, float): void)|null $afterPage
     */
    public function eachListedItem(
        MediaServerSyncStats $stats,
        int                  $pageSize,
        callable             $fetchPage,
        callable             $onItem,
        bool                 $batchPageWrites,
        callable             $itemKey,
        string               $listing,
        ?callable            $afterPage = null,
    ): void {
        $movesBefore = $stats->getListingsMoved();
        $this->eachPage($stats, $pageSize, $fetchPage, $onItem, $batchPageWrites, $itemKey, $afterPage);
        if ($stats->getListingsMoved() === $movesBefore) {
            return;
        }
        $this->logger->info(sprintf(
            '%s changed while Tabularr read it, so Tabularr reads it once more from its start.',
            ucfirst($listing),
        ), LogCategory::forClass(self::class));
        $movesBefore = $stats->getListingsMoved();
        $this->eachPage($stats, $pageSize, $fetchPage, $onItem, $batchPageWrites, $itemKey, $afterPage, readsOnPastMoves: true);
        if ($stats->getListingsMoved() === $movesBefore) {
            return;
        }
        $this->logger->warning(sprintf(
            '%s changed again while Tabularr read it once more, so Tabularr read the rest of the list as it stood, counts this read as incomplete, and removes nothing that the list no longer holds.',
            ucfirst($listing),
        ), LogCategory::forClass(self::class));
        $stats->incrementPagesFailed();
    }

    /**
     * Streams every item of a paged listing, one page at a time, applying `$onItem` to each.
     * Pages are discarded after processing, so a library of tens of thousands of items never
     * has to fit in memory at once.
     *
     * A failed page fetch records `pagesFailed` and stops the pagination. The pass then
     * counts as partial and the stale sweep is skipped, so a mid-run hiccup cannot
     * mass-delete satellite rows that were merely not re-fetched.
     *
     * Paging is by offset, so an item the server removes or adds before the next page moves every
     * later item one place, and an item at the page boundary can be passed over. The walk proves it
     * passed over nothing by the item keys `$itemKey` names: each page after the first starts one
     * place early, on the last item already read, and a page that does not start with that item
     * means the listing moved. That catches what a changed total cannot, such as one item removed
     * before the boundary while another joins after it, which leaves the total as it was. A page
     * that holds fewer items than asked and still ends before its own total, an item with no
     * key, and an item the walk has read already count as a move too. Jellyfin and Emby list by
     * sort name and move a renamed item at once, so two renames between two pages, one of an
     * item already read that now sorts after the place and one of an item not yet read that now
     * sorts before it, leave the item at the boundary where it was, and only the item read twice
     * shows that the walk passed over another. A moved listing ends the walk at once and is counted with
     * {@see MediaServerSyncStats::incrementListingsMoved()} rather than as a failed page, because
     * the caller reads the listing once more, and only a second move counts as failed.
     * `$cursor` is the place just past the last item the server answered with, so the next page
     * starts at `$cursor - 1`, and a page needs room for two items, so a smaller `$pageSize` is
     * read as two.
     *
     * A move ends the walk unless `$readsOnPastMoves` is true, which a caller passes when it reads
     * the listing for the second time. Then the first move is counted as before, so the caller sees
     * it, and the walk goes on to the end of the listing without stopping at a later move. Each page
     * then starts after the last item read when that item is still on it, and is applied whole when
     * it is not, which may apply an item twice or pass over one that moved, but never stops the read
     * before a page reaches the end of the listing. A short page ends such a read, because it is the
     * end of what the server holds at that moment.
     *
     * The walk ends on a page that holds fewer items than asked and reaches its total, or that
     * brings nothing new. A full page that reaches the total is followed by one more request,
     * because a server that counts fewer items than it lists would otherwise end the walk before
     * the end of the listing, and when its count fell on the end of a page the walk would have
     * read exactly as many items as the server counts and passed as a read of the whole listing.
     * The items past the count are read like any others, so a caller that compares what the walk
     * read with the count sees that the two differ.
     *
     * A page at another offset than asked counts as failed, because its items repeat another
     * page's, and a listing that sends no total pages on until a page holds fewer items than asked,
     * and counts as partial, because nothing tells a short page from a listing that moved.
     *
     * `$acceptsTotal` is asked with the first page's total before its items are applied, and an
     * answer of false ends the walk there with nothing applied, for a caller that would rather
     * read the listing another way when it is that long.
     *
     * `$batchPageWrites` commits each page's writes as one transaction; see
     * {@see inPageTransaction()} for when that is safe. An empty page, the tail of an
     * exhausted listing, opens no transaction, because a failed BEGIN over nothing to commit
     * would mark the run partial.
     *
     * @param callable(int, int): Result<array{items: list<array<array-key, mixed>>, total: int|null, offset?: int, bytes?: int}> $fetchPage called with
     *        the start offset, and for a listing with `$tieKey` with the number of items to ask for
     * @param callable(array<array-key, mixed>): void $onItem
     * @param callable(array<array-key, mixed>): ?string $itemKey an item's id, or null for an
     *        item without one, which counts as a move because it cannot be checked
     * @param (callable(int, int, float): void)|null $afterPage called with the next offset, the
     *        total, or the next offset where none was sent, and how many seconds the server took
     * @param (callable(int): bool)|null $acceptsTotal
     * @param (callable(array<array-key, mixed>): string)|null $tieKey an item's sort key, for a
     *        listing whose server returns items that share a sort key in another order on each
     *        page, which {@see eachTiedPage()} reads. A listing without one pages as described here.
     */
    public function eachPage(
        MediaServerSyncStats $stats,
        int                  $pageSize,
        callable             $fetchPage,
        callable             $onItem,
        bool                 $batchPageWrites,
        callable             $itemKey,
        ?callable            $afterPage = null,
        ?callable            $acceptsTotal = null,
        bool                 $readsOnPastMoves = false,
        ?callable            $tieKey = null,
    ): void {
        // One item of overlap needs a page of two, or a page would bring nothing new.
        $pageSize = max(2, $pageSize);
        if ($tieKey !== null) {
            $this->eachTiedPage($stats, $pageSize, $fetchPage, $onItem, $batchPageWrites, $itemKey, $tieKey, $afterPage, $acceptsTotal, $readsOnPastMoves);
            return;
        }
        $cursor = 0;
        $lastKey = null;
        $untold = false;
        $readingOn = false;
        // The hash of each key the walk applied, as an integer, which holds a 296,000-track walk
        // in about 16 MB. Two keys that share a hash count as a move, the safe direction, which
        // is expected about once in 10^8 walks of that size.
        /** @var array<int, true> $read */
        $read = [];
        // Called with the sentence that says why the listing moved, and returns whether the walk
        // goes on, which only a walk that reads on past moves does.
        $moved = function (string $why) use ($stats, $readsOnPastMoves, &$readingOn): bool {
            if ($readingOn) {
                return true;
            }
            $stats->incrementListingsMoved();
            if (!$readsOnPastMoves) {
                $this->logger->info($why . ', so the walk stops there and the listing is read again.', LogCategory::forClass(self::class));
                return false;
            }
            $this->logger->info($why . ', so the walk reads on to the end of the listing without checking again that it held still.', LogCategory::forClass(self::class));
            $readingOn = true;

            return true;
        };
        while (true) {
            $first = $cursor === 0;
            $start = $first ? 0 : $cursor - 1;
            [$page, $answeredIn] = $this->timedFetch($fetchPage, $start, $pageSize);
            if ($page === null) {
                $stats->incrementPagesFailed();
                return;
            }
            if (!$this->answeredAt($stats, $page, $start)) {
                return;
            }
            $answered = $page['items'];
            $total = $page['total'];
            $untold = $this->noteUntoldTotal($stats, $total, $start, $untold);
            if ($first && $acceptsTotal !== null && $total !== null && !$acceptsTotal($total)) {
                return;
            }
            // A page that holds fewer items than asked and still ends before its own total
            // disagrees with its count, and a walk that ended on it would pass over the rest.
            $short = count($answered) < $pageSize;
            if ($total !== null && $short && $start + count($answered) < $total && !$moved(sprintf(
                'The page at offset %d holds %s and ends before the %s the listing counts',
                $start,
                CountFormatter::withNoun(count($answered), 'item', 'items'),
                CountFormatter::withNoun($total, 'item', 'items'),
            ))) {
                return;
            }
            $batch = $answered;
            if (!$first) {
                if ($answered !== [] && $itemKey($answered[0]) === $lastKey) {
                    $batch = array_slice($answered, 1);
                } elseif (!$moved(sprintf('The listing moved during the walk, because the page at offset %d no longer starts with the item the page before it ended on', $start))) {
                    return;
                } else {
                    $batch = self::itemsAfter($answered, $lastKey, $itemKey);
                }
            }
            foreach ($batch as $item) {
                $key = $itemKey($item);
                if ($key === null) {
                    if (!$moved(sprintf('An item on the page at offset %d has no ID, so the walk cannot check that the listing held still', $start))) {
                        return;
                    }
                    continue;
                }
                $hash = self::keyHash($key);
                if (isset($read[$hash]) && !$moved(sprintf('The listing moved during the walk, because the page at offset %d lists an item the walk read already', $start))) {
                    return;
                }
                $read[$hash] = true;
            }
            $this->applyPage($stats, $batch, $onItem, $batchPageWrites);
            $cursor = $start + count($answered);
            if ($answered !== []) {
                $lastKey = $itemKey($answered[array_key_last($answered)]);
            }
            // The request that only confirms the end of the listing brings nothing to report.
            if ($afterPage !== null && ($first || $batch !== [])) {
                $afterPage($cursor, $total ?? $cursor, $answeredIn);
            }
            $more = $total === null ? !$short : $cursor < $total;
            // A full page that reaches the total does not show that the listing ends there, so the
            // walk asks once more, and the listing ends on a page that brings nothing new.
            if ($readingOn ? ($answered === [] || $short || !$more) : ($batch === [] || (!$more && $short))) {
                return;
            }
        }
    }

    /**
     * Streams every item of a paged listing as {@see eachPage()} does, for a server that sorts by a
     * key many items can share and returns the items that share it in another order on each page.
     * Jellyfin 10.11 does that with its tracks, measured in the lab on 2026-11-29 with 1,201 tracks
     * of one sort name: a walk that started each page on the last item read found another item
     * there, at the same offset in every run, read one track twice, and so never finished the
     * library.
     *
     * Each page after the first starts at the first item of the run of items at the end of the
     * page before that share its last item's sort key, `$tieKey`. Every item before that run sorts
     * lower, so the walk has read it for certain, and the items of the run come back on the next
     * page as a set, in any order, followed by the items that sort higher. An item the walk read
     * already is passed over when it belongs to that run. A page that the run fills is asked again
     * from the same place with twice as many items, until the run ends inside a page, up to
     * {@see self::TIED_PAGE_GROWTH} times the page size, past which the page counts as failed. A page
     * whose fetch says how many bytes it read is bounded by its bytes too, and the page that would
     * pass {@see SettingsRegistry::MEDIASERVER_TIED_PAGE_MAX_BYTES} counts as failed as well, so a
     * run of large items never asks for a page that outgrows the worker's memory.
     *
     * The listing moved when the next page does not open with the run's sort key for as many items
     * as the run held, when the page on which the run ends lacks an item of the run read before,
     * or when an item outside the run was read already, and each counts as a move, as in
     * {@see eachPage()}. Two more checks catch an item removed before the run, which moves every
     * later item one place toward the start, so one unread item of the run would sit below the
     * next page's start while every check above passes. Each page after the first is asked from one
     * place before the run, and its first item must carry the sort key of the item that stood there,
     * which a removal before the run replaces with an item of the run. A walk that reaches the end
     * of the listing must have read as many distinct items as the listing's last page counts. Either
     * failing counts as a move, so a sweeping pass never removes an item the walk did not read.
     * `$tieKey` must give one key to every two items the server sorts as equal,
     * so a key that folds case is right for a server that compares case, but a key that compares
     * case is wrong for a server that folds it.
     *
     * @param callable(int, int): Result<array{items: list<array<array-key, mixed>>, total: int|null, offset?: int, bytes?: int}> $fetchPage
     *        called with the start offset and the number of items to ask for, whose answer may say
     *        how many bytes the page read
     * @param callable(array<array-key, mixed>): void $onItem
     * @param callable(array<array-key, mixed>): ?string $itemKey
     * @param callable(array<array-key, mixed>): string $tieKey
     * @param (callable(int, int, float): void)|null $afterPage
     * @param (callable(int): bool)|null $acceptsTotal
     */
    private function eachTiedPage(
        MediaServerSyncStats $stats,
        int                  $pageSize,
        callable             $fetchPage,
        callable             $onItem,
        bool                 $batchPageWrites,
        callable             $itemKey,
        callable             $tieKey,
        ?callable            $afterPage,
        ?callable            $acceptsTotal,
        bool                 $readsOnPastMoves,
    ): void {
        $start = 0;
        $limit = $pageSize;
        $first = true;
        $untold = false;
        $readingOn = false;
        $runKey = '';
        // The sort key of the item just before the run the next page starts with, which the page
        // is asked to repeat, or null while the run starts the listing.
        $anchorKey = null;
        /** @var array<string, true> $runIds the ids of the run the page before ended on */
        $runIds = [];
        /** @var array<int, true> $read */
        $read = [];
        $moved = function (string $why) use ($stats, $readsOnPastMoves, &$readingOn): bool {
            if ($readingOn) {
                return true;
            }
            $stats->incrementListingsMoved();
            if (!$readsOnPastMoves) {
                $this->logger->info($why . ', so the walk stops there and the listing is read again.', LogCategory::forClass(self::class));
                return false;
            }
            $this->logger->info($why . ', so the walk reads on to the end of the listing without checking again that it held still.', LogCategory::forClass(self::class));
            $readingOn = true;

            return true;
        };
        while (true) {
            $anchored = $anchorKey !== null;
            $askedFrom = $anchored ? $start - 1 : $start;
            [$page, $answeredIn] = $this->timedFetch($fetchPage, $askedFrom, $anchored ? $limit + 1 : $limit);
            if ($page === null) {
                $stats->incrementPagesFailed();
                return;
            }
            if (!$this->answeredAt($stats, $page, $askedFrom)) {
                return;
            }
            $answered = $page['items'];
            $total = $page['total'];
            if ($anchored) {
                $before = array_shift($answered);
                if (($before === null || $tieKey($before) !== $anchorKey) && !$moved(sprintf(
                    'The listing moved during the walk, because the item before the page at offset %d no longer sorts where the walk left it',
                    $start,
                ))) {
                    return;
                }
            }
            $untold = $this->noteUntoldTotal($stats, $total, $start, $untold);
            if ($first && $acceptsTotal !== null && $total !== null && !$acceptsTotal($total)) {
                return;
            }
            $short = count($answered) < $limit;
            if ($total !== null && $short && $start + count($answered) < $total && !$moved(sprintf(
                'The page at offset %d holds %s and ends before the %s the listing counts',
                $start,
                CountFormatter::withNoun(count($answered), 'item', 'items'),
                CountFormatter::withNoun($total, 'item', 'items'),
            ))) {
                return;
            }
            $keys = array_map($tieKey, $answered);
            $ids = array_map(static fn(array $item): string => (string) $itemKey($item), $answered);
            if (!$first && !self::opensWithRun($keys, $ids, $runKey, $runIds) && !$moved(sprintf(
                'The listing moved during the walk, because the page at offset %d no longer starts with the items the page before it ended on',
                $start,
            ))) {
                return;
            }
            $batch = [];
            foreach ($answered as $at => $item) {
                $key = $itemKey($item);
                if ($key === null) {
                    if (!$moved(sprintf('An item on the page at offset %d has no ID, so the walk cannot check that the listing held still', $start))) {
                        return;
                    }
                    continue;
                }
                $hash = self::keyHash($key);
                if (isset($read[$hash])) {
                    if (($first || $keys[$at] !== $runKey) && !$moved(sprintf('The listing moved during the walk, because the page at offset %d lists an item the walk read already', $start))) {
                        return;
                    }
                    continue;
                }
                $read[$hash] = true;
                $batch[] = $item;
            }
            $this->applyPage($stats, $batch, $onItem, $batchPageWrites);
            $cursor = $start + count($answered);
            if ($afterPage !== null && ($first || $batch !== [])) {
                $afterPage($cursor, $total ?? $cursor, $answeredIn);
            }
            $more = $total === null ? !$short : $cursor < $total;
            if ($answered === [] || ($short && (!$more || $readingOn))) {
                $this->checkReadAgainstTotal(count($read), $total, $moved);
                return;
            }
            $tail = $keys[count($keys) - 1];
            $runStart = count($keys) - 1;
            while ($runStart > 0 && $keys[$runStart - 1] === $tail) {
                $runStart--;
            }
            // A page the run fills is asked again from the same place, and a page with other items
            // before the run ends the read when it brought nothing new, which is the end of the
            // listing once the run was read. The next page holds the whole run and one item more,
            // so a run longer than a page is asked for with twice the room until it fits.
            $fills = $runStart === 0 && !$short;
            if (!$fills && $batch === []) {
                $this->checkReadAgainstTotal(count($read), $total, $moved);
                return;
            }
            $runLength = count($keys) - $runStart;
            $limit = $pageSize;
            while ($limit <= $runLength) {
                $limit *= 2;
            }
            if ($limit > $pageSize * self::TIED_PAGE_GROWTH || self::outgrowsItsBytes($page, $limit, $pageSize)) {
                $this->logger->warning(sprintf(
                    'More than %s items in a row share one sort key at offset %d, which is more than one page may hold, so the walk cannot check that it read each of them once, and it stops there and counts as partial.',
                    CountFormatter::format($runLength - 1),
                    $start + $runStart,
                ), LogCategory::forClass(self::class));
                $stats->incrementPagesFailed();
                return;
            }
            $runKey = $tail;
            $runIds = array_fill_keys(array_slice($ids, $runStart), true);
            // A run that fills the page keeps the item before it, which stays where it was.
            if ($runStart > 0) {
                $anchorKey = $keys[$runStart - 1];
            }
            $start += $runStart;
            $first = false;
            // The page before is let go before the next is asked for, so a worker holds one
            // grown page at a time rather than two.
            unset($page, $answered, $batch, $keys, $ids);
        }
    }

    /**
     * Whether a page of `$limit` items, the next page of a run of tied items, would pass
     * {@see SettingsRegistry::MEDIASERVER_TIED_PAGE_MAX_BYTES}, judged by the bytes per item of
     * `$page`, the page before it, when its fetch says how many bytes it read. A page of the
     * walk's own size is never refused.
     *
     * @param array{items: list<array<array-key, mixed>>, total: int|null, offset?: int, bytes?: int} $page
     */
    private static function outgrowsItsBytes(array $page, int $limit, int $pageSize): bool
    {
        $bytes = $page['bytes'] ?? null;
        $items = count($page['items']);
        if ($limit <= $pageSize || $bytes === null || $items === 0) {
            return false;
        }

        // The next page holds the item before the run as well.
        return $bytes / $items * ($limit + 1) > SettingsRegistry::MEDIASERVER_TIED_PAGE_MAX_BYTES;
    }

    /**
     * Counts a move when a tied walk that reached the end of its listing read another number of
     * distinct items than the listing's last page counts, because then it passed over an item or
     * read one the listing no longer holds, and a sweeping pass after it could remove an item it did
     * not read. A listing that sends no total is counted as partial already.
     *
     * @param \Closure(string): bool $moved
     */
    private function checkReadAgainstTotal(int $distinctRead, ?int $total, \Closure $moved): void
    {
        if ($total !== null && $distinctRead !== $total) {
            $moved(sprintf(
                'The walk read %s where the listing counts %s',
                CountFormatter::withNoun($distinctRead, 'distinct item', 'distinct items'),
                CountFormatter::withNoun($total, 'item', 'items'),
            ));
        }
    }

    /**
     * Whether a page opens with the run the page before ended on: its first items, as many as the
     * run held, carry the run's sort key, and when the run ends on this page, the items before
     * that end include every item of the run read before.
     *
     * @param list<string> $keys the sort key of each item on the page
     * @param list<string> $ids the id of each item on the page
     * @param array<string, true> $runIds
     */
    private static function opensWithRun(array $keys, array $ids, string $runKey, array $runIds): bool
    {
        $held = count($runIds);
        if (count($keys) < $held) {
            return false;
        }
        for ($at = 0; $at < $held; $at++) {
            if ($keys[$at] !== $runKey) {
                return false;
            }
        }
        $ends = $held;
        while ($ends < count($keys) && $keys[$ends] === $runKey) {
            $ends++;
        }
        if ($ends === count($keys)) {
            return true;
        }

        return array_diff_key($runIds, array_fill_keys(array_slice($ids, 0, $ends), true)) === [];
    }

    /** An item key's eight-byte hash as an integer, for the walk's record of the items it read. */
    private static function keyHash(string $key): int
    {
        $unpacked = unpack('q', hash('xxh64', $key, true));

        return is_array($unpacked) && is_int($unpacked[1] ?? null) ? $unpacked[1] : 0;
    }

    /**
     * The items of a page after the one with `$lastKey`, or the whole page when that item is no
     * longer on it, for a walk that reads on past a move.
     *
     * @param list<array<array-key, mixed>> $answered
     * @param callable(array<array-key, mixed>): ?string $itemKey
     * @return list<array<array-key, mixed>>
     */
    private static function itemsAfter(array $answered, ?string $lastKey, callable $itemKey): array
    {
        if ($lastKey !== null) {
            foreach ($answered as $at => $item) {
                if ($itemKey($item) === $lastKey) {
                    return array_slice($answered, $at + 1);
                }
            }
        }

        return $answered;
    }

    /**
     * Fetches one page and measures how long the server took. The page is null when the fetch
     * failed.
     *
     * A page that failed, such as one that timed out, or that came back with no items although
     * the listing counts items at its offset, is asked for once more after
     * {@see SettingsRegistry::MEDIASERVER_PAGE_RETRY_WAIT_SECONDS}, because one slow answer of a
     * server that answers every other page would otherwise leave the whole pass unfinished. The
     * first failure is logged at the info level, because only the second one decides the page,
     * and the time is that of the answer the walk reads. A page the server refused as a request,
     * which its client returns as an invalid argument failure, is not asked for again, because
     * the same request gets the same answer, as Jellyfin's HTTP 400 for a parent ID it does not
     * hold did on every second request.
     *
     * @param callable(int, int): Result<array{items: list<array<array-key, mixed>>, total: int|null, offset?: int, bytes?: int}> $fetchPage
     * @return array{0: array{items: list<array<array-key, mixed>>, total: int|null, offset?: int, bytes?: int}|null, 1: float}
     */
    private function timedFetch(callable $fetchPage, int $start, int $limit): array
    {
        $askedAt = $this->clock->now();
        $result = $fetchPage($start, $limit);
        $answeredIn = max(0.0, $this->clock->now() - $askedAt);
        $why = self::whyAskAgain($result, $start);
        if ($why === null) {
            $this->resultHandler->log($result, __METHOD__);

            return [$result->isFailure() ? null : $result->getValue(), $answeredIn];
        }
        if ($result->isFailure()) {
            $this->resultHandler->log($result->withLogLevel(LogLevel::Info), __METHOD__);
        }
        $this->logger->info(sprintf(
            'The page at offset %d %s, so Tabularr asks for it once more in %s.',
            $start,
            $why,
            CountFormatter::withNoun(SettingsRegistry::MEDIASERVER_PAGE_RETRY_WAIT_SECONDS, 'second', 'seconds'),
        ), LogCategory::forClass(self::class));
        ($this->sleeper)(SettingsRegistry::MEDIASERVER_PAGE_RETRY_WAIT_SECONDS);
        $askedAt = $this->clock->now();
        $result = $fetchPage($start, $limit);
        $answeredIn = max(0.0, $this->clock->now() - $askedAt);
        $this->resultHandler->log($result, __METHOD__);

        return [$result->isFailure() ? null : $result->getValue(), $answeredIn];
    }

    /**
     * Why a page is asked for once more, as the end of "The page at offset N …", or null when
     * its answer stands: it failed for a reason a second request can get past, or it holds no
     * items although its listing counts more items than its offset. A request the server refused,
     * such as with HTTP 400, or that names no API key, is an invalid argument failure, and its
     * answer stands.
     *
     * @param Result<array{items: list<array<array-key, mixed>>, total: int|null, offset?: int, bytes?: int}> $result
     */
    private static function whyAskAgain(Result $result, int $start): ?string
    {
        if ($result->isInvalidArgumentFailure()) {
            return null;
        }
        if ($result->isFailure()) {
            return 'failed: ' . rtrim($result->getMessage(), '.');
        }
        $page = $result->getValue();
        if ($page['items'] === [] && $page['total'] !== null && $start < $page['total']) {
            return sprintf('came back with no items although the listing counts %s', CountFormatter::withNoun($page['total'], 'item', 'items'));
        }

        return null;
    }

    /**
     * Whether the server answered the page at the offset the pager asked for. A page at another
     * offset counts as failed, because its items repeat another page's.
     *
     * @param array{items: list<array<array-key, mixed>>, total: int|null, offset?: int} $page
     */
    private function answeredAt(MediaServerSyncStats $stats, array $page, int $start): bool
    {
        if (!isset($page['offset']) || $page['offset'] === $start) {
            return true;
        }
        $this->logger->warning(sprintf(
            'The server answered the page at offset %d with the page at offset %d, so the walk stops there and counts as partial.',
            $start,
            $page['offset'],
        ), LogCategory::forClass(self::class));
        $stats->incrementPagesFailed();

        return false;
    }

    /**
     * Counts a listing that sends no total as partial once, and returns whether it has been
     * counted, because nothing tells its short last page from a listing that moved.
     */
    private function noteUntoldTotal(MediaServerSyncStats $stats, ?int $total, int $start, bool $counted): bool
    {
        if ($total !== null || $counted) {
            return $counted;
        }
        $this->logger->warning(sprintf(
            'The server sent no item count for the listing at offset %d, so the walk reads on to a short page and counts as partial.',
            $start,
        ), LogCategory::forClass(self::class));
        $stats->incrementPagesFailed();

        return true;
    }

    /**
     * Applies `$onItem` to a page's items, inside one transaction when the caller asked for it.
     *
     * @param list<array<array-key, mixed>> $batch
     * @param callable(array<array-key, mixed>): void $onItem
     */
    private function applyPage(MediaServerSyncStats $stats, array $batch, callable $onItem, bool $batchPageWrites): void
    {
        $apply = static function () use ($batch, $onItem): void {
            foreach ($batch as $item) {
                $onItem($item);
            }
        };
        if ($batchPageWrites && $batch !== []) {
            $this->inPageTransaction($stats, $apply);
        } else {
            $apply();
        }
    }
}

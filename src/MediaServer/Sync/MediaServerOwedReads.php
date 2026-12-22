<?php

declare(strict_types=1);

namespace App\MediaServer\Sync;

use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\FolderWatchStatus;
use App\Connections\Registry\ScanRequests;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\FolderRoots;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryPathCache;
use App\Library\Scanner\ScanFence;
use App\MediaServer\FolderWatchStatusStore;
use App\MediaServer\MediaServerHeldFolders;
use App\MediaServer\MediaServerService;
use App\MediaServer\Notify\MediaServerNotifier;
use App\MediaServer\Notify\ServerFolderReadWait;
use App\MediaServer\Repositories\MediaServerOwedReadRepository;
use App\MediaServer\Repositories\MediaServerTitleAbsenceRepository;
use App\MediaServer\Repositories\MediaServerUnmatchedSyncRepository;
use App\MediaServer\Support\MediaServerPathPolicy;
use App\MediaServer\Support\MediaServerScanTime;
use App\MediaServer\Support\MediaServerSyncStats;

/**
 * Tracks changed files until their servers list them or answer that they hold none.
 * A file waits on six timed reads, then on its library's next scans. A server that neither
 * watches its folders nor is asked to scan learns of a file only by scanning, so its files wait
 * on the library from the start. Listed files, deleted files and connections that cannot read
 * leave the pending table.
 *
 * A read that failed is no answer. Its rows wait for the next read, and a row that has waited
 * {@see SettingsRegistry::MEDIASERVER_OWED_READ_MAX_AGE_DAYS} ends as unanswered. A row that
 * ends because the server scanned without listing its file is recorded as the server's answer
 * for its title, which name matching reads.
 *
 * @phpstan-import-type OwedRead from MediaServerOwedReadRepository
 * @phpstan-import-type LibraryWait from MediaServerOwedReadRepository
 * @phpstan-import-type MovedLibraryWait from MediaServerOwedReadRepository
 * @phpstan-import-type LibraryWaitFile from MediaServerOwedReadRepository
 * @phpstan-import-type MediaServerLibraryMark from MediaServerSyncPipeline
 * @phpstan-type ReadableServer = array{service: MediaServerService, label: string, key: string, scanRequests: ScanRequests, watchStatus: FolderWatchStatus, connection: Connection}
 * @phpstan-type CoveredFile = array{media_file_id: int, file_path: string, title_path: string, library_id: ?int, file_mtime: int}
 */
class MediaServerOwedReads
{
    public function __construct(
        private readonly MediaServerOwedReadRepository  $repository,
        private readonly MediaServerUnmatchedSyncRepository    $unmatchedSyncs,
        private readonly ConnectionRegistry                $connectionRegistry,
        private readonly LibraryPathCache                  $libraryPathCache,
        private readonly ResultHandler                     $resultHandler,
        private readonly LoggerInterface                   $logger,
        private readonly FolderWatchStatusStore             $folderWatchStatus,
        private readonly MediaServerNotifier               $notifier,
        private readonly MediaServerHeldFolders            $heldFolders,
        private readonly MediaServerSync                   $sync,
        private readonly MediaServerLibraryFills           $libraryFills,
        private readonly MediaServerTitleAbsenceRepository $absences,
        private readonly ServerFolderReadWait $folderReadWait,
        private readonly RenamedSeriesEnds $renamedSeries,
    ) {}

    /**
     * What the scan owes each media server for the libraries it fills. A scan reads it before
     * its first media-server phase and hands it to {@see recordMisses()} and {@see closeScan()}.
     * A dry run passes `$take` false and changes nothing. `$openedByWalk` are the rows the scan's
     * walk opened through {@see MediaServerLibraryFills::openLibraryOf()}, by library, and
     * `$walkedRoots` the roots its walk reached the end of, which decide whose first fill waits
     * for a later walk, as {@see MediaServerLibraryFills::open()} says.
     *
     * `$fence` holds the scan's folders, and a library that reaches outside it neither owes nor
     * closes anything, see {@see MediaServerLibraryFills::open()}.
     *
     * @param list<int> $changedFileIds
     * @param array<int, list<int>> $openedByWalk
     * @param list<string>|null $walkedRoots
     */
    public function openScan(ScanFence $fence, array $changedFileIds, bool $take, array $openedByWalk = [], ?array $walkedRoots = null): MediaServerScanFill
    {
        return $this->libraryFills->open($changedFileIds, $take, $openedByWalk, $walkedRoots, $fence);
    }

    /**
     * Records the libraries of the changed and owed files, and the others the fill names, as
     * settled with each server the scan read, once the scan has recorded its misses.
     *
     * @param list<int> $changedFileIds
     */
    public function closeScan(MediaServerScanFill $fill, array $changedFileIds): void
    {
        $this->libraryFills->close($fill, $changedFileIds);
    }

    /**
     * The rows due now, with the title paths each media-server connection reads for them.
     *
     * `$libraryScans` adds the rows whose library the server has scanned since they started
     * waiting, which costs a library listing per connection holding such rows. A plain scan
     * passes it, and the timed follow-up read does not. It also deletes each recorded answer
     * whose server now holds the title.
     *
     * A server whose type is in `$leftOut` takes no part in the caller's scan. Its rows and its
     * recorded answers stay as they are, and it is sent no request.
     *
     * `$timed` false leaves out the rows a timed read owes, which Finish Media Server Reads takes,
     * so Get Recent Changes from Managers and Servers settles the rows waiting on a library scan
     * alone.
     *
     * @param list<MediaServerService> $leftOut
     */
    public function due(bool $libraryScans = false, array $leftOut = [], bool $timed = true): MediaServerOwedReadBatch
    {
        return $this->dueInside(ScanFence::everyLibrary(), $libraryScans, $leftOut, $timed);
    }

    /**
     * The rows due now for a scan, as {@see due()} takes them with the library rows, of the
     * titles `$fence` holds alone. Every other row, the recorded answers of titles outside the
     * fence, and the titles a server linked again are left exactly as they are and sent no
     * request, so the next run that covers them reads them, as docs/LIBRARY_SCAN_CONTRACT.md "A
     * scan over selected paths stays inside them" says.
     *
     * @param list<MediaServerService> $leftOut
     */
    public function dueForScan(ScanFence $fence, array $leftOut = []): MediaServerOwedReadBatch
    {
        return $this->dueInside($fence, true, $leftOut);
    }

    /** @param list<MediaServerService> $leftOut */
    private function dueInside(ScanFence $fence, bool $libraryScans, array $leftOut, bool $timed = true): MediaServerOwedReadBatch
    {
        $readAt = DbClock::now();
        $due = $timed ? $this->repository->due($readAt)->log($this->resultHandler, __METHOD__) : null;
        $clockRows = array_values(array_filter(
            $due !== null && $due->isSuccess() ? $due->getValue() : [],
            static fn(array $row): bool => $fence->holds($row['title_path']),
        ));
        $services = $clockRows === [] && $leftOut === [] ? [] : $this->readableServicesById();
        $leftOutIds = array_keys(array_filter(
            $services,
            static fn(array $server): bool => in_array($server['service'], $leftOut, true),
        ));
        $clockRows = array_values(array_filter(
            $clockRows,
            static fn(array $row): bool => !in_array($row['connection_id'], $leftOutIds, true),
        ));
        $moved = [];
        $held = [];
        if ($libraryScans) {
            // A title a server linked again lies anywhere, and recording it asks the server about
            // its library, so a scan over selected paths leaves it for a scan of every library.
            if ($fence->coversEveryLibrary()) {
                $this->recordRelinkedTitles($leftOutIds);
                $this->absences->forgetListed($leftOutIds)->log($this->resultHandler, __METHOD__);
            }
            [$moved, $held] = $this->movedLibraryWaits($leftOutIds, $fence);
        }
        if ($clockRows === [] && $moved === []) {
            return $held === [] ? MediaServerOwedReadBatch::empty() : new MediaServerOwedReadBatch([], [], DbClock::now(), [], $held);
        }

        $services = $services === [] ? $this->readableServicesById() : $services;
        $paths = [];
        $titles = [];
        $files = [];
        foreach ($clockRows as $row) {
            $server = $services[$row['connection_id']] ?? null;
            if ($server !== null && self::canRead($server['scanRequests'], $server['watchStatus'], $row['app_change'])) {
                $paths[$server['service']->value][$server['key']][$row['title_path']] = true;
                $titles[$row['title_path']] = true;
                $files[$row['media_file_id']] = true;
            }
        }
        foreach ($moved as $row) {
            $server = $services[$row['connection_id']] ?? null;
            if ($server !== null) {
                $paths[$server['service']->value][$server['key']][$row['title_path']] = true;
                $titles[$row['title_path']] = true;
                $files[$row['media_file_id']] = true;
            }
        }

        $byService = [];
        foreach ($paths as $service => $connections) {
            foreach ($connections as $connectionKey => $titlePaths) {
                $byService[$service][$connectionKey] = array_map(strval(...), array_keys($titlePaths));
            }
        }
        $this->logger->verbose(sprintf(
            'Reading %s again for %s a media server had not listed, %s in all.',
            CountFormatter::withNoun(count($titles), 'title', 'titles'),
            CountFormatter::withNoun(count($files), 'file', 'files'),
            CountFormatter::withNoun(count($clockRows) + count($moved), 'read', 'reads'),
        ), LogCategory::forClass(self::class));

        return new MediaServerOwedReadBatch($clockRows, $byService, $readAt, $moved, $held);
    }

    /**
     * The batch with its library rows decided by the change feed of each connection in
     * `$namedByConnection`, which holds, by connection config key, the title folders that
     * connection's feed named when the scan read it up to the present. On such a connection a
     * row waiting on a library scan joins the scope when the feed named its file's title, whether
     * its library moved or not, because the feed names each item the server saved, and a row
     * whose library moved but whose title the feed did not name joins no scope: the settle counts
     * the server's scan for it with no read, and after
     * {@see SettingsRegistry::MEDIASERVER_OWED_READ_LIBRARY_SCANS} it ends as the server's answer.
     * A connection the map does not name keeps the rule of {@see due()}, and so does every timed
     * row. Deciding a connection twice gives the same batch. docs/LIBRARY_SCAN_CONTRACT.md "A server
     * that is not watching waits on its library's next scan" states the rule.
     *
     * @param array<string, list<string>> $namedByConnection
     */
    public function heedFeeds(MediaServerOwedReadBatch $batch, array $namedByConnection): MediaServerOwedReadBatch
    {
        if ($namedByConnection === [] || ($batch->libraryRows === [] && $batch->heldLibraryRows === [])) {
            return $batch;
        }
        $services = $this->readableServicesById();
        /** @var array<int, array<string, true>> $named connection id => the normalized title folders its feed named */
        $named = [];
        foreach ($services as $id => $server) {
            if (isset($namedByConnection[$server['key']])) {
                $named[$id] = array_fill_keys(array_map(PathNormalizer::normalize(...), $namedByConnection[$server['key']]), true);
            }
        }
        if ($named === []) {
            return $batch;
        }

        $libraryRows = [];
        $unread = $batch->unreadLibraryRows;
        foreach ($batch->libraryRows as $row) {
            if (!isset($named[$row['connection_id']]) || isset($named[$row['connection_id']][PathNormalizer::normalize($row['title_path'])])) {
                $libraryRows[] = $row;
            } else {
                $unread[] = $row;
            }
        }
        $held = [];
        foreach ($batch->heldLibraryRows as $row) {
            if (isset($named[$row['connection_id']][PathNormalizer::normalize($row['title_path'])])) {
                $libraryRows[] = $row;
            } else {
                $held[] = $row;
            }
        }

        $paths = $batch->titlePaths;
        foreach (array_keys($named) as $connectionId) {
            $server = $services[$connectionId];
            $titles = [];
            foreach ($batch->rows as $row) {
                if ($row['connection_id'] === $connectionId && self::canRead($server['scanRequests'], $server['watchStatus'], $row['app_change'])) {
                    $titles[$row['title_path']] = true;
                }
            }
            foreach ($libraryRows as $row) {
                if ($row['connection_id'] === $connectionId) {
                    $titles[$row['title_path']] = true;
                }
            }
            if ($titles === []) {
                unset($paths[$server['service']->value][$server['key']]);
                if (($paths[$server['service']->value] ?? null) === []) {
                    unset($paths[$server['service']->value]);
                }
            } else {
                $paths[$server['service']->value][$server['key']] = array_map(strval(...), array_keys($titles));
            }
        }
        if ($unread !== $batch->unreadLibraryRows) {
            $this->logger->verbose(self::unnamedLine(count($unread) - count($batch->unreadLibraryRows)), LogCategory::forClass(self::class));
        }

        return new MediaServerOwedReadBatch($batch->rows, $paths, $batch->readAt === '' ? DbClock::now() : $batch->readAt, $libraryRows, $held, $unread);
    }

    /**
     * Ties each clock row that has had every timed read to its library's scans, as a row is tied
     * after its last read, with no read of its own. Only a row an older build recorded, when the
     * rows were read six times, has had its third read and still waits for another, and no
     * follow-up reads it. It costs one indexed probe when none is left.
     */
    private function tieRowsPastTheirReads(): void
    {
        $rows = $this->repository->clockRowsPastTheirReads()->log($this->resultHandler, __METHOD__);
        if ($rows->isFailure() || $rows->getValue() === []) {
            return;
        }
        $tied = $this->tieSpentReadsToLibraryScans($rows->getValue(), $this->readableServicesById());
        $this->logger->verbose(sprintf(
            '%s had had every timed read Tabularr now gives a file a media server has not listed, so %s on a library scan.',
            CountFormatter::withNoun(count($rows->getValue()), 'waiting file', 'waiting files'),
            $tied === count($rows->getValue()) ? 'each waits' : CountFormatter::format($tied) . ' wait',
        ), LogCategory::forClass(self::class));
    }

    /**
     * The config keys of the connections whose pass read every page, from the stats a scoped
     * pass returns. A connection missing from the stats was not read.
     *
     * @param array<string, MediaServerSyncStats> $stats keyed by connection config key
     * @return list<string>
     */
    public static function readKeysOf(array $stats): array
    {
        $keys = [];
        foreach ($stats as $key => $stat) {
            if ($stat->getPagesFailed() === 0) {
                $keys[] = (string) $key;
            }
        }

        return $keys;
    }

    /**
     * Ends the row of each file the read listed, that is no longer live, whose connection
     * is off or held by the no-match check, or whose title lies under no library path that
     * names the connection. It moves the rest to their next read or, after the last, ties
     * them to their library's scans.
     *
     * Only a connection in `$readKeys` was read, see {@see readKeysOf()}. A row of any other
     * connection counts no read: a clock row tries again, and a library row waits as it was.
     * Every row that waits again moves to a time taken once for the whole batch, so the rows
     * one read covered fall due together and cost one follow-up read per delay step.
     *
     * A title the read found on a server that lists none of its waiting files is first sent
     * one scan request, see {@see rescanTitlesListingNoWaitingFile()}. The rows that waited on
     * a scan are settled by {@see settleLibraryWaits()}. A series whose files were renamed is then
     * judged and drawn again, see {@see RenamedSeriesEnds}.
     *
     * @param list<string> $readKeys
     */
    public function settle(MediaServerOwedReadBatch $batch, array $readKeys): void
    {
        $renamed = $this->renamedSeries->seriesOf(array_values(array_unique(array_column($batch->rows, 'media_file_id'))));
        $this->settleRows($batch, $readKeys);
        $this->renamedSeries->settled($renamed);
    }

    /** @param list<string> $readKeys */
    private function settleRows(MediaServerOwedReadBatch $batch, array $readKeys): void
    {
        $this->tieRowsPastTheirReads();
        if ($batch->rows === [] && $batch->libraryRows === [] && $batch->unreadLibraryRows === []) {
            return;
        }

        $services = $this->readableServicesById();
        $read = array_fill_keys($readKeys, true);
        // A row the change feed left unread counts the server's scan whatever the read did.
        $libraryRows = $batch->unreadLibraryRows;
        foreach ($batch->libraryRows as $row) {
            $server = $services[$row['connection_id']] ?? null;
            if ($server === null || isset($read[$server['key']])) {
                $libraryRows[] = $row;
            }
        }
        $this->settleLibraryWaits($libraryRows, $services);
        if ($batch->rows === []) {
            return;
        }
        $nextReadAt = $this->nextReadTimes($services);

        // A path that stopped naming the connection after the row was recorded is read by
        // nothing, because the pass narrows each connection to the paths that name it. Such a
        // row ends here, as one of a connection that is off does, rather than waiting out
        // reads that never happen and ending with a notice that it was not listed.
        // Library paths that cannot be read end nothing, so every row waits as it was.
        $policy = $this->libraryPathPolicy(__METHOD__);
        if ($policy === null) {
            return;
        }
        $bound = [];
        $served = [];
        $unread = [];
        $unserved = [];
        foreach ($batch->rows as $row) {
            $bound[$row['connection_id']] ??= FolderRoots::of($policy->pathsFor($row['connection_id']));
            $server = $services[$row['connection_id']] ?? null;
            if ($server === null
                || !self::canRead($server['scanRequests'], $server['watchStatus'], $row['app_change'])
                || !$bound[$row['connection_id']]->holds($row['title_path'])) {
                $unserved[] = $row;
            } elseif (isset($read[$server['key']])) {
                $served[] = $row;
            } else {
                $unread[] = $row;
            }
        }
        $this->rescanTitlesListingNoWaitingFile($served, $batch->readAt, $services);

        $settled = $this->repository->settle($served, array_fill_keys(array_keys($services), true), $nextReadAt['each'], $nextReadAt['by connection'])
            ->log($this->resultHandler, __METHOD__);
        if ($settled->isFailure()) {
            return;
        }
        $outcome = $settled->getValue();
        if ($unserved !== []) {
            $ended = $this->repository->settle($unserved, [], $nextReadAt['each'])->log($this->resultHandler, __METHOD__);
            if ($ended->isSuccess()) {
                $outcome['dropped'] += $ended->getValue()['dropped'];
            }
        }
        $retried = $this->retryUnread([...$unread, ...$outcome['unread']], $services);

        $tied = $this->tieSpentReadsToLibraryScans($outcome['spent'], $services);

        $this->logger->verbose(sprintf(
            'Media-server reads settled: %d listed, %d waiting, %s waiting on a library scan, %s given up, %s not read and tried again, %d ended because their connection no longer reads them.',
            $outcome['listed'],
            $outcome['waiting'],
            CountFormatter::format($tied),
            CountFormatter::format(count($outcome['spent']) - $tied),
            CountFormatter::format($retried),
            $outcome['dropped'],
        ), LogCategory::forClass(self::class));
    }

    /**
     * Records each changed file a media server of `$services` covers and has not listed, and
     * returns how many rows it wrote.
     *
     * A server covers a file when a library path bound to that connection holds it and a
     * folder of one of its libraries holds it too, so a music-only server records no video.
     * A server whose folders cannot be read keeps the library-path rule alone. A file that
     * accompanies the media, such as a sidecar subtitle, never gets a file row of its own, so
     * it is not recorded. A server the no-match check holds matched no file of any library,
     * so none of its misses is recorded. Each server also records the files `$fill` says it
     * owes. A file in a library the server fills for the first time is recorded only while the
     * server may not have scanned it, see
     * {@see filesTheServerHasNotScanned()}. A server no timed read can confirm, see
     * {@see canRead()}, records each miss waiting on the scan of the library that holds it.
     * `$onlyConnectionId` limits the record to that connection.
     *
     * @param list<int> $changedFileIds
     * @param list<MediaServerService> $services
     */
    public function recordMisses(array $changedFileIds, array $services, bool $appChange, ?MediaServerScanFill $fill = null, ?int $onlyConnectionId = null): int
    {
        $fill ??= MediaServerScanFill::everyLibraryFilled();
        if (($changedFileIds === [] && !$fill->owesAny()) || $services === []) {
            return 0;
        }

        // Library paths that cannot be read say no server covers a file, so nothing is recorded.
        $policy = $this->libraryPathPolicy(__METHOD__);
        if ($policy === null) {
            return 0;
        }
        $now = DbClock::now();
        $readable = $this->readableServicesById();
        // A server that waits before it reads the folder a library scan names is read after it,
        // so the read does not find the file unlisted and ask again, which Emby counts as a new
        // request and starts its wait over for.
        $waits = $this->folderReadWait->waits(array_values(array_map(static fn(array $server): string => $server['key'], $readable)));
        $firstReadAt = '';
        $written = 0;
        $fileIds = [];
        foreach ($readable as $connectionId => $server) {
            if (!in_array($server['service'], $services, true) || ($onlyConnectionId !== null && $onlyConnectionId !== $connectionId)) {
                continue;
            }
            $readAt = DbClock::fromTimestamp(time() + max(SettingsRegistry::MEDIASERVER_OWED_READ_DELAYS_SECONDS[0], $waits[$server['key']]));
            // The folders are keyed once for every file asked about, see FolderRoots.
            $bound = FolderRoots::of($policy->pathsFor($connectionId));
            if ($bound->isEmpty()) {
                continue;
            }
            $fileIdsToRead = array_values(array_unique([...$changedFileIds, ...$fill->owedFor($connectionId)]));
            if ($fileIdsToRead === []) {
                continue;
            }
            $files = $this->repository->undecoratedFiles($connectionId, $fileIdsToRead)->log($this->resultHandler, __METHOD__);
            if ($files->isFailure()) {
                continue;
            }
            $covered = array_values(array_filter(
                $files->getValue(),
                static fn(array $file): bool => $bound->holds($file['file_path']),
            ));
            $titlePaths = array_values(array_unique(array_column($covered, 'title_path')));
            $marks = null;
            $marksRead = false;
            $readMarks = function () use ($server, $titlePaths, &$marks, &$marksRead): ?array {
                if (!$marksRead) {
                    $marks = $this->sync->libraryMarks($server['connection'], $titlePaths);
                    $marksRead = true;
                }

                return $marks;
            };
            $late = [];
            if (!$appChange) {
                $split = $this->filesTheServerHasNotScanned($connectionId, $server, $covered, $fill, $readMarks);
                $covered = $split['kept'];
                $late = $split['late'];
                if ($split['answered'] !== []) {
                    $this->absences->record($connectionId, array_column($split['answered'], 'media_file_id'), $now)
                        ->log($this->resultHandler, __METHOD__);
                }
                $written += $this->recordUndecided($connectionId, $server, $split['undecided'], $now, $fileIds);
            }
            if ($covered === []) {
                continue;
            }
            if (!self::canRead($server['scanRequests'], $server['watchStatus'], $appChange)) {
                $written += $this->recordLibraryWaits($connectionId, $server, $covered, $readMarks(), $now, $appChange, $fileIds, $late);
                continue;
            }
            $heldFolders = $this->heldFolders->heldFolders($server['connection']);
            if ($heldFolders !== null) {
                $held = FolderRoots::of($heldFolders);
                $inBound = count($covered);
                $covered = array_values(array_filter(
                    $covered,
                    static fn(array $file): bool => $held->holds($file['file_path']),
                ));
                if (count($covered) < $inBound) {
                    $this->logger->debug(self::outsideLine($server['label'], $inBound - count($covered), $inBound), LogCategory::forClass(self::class));
                }
            }
            if ($covered === []) {
                continue;
            }
            $recorded = $this->repository->record($connectionId, $covered, $now, $readAt, $appChange)->log($this->resultHandler, __METHOD__);
            if ($recorded->isSuccess()) {
                $firstReadAt = $firstReadAt === '' ? $readAt : min($firstReadAt, $readAt);
                $written += $recorded->getValue();
                foreach ($covered as $file) {
                    $fileIds[$file['media_file_id']] = true;
                }
            }
        }

        if ($written > 0) {
            $this->logger->verbose(self::notListedLine(count($fileIds), $written, $firstReadAt), LogCategory::forClass(self::class));
            $this->renamedSeries->recorded(array_keys($fileIds));
        }

        return $written;
    }

    /**
     * The earliest readable title batch, or null when no readable row waits. It holds the
     * titles due first and those due within the coalescing window after them, and starts when
     * the last of those falls due. It queues nothing, because the follow-up duty launches the
     * task only once the batch is due.
     */
    public function nextFollowUp(): ?MediaServerFollowUpPlan
    {
        $any = $this->repository->anyWaiting()->log($this->resultHandler, __METHOD__);
        if ($any->isFailure() || !$any->getValue()) {
            return null;
        }
        $services = $this->readableServicesById();
        if ($services === []) {
            return null;
        }
        // A timed read confirms every row of a server asked to scan every change or watching
        // its folders, and only the rows for Tabularr's own changes of one asked to scan those,
        // as canRead() says. The plan is read as aggregates over those rows, because the
        // follow-up duty asks every 15 seconds in the background runner, and a first scan of a
        // large library leaves a row for every file a server has not listed yet.
        $anyIds = [];
        $appOnlyIds = [];
        foreach ($services as $connectionId => $server) {
            if (self::canRead($server['scanRequests'], $server['watchStatus'], false)) {
                $anyIds[] = $connectionId;
            } elseif (self::canRead($server['scanRequests'], $server['watchStatus'], true)) {
                $appOnlyIds[] = $connectionId;
            }
        }
        $firstDue = $this->repository->firstReadableDue($anyIds, $appOnlyIds)->log($this->resultHandler, __METHOD__);
        if ($firstDue->isFailure() || $firstDue->getValue() === '') {
            return null;
        }
        $first = DbClock::parse($firstDue->getValue()) ?? time();
        $lastDue = $this->repository->lastTitleDueBy(
            $anyIds,
            $appOnlyIds,
            DbClock::fromTimestamp($first + SettingsRegistry::MEDIASERVER_OWED_READ_COALESCE_SECONDS),
        )->log($this->resultHandler, __METHOD__);
        if ($lastDue->isFailure()) {
            return null;
        }
        $startAt = max($first, DbClock::parse($lastDue->getValue()) ?? $first);

        // The rows due by the plan's start, and those a clock set back left far ahead of now.
        $dueAt = DbClock::fromTimestamp($startAt);
        $clockNow = DbClock::now();
        $counts = $this->repository->dueCounts($anyIds, $appOnlyIds, $dueAt, $clockNow)->log($this->resultHandler, __METHOD__);
        if ($counts->isFailure() || $counts->getValue()['files'] === 0) {
            return null;
        }
        $paths = $this->repository->dueTitlePaths($anyIds, $appOnlyIds, $dueAt, $clockNow)->log($this->resultHandler, __METHOD__);
        if ($paths->isFailure() || $paths->getValue() === []) {
            return null;
        }
        $titlePaths = $paths->getValue();
        $summary = sprintf(
            '%s: %s in %s (%s). Read %d of %s.',
            implode(', ', array_map(static fn(int $id): string => $services[$id]['label'] ?? '', $counts->getValue()['connection_ids'])),
            CountFormatter::withNoun($counts->getValue()['files'], 'file', 'files'),
            CountFormatter::withNoun(count($titlePaths), 'title', 'titles'),
            basename($titlePaths[0]),
            $counts->getValue()['reads'] + 1,
            CountFormatter::format(count(SettingsRegistry::MEDIASERVER_OWED_READ_DELAYS_SECONDS)),
        );

        return new MediaServerFollowUpPlan($titlePaths, $summary, $startAt);
    }

    /**
     * Records the files of each title a server answered it did not hold and has linked since
     * while listing none of its files, so they wait for that server's next scan as a changed
     * file does. The server found the title at another folder, as after a rename, and its
     * answer is the one `forgetListed()` drops next. A connection of `$leftOutIds` records none.
     *
     * @param list<int> $leftOutIds
     */
    private function recordRelinkedTitles(array $leftOutIds): void
    {
        $relinked = $this->absences->relinkedTitleFiles()->log($this->resultHandler, __METHOD__);
        if ($relinked->isFailure()) {
            return;
        }
        foreach ($relinked->getValue() as $connectionId => $fileIds) {
            if (in_array($connectionId, $leftOutIds, true)) {
                continue;
            }
            $this->recordMisses($fileIds, MediaServerService::cases(), false, null, $connectionId);
        }
    }

    /**
     * Splits the covered files by whether the server may not have scanned them yet. A file in a
     * library the record names as settled before this scan is new to the server and kept. Any
     * other library is a first fill. A server that lists none of its files has not scanned them,
     * so they are kept. A server that lists some has scanned the library, so a file it left out
     * is its answer, unless the file is newer than the server's last scan of the library as the
     * walk that listed it read that scan, see {@see arrivedAfterTheLastScan()}, or the server
     * holds the file's title and lists none of
     * its files. The server then holds the title at another folder, as after a rename that keeps
     * the files' times, and its next scan finds them. A file the server's library state cannot
     * decide, because the listing or the state read failed, is undecided and waits for the next
     * listing. A file with no library, or that a failed database read cannot place, is kept.
     *
     * @param ReadableServer $server
     * @param list<CoveredFile> $covered
     * @param \Closure(): (array<string, MediaServerLibraryMark>|null) $readMarks the server's library marks, read once
     * @return array{kept: list<CoveredFile>, undecided: list<CoveredFile>, answered: list<CoveredFile>, late: array<int, true>}
     */
    private function filesTheServerHasNotScanned(int $connectionId, array $server, array $covered, MediaServerScanFill $fill, \Closure $readMarks): array
    {
        $kept = [];
        $undecided = [];
        $answered = [];
        $unscanned = [];
        /** @var array<int, true> $late the kept files newer than the walk's scan time, by id */
        $late = [];
        foreach ($covered as $file) {
            $libraryId = $file['library_id'];
            if ($libraryId === null || $fill->filledBefore($libraryId, $connectionId)) {
                $kept[] = $file;
                continue;
            }
            if (!isset($unscanned[$libraryId])) {
                $lists = $this->repository->listsAnyFileOf($connectionId, $libraryId)->log($this->resultHandler, __METHOD__);
                $unscanned[$libraryId] = $lists->isFailure() || !$lists->getValue();
            }
            if ($unscanned[$libraryId]) {
                $kept[] = $file;
                continue;
            }
            $marks = $readMarks();
            $holding = $marks === null ? null : self::libraryHolding($marks, $file['title_path']);
            if ($marks === null || ($holding !== null && !$marks[$holding]['state_read'])) {
                $undecided[] = $file;
            } elseif ($holding !== null && self::arrivedAfterTheLastScan($file['file_mtime'], $marks[$holding]['walked_through'])) {
                $kept[] = $file;
                $late[$file['media_file_id']] = true;
            } else {
                $answered[] = $file;
            }
        }
        $moved = 0;
        if ($answered !== []) {
            $held = $this->repository->titlesHeldWithNoFileListed($connectionId, array_values(array_unique(array_column($answered, 'title_path'))))
                ->log($this->resultHandler, __METHOD__);
            $heldPaths = $held->isSuccess() ? $held->getValue() : [];
            $stillAnswered = [];
            foreach ($answered as $file) {
                if (isset($heldPaths[$file['title_path']])) {
                    $kept[] = $file;
                    $moved++;
                } else {
                    $stillAnswered[] = $file;
                }
            }
            $answered = $stillAnswered;
        }
        if ($answered !== [] || $late !== [] || $moved > 0 || $undecided !== []) {
            $this->logger->debug(self::firstFillLine($server['label'], count($answered), count($late), $moved, count($undecided)), LogCategory::forClass(self::class));
        }

        return ['kept' => $kept, 'undecided' => $undecided, 'answered' => $answered, 'late' => $late];
    }

    /**
     * Whether a file's mtime is newer than the server's last scan of the library holding it,
     * less {@see SettingsRegistry::MEDIASERVER_FIRST_FILL_CLOCK_MARGIN_SECONDS}, as
     * {@see MediaServerScanTime::isNewerThanTheScan()} decides. The scan time is the one the
     * library's last complete walk read, because a scan the server finished after that walk
     * lists files the stored rows do not hold. No scan time answers no.
     */
    private static function arrivedAfterTheLastScan(int $fileMtime, ?int $scannedThrough): bool
    {
        return MediaServerScanTime::isNewerThanTheScan($fileMtime, $scannedThrough);
    }

    /**
     * The mark a library row waits from: the library's mark now, or for a first-fill file newer
     * than the walk's scan time the mark the walk stored. The live mark of such a file can hold
     * a server scan that already listed it, so waiting on it would wait for the scan after.
     *
     * @param MediaServerLibraryMark $library
     */
    private static function waitMark(array $library, bool $late): string
    {
        return $late && $library['walked_mark'] !== '' ? $library['walked_mark'] : $library['mark'];
    }

    /**
     * Records the first-fill files the server's library state could not decide, each waiting on
     * its library's next listing, which decides it as {@see filesTheServerHasNotScanned()} would
     * have. Returns how many rows it wrote.
     *
     * @param ReadableServer $server
     * @param list<CoveredFile> $files
     * @param array<int, true> $fileIds the files recorded so far, added to
     */
    private function recordUndecided(int $connectionId, array $server, array $files, string $now, array &$fileIds): int
    {
        if ($files === []) {
            return 0;
        }
        $rows = array_map(static fn(array $file): array => [
            'media_file_id'     => $file['media_file_id'],
            'title_path'        => $file['title_path'],
            'remote_library_id' => '',
            'library_mark'      => '',
            'scan_mark'         => '',
            'first_fill'        => true,
        ], $files);
        $recorded = $this->repository->recordLibraryWaits($connectionId, $rows, $now, false)->log($this->resultHandler, __METHOD__);
        if ($recorded->isFailure()) {
            return 0;
        }
        foreach ($files as $file) {
            $fileIds[$file['media_file_id']] = true;
        }
        $this->logger->verbose(sprintf(
            '%s did not give the state of a library this scan filled for the first time, so %s %s for its next listing.',
            LogText::name($server['label']),
            CountFormatter::withNoun(count($files), 'changed file', 'changed files'),
            count($files) === 1 ? 'waits' : 'wait',
        ), LogCategory::forClass(self::class));

        return $recorded->getValue();
    }

    /**
     * Records each covered file of a server no timed read can confirm, waiting on the scan of
     * the library that holds it, and returns how many rows it wrote. The library listing is
     * also the folder check, so a file no library holds is not recorded. A server that cannot
     * list its libraries records each file with no library, and the next listing places it.
     * A late first-fill file waits on the mark the library's walk stored, because a server scan
     * since that walk may list it already, and the next settle then reads it.
     *
     * @param ReadableServer $server
     * @param list<CoveredFile> $covered
     * @param array<string, MediaServerLibraryMark>|null $marks the server's libraries, null when it could not list them
     * @param array<int, true> $fileIds the files recorded so far, added to
     * @param array<int, true> $late the first-fill files newer than the walk's scan time, by id
     */
    private function recordLibraryWaits(int $connectionId, array $server, array $covered, ?array $marks, string $now, bool $appChange, array &$fileIds, array $late = []): int
    {
        $files = [];
        foreach ($covered as $file) {
            $libraryId = $marks === null ? '' : self::libraryHolding($marks, $file['title_path']);
            if ($libraryId !== null) {
                $files[] = [
                    'media_file_id'     => $file['media_file_id'],
                    'title_path'        => $file['title_path'],
                    'remote_library_id' => $libraryId,
                    'library_mark'      => $marks === null || $libraryId === '' ? '' : self::waitMark($marks[$libraryId], isset($late[$file['media_file_id']])),
                    'scan_mark'         => $marks === null || $libraryId === '' ? '' : $marks[$libraryId]['scan'],
                    'first_fill'        => false,
                ];
            }
        }
        if ($files === []) {
            return 0;
        }
        $recorded = $this->repository->recordLibraryWaits($connectionId, $files, $now, $appChange)->log($this->resultHandler, __METHOD__);
        if ($recorded->isFailure()) {
            return 0;
        }
        foreach ($files as $file) {
            $fileIds[$file['media_file_id']] = true;
        }
        if ($recorded->getValue() > 0) {
            $this->logger->verbose(sprintf(
                $marks === null
                    ? '%s neither watches its folders nor is asked to scan, and did not list its libraries, so %s it has not listed wait for its next listing.'
                    : '%s neither watches its folders nor is asked to scan, so %s it has not listed wait on its next library scan.',
                LogText::name($server['label']),
                CountFormatter::withNoun($recorded->getValue(), 'changed file', 'changed files'),
            ), LogCategory::forClass(self::class));
        }

        return $recorded->getValue();
    }

    /**
     * The library rows whose library the server has scanned since they started waiting, each
     * with the library's mark now, after ending the rows nothing can read any more.
     *
     * A row ends when its server lists the file or the file is gone, when its connection no
     * longer reads, when its title lies under no path bound to the connection, or when its
     * library no longer holds the title. A row older than
     * {@see SettingsRegistry::MEDIASERVER_OWED_READ_MAX_AGE_DAYS} ends as the server's answer.
     * A server that cannot list its libraries leaves its rows for the next scan. A row with no
     * library takes the one that holds its title, a row with no mark takes the first one the
     * server gives, and a first-fill row is decided from the library's state. The rows of
     * `$leftOutIds` are not read, and neither are the rows of a title outside `$fence`, which
     * stay exactly as they are, with no row ended and no library asked about. The second list
     * holds the rows whose library has not moved, with its mark now, which a change feed may
     * still name, see {@see heedFeeds()}.
     *
     * @param list<int> $leftOutIds
     * @return array{0: list<MovedLibraryWait>, 1: list<MovedLibraryWait>}
     */
    private function movedLibraryWaits(array $leftOutIds, ScanFence $fence): array
    {
        $any = $this->repository->anyLibraryWaits()->log($this->resultHandler, __METHOD__);
        if ($any->isFailure() || !$any->getValue()) {
            return [[], []];
        }
        if ($fence->coversEveryLibrary()) {
            $this->repository->forgetAnsweredLibraryWaits()->log($this->resultHandler, __METHOD__);
        }
        $waits = $this->repository->libraryWaits()->log($this->resultHandler, __METHOD__);
        if ($waits->isFailure() || $waits->getValue() === []) {
            return [[], []];
        }

        $services = $this->readableServicesById();
        // Library paths that cannot be read end no wait, so every row waits as it was.
        $policy = $this->libraryPathPolicy(__METHOD__);
        if ($policy === null) {
            return [[], []];
        }
        $now = time();
        $bound = [];
        $byConnection = [];
        $ended = [];
        $aged = [];
        foreach ($waits->getValue() as $row) {
            $connectionId = $row['connection_id'];
            if (in_array($connectionId, $leftOutIds, true) || !$fence->holds($row['title_path'])) {
                continue;
            }
            $bound[$connectionId] ??= FolderRoots::of($policy->pathsFor($connectionId));
            if (!isset($services[$connectionId])
                || !$bound[$connectionId]->holds($row['title_path'])) {
                $ended[] = $row;
            } elseif (self::aged($row['owed_at'], $now)) {
                $aged[] = $row;
            } else {
                $byConnection[$connectionId][] = $row;
            }
        }

        $moved = [];
        $held = [];
        $firstFillAnswered = [];
        foreach ($byConnection as $connectionId => $rows) {
            $marks = $this->sync->libraryMarks($services[$connectionId]['connection'], array_values(array_unique(array_column($rows, 'title_path'))));
            if ($marks === null) {
                continue;
            }
            foreach ($rows as $row) {
                $libraryId = $row['remote_library_id'] === '' ? self::libraryHolding($marks, $row['title_path']) : $row['remote_library_id'];
                $library = $libraryId === null ? null : ($marks[$libraryId] ?? null);
                if ($libraryId === null || $library === null || !in_array(trim($row['title_path']), $library['title_paths'], true)) {
                    $ended[] = $row;
                    continue;
                }
                if ($row['first_fill']) {
                    if (!$library['state_read']) {
                        continue;
                    }
                    if (self::arrivedAfterTheLastScan($row['file_mtime'], $library['walked_through'])) {
                        $this->repository->markLibraryScan($connectionId, $row['media_file_id'], $libraryId, 0, self::waitMark($library, true), $library['scan'])
                            ->log($this->resultHandler, __METHOD__);
                    } else {
                        $firstFillAnswered[] = $row;
                    }
                    continue;
                }
                $mark = $library['mark'];
                if ($row['remote_library_id'] === '' || $row['library_mark'] === '') {
                    $this->repository->markLibraryScan($connectionId, $row['media_file_id'], $libraryId, $row['reads'], $mark, $library['scan'])
                        ->log($this->resultHandler, __METHOD__);
                    continue;
                }
                if ($mark === '') {
                    continue;
                }
                if ($mark === $row['library_mark']) {
                    $held[] = [...$row, 'library_mark_now' => $mark, 'scan_mark_now' => $library['scan']];
                    continue;
                }
                $moved[] = [...$row, 'library_mark_now' => $mark, 'scan_mark_now' => $library['scan']];
            }
        }

        if ($ended !== []) {
            $this->repository->forgetRows($ended)->log($this->resultHandler, __METHOD__);
            $this->logger->verbose(sprintf(
                'Ended %s waiting on a library scan that no server can read any more.',
                CountFormatter::withNoun(count($ended), 'media-server read', 'media-server reads'),
            ), LogCategory::forClass(self::class));
        }
        if ($firstFillAnswered !== []) {
            $this->endAnswered($firstFillAnswered);
            $this->logger->verbose(self::endedFirstFillLine(count($firstFillAnswered)), LogCategory::forClass(self::class));
        }
        $this->endAged($aged, $services);
        if ($moved !== []) {
            $this->logger->verbose(self::movedLine(count($moved)), LogCategory::forClass(self::class));
        }

        return [$moved, $held];
    }

    /**
     * Settles the library rows a read covered. A row ends when the server now lists its file,
     * the file is gone or its connection no longer reads. A row whose answer cannot be read is
     * left as it was. Only a scan stamp that moved counts a scan, so a library that changed for
     * another reason, such as a label the app wrote, is read and counts nothing. A row whose
     * library the server has now scanned as often as
     * {@see SettingsRegistry::MEDIASERVER_OWED_READ_LIBRARY_SCANS} ends as the server's answer
     * that it holds no such file. Every other row waits from the library's mark now.
     *
     * @param list<MovedLibraryWait> $rows
     * @param array<int, ReadableServer> $services
     */
    private function settleLibraryWaits(array $rows, array $services): void
    {
        if ($rows === []) {
            return;
        }

        $ended = [];
        $spent = [];
        $listed = 0;
        $waiting = 0;
        foreach ($rows as $row) {
            if (!isset($services[$row['connection_id']])) {
                $ended[] = $row;
                continue;
            }
            $answered = $this->repository->isAnswered($row['connection_id'], $row['media_file_id'])->log($this->resultHandler, __METHOD__);
            if ($answered->isFailure()) {
                continue;
            }
            if ($answered->getValue()) {
                $ended[] = $row;
                $listed++;
                continue;
            }
            $scanned = self::scanMoved($row['scan_mark'], $row['scan_mark_now']);
            $scans = $row['reads'] + ($scanned ? 1 : 0);
            if ($scans >= SettingsRegistry::MEDIASERVER_OWED_READ_LIBRARY_SCANS) {
                $spent[] = $row;
                continue;
            }
            $this->repository->markLibraryScan(
                $row['connection_id'],
                $row['media_file_id'],
                $row['remote_library_id'],
                $scans,
                $row['library_mark_now'],
                $row['scan_mark_now'] !== '' ? $row['scan_mark_now'] : $row['scan_mark'],
            )->log($this->resultHandler, __METHOD__);
            $waiting++;
        }
        $this->repository->forgetRows($ended)->log($this->resultHandler, __METHOD__);
        $this->endAnswered($spent);

        foreach (self::groupByTitle($spent) as $group) {
            $row = $group['row'];
            $one = $group['count'] === 1;
            $this->logger->notice(sprintf(
                NameMark::fromStars('%s scanned the library holding "%s" %d times and did not list %s changed %s. *Scan & Update* reads %s.'),
                LogText::name($services[$row['connection_id']]['label'] ?? 'A media server'),
                LogText::path($row['title_path']),
                SettingsRegistry::MEDIASERVER_OWED_READ_LIBRARY_SCANS,
                CountFormatter::format($group['count']),
                $one ? 'file' : 'files',
                $one ? 'it' : 'them',
            ), LogCategory::forClass(self::class));
        }
        $this->logger->verbose(sprintf(
            'Media-server reads after a library scan settled: %d listed, %d waiting on the next scan, %d answered as not there.',
            $listed,
            $waiting,
            count($spent),
        ), LogCategory::forClass(self::class));
    }

    /**
     * Whether the server scanned the library between two of its scan stamps. A stamp is one or
     * more parts joined by `|`, as {@see MediaServerSyncAdapter::libraryScanStamp()} gives it, and
     * the server scanned when a part both stamps give differs. A part either stamp lacks, or holds
     * empty because the server could not give it, is not compared, so a row recorded when the
     * stamp had fewer parts compares the parts it has and counts no scan the server did not run.
     */
    private static function scanMoved(string $before, string $now): bool
    {
        if ($before === '' || $now === '') {
            return false;
        }
        $was = explode('|', $before);
        $is = explode('|', $now);
        for ($part = 0, $parts = min(count($was), count($is)); $part < $parts; $part++) {
            if ($was[$part] !== '' && $is[$part] !== '' && $was[$part] !== $is[$part]) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ties each row that spent its timed reads to the scans of the library that holds its
     * title, and returns how many it tied. A row whose server cannot list its libraries is tied
     * with no library, and the next listing places it. A row whose title no library holds ends
     * as the server's answer, with a notice, and Scan & Update reads its file.
     *
     * @param list<OwedRead> $spentRows
     * @param array<int, ReadableServer> $services
     */
    private function tieSpentReadsToLibraryScans(array $spentRows, array $services): int
    {
        if ($spentRows === []) {
            return 0;
        }

        $byConnection = [];
        foreach ($spentRows as $row) {
            $byConnection[$row['connection_id']][] = $row;
        }
        $tied = [];
        $ended = [];
        foreach ($byConnection as $connectionId => $rows) {
            $server = $services[$connectionId] ?? null;
            $marks = $server === null ? null
                : $this->sync->libraryMarks($server['connection'], array_values(array_unique(array_column($rows, 'title_path'))));
            foreach ($rows as $row) {
                $libraryId = $marks === null ? '' : self::libraryHolding($marks, $row['title_path']);
                if ($server === null || $libraryId === null) {
                    $ended[] = $row;
                    continue;
                }
                $tied[] = [
                    'connection_id'     => $connectionId,
                    'media_file_id'     => $row['media_file_id'],
                    'remote_library_id' => $libraryId,
                    'library_mark'      => $marks === null || $libraryId === '' ? '' : $marks[$libraryId]['mark'],
                    'scan_mark'         => $marks === null || $libraryId === '' ? '' : $marks[$libraryId]['scan'],
                ];
            }
        }

        $tiedCount = 0;
        if ($tied !== []) {
            $result = $this->repository->waitOnLibraryScans($tied, DbClock::now())->log($this->resultHandler, __METHOD__);
            $tiedCount = $result->isSuccess() ? count($tied) : 0;
            if ($result->isFailure()) {
                $ended = [...$ended, ...$tied];
            }
        }
        $this->endAnswered($ended);

        $endedKeys = [];
        foreach ($ended as $row) {
            $endedKeys[$row['connection_id'] . "\0" . $row['media_file_id']] = true;
        }
        foreach (self::groupByTitle($spentRows) as $group) {
            $row = $group['row'];
            $one = $group['count'] === 1;
            $waits = !isset($endedKeys[$row['connection_id'] . "\0" . $row['media_file_id']]);
            $message = sprintf(
                '%s did not list %s changed %s of "%s" after %d reads. %s',
                $services[$row['connection_id']]['label'] ?? 'A media server',
                CountFormatter::format($group['count']),
                $one ? 'file' : 'files',
                $row['title_path'],
                $row['reads'] + 1,
                $waits ? 'The next scans of its library are read for ' . ($one ? 'it' : 'them') . '.' : NameMark::fromStars('*Scan & Update* reads ') . ($one ? 'it' : 'them') . '.',
            );
            if ($waits) {
                $this->logger->verbose($message, LogCategory::forClass(self::class));
            } else {
                $this->logger->notice($message, LogCategory::forClass(self::class));
            }
        }

        return $tiedCount;
    }

    /**
     * Moves the clock rows whose read did not happen to one later try, and ends those older than
     * the age limit. The try waits as long as the oldest row has waited, from the first delay
     * up to the last, so a server that stays down is asked less and less often. Returns how many
     * rows it moved.
     *
     * @param list<OwedRead> $rows
     * @param array<int, ReadableServer> $services
     */
    private function retryUnread(array $rows, array $services): int
    {
        if ($rows === []) {
            return 0;
        }
        $delays = SettingsRegistry::MEDIASERVER_OWED_READ_DELAYS_SECONDS;
        $now = time();
        $aged = [];
        $retry = [];
        $waited = 0;
        foreach ($rows as $row) {
            if (self::aged($row['owed_at'], $now)) {
                $aged[] = $row;
                continue;
            }
            $retry[] = $row;
            $owedAt = DbClock::parse($row['owed_at']) ?? $now;
            $waited = max($waited, $now - $owedAt);
        }
        $this->endAged($aged, $services);
        if ($retry === []) {
            return 0;
        }
        $delay = min(max($waited, $delays[0]), $delays[count($delays) - 1]);
        $moved = $this->repository->retry($retry, DbClock::fromTimestamp($now + $delay))->log($this->resultHandler, __METHOD__);

        return $moved->isSuccess() ? count($retry) : 0;
    }

    /**
     * Ends rows older than {@see SettingsRegistry::MEDIASERVER_OWED_READ_MAX_AGE_DAYS} as the
     * server's answer, with a notice per title.
     *
     * @param list<OwedRead>|list<LibraryWait> $rows
     * @param array<int, ReadableServer> $services
     */
    private function endAged(array $rows, array $services): void
    {
        if ($rows === []) {
            return;
        }
        $this->endAnswered($rows);
        foreach (self::groupByTitle($rows) as $group) {
            $row = $group['row'];
            $one = $group['count'] === 1;
            $this->logger->notice(sprintf(
                NameMark::fromStars('%s gave no answer for %s changed %s of "%s" in %d days, so the wait ended. *Scan & Update* reads %s.'),
                LogText::name($services[$row['connection_id']]['label'] ?? 'A media server'),
                CountFormatter::format($group['count']),
                $one ? 'file' : 'files',
                LogText::path($row['title_path']),
                SettingsRegistry::MEDIASERVER_OWED_READ_MAX_AGE_DAYS,
                $one ? 'it' : 'them',
            ), LogCategory::forClass(self::class));
        }
    }

    /**
     * Ends the rows and records each title as one their server does not hold, which name
     * matching reads as that server's answer.
     *
     * @param list<array{connection_id: int, media_file_id: int}> $rows
     */
    private function endAnswered(array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $this->repository->forgetRows($rows)->log($this->resultHandler, __METHOD__);
        $byConnection = [];
        foreach ($rows as $row) {
            $byConnection[$row['connection_id']][] = $row['media_file_id'];
        }
        $now = DbClock::now();
        foreach ($byConnection as $connectionId => $fileIds) {
            $this->absences->record($connectionId, $fileIds, $now)->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * The rows grouped by connection and title, each group with its first row and its count.
     *
     * @template T of array{connection_id: int, title_path: string}
     * @param list<T> $rows
     * @return array<string, array{row: T, count: int}>
     */
    private static function groupByTitle(array $rows): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $key = $row['connection_id'] . "\0" . $row['title_path'];
            $groups[$key] ??= ['row' => $row, 'count' => 0];
            $groups[$key]['count']++;
        }

        return $groups;
    }

    /** Whether a row recorded at `$owedAt` is older than the age limit at `$now`. */
    private static function aged(string $owedAt, int $now): bool
    {
        $at = DbClock::parse($owedAt);

        return $at !== null && $at + SettingsRegistry::MEDIASERVER_OWED_READ_MAX_AGE_DAYS * 86_400 < $now;
    }

    /**
     * The id of the first library of `$marks` that holds the title, or null.
     *
     * @param array<string, MediaServerLibraryMark> $marks
     */
    private static function libraryHolding(array $marks, string $titlePath): ?string
    {
        foreach ($marks as $libraryId => $library) {
            if (in_array(trim($titlePath), $library['title_paths'], true)) {
                return (string) $libraryId;
            }
        }

        return null;
    }

    /**
     * The time each later read falls due, by its read count, from now: the fixed delay of
     * {@see SettingsRegistry::MEDIASERVER_OWED_READ_DELAYS_SECONDS}, and for a connection whose
     * server waits longer before it reads a folder, past that wait, because the read before may
     * have sent a library scan the server starts its wait over for.
     *
     * @param array<int, ReadableServer> $services
     * @return array{each: array<int, string>, 'by connection': array<int, array<int, string>>}
     */
    private function nextReadTimes(array $services): array
    {
        $now = time();
        $waits = $this->folderReadWait->waits(array_values(array_map(static fn(array $server): string => $server['key'], $services)));
        $each = [];
        $byConnection = [];
        foreach (SettingsRegistry::MEDIASERVER_OWED_READ_DELAYS_SECONDS as $reads => $delay) {
            if ($reads === 0) {
                continue;
            }
            $each[$reads] = DbClock::fromTimestamp($now + $delay);
            foreach ($services as $connectionId => $server) {
                if ($waits[$server['key']] > $delay) {
                    $byConnection[$connectionId][$reads] = DbClock::fromTimestamp($now + $waits[$server['key']]);
                }
            }
        }

        return ['each' => $each, 'by connection' => $byConnection];
    }

    /**
     * Every enabled media-server connection the no-match check does not hold, by its
     * `connections`-table id.
     *
     * @return array<int, ReadableServer>
     */
    private function readableServicesById(): array
    {
        $held = $this->unmatchedSyncs->listMisses()->log($this->resultHandler, __METHOD__);
        $heldKeys = $held->isSuccess() ? $held->getValue() : [];

        $watchStatuses = $this->folderWatchStatus->statuses();
        $serviceByKey = [];
        foreach (MediaServerService::cases() as $service) {
            foreach ($this->connectionRegistry->getEnabledConnections($service->value) as $connection) {
                if (!isset($heldKeys[$connection->id])) {
                    $serviceByKey[$connection->id] = [
                        'service'      => $service,
                        'label'        => $connection->name,
                        'key'          => $connection->id,
                        'scanRequests' => $connection->scanRequests,
                        'watchStatus'  => $watchStatuses[$connection->id] ?? FolderWatchStatus::Unknown,
                        'connection'   => $connection,
                    ];
                }
            }
        }
        if ($serviceByKey === []) {
            return [];
        }

        $ids = $this->repository->connectionIds(array_map(strval(...), array_keys($serviceByKey)))->log($this->resultHandler, __METHOD__);
        if ($ids->isFailure()) {
            return [];
        }
        $services = [];
        foreach ($ids->getValue() as $configKey => $connectionId) {
            $service = $serviceByKey[$configKey] ?? null;
            if ($service !== null) {
                $services[$connectionId] = $service;
            }
        }

        return $services;
    }

    /**
     * The connections a timed read can confirm a change on, by their `connections`-table ids, for a
     * change Tabularr made or for one a scan found, as {@see canRead()} says.
     *
     * @return list<int>
     */
    public function readableConnections(bool $appChange): array
    {
        return array_keys(array_filter($this->readableServicesById(), static fn(array $server): bool => self::canRead($server['scanRequests'], $server['watchStatus'], $appChange)));
    }

    /**
     * Reads a miss only when the server can learn about that change.
     * | Scan requests | Folder watch | App origin | Discovery origin |
     * |---|---|---|---|
     * | Off | Yes, Some, Unknown | Yes | Yes |
     * | Off | No | No | No |
     * | This App's Changes | Yes, Some, Unknown | Yes | Yes |
     * | This App's Changes | No | Yes | No |
     * | All Changes | Yes, Some, No, Unknown | Yes | Yes |
     * The no-match check excludes the connection before this rule.
     * An unasked server that does not watch lists a discovered change only after its next
     * library scan, so the miss waits on that scan rather than on the clock.
     */
    private static function canRead(ScanRequests $requests, FolderWatchStatus $watch, bool $appChange): bool
    {
        return $requests === ScanRequests::All
            || $watch !== FolderWatchStatus::No
            || ($appChange && $requests === ScanRequests::App);
    }

    /**
     * Sends one `Modified` request for each title a server's read found while it lists none
     * of the title's waiting files, and stamps the title's rows so the request is sent once.
     *
     * Jellyfin applies a scan request for a folder it does not know to the nearest item it
     * does, so a new series folder refreshes the library root. That creates the series with
     * no episodes, and only a request naming the series folder fills it. A row on its last
     * read sends nothing, because no read follows to see the result.
     *
     * A title the server does not hold at all is asked about too, from its second read on,
     * because the scan that found its files asks the server to scan their folder only as the
     * scan ends. A scan stopped before its end, by a restart or by Stop, never sends that
     * request, and the scan after it finds the files already indexed and sends none either, so
     * a server that does not watch its folders would list them only after its own next library
     * scan, which Plex does not run unless a person turns it on. The request goes only where a
     * scan would have sent it, to a server whose Scan Requests is All, or This App's Changes for
     * a change Tabularr made, and it is left out when the titles pass the cap a scan keeps, as a
     * scan leaves a bulk change to the server's own scanner.
     *
     * @param list<OwedRead> $rows the rows a read covered
     * @param array<int, ReadableServer> $services
     */
    private function rescanTitlesListingNoWaitingFile(array $rows, string $readAt, array $services): void
    {
        if ($readAt === '') {
            return;
        }

        $delays = SettingsRegistry::MEDIASERVER_OWED_READ_DELAYS_SECONDS;
        /** @var array<int, array<string, int>> $waiting connection id to title path to file count */
        $waiting = [];
        /** @var array<int, array<string, int>> $unheld the same, for the rows a scan would have asked about, past their first read */
        $unheld = [];
        foreach ($rows as $row) {
            $server = $services[$row['connection_id']] ?? null;
            if ($server === null || $server['scanRequests'] === ScanRequests::Off
                || !isset($delays[$row['reads'] + 1])) {
                continue;
            }
            $waiting[$row['connection_id']][$row['title_path']] = ($waiting[$row['connection_id']][$row['title_path']] ?? 0) + 1;
            if ($row['reads'] > 0 && ($server['scanRequests'] === ScanRequests::All || $row['app_change'])) {
                $unheld[$row['connection_id']][$row['title_path']] = ($unheld[$row['connection_id']][$row['title_path']] ?? 0) + 1;
            }
        }

        foreach ($waiting as $connectionId => $files) {
            $server = $services[$connectionId];
            $titles = $this->repository->titlesListingNoWaitingFile($connectionId, array_map(strval(...), array_keys($files)), $readAt)
                ->log($this->resultHandler, __METHOD__);
            if ($titles->isFailure() || $titles->getValue() === []) {
                continue;
            }
            $asked = $this->notifier->rescanTitlesFor($server['key'], $titles->getValue());
            if ($asked === []) {
                continue;
            }
            $this->repository->markRescanRequested($connectionId, $asked, DbClock::now())
                ->log($this->resultHandler, __METHOD__);
            foreach ($asked as $titlePath) {
                $count = $files[$titlePath] ?? 0;
                $this->logger->verbose(sprintf(
                    'Asked %s to scan "%s" again. It holds the title and lists none of its %s.',
                    LogText::name($server['label']),
                    LogText::path($titlePath),
                    CountFormatter::withNoun($count, 'changed file', 'changed files'),
                ), LogCategory::forClass(self::class));
            }
        }

        foreach ($unheld as $connectionId => $files) {
            $this->askAboutTitlesTheServerDoesNotHold($services[$connectionId], $connectionId, $files, $readAt);
        }
    }

    /**
     * Sends one `Modified` request for each title of `$files` that the read did not find on the
     * server at all, unless there are more of them than a scan asks about, and stamps their rows.
     * See {@see rescanTitlesListingNoWaitingFile()}.
     *
     * @param ReadableServer $server
     * @param array<string, int> $files title path to the count of its waiting files
     */
    private function askAboutTitlesTheServerDoesNotHold(array $server, int $connectionId, array $files, string $readAt): void
    {
        $titles = $this->repository->titlesTheServerDoesNotHold($connectionId, array_map(strval(...), array_keys($files)), $readAt)
            ->log($this->resultHandler, __METHOD__);
        if ($titles->isFailure() || $titles->getValue() === []) {
            return;
        }
        $cap = SettingsRegistry::MEDIA_SERVER_NOTIFY_STORM_CAP;
        if (count($titles->getValue()) > $cap) {
            $this->logger->verbose(sprintf(
                '%s does not hold %s whose changed files wait for it, which is more than the %d folders a scan asks a server to scan, so they are left to its own scanner.',
                LogText::name($server['label']),
                CountFormatter::withNoun(count($titles->getValue()), 'title', 'titles'),
                $cap,
            ), LogCategory::forClass(self::class));

            return;
        }
        $asked = $this->notifier->rescanTitlesFor($server['key'], $titles->getValue());
        if ($asked === []) {
            return;
        }
        $this->repository->markRescanRequested($connectionId, $asked, DbClock::now())
            ->log($this->resultHandler, __METHOD__);
        foreach ($asked as $titlePath) {
            $this->logger->verbose(sprintf(
                'Asked %s to scan "%s". It does not hold the title yet and lists none of its %s.',
                LogText::name($server['label']),
                LogText::path($titlePath),
                CountFormatter::withNoun($files[$titlePath] ?? 0, 'changed file', 'changed files'),
            ), LogCategory::forClass(self::class));
        }
    }

    /**
     * The media servers each library path names, or null when the library paths cannot be
     * read, which is logged.
     */
    private function libraryPathPolicy(string $origin): ?MediaServerPathPolicy
    {
        $read = $this->libraryPathCache->getAll()->log($this->resultHandler, $origin);

        return $read->isFailure() ? null : MediaServerPathPolicy::fromLibraryPathRows($read->getValue());
    }

    /** The line of the changed files on a scanned library whose titles the server's change feed did not name. */
    private static function unnamedLine(int $files): string
    {
        return sprintf(
            '%s %s on a library a media server has scanned since, but the server\'s change feed %s.',
            CountFormatter::withNoun($files, 'changed file', 'changed files'),
            $files === 1 ? 'waits' : 'wait',
            CountFormatter::noun($files, 'did not name its title, so it is not read and the scan counts toward its end', 'named none of their titles, so they are not read and the scan counts toward their end'),
        );
    }

    /** The line of the changed files of a server that lie outside its library folders. */
    private static function outsideLine(string $server, int $outside, int $inBound): string
    {
        return sprintf(
            '%s: %d of %s %s outside its library folders, so no read waits on %s.',
            LogText::name($server),
            $outside,
            CountFormatter::withNoun($inBound, 'changed file', 'changed files'),
            $outside === 1 ? 'lies' : 'lie',
            CountFormatter::noun($outside, 'it', 'them'),
        );
    }

    /** The line of the changed files not listed by a server yet, whose titles are read again. */
    private static function notListedLine(int $files, int $reads, string $from): string
    {
        return sprintf(
            '%s not listed by a media server yet, %s in all; %s read again from %s.',
            CountFormatter::withNoun($files, 'changed file', 'changed files'),
            CountFormatter::withNoun($reads, 'read', 'reads'),
            CountFormatter::noun($files, 'its title is', 'their titles are'),
            $from,
        );
    }

    /** The line of what a server's first scan of a library answered of the changed files that wait on it. */
    private static function firstFillLine(string $server, int $answered, int $late, int $moved, int $undecided): string
    {
        return sprintf(
            '%s: %s %s in a library this scan filled for the first time and the server has scanned, so no read waits on %s; %s newer than that scan %s, %s of titles the server holds at another folder %s, and %s %s for a library state the server did not give.',
            LogText::name($server),
            CountFormatter::withNoun($answered, 'changed file', 'changed files'),
            $answered === 1 ? 'lies' : 'lie',
            CountFormatter::noun($answered, 'it', 'them'),
            CountFormatter::format($late),
            $late === 1 ? 'waits' : 'wait',
            CountFormatter::format($moved),
            $moved === 1 ? 'waits' : 'wait',
            CountFormatter::format($undecided),
            $undecided === 1 ? 'waits' : 'wait',
        );
    }

    /** The line of the reads of a first fill that ended, because the server scanned the library and did not list their files. */
    private static function endedFirstFillLine(int $reads): string
    {
        return sprintf(
            'Ended %s of a first fill, because the server scanned the library after %s.',
            CountFormatter::withNoun($reads, 'media-server read', 'media-server reads'),
            CountFormatter::noun($reads, 'its file arrived and did not list it', 'their files arrived and did not list them'),
        );
    }

    /** The line of the changed files on a library a server scanned or changed since, whose titles are read again. */
    private static function movedLine(int $files): string
    {
        return sprintf(
            '%s %s on a library a media server has scanned or changed since, so %s read again.',
            CountFormatter::withNoun($files, 'changed file', 'changed files'),
            $files === 1 ? 'waits' : 'wait',
            CountFormatter::noun($files, 'its title is', 'their titles are'),
        );
    }
}

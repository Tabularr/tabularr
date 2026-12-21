<?php

declare(strict_types=1);

namespace App\MediaServer\Sync;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\Library\Libraries\LibraryScopeCoverage;
use App\Library\Scanner\ScanFence;
use App\MediaServer\Repositories\MediaServerLibraryFillRepository;

/**
 * Records which libraries a scan has settled with each media server, so a scan that dies before
 * its settle, or a server that comes after a library's first scan, leaves a record the next
 * scan works.
 *
 * Each server keeps its own row per library it serves. The walk opens a settled library's rows
 * before its first write into that library, through {@see openLibraryOf()}, and the scan closes
 * the rows of each server it read once {@see MediaServerOwedReads::recordMisses()} has run. A
 * served library with live files and no row for a server was never settled with it, which is a
 * server added, turned back on or newly checked on a path after the library's first scan as much
 * as an interrupted first scan. A row an earlier scan left open means that scan died after
 * writing there. The next scan reads such a library on that server alone and settles its files:
 * the roots and every live file of a library with no row, and the title folders of the files
 * added since the last settle of an open one. The record also decides a first fill: a library
 * with no row for a server is one, however many files an interrupted scan already added to it.
 *
 * A library whose first scan was cut off after its walk began waits for the scan that walks it.
 * While a path of it has started its first scan and not finished it, a scan whose own walk does
 * not reach the end of that path reads neither the library's owed files nor its roots, and closes
 * nothing of it, because the files the cut-off walk had not reached, and the music tracks only a
 * finished scan builds, are not there for the servers' answers to land on. That scan still reads
 * its own changed files on every server, so its new items wait for nothing.
 *
 * A server's first fill of a library closes only when its pass read a server library that lies
 * over that library's folders. A pass that read none, because the server lists no library there,
 * as a wrong path mapping does, or lists no library at all, leaves the fill open and counts the
 * scan in `runtime.mediaserver_library_fill_tries`. The fill stays open for
 * {@see SettingsRegistry::MEDIASERVER_EMPTY_FILL_RETRIES} more scans, and the scan after them
 * closes it with a warning on the Events page that names the server and the library, so the
 * person is told once rather than every scan searching again. See {@see close()}.
 */
class MediaServerLibraryFills
{
    public function __construct(
        private readonly MediaServerLibraryFillRepository $repository,
        private readonly LibraryRepository                $libraryRepository,
        private readonly ResultHandler                    $resultHandler,
        private readonly LoggerInterface                  $logger,
        private readonly ConnectionRegistry               $connectionRegistry,
    ) {}

    /**
     * Opens the rows of the settled library holding the file, before the walk's first write
     * into that library, so a scan that dies after that write leaves its records open and every
     * other library's closed. A row an earlier scan left open keeps its time. Returns the
     * connections whose row this call opened, by library, which the scan does not owe itself.
     *
     * @return array<int, list<int>>
     */
    public function openLibraryOf(string $filePath): array
    {
        $opened = $this->repository->openLibraryOf($filePath, DbClock::now())->log($this->resultHandler, __METHOD__);

        return $opened->isSuccess() ? $opened->getValue() : [];
    }

    /**
     * Forgets the records of the pairs, so each server's next scan reads the library for the
     * first time. A save that makes a server serve a library calls it, because a server that
     * served the library before may have missed what changed while it did not.
     *
     * @param array<int, list<int>> $libraryIdsByConnection
     */
    public function forget(array $libraryIdsByConnection): void
    {
        if ($libraryIdsByConnection !== []) {
            $this->repository->forget($libraryIdsByConnection)->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * Gives each library a path moved to the record the server keeps of the libraries the path
     * left, and of its own when `own` says the server served it before: settled when every one
     * of them is, from the earliest settle and still open when one is open, and forgotten when
     * one is missing, so the next scan reads it as a first fill.
     *
     * @param list<array{connection_id: int, library_id: int, from: list<int>, own: bool}> $moves
     */
    public function carry(array $moves): void
    {
        foreach ($moves as $move) {
            $this->repository->carry($move['connection_id'], $move['library_id'], $move['from'], $move['own'])->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * The libraries each enabled media server serves, by connection id, with its config key and
     * type, and each library's config key by its id. Null when the record cannot be read.
     *
     * @return array<int, array{key: string, type: string, libraries: array<int, string>}>|null
     */
    public function served(): ?array
    {
        $served = $this->repository->servedLibraries()->log($this->resultHandler, __METHOD__);
        if ($served->isFailure()) {
            return null;
        }

        return $served->getValue();
    }

    /**
     * The live paths of each library that name each enabled media server, by connection id and
     * then library id. Null when they cannot be read.
     *
     * @return array<int, array<int, list<string>>>|null
     */
    public function servedPaths(): ?array
    {
        $paths = $this->repository->servedLibraryPaths()->log($this->resultHandler, __METHOD__);

        return $paths->isFailure() ? null : $paths->getValue();
    }

    /**
     * The paths {@see open()} will read on each media server for the libraries it has not
     * settled, keyed by config key, read before this scan's first write, so its progress bar can
     * price those reads. It writes nothing. A scan asks once, as its walk first returns, because
     * a library its own walk then opens would read as one an earlier scan left open.
     * `$walkRoots` are the folders the scan walks, null for every library, and a library whose
     * first scan that walk does not finish is left out, as {@see open()} leaves it, and so is a
     * library with a root outside the fence of a scan over selected paths.
     *
     * @param list<string>|null $walkRoots
     * @return array<string, list<string>>
     */
    public function unsettledScopePaths(?array $walkRoots = null, ?ScanFence $fence = null): array
    {
        $owing = $this->owingLibraries($walkRoots, $fence);
        if ($owing === null) {
            return [];
        }
        $pathCache = [];
        $byKey = [];
        foreach ($owing['libraries'] as $connectionId => $libraries) {
            $key = $owing['served'][$connectionId]['key'] ?? '';
            $paths = $key === '' ? [] : $this->scopePaths($libraries, $pathCache);
            if ($paths !== []) {
                $byKey[$key] = $paths;
            }
        }

        return $byKey;
    }

    /**
     * The files {@see open()} will owe each type of media server for the libraries it has not
     * settled, summed over the servers of each type and keyed by type, read before this scan's
     * first write, which price the unlisted-file check that asks each server about each of its
     * owed files. It writes nothing, and it reads the libraries {@see unsettledScopePaths()} reads.
     * The scan's own changed files are not counted here, because the walk has not found them yet.
     *
     * @param list<string>|null $walkRoots
     * @return array<string, int>
     */
    public function owedFileCounts(?array $walkRoots = null, ?ScanFence $fence = null): array
    {
        $owing = $this->owingLibraries($walkRoots, $fence);
        if ($owing === null) {
            return [];
        }
        $countCache = [];
        $byType = [];
        foreach ($owing['libraries'] as $connectionId => $libraries) {
            $type = $owing['served'][$connectionId]['type'] ?? '';
            if ($type === '') {
                continue;
            }
            foreach ($libraries as $libraryId => $since) {
                $count = $countCache[$libraryId . '|' . $since] ??= $this->repository->liveFileCount($libraryId, $since)->log($this->resultHandler, __METHOD__);
                if ($count->isSuccess()) {
                    $byType[$type] = ($byType[$type] ?? 0) + $count->getValue();
                }
            }
        }

        return array_filter($byType, static fn(int $files): bool => $files > 0);
    }

    /**
     * The libraries each media server has not settled that hold a file added since their settle,
     * by connection id and then library id with the time of that settle, '' for a library never
     * settled, beside the served libraries. A library whose first scan the walk of `$walkRoots`
     * does not finish is left out, and so is one with a root outside `$fence`, as {@see open()}
     * leaves them out. Null when the record cannot be read.
     *
     * @param list<string>|null $walkRoots
     * @return array{served: array<int, array{key: string, type: string, libraries: array<int, string>}>, libraries: array<int, array<int, string>>}|null
     */
    private function owingLibraries(?array $walkRoots, ?ScanFence $fence): ?array
    {
        $served = $this->repository->servedLibraries()->log($this->resultHandler, __METHOD__);
        $unfinished = $this->repository->unfinishedLibraries()->log($this->resultHandler, __METHOD__);
        if ($served->isFailure() || $unfinished->isFailure()) {
            return null;
        }
        $waiting = $this->librariesWaitingForTheirWalk($walkRoots) + $this->librariesOutside($served->getValue(), $fence);
        $outsideCache = [];
        $owing = [];
        foreach ($unfinished->getValue() as $connectionId => $libraries) {
            foreach ($libraries as $libraryId => $since) {
                if (isset($waiting[$libraryId])) {
                    continue;
                }
                $outside = $outsideCache[$libraryId . '|' . $since] ??= $this->repository->holdsFileOutside($libraryId, $since, [])->log($this->resultHandler, __METHOD__);
                if ($outside->isSuccess() && $outside->getValue()) {
                    $owing[$connectionId][$libraryId] = $since;
                }
            }
        }

        return ['served' => $served->getValue(), 'libraries' => $owing];
    }

    /**
     * Reads what the scan owes each media server for the files it changed. `$openedByWalk` are
     * the rows the walk opened, which were settled before it and owe nothing. A dry run passes
     * `$take` false and its settle writes nothing. A taken fill first forgets the rows of the
     * servers that no longer serve their library. A record that cannot be read counts every
     * library as settled and owes nothing.
     *
     * `$walkedRoots` are the roots this scan's walk reached the end of, with the roots it could not
     * open or found gone, null for a caller that counts every path as walked. A library the server
     * has not settled that holds a path whose first scan started and has not finished, at or below
     * none of those roots, waits: the scan owes none of its files, reads none of its paths, and
     * closes none of its records, so the scan that walks the path, or finds it unreachable, takes
     * the fill up. The scan's own changed files there are read as any changed file is.
     *
     * `$fence` is the fence of a scan over selected paths, or null for a scan of every library.
     * A library with a root outside it waits in the same way, because its record stands for
     * titles the scan does not read, and the settle closes the record of no such library, as
     * docs/LIBRARY_SCAN_CONTRACT.md "A scan over selected paths stays inside them" says.
     *
     * @param list<int> $changedFileIds
     * @param array<int, list<int>> $openedByWalk connection ids by library
     * @param list<string>|null $walkedRoots
     */
    public function open(array $changedFileIds, bool $take, array $openedByWalk = [], ?array $walkedRoots = null, ?ScanFence $fence = null): MediaServerScanFill
    {
        if ($take) {
            $this->repository->forgetUnserved()->log($this->resultHandler, __METHOD__);
        }
        $served = $this->repository->servedLibraries()->log($this->resultHandler, __METHOD__);
        $filled = $this->repository->filledLibraries()->log($this->resultHandler, __METHOD__);
        $unfinished = $this->repository->unfinishedLibraries()->log($this->resultHandler, __METHOD__);
        if ($served->isFailure() || $filled->isFailure() || $unfinished->isFailure()) {
            return MediaServerScanFill::everyLibraryFilled();
        }

        $waitingLibraries = $this->librariesWaitingForTheirWalk($walkedRoots) + $this->librariesOutside($served->getValue(), $fence);
        $changed = array_fill_keys($changedFileIds, true);
        $openedHere = [];
        foreach ($openedByWalk as $libraryId => $connectionIds) {
            foreach ($connectionIds as $connectionId) {
                $openedHere[$connectionId][$libraryId] = true;
            }
        }
        $outsideCache = [];
        $idsCache = [];
        $pathCache = [];
        $owed = [];
        $fileLibraries = [];
        $scopePaths = [];
        $closedAtSettle = [];
        $recoveredLibraries = [];
        $waiting = [];
        $owedCount = 0;
        foreach ($unfinished->getValue() as $connectionId => $libraries) {
            $recovered = [];
            $read = [];
            foreach ($libraries as $libraryId => $since) {
                if (isset($openedHere[$connectionId][$libraryId])) {
                    continue;
                }
                if (isset($waitingLibraries[$libraryId])) {
                    $waiting[$connectionId][$libraryId] = true;
                    continue;
                }
                $outside = $outsideCache[$libraryId . '|' . $since] ??= $this->repository->holdsFileOutside($libraryId, $since, $changed)->log($this->resultHandler, __METHOD__);
                if ($outside->isFailure()) {
                    continue;
                }
                if (!$outside->getValue()) {
                    $read[] = $libraryId;
                    continue;
                }
                $ids = $idsCache[$libraryId . '|' . $since] ??= $this->repository->liveFileIds($libraryId, $since)->log($this->resultHandler, __METHOD__);
                if ($ids->isFailure()) {
                    continue;
                }
                $recovered[$libraryId] = $since;
                $recoveredLibraries[$libraryId] = true;
                $read[] = $libraryId;
                foreach ($ids->getValue() as $id) {
                    if (!isset($changed[$id])) {
                        $owed[$connectionId][] = $id;
                        $fileLibraries[$id] = $libraryId;
                        $owedCount++;
                    }
                }
            }
            $paths = $this->scopePaths($recovered, $pathCache);
            if ($paths !== []) {
                $scopePaths[$connectionId] = $paths;
            }
            if ($read !== []) {
                $closedAtSettle[$connectionId] = $read;
            }
        }
        foreach ($openedHere as $connectionId => $libraries) {
            $closedAtSettle[$connectionId] = array_values(array_unique([...($closedAtSettle[$connectionId] ?? []), ...array_keys($libraries)]));
        }
        if ($recoveredLibraries !== []) {
            $this->logger->verbose(sprintf(
                '%s %s no media-server settle, so this scan reads %s from %s.',
                CountFormatter::withNoun(count($recoveredLibraries), 'library', 'libraries'),
                count($recoveredLibraries) === 1 ? 'has' : 'have',
                CountFormatter::withNoun($owedCount, 'owed file read', 'owed file reads'),
                CountFormatter::withNoun(count($scopePaths), 'media server', 'media servers'),
            ), LogCategory::forClass(self::class));
        }
        $waitingCount = count(array_unique(array_merge([], ...array_values(array_map(array_keys(...), $waiting)))));
        if ($waitingCount > 0) {
            $this->logger->verbose(sprintf(
                '%s %s a path whose first scan has not finished, so this scan reads only its own changed files there on the media servers, and the scan that walks those paths to the end reads the rest.',
                CountFormatter::withNoun($waitingCount, 'library', 'libraries'),
                $waitingCount === 1 ? 'has' : 'have',
            ), LogCategory::forClass(self::class));
        }

        return new MediaServerScanFill(
            $filled->getValue(),
            $owed,
            $scopePaths,
            $take,
            closedAtSettle: $closedAtSettle,
            served: $served->getValue(),
            fileLibraries: $fileLibraries,
            libraryRoots: $this->servedRoots($served->getValue()),
            waiting: $waiting,
            heldWhole: $fence === null || $fence->coversEveryLibrary() ? null : $this->librariesHeldWhole($served->getValue(), $fence),
        );
    }

    /**
     * The served libraries with a root outside the fence of a scan over selected paths, as a set
     * of ids, and none when the fence holds every library.
     *
     * @param array<int, array{key: string, type: string, libraries: array<int, string>}> $served
     * @return array<int, true>
     */
    private function librariesOutside(array $served, ?ScanFence $fence): array
    {
        if ($fence === null || $fence->coversEveryLibrary()) {
            return [];
        }
        $held = $this->librariesHeldWhole($served, $fence);
        $outside = [];
        foreach ($served as $server) {
            foreach (array_keys($server['libraries']) as $libraryId) {
                if (!isset($held[$libraryId])) {
                    $outside[$libraryId] = true;
                }
            }
        }

        return $outside;
    }

    /**
     * The served libraries whose every root the fence holds, as a set of ids. A library whose
     * roots cannot be read is not held.
     *
     * @param array<int, array{key: string, type: string, libraries: array<int, string>}> $served
     * @return array<int, true>
     */
    private function librariesHeldWhole(array $served, ScanFence $fence): array
    {
        $held = [];
        foreach ($this->servedRoots($served) as $libraryId => $roots) {
            if ($fence->holdsAll($roots)) {
                $held[$libraryId] = true;
            }
        }

        return $held;
    }

    /**
     * The libraries holding a path whose first scan started and has not finished, at or below
     * none of `$walkedRoots`, as a set of ids. Null roots count every path as walked, and a
     * record that cannot be read holds no library back, so the scan reads as it did before.
     *
     * @param list<string>|null $walkedRoots
     * @return array<int, true>
     */
    private function librariesWaitingForTheirWalk(?array $walkedRoots): array
    {
        if ($walkedRoots === null) {
            return [];
        }
        $unfinished = $this->repository->unfinishedFirstScanPaths()->log($this->resultHandler, __METHOD__);
        if ($unfinished->isFailure()) {
            return [];
        }
        $waiting = [];
        foreach ($unfinished->getValue() as $libraryId => $paths) {
            foreach ($paths as $path) {
                $walked = array_filter($walkedRoots, static fn(string $root): bool => PathNormalizer::isAncestorOrEqualOnDisk($root, $path));
                if ($walked === []) {
                    $waiting[$libraryId] = true;
                    break;
                }
            }
        }

        return $waiting;
    }

    /**
     * The paths of each library a connection serves, by library id, which tell the settle which
     * library a failed page lies in. A read that fails gives none, so a failed page then keeps
     * every library of its connection open.
     *
     * @param array<int, array{key: string, type: string, libraries: array<int, string>}> $served
     * @return array<int, list<string>>
     */
    private function servedRoots(array $served): array
    {
        $libraryIds = [];
        foreach ($served as $server) {
            foreach (array_keys($server['libraries']) as $libraryId) {
                $libraryIds[$libraryId] = $libraryId;
            }
        }
        $roots = $this->repository->rootPathsByLibrary(array_values($libraryIds))->log($this->resultHandler, __METHOD__);

        return $roots->isSuccess() ? $roots->getValue() : [];
    }

    /**
     * The paths a media server reads for its owing libraries, each mapped to the time its owed
     * files start from. A library the server never settled gives its roots, because it owes
     * every live file. A library an earlier scan left open gives the title folders of the files
     * added since its settle, so a few owed files cost a read of their titles, and the server's
     * own scope dispatch still walks the library when that is cheaper.
     *
     * @param array<int, string> $owing
     * @param array<string, list<string>> $cache paths already read, by library and time
     * @return list<string>
     */
    private function scopePaths(array $owing, array &$cache): array
    {
        $paths = [];
        foreach ($owing as $libraryId => $since) {
            $cacheKey = $libraryId . '|' . $since;
            if (!isset($cache[$cacheKey])) {
                $titles = $since === '' ? null : $this->repository->titlePaths($libraryId, $since)->log($this->resultHandler, __METHOD__);
                if ($titles !== null && $titles->isSuccess()) {
                    $cache[$cacheKey] = $titles->getValue();
                } else {
                    $roots = $this->repository->rootPaths([$libraryId])->log($this->resultHandler, __METHOD__);
                    $cache[$cacheKey] = $roots->isSuccess() ? $roots->getValue() : [];
                }
            }
            $paths = [...$paths, ...$cache[$cacheKey]];
        }

        return array_values(array_unique($paths));
    }

    /**
     * Records as settled, for each connection the scan read, every library it serves that holds
     * one of the scan's changed files or one of its owed files, every library the walk opened
     * and every library it left unsettled that this scan read. A library whose fill waits for
     * the walk of its unfinished first scan stays as it was, and so does a library whose read
     * failed a page with the connection. A connection the fill keeps whole, a dry run's fill and
     * one that could not read the record write nothing back.
     *
     * A first fill whose pass read no server library over the library's folders, see
     * {@see MediaServerScanFill::readNothingOf()}, stays open and counts this scan, until the scan
     * that is {@see SettingsRegistry::MEDIASERVER_EMPTY_FILL_RETRIES} past the first closes it with
     * a warning. A count that cannot be written keeps the fill open.
     *
     * @param list<int> $changedFileIds
     */
    public function close(MediaServerScanFill $fill, array $changedFileIds): void
    {
        if (!$fill->taken || $fill->everyLibrary) {
            return;
        }
        $changedLibraries = [];
        if ($changedFileIds !== []) {
            $holding = $this->repository->librariesOf($changedFileIds)->log($this->resultHandler, __METHOD__);
            if ($holding->isFailure()) {
                return;
            }
            $changedLibraries = $holding->getValue();
        }
        $pairs = [];
        $readNothing = [];
        foreach ($fill->served as $connectionId => $server) {
            if (isset($fill->kept[$connectionId])) {
                continue;
            }
            $waiting = $fill->waiting[$connectionId] ?? [];
            $libraries = array_values(array_filter(
                array_unique([...$changedLibraries, ...($fill->closedAtSettle[$connectionId] ?? [])]),
                static fn(int $libraryId): bool => isset($server['libraries'][$libraryId]) && $fill->closes($libraryId, $connectionId) && !isset($waiting[$libraryId]),
            ));
            foreach ($libraries as $libraryId) {
                if ($fill->readNothingOf($libraryId, $connectionId)) {
                    $readNothing[$connectionId][] = $libraryId;
                } else {
                    $pairs[$connectionId][] = $libraryId;
                }
            }
        }
        foreach ($readNothing === [] ? [] : $this->closedAfterEmptyReads($readNothing, $fill) as $connectionId => $libraryIds) {
            $pairs[$connectionId] = [...$pairs[$connectionId] ?? [], ...$libraryIds];
        }
        if ($pairs !== []) {
            $this->repository->record($pairs, DbClock::now())->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * Counts this scan for each first fill whose pass read no server library over the library's
     * folders, and returns the ones whose count passed
     * {@see SettingsRegistry::MEDIASERVER_EMPTY_FILL_RETRIES}, which the settle closes after a
     * warning that names the server and the library. The others stay open for the next scan. A
     * count that cannot be written closes none.
     *
     * @param array<int, list<int>> $readNothing library ids by connection id
     * @return array<int, list<int>> the libraries to close, by connection id
     */
    private function closedAfterEmptyReads(array $readNothing, MediaServerScanFill $fill): array
    {
        $counted = $this->repository->countEmptyRead($readNothing, DbClock::now())->log($this->resultHandler, __METHOD__);
        if ($counted->isFailure()) {
            return [];
        }
        $names = $this->libraryRepository->loadNameMap();
        $closing = [];
        foreach ($counted->getValue() as $connectionId => $tries) {
            $key = $fill->served[$connectionId]['key'] ?? '';
            $connection = $this->connectionRegistry->getConnection($key);
            $server = $connection === null ? $key : ConnectionTypeCatalog::displayName($connection->name, $connection->type);
            foreach ($tries as $libraryId => $scans) {
                $library = $names[$libraryId] ?? ('#' . $libraryId);
                if ($scans <= SettingsRegistry::MEDIASERVER_EMPTY_FILL_RETRIES) {
                    $this->logger->verbose(sprintf(
                        '%s lists no library over the folders of the library "%s", so its first read of that library stays open, and the next scan asks it again. This was scan %d of %d.',
                        $server,
                        LogText::name($library),
                        $scans,
                        SettingsRegistry::MEDIASERVER_EMPTY_FILL_RETRIES + 1,
                    ), LogCategory::forClass(self::class));
                    continue;
                }
                $closing[$connectionId][] = $libraryId;
                $this->logger->warning(sprintf(
                    '%1$s listed no library over the folders of the library "%2$s" in %3$d scans in a row, so Tabularr stopped asking it about that library, and the details from %1$s stay empty there. Check on the Connections page that the path mapping of %1$s turns its folders into the folders of "%2$s", or add a library over those folders on the server, and then run Scan & Update on "%2$s".',
                    $server,
                    LogText::name($library),
                    $scans,
                ), LogCategory::forClass(self::class));
            }
        }

        return $closing;
    }

    /**
     * Records as settled, with each connection a forced pass read in full, every library it
     * serves whose every path the fence holds, for a run that changed no file, such as Get
     * Latest from Plex. A fence of every library holds them all. A connection that also failed a page
     * leaves the library that page lies in as it was, by `$failedFolders`, so the next plain scan
     * fills what this pass missed there, and one whose failed page lies in no library a walk
     * placed it in leaves every library as it was.
     *
     * @param list<string> $readKeys config keys of the connections read in full
     * @param list<string> $failedKeys config keys of the connections a pass failed to read
     * @param array<string, list<string>> $failedFolders the folders on this machine of the
     *        libraries whose read failed a page, by config key, as
     *        {@see MediaServerScanFill::afterReads()} takes them
     */
    public function closeReadUnder(array $readKeys, array $failedKeys, ScanFence $fence, array $failedFolders = []): void
    {
        $failedSet = array_fill_keys($failedKeys, true);
        $readSet = [];
        foreach ($readKeys as $key) {
            if (!isset($failedSet[$key])) {
                $readSet[$key] = [];
            }
        }
        foreach ($failedKeys as $key) {
            if (isset($failedFolders[$key])) {
                $readSet[$key] = $failedFolders[$key];
            }
        }
        if ($readSet === []) {
            return;
        }
        $served = $this->repository->servedLibraries()->log($this->resultHandler, __METHOD__);
        $libraries = $this->libraryRepository->listLibrariesWithPaths()->log($this->resultHandler, __METHOD__);
        if ($served->isFailure() || $libraries->isFailure()) {
            return;
        }
        $covered = LibraryScopeCoverage::covered($libraries->getValue(), $fence->paths());
        $pairs = [];
        foreach ($served->getValue() as $connectionId => $server) {
            if (!isset($readSet[$server['key']])) {
                continue;
            }
            $failed = LibraryScopeCoverage::touched($libraries->getValue(), $readSet[$server['key']]);
            $libraryIds = array_values(array_filter(
                array_keys($server['libraries']),
                static fn(int $libraryId): bool => isset($covered[$libraryId]) && !isset($failed[$libraryId]),
            ));
            if ($libraryIds !== []) {
                $pairs[$connectionId] = $libraryIds;
            }
        }
        if ($pairs !== []) {
            $this->repository->record($pairs, DbClock::now())->log($this->resultHandler, __METHOD__);
        }
    }
}

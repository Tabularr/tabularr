<?php

declare(strict_types=1);

namespace App\MediaServer\Notify;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Model\PathMapper;
use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionRunWatch;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ScanRequests;
use App\Core\Files\FileTypeService;
use App\Core\Files\FolderListing;
use App\Core\Files\FolderTimes;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\MediaManager\PathChanges;
use App\MediaServer\Repositories\MediaServerItemCopyRepository;
use App\MediaServer\Repositories\MediaServerLeftFolderRepository;
use App\MediaServer\Repositories\MediaServerTitleRepository;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;
use UnexpectedValueException;

/**
 * Best-effort, path-scoped notification of file changes to every media server.
 *
 * Library-path connection assignments are the targeting authority. Every outbound
 * path is translated through that connection's PathMapper, coalesced per directory,
 * and filtered by the connection's Scan Requests choice. Explicit rescan requests bypass that choice.
 *
 * The {@see MediaServerNotifyClient} of the connection's type builds the requests. They
 * leave through {@see RequestPacer}, which holds a minimum gap between consecutive requests
 * to one server, keyed on the server as {@see ServerKeys} names it and enforced across every
 * task worker on the machine, so a large batch cannot flood a media server. Only the requests are paced, and a read the
 * client makes to build them is not.
 *
 * A run's changes can owe a server one request after the last of them, such as a library scan of
 * a whole library. {@see beginRun()} and {@see endRun()} bound what is held, and a call made
 * outside an open run is a run of its own, so every rule of a run holds for it too. A {@see RemovalLedger} keeps it past the end of the process, and
 * {@see requestsOwedBy()} makes the requests of a run that was stopped. The ledger also keeps the title
 * folders each file of a run that asks connections to rescan leaves and goes to, from
 * {@see movingFiles()} before the file moves until the run asks about them, so a run that is stopped
 * after it moved a title has the library scans of its folders sent all the same.
 *
 * @phpstan-import-type MediaServerUpdate from MediaServerNotifyClient
 * @phpstan-import-type MediaServerItemRefresh from MediaServerNotifyClient
 * @phpstan-type MediaServerEvent = array{sourcePath: string, directory: string, type: MediaServerUpdateType, gone?: bool, arrived?: bool, left?: array{from: string, to: list<string>}, removed?: array<string, list<string>|null>, sidecarOnly?: bool, untimedFrom?: string, inPlace?: true}
 * @phpstan-type ScanLedgerBatch = array{connection: Connection, events: list<MediaServerEvent>, media: array<string, true>, sidecar: array<string, true>, unread: array<string, true>}
 */
class MediaServerNotifier
{
    private bool $runIsOpen = false;

    /** @var array<string, array<string, OwedRequest>> By server, then the client's key. */
    private array $owedAtRunEnd = [];

    /** What outlives this process, from the first file the run removes. */
    private ?RemovalLedger $ledger = null;

    private bool $ledgerRefused = false;

    /** @var array<string, bool> By folder, whether a removal there is written down. */
    private array $ledgered = [];

    /** Whether the open run asks connections to rescan, so the moves it makes are written down. */
    private bool $runAsksConnections = false;

    /**
     * The title folders the open run's files left and went to that are written down and not asked
     * about yet, by the two folders joined, and whether the run told Sonarr and Radarr of them.
     *
     * @var array<string, array{from: string, to: string, managersTold: bool, wholeFolder?: bool}>
     */
    private array $movesWritten = [];

    /** @var array<string, true> The title folders whose kept file records the open run wrote down. */
    private array $recordsKeptWritten = [];

    /** @var array<string, true> The title folders the open run changed files of in place, written down and not asked about yet. */
    private array $changesWritten = [];

    /** @var list<array{connections: list<string>, from: string, to: string}> The folders the open run's titles left whole, with the connections they were written down for. */
    private array $leftThisRun = [];

    /**
     * How many batches of requests failed in this process, so a change whose requests did not all
     * leave keeps its moves untold, and a run stopped while it sends them owes them still.
     */
    private int $batchesFailed = 0;

    /**
     * The folders this run removed, by the folder of each copy that stayed. A server lists the
     * removed files until it has scanned, so they count as copies when that folder goes too.
     *
     * @var array<string, array<string, true>>
     */
    private array $removedBeside = [];

    /** @var array<string, list<string>> The files this run removed, by the folder they were in. */
    private array $removedFromFolder = [];

    /**
     * The library scans of one folder each server was sent in the open run, by the server and the
     * client's key, so a run sends each one once and counts them against the cap.
     *
     * @var array<string, array<string, true>>
     */
    private array $sentThisRun = [];

    /** The path the first owed request is about, as the progress of the run's end names it. */
    private ?string $owedPath = null;

    /**
     * The requests of a run's end that a server did not take, by the server and the request's key,
     * while {@see askToScanTitles()} reads them, and null otherwise.
     *
     * @var array<string, LibraryScanAnswer>|null
     */
    private ?array $endAnswers = null;

    /**
     * What came of the folder {@see askToScanTitles()} asks about, with the requests held for the run's end.
     *
     * @var array{answer: LibraryScanAnswer, held: list<string>}|null
     */
    private ?array $asked = null;

    public function __construct(
        private readonly Config $config,
        private readonly RunOptions $runOptions,
        private readonly LibraryRegistry $libraryRegistry,
        private readonly ConnectionRegistry $connectionRegistry,
        private readonly MediaServerNotifyClients $notifyClients,
        private readonly RequestPacer $requestPacer,
        private readonly MediaServerItemCopyRepository $itemCopies,
        private readonly RemovalLedgers $ledgers,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
        private readonly ServerKeyReader $serverKeys,
        /**
         * The open run's watch, so a run tells no server it may not ask: one that did not answer
         * earlier in the run, or that the connection monitor holds unavailable. The run's message
         * names it once. Optional for the tests, and the container names it.
         */
        private readonly ?ConnectionRunWatch $runWatch = null,
        private readonly FolderTimes $folderTimes = new FolderTimes(),
        /**
         * The titles each server held at its last reading, which a client that
         * {@see MediaServerNotifyClient::readsHeldTitles()} is told of. Optional for the tests,
         * and the container names it. Without it no title counts as held.
         */
        private readonly ?MediaServerTitleRepository $heldTitles = null,
        /**
         * The folders titles left whole, for the servers that can go on listing a file there. Optional
         * for the tests, and the container names it. Without it no such folder is written down.
         */
        private readonly ?MediaServerLeftFolderRepository $leftFolders = null,
    ) {}

    /** Starts holding what the run's changes owe at its end, and forgets what an earlier run left. */
    public function beginRun(): void
    {
        $this->forgetRun();
        $this->runIsOpen = true;
    }

    /**
     * Says whether the open run asks connections to rescan, as its Ask Connections to Rescan option
     * or its plan says, which {@see movingFiles()} reads.
     */
    public function runAsksConnections(bool $asks): void
    {
        $this->runAsksConnections = $this->runIsOpen && $asks;
    }

    /** Whether the open run asks connections to rescan, which is true while no run is open. */
    public function asksConnections(): bool
    {
        return !$this->runIsOpen || $this->runAsksConnections;
    }

    /**
     * Writes down the title folder a file of the open run is about to leave and the one it goes to,
     * once for each two folders until the run asks about them, so a run that is stopped before it
     * asks still has their library scans sent, see {@see requestsOwedBy()}. `$byMediaManager` says
     * Sonarr or Radarr makes the move, so the finished run would not ask them to rescan. A run that
     * does not ask connections to rescan, and a dry run, write nothing.
     */
    public function movingFiles(string $source, string $destination, bool $isFolder, bool $byMediaManager): void
    {
        if (!$this->runIsOpen || !$this->runAsksConnections || $this->runOptions->isDryRun()) {
            return;
        }
        $source = PathNormalizer::normalize($source);
        $destination = PathNormalizer::normalize($destination);
        if ($source === '' || $destination === '') {
            return;
        }
        $from = $this->titleFolderOf($isFolder ? $source : dirname($source));
        $to = $this->titleFolderOf($isFolder ? $destination : dirname($destination));
        $key = $from . "\0" . $to;
        // A title folder renamed whole is written down as such, because the finished run sets its time for Plex.
        $wholeFolder = $isFolder && $from === $source && $to === $destination;
        if (isset($this->movesWritten[$key]) && ($byMediaManager || !$this->movesWritten[$key]['managersTold'])
            && (!$wholeFolder || ($this->movesWritten[$key]['wholeFolder'] ?? false))) {
            return;
        }
        if ($this->openLedger() === null) {
            return;
        }
        // A title folder that holds nothing yet gets all it holds from the run, as at the end of a
        // finished run where it holds nothing but what the run brought.
        $arrived = !PathNormalizer::equalsOnDisk($from, $to) && !self::holdsAnything($to);
        $this->ledger?->moving($from, $to, $arrived, !$byMediaManager, $wholeFolder);
        $this->movesWritten[$key] = ['from' => $from, 'to' => $to, 'managersTold' => false, 'wholeFolder' => $wholeFolder];
    }

    /**
     * Writes down the title folders that the files of a batch go between, with the files themselves, before
     * the first of them moves and on the disk, as {@see movingFiles()} writes the folders of each file as it
     * moves. A pair of folders written down already is left as it is, and each file that moves later finds
     * its pair written down.
     *
     * @param list<array{string, string}> $moves each file's path and the one it gets
     */
    public function movingFilesAhead(array $moves): void
    {
        if (!$this->runIsOpen || !$this->runAsksConnections || $this->runOptions->isDryRun()) {
            return;
        }
        $planned = [];
        foreach ($moves as [$source, $destination]) {
            $source = PathNormalizer::normalize($source);
            $destination = PathNormalizer::normalize($destination);
            if ($source === '' || $destination === '') {
                continue;
            }
            $from = $this->titleFolderOf(dirname($source));
            $to = $this->titleFolderOf(dirname($destination));
            $key = $from . "\0" . $to;
            if (isset($this->movesWritten[$key])) {
                continue;
            }
            $planned[$key] ??= ['from' => $from, 'to' => $to, 'arrived' => !PathNormalizer::equalsOnDisk($from, $to) && !self::holdsAnything($to), 'asksMediaManagers' => true, 'files' => []];
            $planned[$key]['files'][] = [$source, $destination];
        }
        if ($planned === [] || $this->openLedger() === null) {
            return;
        }
        $this->ledger?->planned(array_values($planned));
        foreach ($planned as $key => $move) {
            $this->movesWritten[$key] = ['from' => $move['from'], 'to' => $move['to'], 'managersTold' => false];
        }
    }

    /**
     * The run told Sonarr and Radarr of the moves out of or into the title folders that hold these
     * paths, so a stop of the run owes them to the media servers alone.
     *
     * @param list<string> $folders
     */
    public function mediaManagersTold(array $folders): void
    {
        $told = $this->changesIn($folders);
        foreach ($this->movesOutOfOrInto($folders) as $key => $move) {
            $told[$move['from']] = true;
            $told[$move['to']] = true;
            $this->movesWritten[$key]['managersTold'] = true;
        }
        if ($told !== []) {
            $this->ledger?->mediaManagersTold(array_map(strval(...), array_keys($told)));
        }
    }

    /**
     * Sends the requests for a change, and only once each of them left writes the moves out of or
     * into its title folders down as told, because a run stopped while the pacing holds a request
     * back has not told the servers yet, and what it owes is sent from outside it.
     *
     * @param list<MediaServerEvent>|(\Closure(): iterable<list<MediaServerEvent>>) $events
     * @param list<string> $folders
     */
    private function dispatchThenTell(array|\Closure $events, MediaServerSender $sender, array $folders): void
    {
        $failed = $this->batchesFailed;
        $this->dispatch($events, $sender);
        if ($this->batchesFailed === $failed) {
            $this->movesTold($folders);
        }
    }

    /**
     * Writes down that the open run kept what Sonarr or Radarr records for files of the title folder
     * that holds `$titlePath`, so a stop of the run leaves its rescan to Finish Stopped Renames, which
     * asks for it before it gives the records back. A run that does not ask connections to rescan,
     * and a dry run, write nothing.
     */
    public function recordsKept(string $titlePath): void
    {
        if (!$this->runIsOpen || !$this->runAsksConnections || $this->runOptions->isDryRun()) {
            return;
        }
        $titlePath = PathNormalizer::normalize($titlePath);
        if ($titlePath === '') {
            return;
        }
        $title = $this->titleFolderOf($titlePath);
        if (isset($this->recordsKeptWritten[$title]) || $this->openLedger() === null) {
            return;
        }
        $this->ledger?->recordsKept($title);
        $this->recordsKeptWritten[$title] = true;
    }

    /**
     * Writes down that the open run changed a file of the title folder that holds `$path` in place, once for
     * each title until the run asks about it, so a run stopped before it finished the title, as one stopped
     * between two seasons of a series is, still has the title asked about, see {@see requestsOwedBy()}. A
     * title whose files the run moves is written down by its moves already. A run that does not ask
     * connections to rescan, and a dry run, write nothing.
     */
    public function changingInPlace(string $path): void
    {
        if (!$this->runIsOpen || !$this->runAsksConnections || $this->runOptions->isDryRun()) {
            return;
        }
        $path = PathNormalizer::normalize($path);
        if ($path === '') {
            return;
        }
        $title = $this->titleFolderOf(is_dir(WindowsLongPath::forPhp($path)) ? $path : dirname($path));
        if (isset($this->changesWritten[$title]) || $this->movesOutOfOrInto([$title]) !== [] || $this->openLedger() === null) {
            return;
        }
        $this->ledger?->changedInPlace($title, true);
        $this->changesWritten[$title] = true;
    }

    /** The open run's ledger, started on its first line, or null where none could be. */
    private function openLedger(): ?RemovalLedger
    {
        if ($this->ledger === null && !$this->ledgerRefused) {
            $this->ledger = $this->ledgers->start();
            $this->ledgerRefused = $this->ledger === null;
        }

        return $this->ledger;
    }

    /** Whether a folder is there and lists anything. */
    private static function holdsAnything(string $folder): bool
    {
        $handle = @opendir(WindowsLongPath::forPhp($folder));
        if ($handle === false) {
            return false;
        }
        try {
            while (($entry = FolderListing::read($handle)) !== false) {
                if ($entry !== '.' && $entry !== '..') {
                    return true;
                }
            }
        } finally {
            closedir($handle);
        }

        return false;
    }

    /**
     * The run asked about the title folders that hold these paths, so the moves written down out
     * of or into each of them are told.
     *
     * @param list<string> $folders
     */
    private function movesTold(array $folders): void
    {
        $told = $this->changesIn($folders);
        $this->changesWritten = array_diff_key($this->changesWritten, $told);
        foreach ($this->movesOutOfOrInto($folders) as $key => $move) {
            $told[$move['from']] = true;
            $told[$move['to']] = true;
            unset($this->movesWritten[$key]);
        }
        $this->ledger?->movesTold(array_map(strval(...), array_keys($told)));
    }

    /**
     * The title folders written down as changed in place that hold these paths.
     *
     * @param list<string> $folders
     * @return array<string, true>
     */
    private function changesIn(array $folders): array
    {
        if ($this->changesWritten === []) {
            return [];
        }
        $titles = [];
        foreach ($folders as $folder) {
            $folder = PathNormalizer::normalize($folder);
            if ($folder !== '') {
                $titles[$this->titleFolderOf($folder)] = true;
            }
        }

        return array_intersect_key($titles, $this->changesWritten);
    }

    /**
     * The moves written down out of or into the title folders that hold these paths.
     *
     * @param list<string> $folders
     * @return array<string, array{from: string, to: string, managersTold: bool}>
     */
    private function movesOutOfOrInto(array $folders): array
    {
        if ($this->movesWritten === []) {
            return [];
        }
        $titles = [];
        foreach ($folders as $folder) {
            $folder = PathNormalizer::normalize($folder);
            if ($folder !== '') {
                $titles[$this->titleFolderOf($folder)] = true;
            }
        }

        return array_filter($this->movesWritten, static fn(array $move): bool => isset($titles[$move['from']]) || isset($titles[$move['to']]));
    }

    /** The path of a change that {@see endRun()} has a request for, or null when it has none. */
    public function pathOwedAtRunEnd(): ?string
    {
        return $this->owedPath ?? $this->ledger?->contents()->untold[0] ?? null;
    }

    /**
     * Writes down a file the run is about to remove, where a server is asked differently beside a
     * copy, so a run that is stopped before {@see afterDelete()} still has the file told.
     */
    public function removingFile(string $path): void
    {
        $file = PathNormalizer::normalize($path);
        if (!$this->runIsOpen || $file === '' || $this->runOptions->isDryRun()
            || !($this->ledgered[dirname($file)] ??= $this->asksAboutCopies(dirname($file)))) {
            return;
        }
        if ($this->ledger === null && !$this->ledgerRefused) {
            $this->ledger = $this->ledgers->start();
            $this->ledgerRefused = $this->ledger === null;
        }
        $this->ledger?->removed($file);
    }

    /** A file the run was to remove is at its place, because it came back or never went. */
    public function filePutBack(string $path): void
    {
        $this->ledger?->putBack(PathNormalizer::normalize($path));
    }

    private function forgetRun(): void
    {
        $this->runIsOpen = false;
        $this->owedAtRunEnd = [];
        $this->sentThisRun = [];
        $this->owedPath = null;
        $this->removedBeside = [];
        $this->removedFromFolder = [];
        $this->ledger?->release();
        $this->ledger = null;
        $this->ledgerRefused = false;
        $this->ledgered = [];
        $this->runAsksConnections = false;
        $this->movesWritten = [];
        $this->recordsKeptWritten = [];
        $this->changesWritten = [];
        $this->leftThisRun = [];
    }

    /**
     * Sends each owed request once. A run that failed before its {@see afterDelete()} owes the
     * requests for what it removed until then too. Before the first request that waits for a server
     * to list a moved title at its new folder, `$beforeWaits` is told how many of the owed requests
     * wait so and the name of the app that holds them, such as Plex, so a person sees what the run
     * waits for.
     *
     * @param (\Closure(int, string): void)|null $beforeWaits
     */
    public function endRun(?\Closure $beforeWaits = null): void
    {
        $contents = $this->ledger?->contents();
        $owed = $contents === null || $contents->untold === [] ? [] : $this->requestsForUntold($contents, false, $this->serverKeys->current());
        foreach ($this->owedAtRunEnd as $requests) {
            foreach ($requests as $request) {
                $owed[RemovalLedgerContents::requestKey($request->connectionId, $request->key)] = $request;
            }
        }
        $owed = self::oncePerServer($owed);
        $ledger = $this->ledger;
        $this->ledger = null;
        $left = $this->leftThisRun;
        $this->forgetRun();
        $gapMs = $owed === [] ? 0 : $this->config->settingInt('library.media_server_notify_gap_ms');
        $waiting = array_values(array_filter($owed, static fn(OwedRequest $request): bool => $request->waitsForListing));
        foreach ($owed as $request) {
            if ($beforeWaits !== null && $waiting !== [] && $request === $waiting[0]) {
                $type = $this->connectionRegistry->getConnection($request->connectionId)->type ?? '';
                $beforeWaits(count($waiting), ConnectionTypes::find($type)->label ?? $type);
            }
            try {
                $this->requestPacer->pace($request->server, $gapMs, function () use ($ledger, $request): void {
                    $answer = self::answerOf(($request->send)());
                    if ($this->endAnswers !== null && $answer !== LibraryScanAnswer::Sent) {
                        $this->endAnswers[$request->server . "\0" . $request->key] = $answer;
                    }
                    $ledger?->sent($request->connectionId, $request->key);
                });
            } catch (Throwable $e) {
                $name = $this->connectionRegistry->getConnection($request->connectionId)->name ?? $request->connectionId;
                $this->logger->error('Notification failed for ' . LogText::name($name) . ': ' . $e->getMessage(), LogCategory::forClass(self::class));
            }
        }
        $ledger?->finish();
        $this->askSoonAboutCopies($left);
    }

    /**
     * Has {@see LeftFolderDuty} ask each server soon about the folders the run's titles left, for the
     * titles alone one of whose videos has an identical copy, because only of such a video does a
     * server keep the old path. The run has sent its library scans by now.
     *
     * @param list<array{connections: list<string>, from: string, to: string}> $left
     */
    private function askSoonAboutCopies(array $left): void
    {
        foreach ($left as ['connections' => $connections, 'from' => $from, 'to' => $to]) {
            if (!$this->holdsACopiedVideo($from, $to)) {
                continue;
            }
            foreach ($connections as $connectionId) {
                $this->leftFolders?->askSoon($connectionId, $from)->log($this->resultHandler, __METHOD__);
            }
        }
    }

    private function holdsACopiedVideo(string $from, string $to): bool
    {
        $holds = $this->leftFolders?->holdsACopiedVideo($from, $to)->log($this->resultHandler, __METHOD__);

        return $holds !== null && $holds->isSuccess() && $holds->getValue();
    }

    /** A folder the server is not done with yet, which is asked about again only for a title with a copied video. */
    private function waitForLeftFolder(string $connectionId, string $from, string $to): void
    {
        $waits = $this->holdsACopiedVideo($from, $to) ? $this->leftFolders?->askAgain($connectionId, $from) : $this->leftFolders?->wait($connectionId, $from);
        $waits?->log($this->resultHandler, __METHOD__);
    }

    /**
     * What a run that was stopped still owes, from the ledger it left. What it removed goes to the
     * servers that are asked differently beside a copy, and no library folder is read for it, so a
     * folder whose files went counts as gone. What it moved goes to every server that holds the
     * title folders, as the library scans the finished run would have sent, see
     * {@see requestsForUntoldMoves()}.
     */
    public function requestsOwedBy(RemovalLedgerContents $contents): OwedRequests
    {
        $keys = $this->serverKeys->current();
        $owed = $this->requestsForUntold($contents, true, $keys, $isComplete);
        $owed += $this->requestsForUntoldMoves($contents, $keys, $movesComplete);
        $isComplete = $isComplete && $movesComplete;
        foreach ($contents->held as $held) {
            foreach ($this->connectionRegistry->getConnections() as $connection) {
                if ($connection->id !== $held['connectionId'] || !$connection->isUsable() || !$connection->scanRequests->includesAppChanges()) {
                    continue;
                }
                $baseUrl = $this->connectionRegistry->buildConnectionBaseUrl($connection);
                $client = $this->notifyClients->forType($connection->type);
                $send = $client?->atRunEnd($connection, $baseUrl, $held['key']);
                if ($client !== null && $send !== null) {
                    $isComplete = $isComplete && $client->requests($connection, $baseUrl, [], MediaServerSender::Deletion)->serverAnswered;
                    $owed[RemovalLedgerContents::requestKey($connection->id, $held['key'])] = new OwedRequest($keys->of($connection, $baseUrl), $connection->id, $held['key'], $send);
                }
            }
        }

        return new OwedRequests(self::oncePerServer($owed), $isComplete);
    }

    /**
     * The library scans of the title folders a stopped run moved files out of and into without
     * asking about them, as the finished run would have asked each server that holds them, and never
     * a metadata refresh. A title folder that holds only what the run brought is one the server does
     * not hold yet, as at the end of a finished run. The title folders it changed files of in place
     * and did not ask about get the library scan the finished run sends for a change in place, as a
     * run stopped between two seasons of a series leaves its title. Past
     * {@see SettingsRegistry::MEDIA_SERVER_NOTIFY_STORM_CAP} folders of one server, a folder that a
     * library scan of its whole library also reaches is left to that one library scan, as in a run.
     *
     * @param-out bool $isComplete Whether every server answered what its requests are made from.
     * @return array<string, OwedRequest> by {@see RemovalLedgerContents::requestKey()}
     */
    private function requestsForUntoldMoves(RemovalLedgerContents $contents, ServerKeys $keys, ?bool &$isComplete = null): array
    {
        $isComplete = true;
        $events = [];
        foreach ($contents->untoldMoves as $move) {
            $from = $move['from'];
            $to = $move['to'];
            if ($from !== '' && !PathNormalizer::equalsOnDisk($from, $to)) {
                $events[] = ['sourcePath' => $from, 'directory' => $from, 'type' => MediaServerUpdateType::Deleted, 'left' => ['from' => $from, 'to' => [$to]]];
            }
            $created = ['sourcePath' => $to, 'directory' => $to, 'type' => MediaServerUpdateType::Created, 'arrived' => $move['arrived']];
            // A title folder the run renamed whole gets what the finished run gives it before the library scan.
            if (($move['wholeFolder'] ?? false) && $from !== '' && $this->setOwedFolderTimes($to) === false) {
                $created['untimedFrom'] = $from;
            }
            $events[] = $created;
        }
        // Each names its title folder itself, whether or not it is there now, so a folder gone since the stop is
        // asked for nowhere rather than read as a file of the library's own folder.
        $changed = [];
        foreach ($contents->untoldChanges as $change) {
            $folder = PathNormalizer::normalize($change['folder']);
            if ($folder !== '') {
                $changed[] = ['sourcePath' => $folder, 'directory' => $folder, 'type' => MediaServerUpdateType::Modified, 'gone' => $this->isGone($folder), 'inPlace' => true];
            }
        }
        /** @var array<string, array<string, true>> $folders The library scans of one folder each server is owed, by the server. */
        $folders = [];
        $owed = $this->owedRequestsFor($events, MediaServerSender::MoveOrRename, $contents, $keys, $folders, $movesComplete);
        $owed += $this->owedRequestsFor($changed, MediaServerSender::ChangeInPlace, $contents, $keys, $folders, $changesComplete);
        $isComplete = $movesComplete && $changesComplete;

        return $owed;
    }

    /**
     * The requests of one kind of change a stopped run owes, as {@see requestsForUntoldMoves()} makes them.
     *
     * @param list<MediaServerEvent> $events
     * @param array<string, array<string, true>> $folders The library scans of one folder each server is owed so far, by the server.
     * @param-out bool $isComplete
     * @return array<string, OwedRequest>
     */
    private function owedRequestsFor(array $events, MediaServerSender $sender, RemovalLedgerContents $contents, ServerKeys $keys, array &$folders, ?bool &$isComplete = null): array
    {
        $isComplete = true;
        if ($events === []) {
            return [];
        }
        $owed = [];
        foreach ($this->batches([$events], false, false, null, $keys) as $batch) {
            $connection = $batch['connection'];
            $client = $this->notifyClients->forType($connection->type);
            if ($client === null) {
                continue;
            }
            $baseUrl = $this->connectionRegistry->buildConnectionBaseUrl($connection);
            $server = $keys->of($connection, $baseUrl);
            try {
                $built = $client->requests($connection, $baseUrl, $batch['updates'], $sender);
            } catch (Throwable $e) {
                $this->logger->error('Notification failed for ' . LogText::name($connection->name) . ': ' . $e->getMessage(), LogCategory::forClass(self::class));
                continue;
            }
            $isComplete = $isComplete && $built->serverAnswered;
            // The library scans of folders go first and the requests of the run's end after them,
            // because a metadata refresh of a moved title waits until Plex lists the title at its new
            // folder, which Plex does only once it has been sent the library scan of that folder.
            $requests = [];
            foreach ($built->now as $key => $send) {
                $whole = is_string($key) ? ($built->coveredBy[$key] ?? null) : null;
                if ($whole !== null && count($folders[$server] ?? []) >= SettingsRegistry::MEDIA_SERVER_NOTIFY_STORM_CAP) {
                    $wholeSend = $built->atRunEnd[$whole] ?? $client->atRunEnd($connection, $baseUrl, $whole);
                    if ($wholeSend !== null) {
                        $requests[$whole] ??= $wholeSend;
                        continue;
                    }
                }
                if (is_string($key)) {
                    $folders[$server][$key] = true;
                }
                $requests[$key] = $send;
            }
            $requests += $built->atRunEnd;
            foreach ($requests as $key => $send) {
                $requestKey = RemovalLedgerContents::requestKey($connection->id, (string) $key);
                if (!isset($contents->sent[$requestKey])) {
                    $owed[$requestKey] = new OwedRequest($server, $connection->id, (string) $key, $send);
                }
            }
        }

        return $owed;
    }

    /**
     * Two connections to one server ask it once for one thing.
     *
     * @param array<array-key, OwedRequest> $owed
     * @return list<OwedRequest>
     */
    private static function oncePerServer(array $owed): array
    {
        $once = [];
        foreach ($owed as $request) {
            $once[$request->server . "\0" . $request->key] ??= $request;
        }

        return array_values($once);
    }

    /**
     * The requests for the files no server was asked about, without those that left already.
     *
     * @param bool $takeAsGone Counts every folder whose files went as gone, without looking.
     * @param bool|null $isComplete Whether every server answered what its requests are made from.
     * @param-out bool $isComplete
     * @return array<string, OwedRequest> by {@see RemovalLedgerContents::requestKey()}
     */
    private function requestsForUntold(RemovalLedgerContents $contents, bool $takeAsGone, ServerKeys $keys, ?bool &$isComplete = null): array
    {
        $isComplete = true;
        $events = [];
        foreach ($contents->untold as $file) {
            $folder = dirname($file);
            $events[$folder] = ['sourcePath' => $folder, 'directory' => $folder, 'type' => MediaServerUpdateType::Deleted];
        }
        $files = $contents->untold;
        if ($takeAsGone) {
            foreach ($contents->told as $file) {
                if (isset($events[dirname($file)])) {
                    $files[] = $file;
                }
            }
        }
        $owed = [];
        foreach ($this->batches([$this->withRemovedFolders(array_values($events), $files, $takeAsGone)], false, false, null, $keys) as $batch) {
            $client = $this->notifyClients->forType($batch['connection']->type);
            if ($client === null || !$client->asksDifferentlyBesideACopy()) {
                continue;
            }
            $baseUrl = $this->connectionRegistry->buildConnectionBaseUrl($batch['connection']);
            try {
                $built = $client->requests($batch['connection'], $baseUrl, $batch['updates'], MediaServerSender::Deletion);
            } catch (Throwable $e) {
                $this->logger->error('Notification failed for ' . LogText::name($batch['connection']->name) . ': ' . $e->getMessage(), LogCategory::forClass(self::class));
                continue;
            }
            $isComplete = $isComplete && $built->serverAnswered;
            foreach ($built->now + $built->atRunEnd as $key => $send) {
                $requestKey = RemovalLedgerContents::requestKey($batch['connection']->id, (string) $key);
                if (!isset($contents->sent[$requestKey])) {
                    $owed[$requestKey] = new OwedRequest($keys->of($batch['connection'], $baseUrl), $batch['connection']->id, (string) $key, $send);
                }
            }
        }

        return $owed;
    }

    /**
     * Each change is told twice, as the folder its files left and the folder they went to, and a
     * server is sent a library scan of each.
     *
     * A folder renamed whole keeps its modified time, and Plex reads the subtitle files beside the
     * videos of a folder again in a library scan only when that time is newer than the one it
     * stored. So before the library scan, the folder each moved or renamed folder became, and every
     * folder inside it, takes the time of now, where a server on its library path has
     * {@see \App\Connections\Registry\ConnectionFolderTimes::LABEL} on. Where no such server
     * asks for it, or the time cannot be set, which a warning names, the library scan is sent all the
     * same, and the folder the title left goes with it as `untimedFrom`, so a server that reads those
     * subtitle files again only through a metadata refresh is sent one of that title alone once it
     * lists the title at its new folder. Every caller is a move or a rename Tabularr made or asked
     * Sonarr or Radarr for, because a folder another app renamed on its own reaches the servers
     * through {@see afterScanLedger()}, which sends at most a library scan.
     *
     * The changes are a list held whole, or {@see PathChanges} that give the files a page at a time, as
     * the end of a large move gives them. Each page's events are added to what each server is sent, which
     * is sent once every page is read, so a server is sent the same requests either way.
     *
     * @param list<array{kind: string, oldPath: string, newPath: string}>|PathChanges $pathChanges
     */
    public function afterMoveOrRename(array|PathChanges $pathChanges, bool $notify): void
    {
        $changes = $pathChanges instanceof PathChanges ? $pathChanges : PathChanges::of($pathChanges);
        $folders = $changes->changedFolders();
        if (!$notify) {
            $this->movesTold($folders);
            return;
        }

        /** @var array<string, bool> $heldBefore by title folder, whether it holds a file the changes did not bring */
        $heldBefore = [];
        $events = function () use ($changes, &$heldBefore): \Generator {
            foreach ($changes->pages() as $page) {
                $events = [];
                foreach ($page as $change) {
                    $oldPath = PathNormalizer::normalize($change['oldPath']);
                    $newPath = PathNormalizer::normalize($change['newPath']);
                    $isFolder = $change['kind'] === 'folder';
                    $newDirectory = $isFolder ? $newPath : dirname($newPath);
                    $newTitle = $this->titleFolderOf($newDirectory);
                    $timed = !$isFolder || $this->setFolderTimes($newPath);
                    $events[] = [
                        'sourcePath' => $oldPath,
                        'directory' => dirname($oldPath),
                        'type' => MediaServerUpdateType::Deleted,
                        'left' => ['from' => $isFolder ? $oldPath : dirname($oldPath), 'to' => [$newDirectory]],
                    ];
                    $created = [
                        'sourcePath' => $newPath,
                        'directory' => $newDirectory,
                        'type' => MediaServerUpdateType::Created,
                        // A title folder the change went to from another title's folder is one the server
                        // does not hold yet when it holds nothing but what the change brought, as a renamed
                        // title folder or a folder made for the move does. One that held files before is
                        // the server's to hold, as its last reading says. The disk does not change while the
                        // events are made, so each title folder is read once.
                        'arrived' => $newTitle !== $this->titleFolderOf($isFolder ? $oldPath : dirname($oldPath))
                            && !($heldBefore[$newTitle] ??= $this->holdsFilesNotBrought($newTitle, $changes)),
                    ];
                    if (!$timed) {
                        $created['untimedFrom'] = $oldPath;
                    }
                    $events[] = $created;
                }
                yield $events;
            }
        };

        $this->dispatchThenTell($events, MediaServerSender::MoveOrRename, $folders);
        foreach ($changes->folders() as $change) {
            $this->rememberLeftFolder(PathNormalizer::normalize($change['oldPath']), PathNormalizer::normalize($change['newPath']));
        }
    }

    /** Writes down the folder a whole title left, for each server that can go on listing a file there. */
    private function rememberLeftFolder(string $from, string $to): void
    {
        if ($this->leftFolders === null || $this->runOptions->isDryRun() || !$this->isTitleFolder($from) || !$this->isTitleFolder($to)) {
            return;
        }
        $connections = [];
        foreach ($this->connectionsForPath($to, false, false) as $connection) {
            if ($this->notifyClients->forType($connection->type)?->keepsLeftFolders() === true
                && $this->leftFolders->record($connection->id, $from, $to)->log($this->resultHandler, __METHOD__)->isSuccess()) {
                $connections[] = $connection->id;
            }
        }
        if ($connections === []) {
            return;
        }
        $left = ['connections' => $connections, 'from' => $from, 'to' => $to];
        if ($this->runIsOpen) {
            $this->leftThisRun[] = $left;
        } else {
            $this->askSoonAboutCopies([$left]);
        }
    }

    private function isTitleFolder(string $folder): bool
    {
        $title = $this->titleFolderHolding($folder);

        return $title !== null && PathNormalizer::equalsOnDisk($title, $folder);
    }

    /**
     * Sends one connection's server one library scan of a folder that a title left whole, so it drops
     * the old path of a file it goes on listing there. Every condition holds here or in
     * {@see MediaServerNotifyClient::dropLeftFolder()}: Tabularr moved the title, or asked Sonarr or
     * Radarr to, which the caller knows; the old folder is gone from the disk; the server lists every
     * file it lists there at the new folder too; and one folder of one of its libraries holds both.
     * Where one does not hold, nothing is sent. It is never a metadata refresh.
     *
     * @return bool whether the library scan was sent
     */
    public function dropLeftFolder(string $connectionId, string $from, string $to): bool
    {
        $connection = $this->connectionRegistry->getConnection($connectionId);
        $client = $connection === null ? null : $this->notifyClients->forType($connection->type);
        if ($this->runOptions->isDryRun()) {
            return false;
        }
        if ($connection === null || $client === null || !$client->keepsLeftFolders() || !$this->isTitleFolder($from) || !$this->isTitleFolder($to)
            || !in_array($connection, $this->connectionsForPath($to, false, false), true) || file_exists(WindowsLongPath::forPhp($from))) {
            $this->leftFolders?->forget($connectionId, $from)->log($this->resultHandler, __METHOD__);

            return false;
        }
        // Where the library folder does not answer, a folder that is not there is not known to be gone.
        $itemIds = $this->isGone($from) && !$this->isGone($to) ? $this->heldItemIds($connection, [$to]) : [];
        if ($itemIds === [] || ($this->runWatch !== null && !$this->runWatch->mayAsk($connection->id))) {
            $this->waitForLeftFolder($connectionId, $from, $to);

            return false;
        }

        return $this->inRun(fn(): bool => $this->sendForLeftFolder($connection, $client, $itemIds, $from, $to));
    }

    /** @param list<string> $itemIds */
    private function sendForLeftFolder(Connection $connection, MediaServerNotifyClient $client, array $itemIds, string $from, string $to): bool
    {
        $baseUrl = $this->connectionRegistry->buildConnectionBaseUrl($connection);
        $pacingKey = $this->serverKeys->current()->of($connection, $baseUrl);
        $mapper = new PathMapper($connection->pathMappings);
        $sent = false;
        $isAnswered = true;
        foreach ($mapper->toRemoteCandidates($from) as $remoteFrom) {
            foreach ($mapper->toRemoteCandidates($to) as $remoteTo) {
                $built = $client->dropLeftFolder($connection, $baseUrl, $itemIds, $remoteFrom, $remoteTo);
                $isAnswered = $isAnswered && $built->serverAnswered;
                foreach ($this->keptToTheRun($connection, $baseUrl, $pacingKey, $client, $built) as $request) {
                    $this->requestPacer->pace($pacingKey, $this->config->settingInt('library.media_server_notify_gap_ms'), static function () use ($request): void {
                        $request();
                    });
                }
                $sent = $sent || $built->now !== [];
            }
        }
        if ($sent || $isAnswered) {
            $this->leftFolders?->forget($connection->id, $from)->log($this->resultHandler, __METHOD__);
        } else {
            $this->waitForLeftFolder($connection->id, $from, $to);
        }

        return $sent;
    }

    /**
     * Whether the title folder holds a file that none of the paths a change brought is or holds, so
     * the folder was there before the change. It stops at the first such file, and walks the whole
     * folder only when everything in it came with the change. The changes answer for each file,
     * from the run's plan where they come in pages.
     */
    private function holdsFilesNotBrought(string $titleFolder, PathChanges $changes): bool
    {
        $folder = WindowsLongPath::forPhp($titleFolder);
        if (!is_dir($folder) || $changes->isNewPath($titleFolder)) {
            return false;
        }
        try {
            $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS));
            foreach ($entries as $entry) {
                if (!$entry instanceof \SplFileInfo || !$entry->isFile()) {
                    continue;
                }
                if (!$changes->brought($entry->getPathname(), $titleFolder)) {
                    return true;
                }
            }
        } catch (UnexpectedValueException $e) {
            $this->logger->verbose('Taken as new to the server, because it cannot be read: ' . LogText::path($titleFolder) . '. ' . $e->getMessage(), LogCategory::forClass(self::class));
        }

        return false;
    }

    /**
     * Sets the modified time of a folder the app moved or renamed, and of every folder inside it,
     * when a server on its library path asks for it, whatever that server's Scan Requests says,
     * because the server's own library scan reads the folder then too.
     *
     * @return bool Whether the folder now has a new time, which a dry run counts as set.
     */
    private function setFolderTimes(string $folder): bool
    {
        if ($this->runOptions->isDryRun()) {
            return true;
        }
        if (!array_any($this->connectionsForPath($folder, true, false), static fn(Connection $connection): bool => $connection->setsFolderTimes())) {
            return false;
        }
        $set = $this->folderTimes->setToNow($folder);
        if ($set->isFailure()) {
            $this->logger->warning($set->getMessage() . ' Plex is sent a metadata refresh of the title once it lists the title at its new folder, so it reads the subtitle files beside the moved videos again.', LogCategory::forClass(self::class));

            return false;
        }

        return true;
    }

    /**
     * Sets the modified time of the folder a stopped run renamed a title folder to, and of every folder
     * inside it, as {@see setFolderTimes()} does for a finished run, before the library scan the stopped run
     * owes is sent. True when it is set, false when no server on its library path allows it or it could not
     * be set, so the title is sent a metadata refresh of its own once the server lists it at the new folder,
     * and null when the folder is not there, because the run was stopped before it renamed the folder, which
     * owes the folder no time and the title no metadata refresh.
     */
    private function setOwedFolderTimes(string $folder): ?bool
    {
        if (!array_any($this->connectionsForPath($folder, true, false), static fn(Connection $connection): bool => $connection->setsFolderTimes())) {
            return false;
        }
        $set = $this->folderTimes->setToNow($folder);
        if ($set->isFileNotFoundFailure()) {
            return null;
        }
        if ($set->isFailure()) {
            $this->logger->warning($set->getMessage() . ' Plex is sent a metadata refresh of the title once it lists the title at its new folder, so it reads the subtitle files beside the moved videos again.', LogCategory::forClass(self::class));

            return false;
        }

        return true;
    }

    /**
     * Each title whose files took other episode numbers is told once, as a library scan of its
     * folder: Plex lists each renamed file under its new number after the scan alone (Plex
     * 1.43.6.11212, 2026-12-16).
     *
     * @param list<string> $titlePaths
     */
    public function afterRenumber(array $titlePaths): void
    {
        $this->dispatchThenTell(array_map(static fn(string $path): array => [
            'sourcePath' => PathNormalizer::normalize($path),
            'directory' => PathNormalizer::normalize($path),
            'type' => MediaServerUpdateType::Modified,
        ], $titlePaths), MediaServerSender::Renumber, $titlePaths);
    }

    /**
     * Each title whose waiting folders got their first `.ignore` file, which a version before that
     * file left them without, is told once, as a library scan of its folder, never a metadata
     * refresh, to each server that lists a file of such a folder, so it drops the copy it listed
     * before the update. Only Emby on Windows lists one, as
     * {@see MediaServerNotifyClient::listsFilesOfUnmarkedWaitingFolders()} says, so no other server is
     * sent anything. A server whose answer does not say which system it runs on is named in a notice
     * and sent nothing. The connection's Scan Requests choice applies as it does to the app's other
     * changes.
     *
     * @param list<string> $titlePaths
     * @return list<string> The names of the connections sent a library scan.
     */
    public function afterWaitingFoldersMarked(array $titlePaths): array
    {
        $events = [];
        foreach (array_unique(array_map(PathNormalizer::normalize(...), $titlePaths)) as $directory) {
            if ($directory !== '' && !$this->isGone($directory)) {
                $events[] = ['sourcePath' => $directory, 'directory' => $directory, 'type' => MediaServerUpdateType::Modified];
            }
        }
        if ($events === [] || $this->runOptions->isDryRun()) {
            return [];
        }
        $sent = [];
        foreach ($this->connectionRegistry->getConnections() as $connection) {
            if (!$connection->isUsable() || !$connection->scanRequests->includesAppChanges()) {
                continue;
            }
            $lists = $this->notifyClients->forType($connection->type)
                ?->listsFilesOfUnmarkedWaitingFolders($connection, $this->connectionRegistry->buildConnectionBaseUrl($connection));
            if ($lists === null && $this->notifyClients->forType($connection->type) !== null) {
                $this->logger->notice(
                    LogText::name($connection->name) . ' did not say which system it runs on, so it is sent no library scan of the titles whose waiting folders got their .ignore file.',
                    LogCategory::forClass(self::class),
                );
            }
            if ($lists === true) {
                $sent = [...$sent, ...$this->dispatch($events, MediaServerSender::WaitingFolderMarked, onlyConnectionId: $connection->id)];
            }
        }

        return $sent;
    }

    /** Whether any media server takes this app's changes to the path. */
    public function takesAppChanges(string $path): bool
    {
        return $this->connectionsForPath(PathNormalizer::normalize($path), false, false) !== [];
    }

    /** @param list<string> $destinationPaths */
    public function afterCopy(array $destinationPaths): void
    {
        $this->dispatch($this->eventsForPaths($destinationPaths, MediaServerUpdateType::Created), MediaServerSender::Copy);
    }

    /**
     * A change that moves no file, such as a video written over its source, leaves its title folder
     * neither new nor gone, so a server that reads the titles it holds is sent that folder whether or
     * not Tabularr has read yet that the server holds the title.
     *
     * @param list<string> $paths
     */
    public function afterInPlaceChange(array $paths): void
    {
        $this->dispatchThenTell(array_map(
            static fn(array $event): array => $event + ['inPlace' => true],
            $this->eventsForPaths($paths, MediaServerUpdateType::Modified),
        ), MediaServerSender::ChangeInPlace, array_map(static fn(string $path): string => is_dir(WindowsLongPath::forPhp($path)) ? $path : dirname($path), $paths));
    }

    /**
     * Asks every media server that covers the paths to rescan them, whatever the
     * connection's file change switch says, because a person asked for this rescan. A server
     * whose libraries hold none of the paths is not asked and not named.
     *
     * @param list<string> $paths
     * @return list<string> The names of the connections asked.
     */
    public function rescanOnRequest(array $paths): array
    {
        return $this->dispatch($this->eventsForPaths($paths, MediaServerUpdateType::Modified), MediaServerSender::PersonRescan, true);
    }

    /**
     * Asks one connection to scan title folders again, for a follow-up read that found the
     * server holding the title and none of its changed files. The connection's Scan Requests
     * choice applies as it does to the app's own changes, so Off sends nothing. A folder that
     * has gone since is left to the scan that finds where its files went.
     *
     * @param list<string> $titlePaths
     * @return list<string> The titles asked about.
     */
    public function rescanTitlesFor(string $connectionId, array $titlePaths): array
    {
        $events = [];
        $asked = [];
        foreach ($titlePaths as $path) {
            $directory = PathNormalizer::normalize($path);
            if ($directory !== '' && !$this->isGone($directory)) {
                $events[] = ['sourcePath' => $directory, 'directory' => $directory, 'type' => MediaServerUpdateType::Modified];
                $asked[] = $path;
            }
        }

        return $this->dispatch($events, MediaServerSender::FollowUpRead, onlyConnectionId: $connectionId) === [] ? [] : $asked;
    }

    /**
     * Asks one connection for a library scan of each title folder, as {@see rescanTitlesFor()} does,
     * and says for each folder what came of it, so work that waits for the server to read the titles
     * waits only for what the server was asked. The folders are one run, so a library scan of a whole
     * library that several of them need is sent once.
     *
     * @param list<string> $titlePaths
     * @return array<string, LibraryScanAnswer> by title folder
     */
    public function askToScanTitles(string $connectionId, array $titlePaths): array
    {
        $connection = $this->connectionRegistry->getConnection($connectionId);
        /** @var array<string, array{answer: LibraryScanAnswer, held: list<string>}> $asked */
        $asked = [];
        $this->endAnswers = [];
        try {
            $this->inRun(function () use ($connection, $connectionId, $titlePaths, &$asked): void {
                foreach ($titlePaths as $path) {
                    $directory = PathNormalizer::normalize($path);
                    $this->asked = null;
                    $left = match (true) {
                        $connection === null || !$connection->isUsable()   => LibraryScanAnswer::ConnectionOff,
                        !$connection->scanRequests->includesAppChanges()   => LibraryScanAnswer::ScanRequestsOff,
                        $this->isGone($directory)                          => LibraryScanAnswer::FolderGone,
                        default                                            => null,
                    };
                    if ($left === null) {
                        $this->dispatch([['sourcePath' => $directory, 'directory' => $directory, 'type' => MediaServerUpdateType::Modified]], MediaServerSender::FollowUpRead, onlyConnectionId: $connectionId);
                    }
                    $asked[$path] = $this->asked ?? ['answer' => $left ?? LibraryScanAnswer::NotOnLibraryPath, 'held' => []];
                }
            });
            $answers = [];
            foreach ($asked as $path => $came) {
                $answers[$path] = $came['answer'];
                foreach ($came['answer'] === LibraryScanAnswer::Sent ? $came['held'] : [] as $key) {
                    $answers[$path] = $this->endAnswer($key) ?? $answers[$path];
                }
            }

            return $answers;
        } finally {
            $this->endAnswers = null;
            $this->asked = null;
        }
    }

    /** What a server answered to a request of the run's end when it did not take it, or null. */
    private function endAnswer(string $key): ?LibraryScanAnswer
    {
        return $this->endAnswers[$key] ?? null;
    }

    /**
     * What a server's answer to a request tells the work that waits for it.
     *
     * @param Result<mixed>|null $answer
     */
    private static function answerOf(?Result $answer): LibraryScanAnswer
    {
        if ($answer?->isFailure() !== true) {
            return LibraryScanAnswer::Sent;
        }
        $failure = ConnectionFailure::of($answer);

        return $failure !== null && !$failure->answered() ? LibraryScanAnswer::ServerAway : LibraryScanAnswer::Refused;
    }

    /**
     * @param list<string> $paths Paths are the original media directories/title folders.
     * @param list<string> $removedFiles The files that went, at the paths they had.
     */
    public function afterDelete(array $paths, array $removedFiles): void
    {
        $events = [];
        foreach ($paths as $path) {
            $normalized = PathNormalizer::normalize($path);
            if ($normalized === '') {
                continue;
            }
            $events[] = [
                'sourcePath' => $normalized,
                'directory' => $normalized,
                'type' => MediaServerUpdateType::Deleted,
            ];
        }
        $this->dispatch($this->withRemovedFolders($events, $removedFiles), MediaServerSender::Deletion);
        $this->ledger?->told(array_values(array_filter(array_map(PathNormalizer::normalize(...), $removedFiles))));
    }

    /**
     * Names on each event the folders below its directory that go with their files, and the
     * folders that still hold a copy of one of those files. A folder that stays is not named.
     *
     * @param list<MediaServerEvent> $events
     * @param list<string> $removedFiles
     * @param bool $takeAsGone Counts every folder whose files went as gone, without looking.
     * @return list<MediaServerEvent>
     */
    private function withRemovedFolders(array $events, array $removedFiles, bool $takeAsGone = false): array
    {
        $files = [];
        $byFolder = [];
        foreach (array_map(PathNormalizer::normalize(...), $removedFiles) as $file) {
            if ($file !== '') {
                $byFolder[dirname($file)][] = $file;
            }
        }
        foreach ($byFolder as $folder => $names) {
            $folder = (string) $folder;
            if ($this->runIsOpen) {
                // A later batch can be the one whose files leave the folder empty.
                $names = $this->removedFromFolder[$folder] = [...$this->removedFromFolder[$folder] ?? [], ...$names];
            }
            if (($takeAsGone || $this->goesWithItsFiles($folder)) && $this->asksAboutCopies($folder)) {
                $files[$folder] = $names;
            }
        }
        if ($events === [] || $files === [] || $this->runOptions->isDryRun()) {
            return $events;
        }

        $found = $this->itemCopies->copiesOf(array_merge(...array_values($files)))->log($this->resultHandler, __METHOD__);
        foreach ($files as $folder => $names) {
            $folder = (string) $folder;
            $copies = $this->removedBeside[$folder] ?? [];
            foreach ($found->isSuccess() ? array_intersect_key($found->getValue(), array_flip($names)) : [] as $others) {
                foreach ($others as $other) {
                    $copies[dirname($other)] = true;
                }
            }
            if ($copies === [] && $found->isSuccess()) {
                continue;
            }
            $folders = array_map(strval(...), array_keys($copies));
            foreach ($folders as $other) {
                $this->removedBeside[$other][$folder] = true;
            }
            foreach ($events as $i => $event) {
                if (PathNormalizer::isAncestorOrEqualOnDisk($event['directory'], $folder)) {
                    $events[$i]['removed'][$folder] = $found->isSuccess() ? $folders : null;
                }
            }
        }

        return $events;
    }

    /** Whether a server that takes the app's changes to the folder asks another way beside a copy. */
    private function asksAboutCopies(string $folder): bool
    {
        return array_any(
            $this->connectionsForPath($folder, false, false),
            fn(Connection $connection): bool => $this->notifyClients->forType($connection->type)?->asksDifferentlyBesideACopy() ?? false,
        );
    }

    /**
     * Whether the folder is gone, or holds no file where a media manager is asked to rescan it. A
     * media manager can be set to delete such a folder, and it is asked before the media server.
     */
    private function goesWithItsFiles(string $folder): bool
    {
        $path = WindowsLongPath::forPhp($folder);
        clearstatcache(true, $path);
        if (!file_exists($path)) {
            return true;
        }
        $manager = $this->libraryRegistry->resolveConnectionForPath($folder);
        if ($manager === null || !$manager->scanRequests->includesAppChanges()) {
            return false;
        }
        try {
            $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));
            foreach ($entries as $entry) {
                return false;
            }
        } catch (UnexpectedValueException $e) {
            // The media manager can be deleting it now.
            $this->logger->verbose('Taken as gone, because it cannot be read: ' . LogText::path($folder) . '. ' . $e->getMessage(), LogCategory::forClass(self::class));
        }

        return true;
    }

    /**
     * Notifies All Changes connections from the scan's changed-title ledger, behind a storm cap
     * that each server counts over the folders of every connection to it. A server whose folders
     * with changed media pass the cap is sent nothing. The folders with only changed sidecars
     * have a cap of their own, and past it they are left out while the rest is sent. A watch
     * scan reuses the watch pipeline's debounce.
     *
     * @param list<string> $changedTitlePaths
     * @param array<string, list<string>> $moveDestinations Title folders files left => the title folders they went to.
     * @param list<string> $sidecarOnlyTitlePaths The changed titles and the folders files left whose every changed or departed file is an NFO file, other text, or an image.
     * @param list<string> $heldDestinations The title folders files went to that hold files that did not arrive in the scan, so they held files before it.
     * @param list<string> $goneFiles The files the scan found gone and marked missing.
     */
    public function afterScanLedger(array $changedTitlePaths, string $triggerSource, array $moveDestinations = [], array $sidecarOnlyTitlePaths = [], array $heldDestinations = [], array $goneFiles = []): void
    {
        if ($this->runOptions->isDryRun()) {
            return;
        }

        // The ledger may spell one folder two ways, and the folder is sidecar only when every
        // spelling is, so a new episode under one spelling is never capped as an NFO file. A
        // folder files left counts the same way, by the files that left it.
        $sidecarSpellings = array_fill_keys($sidecarOnlyTitlePaths, true);
        $sidecarOnly = [];
        $withMedia = [];
        $created = [];
        foreach ($changedTitlePaths as $path) {
            $directory = PathNormalizer::normalize($path);
            if ($directory !== '') {
                $key = PathNormalizer::onDiskKey($directory);
                if (isset($sidecarSpellings[$path])) {
                    $sidecarOnly[$key] = true;
                } else {
                    $withMedia[$key] = true;
                }
                $created[$key] = [
                    'sourcePath' => $directory,
                    'directory' => $directory,
                    'type' => MediaServerUpdateType::Created,
                    'gone' => $this->isGone($directory),
                ];
            }
        }
        $deleted = [];
        $heldBefore = [];
        foreach ($heldDestinations as $folder) {
            $heldBefore[PathNormalizer::onDiskKey(PathNormalizer::normalize($folder))] = true;
        }
        foreach ($moveDestinations as $source => $destinations) {
            $directory = PathNormalizer::normalize((string) $source);
            if ($directory !== '') {
                $key = PathNormalizer::onDiskKey($directory);
                if (isset($sidecarSpellings[(string) $source])) {
                    $sidecarOnly[$key] = true;
                } else {
                    $withMedia[$key] = true;
                }
                $deleted[$key] = [
                    'sourcePath' => $directory,
                    'directory' => $directory,
                    'type' => MediaServerUpdateType::Deleted,
                    'left' => ['from' => $directory, 'to' => [...$deleted[$key]['left']['to'] ?? [], ...array_map(PathNormalizer::normalize(...), $destinations)]],
                ];
                // A title folder files went to from another title's folder is one the server
                // does not hold yet when it holds nothing but what arrived, as a renamed title
                // folder or a folder made for the files does. One that held files before is the
                // server's to hold, as its last reading says, as on a run's move.
                foreach ($destinations as $destination) {
                    $to = PathNormalizer::normalize($destination);
                    $toKey = PathNormalizer::onDiskKey($to);
                    if (isset($created[$toKey]) && !isset($heldBefore[$toKey]) && $this->titleFolderOf($to) !== $this->titleFolderOf($directory)) {
                        $created[$toKey]['arrived'] = true;
                    }
                }
            }
        }
        // A file the scan found gone is told as a file it found added is: one library scan of its
        // title's folder per run, and of the library's own folder for a file directly in it, under
        // the same cap. It goes as a deletion, the shape Tabularr's own deletions take, so a server
        // that reads a folder as gone takes its items away, and a title the ledger or a move names
        // already is asked for once. A title the ledger names whose folder went with its files is
        // asked for as this deletion in place of the ledger's own entry, because a server such as
        // Plex asks for a changed folder that is gone nowhere, taking it as one somebody moved.
        $gone = [];
        $goneFilesOf = [];
        foreach ($goneFiles as $file) {
            $file = PathNormalizer::normalize($file);
            if ($file === '') {
                continue;
            }
            $title = $this->titleFolderOf(PathNormalizer::normalize(dirname($file)));
            $key = PathNormalizer::onDiskKey($title);
            if (isset($deleted[$key]) || (isset($created[$key]) && !$created[$key]['gone'])) {
                continue;
            }
            unset($created[$key]);
            $gone[$key] ??= ['sourcePath' => $title, 'directory' => $title, 'type' => MediaServerUpdateType::Deleted];
            $goneFilesOf[$key][] = $file;
            if (in_array(FileTypeService::getCategory(pathinfo($file, PATHINFO_EXTENSION)), [FileTypeService::CATEGORY_TEXT, FileTypeService::CATEGORY_IMAGE], true)) {
                $sidecarOnly[$key] ??= true;
            } else {
                $withMedia[$key] = true;
            }
        }
        $gone = $gone === [] ? [] : $this->withRemovedFolders(array_values($gone), array_merge(...array_values($goneFilesOf)));

        $events = [...array_values($created), ...array_values($deleted), ...$gone];
        $sidecarOnly = array_diff_key($sidecarOnly, $withMedia);

        $keys = $this->serverKeys->current();
        /** @var array<string, array<string, ScanLedgerBatch>> $byServer by server, then connection */
        $byServer = [];
        foreach ($events as $event) {
            $key = PathNormalizer::onDiskKey($event['directory']);
            $isSidecarOnly = isset($sidecarOnly[$key]);
            foreach ($this->connectionsForPath($event['sourcePath'], false, true) as $connection) {
                $server = $keys->of($connection, $this->connectionRegistry->buildConnectionBaseUrl($connection));
                // Written in place, because a copy of the batch copies its lists at every event.
                $byServer[$server][$connection->id] ??= ['connection' => $connection, 'events' => [], 'media' => [], 'sidecar' => [], 'unread' => []];
                if ($isSidecarOnly && !self::scanReadsSidecars($connection->type)) {
                    $byServer[$server][$connection->id]['unread'][$key] = true;
                } else {
                    $byServer[$server][$connection->id]['events'][] = $event + ['sidecarOnly' => $isSidecarOnly];
                    $byServer[$server][$connection->id][$isSidecarOnly ? 'sidecar' : 'media'][$key] = true;
                }
            }
        }

        $this->inRun(function () use ($byServer, $keys): void {
            foreach ($byServer as $batches) {
                foreach ($this->withinScanCap($batches) as $connectionId => $sent) {
                    $this->dispatch($sent, MediaServerSender::LibraryScan, fromScan: true, onlyConnectionId: (string) $connectionId, keys: $keys);
                }
            }
        });
    }

    /**
     * Runs the work in the open run, or in a run of its own that ends with it, so a call made
     * outside a run sends each library scan of a folder once, folds what passes the cap into one
     * library scan of the whole library, and sends what is held for a run's end when it is done.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    private function inRun(\Closure $work): mixed
    {
        if ($this->runIsOpen) {
            return $work();
        }
        $this->beginRun();
        try {
            return $work();
        } finally {
            $this->endRun();
        }
    }

    /**
     * Whether a scan of the type's server reads a folder whose only changed files are NFO files,
     * other text, or images. Plex reads them only when it refreshes an item's metadata.
     */
    private static function scanReadsSidecars(string $type): bool
    {
        $categories = ConnectionTypes::find($type)?->changedFileCategories;

        return $categories === null || array_intersect($categories, [FileTypeService::CATEGORY_TEXT, FileTypeService::CATEGORY_IMAGE]) !== [];
    }

    /**
     * The events each connection of one server is sent from a scan's ledger. The cap counts the
     * folders of every connection to the server, because the server takes the requests of all
     * of them. Past it, the folders with changed media send nothing, and the folders with only
     * changed sidecars are left out.
     *
     * @param array<string, ScanLedgerBatch> $batches by connection
     * @return array<string, list<MediaServerEvent>> by connection
     */
    private function withinScanCap(array $batches): array
    {
        $cap = SettingsRegistry::MEDIA_SERVER_NOTIFY_STORM_CAP;
        $media = [];
        $sidecar = [];
        $names = [];
        foreach ($batches as $batch) {
            $media += $batch['media'];
            $sidecar += $batch['sidecar'];
            $names[] = ConnectionTypeCatalog::displayName($batch['connection']->name, $batch['connection']->type);
        }
        $subject = ListWords::joined($names) . (count($names) === 1 ? ' was' : ' were');
        $where = count($names) === 1 ? ' of its folders' : ' folders of the server they share';
        $mediaCount = count($media);
        $sidecarCount = count(array_diff_key($sidecar, $media));
        if ($mediaCount > $cap) {
            $this->logger->info(sprintf(
                '%s not asked to scan, because the scan changed media files in %s%s and the notify cap is %d. Bulk discovery is left to its own scanner.',
                $subject,
                CountFormatter::format($mediaCount),
                $where,
                $cap,
            ), LogCategory::forClass(self::class));

            return [];
        }
        $keepsSidecars = $sidecarCount <= $cap;
        if (!$keepsSidecars && $mediaCount === 0) {
            $this->logger->info(sprintf(
                '%s not asked to scan, because the scan changed only NFO files or images in %s%s and the notify cap for those is %d. They are left to its own scanner.',
                $subject,
                CountFormatter::format($sidecarCount),
                $where,
                $cap,
            ), LogCategory::forClass(self::class));
        } elseif (!$keepsSidecars) {
            // A connection whose own folders are all NFO-only is sent nothing, so it is not named as asked.
            $asked = [];
            $notAsked = [];
            foreach ($batches as $batch) {
                $name = ConnectionTypeCatalog::displayName($batch['connection']->name, $batch['connection']->type);
                if ($batch['media'] !== []) {
                    $asked[] = $name;
                } elseif ($batch['sidecar'] !== []) {
                    $notAsked[] = $name;
                }
            }
            $this->logger->verbose(sprintf(
                '%s asked about the %s and not the %s with only changed NFO files or images, because those pass the notify cap of %d.',
                ListWords::joined($asked) . (count($asked) === 1 ? ' was' : ' were'),
                CountFormatter::withNoun($mediaCount, 'folder with changed media files', 'folders with changed media files'),
                CountFormatter::format($sidecarCount),
                $cap,
            ), LogCategory::forClass(self::class));
            if ($notAsked !== []) {
                $this->logger->info(sprintf(
                    '%s not asked to scan, because the scan changed only NFO files or images in %s folders, and the server %s with %s has %s such folders, which is over the notify cap for those of %d. They are left to its own scanner.',
                    ListWords::joined($notAsked) . (count($notAsked) === 1 ? ' was' : ' were'),
                    count($notAsked) === 1 ? 'its' : 'their',
                    count($notAsked) === 1 ? 'it shares' : 'they share',
                    ListWords::joined($asked),
                    CountFormatter::format($sidecarCount),
                    $cap,
                ), LogCategory::forClass(self::class));
            }
        }

        $sent = [];
        foreach ($batches as $connectionId => $batch) {
            $events = $keepsSidecars
                ? $batch['events']
                : array_values(array_filter($batch['events'], static fn(array $event): bool => !($event['sidecarOnly'] ?? false)));
            $this->logUnreadSidecars($batch, $events !== []);
            if ($events !== []) {
                $sent[$connectionId] = $events;
            }
        }

        return $sent;
    }

    /**
     * Says which folders a connection was not asked about because its server's scan does not
     * read their changed files, at Info when that leaves it asked nothing.
     *
     * @param ScanLedgerBatch $batch
     */
    private function logUnreadSidecars(array $batch, bool $isAsked): void
    {
        $unread = count(array_diff_key($batch['unread'], $batch['media']));
        if ($unread === 0) {
            return;
        }
        $connection = $batch['connection'];
        $name = ConnectionTypeCatalog::displayName($connection->name, $connection->type);
        $label = ConnectionTypeCatalog::label($connection->type);
        if (!$isAsked) {
            $this->logger->info(sprintf(
                '%s was not asked to scan, because the scan changed only NFO files or images in %s of its folders, which a %s scan does not read.',
                LogText::name($name),
                CountFormatter::format($unread),
                LogText::name($label),
            ), LogCategory::forClass(self::class));

            return;
        }
        $this->logger->verbose(sprintf(
            '%s was asked about the %s and not the %s with only changed NFO files or images, which a %s scan does not read.',
            LogText::name($name),
            CountFormatter::withNoun(count($batch['media']), 'folder with changed media files', 'folders with changed media files'),
            CountFormatter::format($unread),
            LogText::name($label),
        ), LogCategory::forClass(self::class));
    }

    /**
     * A changed path that is gone is marked so, because its parent is the folder above a title.
     * A scan of that folder reads a title moved out of it before the one that holds it now.
     *
     * @param list<string> $paths
     * @return list<MediaServerEvent>
     */
    private function eventsForPaths(array $paths, MediaServerUpdateType $type): array
    {
        $events = [];
        foreach ($paths as $path) {
            $normalized = PathNormalizer::normalize($path);
            if ($normalized === '') {
                continue;
            }
            $directory = is_dir($normalized) ? $normalized : dirname($normalized);
            $events[] = ['sourcePath' => $normalized, 'directory' => $directory, 'type' => $type, 'gone' => $this->isGone($normalized)];
        }

        return $events;
    }

    /** Whether nothing is at the path while the library folder it is in answers. */
    private function isGone(string $path): bool
    {
        if (file_exists(WindowsLongPath::forPhp($path))) {
            return false;
        }
        $libraryPath = $this->libraryRegistry->findLibraryPathForPath($path);

        return $libraryPath !== null && is_dir(WindowsLongPath::forPhp($libraryPath->path));
    }

    /**
     * @param list<MediaServerEvent>|(\Closure(): iterable<list<MediaServerEvent>>) $events the events, or a
     *     closure that gives them a page at a time, all of which go into one batch for each server
     * @param MediaServerSender $sender The work that asked, which the client reads for a library's own folder.
     * @param bool $onRequest A person asked, so the connection's file change switch is not read.
     * @param string|null $onlyConnectionId Sends to that connection alone when set.
     * @param ServerKeys|null $keys The servers the connections reach, read now when not given.
     * @return list<string> The names of the connections sent to.
     */
    private function dispatch(array|\Closure $events, MediaServerSender $sender, bool $onRequest = false, bool $fromScan = false, ?string $onlyConnectionId = null, ?ServerKeys $keys = null): array
    {
        if ($events === [] || $this->runOptions->isDryRun()) {
            return [];
        }
        if (!$this->runIsOpen) {
            return $this->inRun(fn(): array => $this->dispatch($events, $sender, $onRequest, $fromScan, $onlyConnectionId, $keys));
        }
        $keys ??= $this->serverKeys->current();

        // Read per dispatch rather than latched, so a saved gap reaches the next batch in a
        // long-lived worker without a restart.
        $gapMs = $this->config->settingInt('library.media_server_notify_gap_ms');

        $sent = [];
        $firstPath = null;
        foreach ($this->batches(is_array($events) ? [$events] : $events(), $onRequest, $fromScan, $onlyConnectionId, $keys, $firstPath) as $batch) {
            try {
                if ($this->sendBatch($batch['connection'], $batch['updates'], $gapMs, $keys, $sender)) {
                    $sent[] = ConnectionTypeCatalog::displayName($batch['connection']->name, $batch['connection']->type);
                }
                if ($this->owedAtRunEnd !== [] && $firstPath !== null) {
                    $this->owedPath ??= $firstPath;
                }
            } catch (Throwable $e) {
                $this->batchesFailed++;
                $this->logger->error(
                    'Notification failed for ' . LogText::name($batch['connection']->name) . ': ' . $e->getMessage(),
                    LogCategory::forClass(self::class),
                );
            }
        }

        return $sent;
    }

    /**
     * The events as each connection's server takes them, one update for each directory. The events of
     * every page go into the same updates, so a page holds only its own events.
     *
     * @param iterable<list<MediaServerEvent>> $eventPages
     * @param string|null $firstPath set to the source path of the first event
     * @return array<string, array{connection: Connection, updates: list<MediaServerUpdate>}> by connection
     */
    private function batches(iterable $eventPages, bool $onRequest, bool $fromScan, ?string $onlyConnectionId, ServerKeys $keys, ?string &$firstPath = null): array
    {
        /** @var array<string, array{connection: Connection, updates: array<string, MediaServerUpdate>}> $batches */
        $batches = [];
        /** @var array<string, array<string, bool>> $gone by connection and update key */
        $gone = [];
        /** @var array<string, array<string, array<string, array<string, true>>>> $left by connection, update key, and folder files left, the folders they went to */
        $left = [];
        /** @var array<string, array<string, array<string, array<string, true>|null>>> $removed by connection, update key, and folder that goes, the folders of copies that stay, or null when they are not known */
        $removed = [];
        /** @var array<string, array<string, string|false>> $heldAt by connection and update key, the title folder the server may hold there, or false where it holds none */
        $heldAt = [];
        /** @var array<string, array<string, bool>> $inPlace by connection and update key, whether every event there changed files in place */
        $inPlace = [];
        /** @var array<string, array<string, array<string, MediaServerItemRefresh>>> $refresh by connection, update key, and item ID, the items of a title whose folder kept its time */
        $refresh = [];
        foreach ($eventPages as $events) {
            foreach ($events as $event) {
                $firstPath ??= $event['sourcePath'];
                // A server that asks for title folders is sent one library scan of a title's folder,
                // however many folders inside it changed. A folder that files left keeps its own,
                // because a deletion is read there.
                $titleFolder = in_array($event['type'], [MediaServerUpdateType::Created, MediaServerUpdateType::Modified], true) && !isset($event['left'])
                    ? $this->titleFolderOf($event['directory'])
                    : $event['directory'];
                // A title that is one file with no title folder around it, as a movie directly in a
                // library's own folder, is asked for by the folder that holds it, which is then gone
                // only when that folder is.
                $titleIsAFile = self::namesAFile($titleFolder);
                if ($titleIsAFile) {
                    $titleFolder = PathNormalizer::normalize(dirname($titleFolder));
                }
                foreach ($this->connectionsForPath($event['sourcePath'], $onRequest, $fromScan) as $connection) {
                    if ($onlyConnectionId !== null && $connection->id !== $onlyConnectionId) {
                        continue;
                    }
                    $mapper = new PathMapper($connection->pathMappings);
                    $readsHeld = $this->notifyClients->forType($connection->type)?->readsHeldTitles() === true;
                    $reached = $readsHeld ? $this->reachedThroughItsTitle($event) : $event;
                    $asksForTitleFolders = $this->notifyClients->forType($connection->type)?->asksForTitleFolders() === true;
                    $directory = $asksForTitleFolders ? $titleFolder : $reached['directory'];
                    // A server that reads the titles it holds is told whether the folder it is sent is gone,
                    // whichever work found it so, and not whether the file in it is.
                    $isGone = match (true) {
                        $readsHeld                             => ($event['arrived'] ?? false) !== true && $this->isGone($directory),
                        $asksForTitleFolders && $titleIsAFile => $this->isGone($titleFolder),
                        default                                => $event['gone'] ?? false,
                    };
                    $titleOf = $readsHeld ? $this->heldTitleFolderOf($reached) : false;
                    $holdingTitle = $this->titleFolderHolding($directory);
                    $remoteTitles = $holdingTitle === null ? [] : $mapper->toRemoteCandidates($holdingTitle);
                    foreach ($mapper->toRemoteCandidates($directory) as $remoteDirectory) {
                        $key = $event['type']->value . "\0" . PathNormalizer::normalize($remoteDirectory);
                        $batches[$connection->id]['connection'] = $connection;
                        $batches[$connection->id]['updates'][$key] ??= ['path' => $remoteDirectory, 'type' => $event['type']];
                        $remoteTitle = array_find($remoteTitles, static fn(string $title): bool => PathNormalizer::isUnderRemoteRoot(PathNormalizer::toUnix($remoteDirectory), PathNormalizer::toUnix($title)));
                        if ($remoteTitle !== null) {
                            $batches[$connection->id]['updates'][$key]['title'] = $remoteTitle;
                        }
                        if (($event['arrived'] ?? false) === true) {
                            $batches[$connection->id]['updates'][$key]['arrived'] = true;
                        }
                        if (isset($event['untimedFrom'])) {
                            foreach ($this->heldItemIds($connection, [$event['directory'], $event['untimedFrom']]) as $id) {
                                $refresh[$connection->id][$key][$id] = ['id' => $id, 'from' => $mapper->toRemoteCandidates($event['untimedFrom'])];
                            }
                        }
                        $heldAt[$connection->id][$key] = isset($heldAt[$connection->id][$key]) && $heldAt[$connection->id][$key] !== $titleOf ? false : $titleOf;
                        $inPlace[$connection->id][$key] = ($event['inPlace'] ?? false) && ($inPlace[$connection->id][$key] ?? true);
                        $gone[$connection->id][$key] = $isGone && ($gone[$connection->id][$key] ?? true);
                        foreach ($event['removed'] ?? [] as $folder => $copies) {
                            $names = $copies === null ? null : $this->namesOnServer($copies, $connection, $keys);
                            foreach ($mapper->toRemoteCandidates((string) $folder) as $from) {
                                $removed[$connection->id][$key][$from] = $names;
                            }
                        }
                        if (isset($event['left'])) {
                            $names = $this->namesOnServer($event['left']['to'], $connection, $keys);
                            foreach ($mapper->toRemoteCandidates($event['left']['from']) as $from) {
                                $left[$connection->id][$key][$from] = ($left[$connection->id][$key][$from] ?? []) + $names;
                            }
                        }
                    }
                }
            }
        }

        $built = [];
        foreach ($batches as $connectionId => $batch) {
            $kinds = $this->heldKinds($batch['connection'], $heldAt[$connectionId] ?? []);
            foreach ($batch['updates'] as $key => $update) {
                $titleFolder = $heldAt[$connectionId][$key] ?? false;
                if ($titleFolder !== false && isset($kinds[$titleFolder])) {
                    $batch['updates'][$key]['held'] = $kinds[$titleFolder];
                } elseif ($titleFolder !== false && ($inPlace[$connectionId][$key] ?? false)) {
                    $kind = $this->libraryKindOfTitle($titleFolder);
                    if ($kind !== null) {
                        $batch['updates'][$key]['held'] = $kind;
                    }
                }
                if ($gone[$connectionId][$key]) {
                    $batch['updates'][$key]['gone'] = true;
                }
                foreach ($removed[$connectionId][$key] ?? [] as $from => $copies) {
                    $batch['updates'][$key]['removed'][] = ['from' => (string) $from, 'copies' => $copies === null ? null : array_map(strval(...), array_keys($copies))];
                }
                foreach ($left[$connectionId][$key] ?? [] as $from => $to) {
                    $batch['updates'][$key]['left'][] = ['from' => (string) $from, 'to' => array_map(strval(...), array_keys($to))];
                }
            }
            foreach ($refresh[$connectionId] ?? [] as $key => $items) {
                if (isset($batch['updates'][$key])) {
                    $batch['updates'][$key]['refresh'] = array_values($items);
                }
            }
            $built[$connectionId] = ['connection' => $batch['connection'], 'updates' => array_values($batch['updates'])];
        }

        return $built;
    }

    /**
     * The event as a server that reads the titles it holds reaches it. A folder that is gone inside
     * a title folder that stays, such as a season folder an undo emptied and removed, is reached
     * through the nearest folder of that title that is still there, which the server holds, so the
     * event names that folder. Any other event is reached as it is, a title folder that is gone or
     * new included, which such a server reaches only through its whole library.
     *
     * @param MediaServerEvent $event
     * @return MediaServerEvent
     */
    private function reachedThroughItsTitle(array $event): array
    {
        $directory = $event['directory'];
        if (($event['arrived'] ?? false) === true || (($event['gone'] ?? false) !== true && !$this->isGone($directory))) {
            return $event;
        }
        $title = $this->titleFolderOf($directory);
        if (PathNormalizer::equalsOnDisk($title, $directory) || !PathNormalizer::isAncestorOrEqualOnDisk($title, $directory) || !is_dir(WindowsLongPath::forPhp($title))) {
            return $event;
        }
        $folder = dirname($directory);
        while (!PathNormalizer::equalsOnDisk($folder, $title) && !is_dir(WindowsLongPath::forPhp($folder))) {
            $folder = dirname($folder);
        }

        return ['directory' => $folder, 'gone' => false] + $event;
    }

    /**
     * The title folder the server may hold at the event's folder, or false when it cannot hold
     * one there: the folder is one a moved title went to, or it is gone.
     *
     * @param MediaServerEvent $event
     */
    private function heldTitleFolderOf(array $event): string|false
    {
        if (($event['arrived'] ?? false) === true || ($event['gone'] ?? false) === true || $this->isGone($event['directory'])) {
            return false;
        }

        return $this->titleFolderOf($event['directory']);
    }

    /**
     * The kind of title the library path of a title folder holds, as `media_titles.kind` names it,
     * or an empty string for a path of other files, which a server whose last reading does not list
     * the title yet is told it holds, because a change in place left the folder where it was. A
     * folder that is a library's own folder, or lies in no library, is null, because a server reaches
     * it only through its whole library.
     */
    private function libraryKindOfTitle(string $titleFolder): ?string
    {
        $libraryPath = $this->libraryRegistry->findLibraryPathForPath($titleFolder);
        if ($libraryPath === null || PathNormalizer::equalsOnDisk(PathNormalizer::normalize($libraryPath->path), $titleFolder)) {
            return null;
        }

        return $libraryPath->kind()?->titleKind() ?? '';
    }

    /**
     * The kind of each title the connection's server held at its last reading, by its folder,
     * for the folders given.
     *
     * @param array<string, string|false> $folders by update key
     * @return array<string, string> title folder => `media_titles.kind`
     */
    private function heldKinds(Connection $connection, array $folders): array
    {
        $folders = array_values(array_unique(array_filter($folders, is_string(...))));
        if ($folders === [] || $this->heldTitles === null) {
            return [];
        }
        $kinds = $this->heldTitles->heldTitleKinds($connection->id, $folders)->log($this->resultHandler, __METHOD__);

        return $kinds->isSuccess() ? $kinds->getValue() : [];
    }

    /**
     * The connection's own IDs of the items of the titles whose folders hold these paths, read
     * before the title's row follows its new folder and after.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    private function heldItemIds(Connection $connection, array $paths): array
    {
        if ($this->heldTitles === null) {
            return [];
        }
        $ids = $this->heldTitles->heldItemIds($connection->id, array_map($this->titleFolderOf(...), $paths))->log($this->resultHandler, __METHOD__);

        return $ids->isSuccess() ? $ids->getValue() : [];
    }

    /**
     * Every name the connection's server may know the folders by. Two connections may hold the
     * mappings of one server's library folders, so all of that server's mappings are asked.
     *
     * @param list<string> $folders
     * @return array<string, true>
     */
    private function namesOnServer(array $folders, Connection $connection, ServerKeys $keys): array
    {
        $server = $keys->of($connection, $this->connectionRegistry->buildConnectionBaseUrl($connection));
        $names = [];
        foreach ($this->connectionRegistry->getConnections() as $other) {
            if ($other->type !== $connection->type || $keys->of($other, $this->connectionRegistry->buildConnectionBaseUrl($other)) !== $server) {
                continue;
            }
            $mapper = new PathMapper($other->pathMappings);
            foreach ($folders as $folder) {
                $names += array_fill_keys($mapper->toRemoteCandidates($folder), true);
            }
        }

        return $names;
    }

    /**
     * The title folder a folder lies in, or the folder itself when it is the title folder, lies
     * above one, or is in no library.
     */
    private function titleFolderOf(string $directory): string
    {
        return $this->titleFolderHolding($directory) ?? $directory;
    }

    /** The title folder a folder is or lies in, or null when it lies above one or is in no library. */
    private function titleFolderHolding(string $directory): ?string
    {
        $libraryPath = $this->libraryRegistry->findLibraryPathForPath($directory);
        if ($libraryPath === null) {
            return null;
        }
        $root = PathNormalizer::normalize($libraryPath->path);
        $normalized = PathNormalizer::normalize($directory);
        if (!PathNormalizer::isAncestorOrEqualOnDisk($root, $normalized) || strlen($normalized) <= strlen(rtrim($root, '/'))) {
            return null;
        }
        $components = array_values(array_filter(explode('/', substr($normalized, strlen(rtrim($root, '/')) + 1)), static fn(string $part): bool => $part !== ''));
        $count = $libraryPath->titleFolderLayout()->titleComponentCount($components);

        return match (true) {
            count($components) > $count   => rtrim($root, '/') . '/' . implode('/', array_slice($components, 0, $count)),
            count($components) === $count => $directory,
            default                       => null,
        };
    }

    /**
     * Whether a title path names a file, as the scan's ledger names a title that is one video or
     * audio file with no title folder around it, such as a movie directly in a library's own
     * folder. A server that asks for title folders is sent the folder that holds such a file,
     * because Plex reads a library scan whose path names a file as a folder it holds no item in:
     * it neither added a new file so named nor took a gone one away, while a library scan of the
     * folder that holds it did both (Plex 1.43.x, 782, lab guest 1515, 2026-12-18). The extension
     * is read first, so a title folder costs no look at the disk, and a folder whose name ends in a
     * video extension is still a folder while it is there.
     */
    private static function namesAFile(string $titlePath): bool
    {
        return FileTypeService::isPrimaryMediaExtension(pathinfo($titlePath, PATHINFO_EXTENSION))
            && !is_dir(WindowsLongPath::forPhp($titlePath));
    }

    /** @return list<Connection> */
    private function connectionsForPath(string $path, bool $onRequest, bool $fromScan): array
    {
        $libraryPath = $this->libraryRegistry->findLibraryPathForPath($path);
        if ($libraryPath === null || $libraryPath->mediaServers === []) {
            return [];
        }

        $allowed = $libraryPath->mediaServers;
        $connections = [];
        foreach ($this->connectionRegistry->getConnections() as $connection) {
            if (ConnectionRole::forType($connection->type) !== ConnectionRole::MediaServer
                || !$connection->isUsable()
                || (!$onRequest && ($fromScan
                    ? $connection->scanRequests !== ScanRequests::All
                    : !$connection->scanRequests->includesAppChanges()))
                || !in_array($connection->id, $allowed, true)) {
                continue;
            }
            $connections[] = $connection;
        }

        return $connections;
    }

    /**
     * The batch's requests that the open run still sends. A library scan of a folder this run
     * already asked the server for is sent once, however many batches name the folder. Past
     * {@see SettingsRegistry::MEDIA_SERVER_NOTIFY_STORM_CAP} folders in one run, a library scan of
     * a folder that a library scan of its whole library also reaches is not sent, and that one
     * library scan of the whole library is held for the run's end instead, which a line says once.
     * Neither is ever a metadata refresh.
     *
     * @return array<array-key, \Closure(): (Result<mixed>|null)>
     */
    private function keptToTheRun(Connection $connection, string $baseUrl, string $pacingKey, MediaServerNotifyClient $client, MediaServerRequests $built): array
    {
        $kept = [];
        foreach ($built->now as $key => $request) {
            if (!is_string($key)) {
                $kept[$key] = $request;
                continue;
            }
            if (isset($this->sentThisRun[$pacingKey][$key])) {
                continue;
            }
            $whole = $built->coveredBy[$key] ?? null;
            if ($whole !== null && count($this->sentThisRun[$pacingKey] ?? []) >= SettingsRegistry::MEDIA_SERVER_NOTIFY_STORM_CAP) {
                $send = $built->atRunEnd[$whole] ?? $client->atRunEnd($connection, $baseUrl, $whole);
                if ($send !== null && !isset($this->owedAtRunEnd[$pacingKey][$whole])) {
                    $this->owedAtRunEnd[$pacingKey][$whole] = new OwedRequest($pacingKey, $connection->id, $whole, $send);
                    $this->ledger?->held($connection->id, $whole);
                    $this->logger->info(sprintf(
                        'This run changed more than %d folders that %s holds, so it is sent a library scan of its whole library once the run is over in place of a library scan of each further folder.',
                        SettingsRegistry::MEDIA_SERVER_NOTIFY_STORM_CAP,
                        LogText::name($connection->name),
                    ), LogCategory::forClass(self::class));
                }
                if ($send !== null) {
                    continue;
                }
            }
            $this->sentThisRun[$pacingKey][$key] = true;
            $kept[$key] = $request;
        }

        return $kept;
    }

    /**
     * Sends one connection's batch through the client of its type, holding the gap between
     * every request to the server.
     *
     * The line after the batch reports the wait actually spent, which includes the gap left by
     * another task worker or by this notifier's own previous dispatch. Those are what explain a
     * task taking longer than its file work, so a line predicting the wait would say nothing.
     * A batch of one request reports the wait it inherited, and a burst reports how it was
     * spaced.
     *
     * @param list<MediaServerUpdate> $updates
     * @return bool Whether the server had a library to ask about.
     */
    private function sendBatch(Connection $connection, array $updates, int $gapMs, ServerKeys $keys, MediaServerSender $sender): bool
    {
        $client = $this->notifyClients->forType($connection->type);
        if ($client === null) {
            $this->logger->warning(
                'No media server client speaks type "' . $connection->type . '", so ' . LogText::name($connection->name) . ' was not notified.',
                LogCategory::forClass(self::class),
            );
            return false;
        }

        if ($this->runWatch !== null && !$this->runWatch->mayAsk($connection->id)) {
            $this->asked = ['answer' => LibraryScanAnswer::ServerAway, 'held' => []];

            return false;
        }
        $baseUrl = $this->connectionRegistry->buildConnectionBaseUrl($connection);
        $pacingKey = $keys->of($connection, $baseUrl);
        $built = $client->requests($connection, $baseUrl, $updates, $sender);
        $this->asked = [
            'answer' => match (true) {
                // Plex reads a library scan only in the library it is sent to, so the library whose
                // request was left out goes on showing the old names, whatever the others were asked.
                $built->leftOut                               => LibraryScanAnswer::HoldsLibraryFolder,
                $built->now !== [] || $built->atRunEnd !== [] => LibraryScanAnswer::Sent,
                !$built->serverAnswered                       => LibraryScanAnswer::ServerAway,
                default                                       => LibraryScanAnswer::NoLibrary,
            },
            'held' => array_map(static fn(int|string $key): string => $pacingKey . "\0" . $key, array_keys($built->atRunEnd)),
        ];
        $requests = $built->now;
        if ($this->runIsOpen) {
            $requests = $this->keptToTheRun($connection, $baseUrl, $pacingKey, $client, $built);
            foreach ($built->atRunEnd as $key => $request) {
                if (!isset($this->owedAtRunEnd[$pacingKey][$key])) {
                    $this->owedAtRunEnd[$pacingKey][$key] = new OwedRequest($pacingKey, $connection->id, (string) $key, $request, in_array((string) $key, $built->waitsForListing, true));
                    $this->ledger?->held($connection->id, (string) $key);
                }
            }
        } else {
            $requests = [...$requests, ...$built->atRunEnd];
        }
        $asked = $requests !== [] || $built->atRunEnd !== [];

        // Held to the gap even when the batch is one request, because a task that finishes
        // title groups one by one dispatches repeatedly.
        $waited = 0;
        foreach ($requests as $key => $request) {
            $waited += $this->requestPacer->pace($pacingKey, $gapMs, function () use ($connection, $key, $request): void {
                $answer = self::answerOf($request());
                if ($this->asked !== null && $answer !== LibraryScanAnswer::Sent) {
                    $this->asked['answer'] = $answer;
                }
                if (is_string($key)) {
                    $this->ledger?->sent($connection->id, $key);
                }
            });
        }
        if ($waited <= 0) {
            return $asked;
        }

        if (count($requests) === 1) {
            $this->logger->debug(sprintf(
                'Waited %.1fs before notifying %s, holding the %dms gap.',
                $waited / 1_000_000,
                LogText::name($connection->name),
                $gapMs,
            ), LogCategory::forClass(self::class));
            return true;
        }

        $this->logger->debug(sprintf(
            'Spaced %s scan requests to %s by %dms, waiting %.1fs in total.',
            CountFormatter::format(count($requests)),
            LogText::name($connection->name),
            $gapMs,
            $waited / 1_000_000,
        ), LogCategory::forClass(self::class));

        return true;
    }
}

<?php

declare(strict_types=1);

namespace App\Library\RecentChanges;

use App\Config\Model\PathMapper;
use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionReach;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionRunWatch;
use App\Connections\Registry\OnlyConnectionOutages;
use App\Core\Http\TransferFailure;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\ScanFence;
use App\MediaManager\MediaManagerOwedReads;
use App\MediaManager\MediaManagerScanSyncs;
use App\MediaServer\MediaServerPause;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerReadKeys;
use App\MediaServer\Support\MediaServerSyncStats;
use App\MediaServer\Sync\MediaServerFeedTitles;
use App\MediaServer\Sync\MediaServerOwedReadRunner;
use App\MediaServer\Sync\MediaServerSync;
use App\MediaServer\Sync\MediaServerSyncRequest;
use App\MediaServer\Sync\MediaServerWalkCover;

/**
 * Reads what each connection changed since its last read, and acts on it between scans.
 *
 * A title the library holds is read again from the connection that reported it. A file the
 * library has not walked, or still holds after the service removed it, queues a plain scan of
 * its title folder through {@see ChangeScanQueue}, once, by the first read that lists the change.
 * Each run also works the owed media manager reads that are due. A cursor moves only past changes
 * that were acted on, and a run that finds nothing writes nothing. docs/LIBRARY_SCAN_CONTRACT.md "Get Recent Changes from Managers and Servers reads what
 * a service says changed" states what it may and may not conclude.
 */
class RecentChangesSync
{
    public function __construct(
        private readonly ConnectionRegistry $connectionRegistry,
        private readonly ConnectionChangeFeeds $feeds,
        private readonly ConnectionChangeCursorRepository $cursors,
        private readonly RecentChangeTargetRepository $targets,
        private readonly TitlePathResolver $titlePaths,
        private readonly LibraryRegistry $libraryRegistry,
        private readonly MediaManagerScanSyncs $mediaManagerSyncs,
        private readonly MediaManagerOwedReads $owedReads,
        private readonly MediaServerSync $mediaServerSync,
        private readonly ChangeScanQueue $scanQueue,
        private readonly MediaServerPause $pause,
        private readonly MediaServerOwedReadRunner $serverWaits,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly MonotonicClock $clock,
        private readonly ConnectionReach $reach,
        private readonly OwedRecentChangesReads $owedChangeReads,
        /**
         * The scan's run watch, so a scan's read of a server's changes asks no server the run may
         * not ask, and the scan's closing line names one it could not read. Optional for the
         * tests, and the container names it.
         */
        private readonly ?ConnectionRunWatch $runWatch = null,
    ) {}

    /**
     * The usable media manager and media server connections whose type has a change feed.
     *
     * @return list<Connection>
     */
    public function feedConnections(): array
    {
        return array_values(array_filter($this->enabledWithFeed(), static fn(Connection $connection): bool => $connection->isUsable()));
    }

    /**
     * The enabled connections of those types that hold no API key, which a run leaves out.
     *
     * @return list<Connection>
     */
    public function keylessFeedConnections(): array
    {
        return array_values(array_filter($this->enabledWithFeed(), static fn(Connection $connection): bool => $connection->lacksApiKey()));
    }

    /** @return list<Connection> */
    private function enabledWithFeed(): array
    {
        return array_values(array_filter(
            $this->connectionRegistry->getEnabledConnections(),
            fn(Connection $connection): bool => in_array(ConnectionRole::forType($connection->type), [ConnectionRole::MediaManager, ConnectionRole::MediaServer], true)
                && $this->feeds->forType($connection->type) !== null,
        ));
    }

    /**
     * One run over every connection with a feed, at `$now` in this machine's clock.
     *
     * Each connection is read in parts of at most
     * {@see SettingsRegistry::RECENT_CHANGES_READ_PART_CHANGES} changes, and a media server's
     * part also ends once its changes name {@see SettingsRegistry::RECENT_CHANGES_READ_PART_TITLES}
     * titles, so its titles are read again by id rather than by walking their libraries. Each
     * part is acted on at once, and the connection's cursor is saved after it, so a run that
     * stops, fails, or dies never reads a finished part again. One connection's reading stops at
     * {@see SettingsRegistry::RECENT_CHANGES_CONNECTION_READ_LIMIT_SECONDS}, keeps what it read,
     * and the run goes on to the next connection, because on 2026-11-27 one Jellyfin that saved
     * its whole library again held every run until it was stopped. From the second part of a run
     * on, a media server's read of titles asks the same limit between its libraries and between
     * its batches, and a part whose titles it did not finish keeps its cursor, so the next run
     * reads that part again. The first part's read of titles asks only the run's own limit and
     * Stop, so every run finishes at least one part, which a slow server that reads a part's
     * titles for longer than the limit would otherwise never do.
     *
     * `$mayGoOn` is asked before each connection, between two pages, and before the titles of a
     * part are read again, so the run's time limit or a Stop ends it there. A part that was read
     * and not acted on is read again by the next run. `$progress` hears a sentence for each step,
     * which the task shows on its row, and then how far the step has come, such as how many
     * changed items or titles it read. Its second argument is true for a sentence that opens a
     * step, because a step can wait a minute on its first page and its sentence must reach the
     * row at once, while how far it has come may wait for the reporter's spacing.
     *
     * @param ?\Closure(): bool $mayGoOn
     * @param ?\Closure(string, bool=): void $progress
     */
    public function run(?int $now = null, ?\Closure $mayGoOn = null, ?\Closure $progress = null, string $onlyConnection = ''): RecentChangesOutcome
    {
        $now ??= time();
        // The run opens the connections' run watch over its own list of the connections it could
        // not read, so the reads of changed and owed titles below ask a media manager that did
        // not answer, or that the connection monitor holds, nothing more.
        $this->runWatch?->begin();
        try {
            return $this->runOpen($now, $mayGoOn, $progress, $onlyConnection);
        } finally {
            $this->runWatch?->end();
        }
    }

    private function runOpen(int $now, ?\Closure $mayGoOn, ?\Closure $progress, string $onlyConnection): RecentChangesOutcome
    {
        $outcome = new RecentChangesOutcome($this->runWatch?->notRead() ?? $this->reach->notRead());
        $feeds = $this->feedConnections();
        if ($onlyConnection !== '') {
            $feeds = array_values(array_filter($feeds, static fn(Connection $connection): bool => $connection->id === $onlyConnection));
        }
        // A connection the connection monitor holds unavailable is not asked, because the
        // request cannot succeed, and the run's message says since when and why.
        $connections = $this->reach->askable($feeds, $outcome->notRead);
        foreach ($connections as $index => $connection) {
            if ($mayGoOn !== null && !$mayGoOn()) {
                $outcome->stopped = true;
                break;
            }
            // A paused server's changes name another server's items, and its cursor stays where it was.
            if (MediaServerService::tryFrom($connection->type) !== null && $this->pause->reasonForKey($connection->id, $connection->name) !== '') {
                $outcome->paused[] = $connection->name;
                continue;
            }
            $place = sprintf('%s, connection %d of %d', $connection->name, $index + 1, count($connections));
            $progress?->__invoke(sprintf('Reading the recent changes of %s.', $place), true);
            $this->readAndAct($connection, $place, $now, $outcome, $mayGoOn, $progress);
            if ($outcome->stopped) {
                break;
            }
        }

        $this->oweUnread($feeds, $outcome);

        // A run for one connection reads that connection's changes and the titles they name, and
        // leaves the reads that are due of other connections to the next run or scan.
        if (!$outcome->stopped && $onlyConnection === '') {
            $outcome->owedReads = $this->readOwedTitles($progress);
            // A file a media server has not listed waits on the server's next scan of its
            // library, and the run counts each scan the server made since, as a Library Scan
            // does, so the wait ends after the server's scans whatever started them.
            // docs/LIBRARY_SCAN_CONTRACT.md "A server that is not watching waits on its library's
            // next scan" states the rule. The task's line says which servers it reads the titles
            // from and how far it has come, as it does for the titles a connection's changes name.
            $outcome->serverWaitsRead = $this->serverWaits->runLibraryWaits(null, $progress === null ? null : static function (string $servers, int $titles) use ($progress): WorkProgressListener {
                $reader = new TitleReadProgress($servers, $titles, false, $progress);
                $reader->start();

                return $reader;
            }, $outcome->titleReadsNotAnswered(...));
        }

        return $outcome;
    }

    /**
     * The run's problem when it is only connections that gave it nothing to read, as
     * {@see ConnectionReach::onlyOutages()} answers it. A title read that a media server did not
     * answer is part of the same problem when the run names that server already.
     */
    public function onlyOutages(RecentChangesOutcome $outcome): ?OnlyConnectionOutages
    {
        return $outcome->failed === [] && array_all(array_keys($outcome->unansweredTitleReads), static fn(int|string $key): bool => $outcome->notRead->has((string) $key))
            ? $this->reach->onlyOutages($outcome->notRead)
            : null;
    }

    /**
     * Owes a read of each connection of the run that gave it no answer, asked and reaching nothing
     * or left out because the connection monitor holds it unavailable, so a run reads it once the
     * monitor sees it answer again, through {@see OwedRecentChangesReads}, and no folder its changes
     * name waits for a run that does not come while the task's schedule is off. A connection that
     * answered with something Tabularr could not use is owed nothing, because the monitor sees it
     * answer at once, and a run for it every five minutes would read it no better.
     *
     * The run's closing line then says that Tabularr reads them again once they answer, when every
     * connection it could not read is owed a read, and otherwise that the next run asks them again, or
     * that the next Library Scan reads them while the schedule of the task is off, which
     * {@see \App\Tasks\System\RecentChangesSyncSystemTask} tells the outcome.
     *
     * @param list<Connection> $feeds
     */
    private function oweUnread(array $feeds, RecentChangesOutcome $outcome): void
    {
        $unread = array_values(array_filter($feeds, static fn(Connection $connection): bool => $outcome->notRead->didNotAnswer($connection->id)));
        if ($unread === []) {
            return;
        }
        $owed = $this->owedChangeReads->owe(array_map(static fn(Connection $connection): string => $connection->id, $unread))->log($this->resultHandler, __METHOD__);
        $outcome->notReadOwed = $owed->isSuccess() && $outcome->notRead->accountsNotRead() === 0 && count($unread) === $outcome->notRead->count();
    }

    /**
     * Reads at most one part of a media server connection's changes for a scan, under a limit of
     * {@see SettingsRegistry::RECENT_CHANGES_SCAN_READ_LIMIT_SECONDS}, and queues a scan of each
     * folder they name that Tabularr does not hold at once, as a run of the task does, through
     * {@see queueOnce()}. A scan reads the feed after its walk, so a folder under the scan's own
     * folders that Tabularr still does not hold arrived after the walk passed it, and it is queued
     * too.
     *
     * The titles Tabularr holds that the changes name are handed back for the scan's own pass,
     * with the server's id of each title where a change gave one, and the cursor is saved only
     * once that pass read them, through {@see finishScanRead()}, so a scan that stops in the
     * middle loses no change and a change is acted on once, by whichever reader takes it first.
     * A read with no title to read saves its cursor at once. A server that saved most of what it
     * holds again, a paused server, and a read that failed hand back nothing and keep the cursor,
     * which leaves them to Get Recent Changes from Managers and Servers. docs/LIBRARY_SCAN_CONTRACT.md
     * "A scan reads what each media server says changed before it reads the server" states the rule.
     *
     * `$fence` holds the scan's own folders. Only the titles it holds are handed back, and when
     * the changes name a title Tabularr holds outside it, the cursor is not saved at all, so Get
     * Recent Changes from Managers and Servers, or a scan that covers that title, reads those
     * changes again. A folder this read queued is not queued again by that read, because the
     * cursor records the changes that named it. A read whose folders could not be queued, or whose
     * record of them the database did not take, keeps the cursor, so the next read queues them.
     * docs/LIBRARY_SCAN_CONTRACT.md "A scan over selected paths stays inside them" states the rule.
     */
    public function readForScan(Connection $connection, ScanFence $fence, ?int $now = null): ScanFeedRead
    {
        $now ??= time();
        $nothing = new ScanFeedRead($connection);
        if (MediaServerService::tryFrom(strtolower($connection->type)) === null || $this->feeds->forType($connection->type) === null) {
            return $nothing;
        }
        // A paused server's changes name another server's items, and its cursor stays where it was.
        if ($this->pause->reasonForKey($connection->id, $connection->name) !== '') {
            return $nothing;
        }
        // A server that did not answer earlier in the scan, or that the connection monitor holds
        // unavailable, is asked nothing, and the scan's closing line names it.
        if ($this->runWatch !== null && !$this->runWatch->mayAsk($connection->id)) {
            $this->owedChangeReads->owe([$connection->id])->log($this->resultHandler, __METHOD__);

            return $nothing;
        }
        $began = $this->clock->now();
        $read = $this->readConnection(
            $connection,
            $now,
            fn(): bool => $this->clock->now() - $began < SettingsRegistry::RECENT_CHANGES_SCAN_READ_LIMIT_SECONDS,
            null,
        );
        if (!$read instanceof RecentChangeRead) {
            $why = is_string($read) ? $read : ($read ?? ConnectionFailure::NoAnswer)->sentence($connection->name, ConnectionFailure::addressOf($connection));
            $this->logger->notice('A scan read no recent change of ' . LogText::name($connection->name) . ': ' . $why, LogCategory::forClass(self::class));
            if (!is_string($read)) {
                $this->runWatch?->notRead()?->failed($connection, $read);
                // A server that gave no answer is read by a run once the monitor sees it answer again.
                if ($read === null || !$read->answered()) {
                    $this->owedChangeReads->owe([$connection->id])->log($this->resultHandler, __METHOD__);
                }
            }

            return $nothing;
        }
        if ($read->savedAgain !== null) {
            $this->logger->verbose(sprintf(
                NameMark::fromStars('%s saved %s of the %s items it holds again, so the scan reads none of its changes and leaves them to *Get Recent Changes from Managers and Servers*.'),
                LogText::name($connection->name),
                CountFormatter::format($read->savedAgain->saved),
                CountFormatter::format($read->savedAgain->held),
            ), LogCategory::forClass(self::class));

            return $nothing;
        }

        $upToPresent = $read->asked && $read->complete;
        $queued = $this->queueOnce($read, new RecentChangesOutcome());
        $readTitles = $fence->keep($read->readTitles);
        $leftOut = count($read->readTitles) - count($readTitles);
        if ($leftOut > 0) {
            $this->logger->verbose(sprintf(
                NameMark::fromStars('The recent changes of %s name %s outside the scanned folders, so this scan reads none of %s and keeps the saved position of the changes, and *Get Recent Changes from Managers and Servers* reads them.'),
                LogText::name($connection->name),
                CountFormatter::withNoun($leftOut, 'title', 'titles'),
                $leftOut === 1 ? 'it' : 'them',
            ), LogCategory::forClass(self::class));
        }
        $result = new ScanFeedRead(
            $connection,
            $readTitles,
            array_intersect_key($read->titleItemIds, array_fill_keys($readTitles, true)),
            array_values(array_unique([...$read->readTitles, ...$read->scanTitles])),
            $upToPresent,
            $leftOut === 0 && $queued ? $read->cursor : null,
            $read->changes,
            $read->takenKeys,
        );
        if ($read->changes > 0) {
            $this->logger->verbose(sprintf(
                'A scan read %s of %s%s: %s to read in the scan, and %s that Tabularr does not hold.',
                CountFormatter::withNoun($read->changes, 'recent change', 'recent changes'),
                LogText::name($connection->name),
                $upToPresent ? ' up to the present' : ', a part of them',
                CountFormatter::withNoun(count($read->readTitles), 'title', 'titles'),
                CountFormatter::withNoun(count($read->scanTitles), 'folder', 'folders'),
            ), LogCategory::forClass(self::class));
        }
        if ($readTitles !== []) {
            return $result;
        }
        $this->finishScanRead($result, true);

        return new ScanFeedRead($connection, [], [], $result->namedTitlePaths, $upToPresent, null, $read->changes);
    }

    /**
     * Saves the cursor of a scan's read once the scan's pass read its titles, which
     * `$titlesRead` says: the pass of that connection failed no page, was not stopped, and was
     * not paused. A pass that did not read them keeps the cursor, so the next reader reads the
     * same changes again. The folders the changes name that Tabularr does not hold were queued by
     * {@see readForScan()} already, so a scan that keeps the cursor leaves no folder waiting.
     */
    public function finishScanRead(ScanFeedRead $read, bool $titlesRead): void
    {
        if ($read->cursor === null || (!$titlesRead && $read->titlePaths !== [])) {
            return;
        }
        $this->saveTaking($read->connection, $read->cursor, $read->takenKeys);
    }

    /**
     * Queues a scan of each folder a read's changes name that Tabularr does not hold, unless an
     * earlier read queued it for the same changes, and records those changes in the stored cursor,
     * and answers whether the read may go on to save its cursor.
     *
     * The first read that lists a change queues its folder at once, whether it then takes the
     * change or keeps the cursor, as a scan whose server did not answer for the titles or whose
     * changes name a title outside its folders keeps it, and no later read of the same changes
     * queues the folder again, because the cursor holds their keys until a read takes them. A
     * change the server makes again carries a new key, so it queues the folder once more. The
     * queued scan carries every id the server's changes gave each folder, so it fetches the
     * folder's title by them.
     *
     * Before it queues anything it asks the database to take a write of the stored cursor, because
     * a record that cannot be saved leaves the folders to the next read, which would queue them
     * again, and so would each scan it queued, one scan after another for as long as the database
     * refuses the write. A read whose cursor the database does not take, or whose folders the queue
     * refused, queues nothing more and keeps the cursor, so the next read queues them. A read that
     * stops between the queue and the record, as a worker that is killed does, has queued the
     * folders and leaves the changes to the next read, which queues them once more, so no folder is
     * lost and a scan still waiting in the queue takes the second request in.
     */
    private function queueOnce(RecentChangeRead $read, RecentChangesOutcome $outcome): bool
    {
        if ($read->scanTitles === []) {
            return true;
        }
        $known = $this->alreadyQueued($read);
        $folders = [];
        foreach ($read->scanTitles as $folder) {
            $changes = $read->scanTitleChanges[$folder] ?? [];
            if ($changes === [] || array_diff_key($changes, $known) !== []) {
                $folders[] = $folder;
            }
        }
        $again = count($read->scanTitles) - count($folders);
        if ($again > 0) {
            $this->logger->verbose(sprintf(
                'The recent changes of %s name %s whose scan an earlier read queued for the same changes, so this read %s again.',
                LogText::name($read->connection->name),
                CountFormatter::withNoun($again, 'folder', 'folders'),
                $again === 1 ? 'does not queue it' : 'queues none of them',
            ), LogCategory::forClass(self::class));
        }
        if ($folders === []) {
            return true;
        }
        if ($this->cursors->confirmWritable($read->connection->id)->log($this->resultHandler, __METHOD__)->isFailure()) {
            return false;
        }
        $queuedFolders = $this->queueScans($read, $folders, $outcome);
        if ($queuedFolders === null) {
            return false;
        }
        $keys = [];
        foreach ($queuedFolders as $folder) {
            $keys += $read->scanTitleChanges[$folder] ?? [];
        }

        return $keys === [] || $this->recordQueued($read->connection, $keys);
    }

    /**
     * The keys of the changes whose folders a read of the connection queued already, as the stored
     * cursor holds them when this read is about to queue: those it records as queued, and those a
     * read took in since this read began, because every read queues its folders before it takes
     * its changes. The cursor as this read found it at its start is not enough, because a scan and
     * a run can read the same server at once, and a run's read lasts up to ten minutes, so the
     * other read may have queued and taken the same changes meanwhile. A stored cursor that cannot
     * be read leaves the record as this read found it.
     *
     * @return array<string, int|null>
     */
    private function alreadyQueued(RecentChangeRead $read): array
    {
        $found = $this->cursors->find($read->connection->id)->log($this->resultHandler, __METHOD__);
        $stored = $found->isSuccess() ? $found->getValue() : null;
        if ($stored === null) {
            return $read->cursor->queued ?? [];
        }

        return $stored->queued + $stored->taken + array_fill_keys($stored->seen, null);
    }

    /**
     * Adds the changes whose folders a read queued to the stored cursor's record of them, and
     * changes nothing else in it, so a read that keeps the cursor still holds them for the next
     * read. False means the database did not take the write.
     *
     * @param array<string, int|null> $keys
     */
    private function recordQueued(Connection $connection, array $keys): bool
    {
        $saved = $this->cursors->change(
            $connection->id,
            static fn(?ConnectionChangeCursor $stored): ?ConnectionChangeCursor => $stored?->withQueued($stored->queued + $keys),
        )->log($this->resultHandler, __METHOD__);

        return $saved->isSuccess() && $saved->getValue();
    }

    /**
     * Saves a read's cursor, and answers whether the database took it. Every read that moves the
     * cursor saves it here, and a read that failed saves only its count through
     * {@see saveTimedOutReads()}. The record of queued changes it saves is the stored one as it is
     * now, which another read may have added to since this read began, less the changes this read
     * takes in and those stamped before the overlap the next read asks from, because no later read
     * lists them again.
     *
     * @param list<string> $takenKeys the keys of the changes the cursor takes in
     */
    private function saveTaking(Connection $connection, ConnectionChangeCursor $cursor, array $takenKeys): bool
    {
        $oldest = $cursor->since - SettingsRegistry::RECENT_CHANGES_OVERLAP_SECONDS;
        $saved = $this->cursors->change(
            $connection->id,
            static function (?ConnectionChangeCursor $stored, bool $read) use ($cursor, $takenKeys, $oldest): ConnectionChangeCursor {
                $queued = array_diff_key($read ? ($stored->queued ?? []) : $cursor->queued, array_fill_keys($takenKeys, true));

                return $cursor->withQueued(array_filter($queued, static fn(?int $stamp): bool => $stamp === null || $stamp >= $oldest));
            },
        )->log($this->resultHandler, __METHOD__);
        if (!$saved->isSuccess() || !$saved->getValue()) {
            return false;
        }
        // The connection answered and its changes were read, so a read it was owed is made.
        $this->owedChangeReads->settle($connection->id)->log($this->resultHandler, __METHOD__);

        return true;
    }

    /**
     * Reads one connection part by part, acts on each part, and saves its cursor after each, until
     * the read is complete, its own limit passes, or the run stops. A connection that cannot be
     * read, or that its limit stops, is put in the outcome with a sentence that says why and what
     * the next run does.
     *
     * @param ?\Closure(): bool $mayGoOn
     * @param ?\Closure(string, bool=): void $progress
     */
    private function readAndAct(Connection $connection, string $place, int $now, RecentChangesOutcome $outcome, ?\Closure $mayGoOn, ?\Closure $progress): void
    {
        $began = $this->clock->now();
        $limit = SettingsRegistry::RECENT_CHANGES_CONNECTION_READ_LIMIT_SECONDS;
        $withinLimit = fn(): bool => $this->clock->now() - $began < $limit;
        $mayReadOn = static fn(): bool => ($mayGoOn === null || $mayGoOn()) && $withinLimit();
        $tell = $progress === null ? null : static function (int $read, int $total) use ($progress, $place): void {
            $progress($total > $read
                ? sprintf('Reading the recent changes of %s: %s of %s changed items read.', $place, CountFormatter::format($read), CountFormatter::format($total))
                : sprintf('Reading the recent changes of %s: %s read.', $place, CountFormatter::withNoun($read, 'changed item', 'changed items')));
        };
        $counted = false;
        // The libraries this run walked, by their folders on this machine, where each walk answered
        // every change of its library up to its start, a whole walk or a filtered walk that proved
        // itself, each with the newest change stamp the read had taken before the walk began.
        // docs/LIBRARY_SCAN_CONTRACT.md "A run walks a library at most once" states the rule.
        /** @var array<string, int|null> $walked */
        $walked = [];
        // The change keys of the items the run's reads of titles read, which tell a later part's
        // change with no stamp that a walk read from one the server saved after the walk.
        $readKeys = new MediaServerReadKeys();
        // The first part's read of titles asks only the run's own limit and Stop, because a part
        // can name 1,500 titles, which a slow server reads for longer than the connection's
        // limit, and a part that limit stopped would be read again from its first title by every
        // run and never finish.
        $firstPart = true;
        while (true) {
            $read = $this->readConnection($connection, $now, $mayReadOn, $tell, $walked, $readKeys);
            if ($read instanceof ConnectionFailure || $read === null) {
                $outcome->notRead->failed($connection, $read);

                return;
            }
            if (is_string($read)) {
                $outcome->notRead($connection->name, $read);

                return;
            }
            if (!$counted) {
                $outcome->connections++;
                $counted = true;
            }
            // The part's folders that Tabularr does not hold are queued at once, and their changes
            // recorded in the cursor, so a run that keeps the cursor leaves no folder waiting and
            // the next run that reads the part again queues none of them again. A part whose folders
            // could not be queued or recorded keeps the cursor, so the next run queues them.
            if (!$this->queueOnce($read, $outcome)) {
                return;
            }
            // The titles it named were not read again, so the next run reads this part again.
            if ($read->readTitles !== [] && $mayGoOn !== null && !$mayGoOn()) {
                $outcome->stopped = true;

                return;
            }
            if ($read->savedAgain !== null) {
                $this->readSavedLibraries($read, $read->savedAgain, $outcome, $mayGoOn, $progress);

                return;
            }
            $titleProgress = null;
            if ($read->readTitles !== [] && $progress !== null) {
                $titleProgress = new TitleReadProgress(
                    $connection->name,
                    count($read->readTitles),
                    ConnectionRole::forType($connection->type) === ConnectionRole::MediaManager,
                    $progress,
                );
                $titleProgress->start();
            }
            $stats = $this->readTitles([$read], $outcome, $titleProgress, $firstPart ? $mayGoOn : $mayReadOn)[$connection->id] ?? null;
            $unread = $stats !== null && ($stats->getPagesFailed() > 0 || $stats->stoppedEarly()) ? $stats : null;
            $firstPart = false;
            if ($unread !== null && $unread->getPagesFailed() > 0) {
                $outcome->notRead($connection->name, sprintf(
                    '%s did not answer %s of the requests for the %s its recent changes name, so the next run reads those changes again.',
                    $connection->name,
                    CountFormatter::format($unread->getPagesFailed()),
                    CountFormatter::withNoun(count($read->readTitles), 'title', 'titles'),
                ));

                return;
            }
            if ($unread !== null) {
                // The read stopped between two libraries or batches, so this part keeps its cursor.
                if ($mayGoOn !== null && !$mayGoOn()) {
                    $outcome->stopped = true;

                    return;
                }
                $this->stopAtLimit($connection, $outcome, $progress, $began, sprintf(
                    'Tabularr read %s for %s, past its limit of %s for one run, and stopped while it read again the titles of the last part of its changes, so the next run reads that part again.',
                    $connection->name,
                    DurationFormatter::words((int) round($this->clock->now() - $began)),
                    DurationFormatter::words($limit),
                ));

                return;
            }
            // A part counts once its titles were read, so a part the next run reads again is not
            // counted twice, the same as its titles.
            $outcome->changes += $read->changes;
            $outcome->titlesRead += $read->answeredTitles;
            $outcome->answeredByWalk($connection->name, $read->answeredTitles, $read->leftTitles, $read->walkedFoldersNamed);
            foreach ($stats?->walkedFolders() ?? [] as $folder) {
                if (!array_key_exists($folder, $walked)) {
                    $walked[$folder] = $read->newestStamp;
                }
            }
            if ($stats !== null) {
                $readKeys->absorb($stats->readKeys());
            }
            if ($read->cursor === null || !$this->saveTaking($connection, $read->cursor, $read->takenKeys)) {
                return;
            }
            if ($read->complete) {
                return;
            }
            if ($mayGoOn !== null && !$mayGoOn()) {
                $outcome->stopped = true;

                return;
            }
            if (!$withinLimit()) {
                $this->stopAtLimit($connection, $outcome, $progress, $began, sprintf(
                    'Tabularr read %s for %s, past its limit of %s for one run, so it went on to the next connection, and the next run goes on from where this one stopped.',
                    $connection->name,
                    DurationFormatter::words((int) round($this->clock->now() - $began)),
                    DurationFormatter::words($limit),
                ));

                return;
            }
        }
    }

    /**
     * Reads once each library of a media server that saved most of what it holds again, in place
     * of its changes, and moves its cursor to the moment its first page answered at, so the next
     * run asks only for what the server saved after that. The read is the scoped pass that reads
     * changed titles again, with these libraries' folders as its titles, so it walks a library
     * when walking costs less than asking for each title, and the shows a TV library's count check
     * reads again, or a walk that the count check started in full, may remove the rows of items
     * the server no longer lists. A server saves most of what
     * it holds again only when a read starts afresh, so this read is always the run's first part,
     * and like the first part's read of titles it asks only the run's own limit and Stop, because
     * a slow server reads a library for longer than the connection's limit, and a read that limit
     * stopped would be started again by every run and never finish. A read that a page failed or
     * that the run stopped keeps the cursor, so the next run finds the same libraries and reads
     * them again.
     *
     * @param ?\Closure(): bool $mayGoOn
     * @param ?\Closure(string, bool=): void $progress
     */
    private function readSavedLibraries(RecentChangeRead $read, SavedLibraries $saved, RecentChangesOutcome $outcome, ?\Closure $mayGoOn, ?\Closure $progress): void
    {
        $connection = $read->connection;
        $names = array_map(strval(...), array_keys($saved->folders));
        $libraries = sprintf(
            '%s %s',
            CountFormatter::noun(count($names), 'library', 'libraries'),
            count($names) <= ListWords::LISTED ? ListWords::joined($names) : ListWords::firstAndMore($names),
        );
        $lead = sprintf(
            '%s had saved %s of the %s items it holds again',
            $connection->name,
            CountFormatter::format($saved->saved),
            CountFormatter::format($saved->held),
        );
        $service = MediaServerService::tryFrom(strtolower($connection->type));
        if ($read->libraryFolders === [] || $service === null) {
            $this->saveCursor($read);
            $outcome->readLibraries($connection->name, $lead . ', none of them in a library Tabularr reads, so the next run reads only what it saves after that.');

            return;
        }

        $titleProgress = null;
        if ($progress !== null) {
            $titleProgress = new TitleReadProgress($connection->name, 0, false, $progress, sprintf('Reading the %s of %s once, because it saved most of what it holds again', $libraries, $connection->name));
            $titleProgress->start();
        }
        $stats = $this->mediaServerSync->syncScopedForPaths($service, [], new MediaServerSyncRequest(
            sweep: false,
            respectWatermark: false,
            fullWalk: false,
            progress: $titleProgress,
            pendingTitlePaths: [$connection->id => $read->libraryFolders],
            mayGoOn: $mayGoOn,
            sweepsAfterCountCheck: true,
        ))[$connection->id] ?? null;
        if ($stats !== null && $stats->getPagesFailed() > 0) {
            $outcome->notRead($connection->name, sprintf(
                '%s, and reading its %s once failed on %s, so the next run reads them again.',
                $lead,
                $libraries,
                CountFormatter::withNoun($stats->getPagesFailed(), 'page', 'pages'),
            ));

            return;
        }
        // Only the run's own limit or Stop can stop this read, so a read stopped early is a run
        // that was stopped.
        if ($stats !== null && $stats->stoppedEarly()) {
            $outcome->stopped = true;

            return;
        }
        $this->saveCursor($read);
        $outcome->readLibraries($connection->name, sprintf('%s, so Tabularr read its %s once rather than each change, and the next run reads only what it saves after that.', $lead, $libraries));
    }

    private function saveCursor(RecentChangeRead $read): void
    {
        if ($read->cursor !== null) {
            $this->saveTaking($read->connection, $read->cursor, $read->takenKeys);
        }
    }

    /**
     * Puts a connection whose read reached its limit in the outcome with `$sentence`, logs the
     * sentence, and says on the task's line that the read stopped.
     *
     * @param ?\Closure(string, bool=): void $progress
     */
    private function stopAtLimit(Connection $connection, RecentChangesOutcome $outcome, ?\Closure $progress, float $began, string $sentence): void
    {
        $outcome->readInPart($connection->name, $sentence);
        $this->logger->notice($sentence, LogCategory::forClass(self::class));
        $progress?->__invoke(sprintf(
            'Stopped reading %s after %s, past its limit of %s, and the next run goes on from there.',
            $connection->name,
            DurationFormatter::words((int) round($this->clock->now() - $began)),
            DurationFormatter::words(SettingsRegistry::RECENT_CHANGES_CONNECTION_READ_LIMIT_SECONDS),
        ), true);
    }

    /**
     * Reads one connection's changes since its cursor and sorts the titles they name. A first
     * read places the cursor an hour before `$now` and asks nothing, so the next read reaches a
     * server whose clock runs behind this machine's. A string is the sentence that says why the
     * cursor or the library lookup could not be read, or that the service's answer took too long,
     * and what the next run does. A request the service did not answer is the kind of its
     * failure, which the run's message names together with the other connections that did not
     * answer.
     *
     * A title in a library that `$walked` holds is answered by that walk when every change that
     * names it was stamped before the second of the newest change the read had taken before the
     * walk began, and is not read again. A title changed after that is left to the next read: its later
     * changes are not taken in, and the cursor's `since` moves no further than that moment, kept
     * under {@see ConnectionChangeCursor::WALKED_THROUGH} until the read finishes, so the next read
     * lists them again. A change with no stamp that a walk answered is taken in only when
     * `$readKeys` holds its key, so the walk read the item as the change names it, and is otherwise
     * left for the next read to read when the server lists it again, see {@see answeredByWalks()}.
     *
     * @param \Closure(): bool $mayReadOn whether the read may ask for another page
     * @param ?\Closure(int, int): void $tell hears how far the read has come
     * @param array<string, int|null> $walked the libraries this run walked, by their folders on this machine, each with the newest change stamp the read had taken before the walk began
     * @param ?MediaServerReadKeys $readKeys the change keys of the items this run's reads of titles read
     * @return RecentChangeRead|string|ConnectionFailure|null the read, the sentence for a fault of
     *         Tabularr's own or a read that ran out of time, or the kind of a failed request, which
     *         is null when the failure carried none
     */
    private function readConnection(Connection $connection, int $now, \Closure $mayReadOn, ?\Closure $tell, array $walked = [], ?MediaServerReadKeys $readKeys = null): RecentChangeRead|string|ConnectionFailure|null
    {
        $feed = $this->feeds->forType($connection->type);
        $found = $this->cursors->find($connection->id)->log($this->resultHandler, __METHOD__);
        if ($feed === null || $found->isFailure()) {
            return sprintf('Tabularr could not read from its database where the last read of %s stopped, so the next run tries again.', $connection->name);
        }
        $cursor = $found->getValue();
        if ($cursor === null) {
            $this->logger->verbose('Recent changes of ' . LogText::name($connection->name) . ' are read from an hour ago on.', LogCategory::forClass(self::class));

            return new RecentChangeRead($connection, new ConnectionChangeCursor($now - SettingsRegistry::RECENT_CHANGES_FIRST_READ_LOOKBACK_SECONDS), asked: false);
        }
        // The count of reads that ran out of time is Tabularr's own, so the adapter never sees
        // it, and every cursor saved from here on leaves it out unless the read runs out again.
        $timedOut = $cursor->timedOutReads();
        $cursor = $cursor->withTimedOutReads(0);
        // The moment an earlier part of this read may move the cursor to at most is Tabularr's
        // own as well.
        $walkedThrough = $cursor->walkedThrough();
        $cursor = $cursor->withWalkedThrough(null);

        $overlap = SettingsRegistry::RECENT_CHANGES_OVERLAP_SECONDS;
        $roots = $this->libraryRoots();
        $mapper = (new PathMapper($connection->pathMappings, $roots))->withRefusalLog($this->resultHandler, __METHOD__);
        $isServer = ConnectionRole::forType($connection->type) === ConnectionRole::MediaServer;
        $titles = $isServer
            ? new ChangedTitles(SettingsRegistry::RECENT_CHANGES_READ_PART_TITLES, fn(string $remote): ?string => $this->localPath($mapper, $remote)[1] ?? null)
            : null;
        // A media server lists its changes library by library, so it is told which of its folders a
        // library path covers, and lists no library that holds no file Tabularr reads.
        $page = $feed->changesSince($connection, new ConnectionChangeQuery(
            $cursor->since - $overlap,
            $cursor->state,
            SettingsRegistry::RECENT_CHANGES_READ_PART_CHANGES,
            $mayReadOn,
            $tell,
            $titles,
            $isServer ? static fn(string $remote): bool => self::overlapsALibrary($mapper, $roots, $remote) : null,
        ))
            ->log($this->resultHandler, __METHOD__);
        if ($page->isFailure()) {
            if ($page->getFailureReason() === TransferFailure::TimeLimit) {
                return $this->afterTimedOutRead($connection, $cursor, $timedOut + 1, $now);
            }
            if ($timedOut > 0) {
                // A failure of another kind ends the row of reads that ran out of time.
                $this->saveTimedOutReads($connection, $cursor, 0);
            }

            return ConnectionFailure::of($page);
        }
        $answer = $page->getValue();
        $was = $cursor->state[ConnectionChangeFeed::SERVER_STATE] ?? '';
        $is = $answer->state[ConnectionChangeFeed::SERVER_STATE] ?? '';
        if ($was !== '' && $is !== '' && $was !== $is) {
            // Its changes were stamped by another server's clock, and their keys are that server's.
            $this->logger->notice(LogText::name($connection->name) . ' answers as another server than its last read, so its recent changes are read from an hour ago on.', LogCategory::forClass(self::class));

            return new RecentChangeRead($connection, new ConnectionChangeCursor($now - SettingsRegistry::RECENT_CHANGES_FIRST_READ_LOOKBACK_SECONDS, [], [ConnectionChangeFeed::SERVER_STATE => $is]), asked: false);
        }

        if ($answer->savedAgain !== null) {
            // Only a folder that overlaps a library path is read, so a server library Tabularr
            // does not hold reads nothing.
            $roots = $this->libraryRoots();
            $folders = [];
            /** @var array<string, list<string>> $held the server's libraries Tabularr holds, with their folders in the server's paths */
            $held = [];
            foreach ($answer->savedAgain->folders as $name => $remoteFolders) {
                foreach ($remoteFolders as $remote) {
                    foreach ($mapper->toLocalCandidates($remote) as $local) {
                        foreach ($roots as $root) {
                            if (PathNormalizer::pathsOverlap($local, $root)) {
                                $folders[$local] = true;
                                $held[(string) $name] = $remoteFolders;
                            }
                        }
                    }
                }
            }
            $savedAgain = new SavedLibraries($answer->savedAgain->saved, $answer->savedAgain->held, $held);
            $this->logger->verbose(sprintf(
                '%s saved %s of the %s items it holds again, in its libraries %s, so those Tabularr holds are read once rather than each change.',
                LogText::name($connection->name),
                CountFormatter::format($answer->savedAgain->saved),
                CountFormatter::format($answer->savedAgain->held),
                ListWords::joined(array_map(strval(...), array_keys($answer->savedAgain->folders))),
            ), LogCategory::forClass(self::class));

            return new RecentChangeRead($connection, self::advance($cursor, $answer, $overlap), savedAgain: $savedAgain, libraryFolders: array_map(strval(...), array_keys($folders)));
        }

        // A change an earlier part of the same read took in was acted on as well.
        $seen = array_fill_keys($cursor->seen, true) + $cursor->taken;
        $fresh = array_values(array_filter($answer->changes, static fn(ConnectionChange $change): bool => !array_key_exists($change->key, $seen)));
        if ($fresh === [] && $answer->state === $cursor->state && $answer->complete) {
            $this->logger->debug(LogText::name($connection->name) . ' reported no change.', LogCategory::forClass(self::class));

            // A read that ran out of time before this one is saved without its count, so a later
            // one starts a new row.
            return new RecentChangeRead($connection, $timedOut > 0 ? $cursor : null);
        }

        $sorted = $this->sortTitles($mapper, $fresh);
        if ($sorted === null) {
            return sprintf('Tabularr could not look up in its database the files that the recent changes of %s name, so the next run reads these changes again.', $connection->name);
        }
        [$scanTitles, $readTitles, $titleItemIds, $titleChanges] = $sorted;
        $newestStamp = self::newestStamp([...array_values($cursor->taken), ...array_map(static fn(ConnectionChange $change): ?int => $change->stamp, $answer->changes)]);
        [$readTitles, $answered, $leftKeys, $leftThrough, $foldersNamed, $unseenKeys] = self::answeredByWalks($readTitles, $titleChanges, $walked, $readKeys ?? new MediaServerReadKeys());
        if ($leftThrough !== null) {
            $walkedThrough = $walkedThrough === null ? $leftThrough : min($walkedThrough, $leftThrough);
        }
        if ($answered > 0 || $leftKeys !== []) {
            $this->logger->verbose(sprintf(
                'The recent changes of %s name %s in a library this run walked already, so that walk answers them and none is read again%s.',
                LogText::name($connection->name),
                CountFormatter::withNoun($answered + count(array_unique(array_values($leftKeys))), 'title', 'titles'),
                $leftKeys === [] ? '' : sprintf(', and the %s changed after the walk began are left to the next read', CountFormatter::withNoun(count(array_unique(array_values($leftKeys))), 'title', 'titles')),
            ), LogCategory::forClass(self::class));
        }

        $notTaken = $leftKeys + $unseenKeys;
        $read = new RecentChangeRead(
            $connection,
            self::advance($cursor, $answer, $overlap, $notTaken, $walkedThrough),
            $scanTitles,
            $readTitles,
            count($fresh),
            $answer->complete,
            titleItemIds: $titleItemIds,
            newestStamp: $newestStamp,
            answeredTitles: $answered,
            leftTitles: count(array_unique(array_values($leftKeys))),
            walkedFoldersNamed: $foldersNamed,
            scanTitleChanges: array_intersect_key($titleChanges, array_fill_keys($scanTitles, true)),
            takenKeys: array_values(array_filter(
                array_map(static fn(ConnectionChange $change): string => $change->key, $answer->changes),
                static fn(string $key): bool => !isset($notTaken[$key]),
            )),
        );
        if ($fresh !== []) {
            $this->logger->verbose(sprintf(
                '%s reported %s: %s to read, %s to scan.',
                LogText::name($connection->name),
                CountFormatter::withNoun(count($fresh), 'change', 'changes'),
                CountFormatter::withNoun(count($readTitles), 'title', 'titles'),
                CountFormatter::withNoun(count($scanTitles), 'folder', 'folders'),
            ), LogCategory::forClass(self::class));
        }

        return $read;
    }

    /**
     * Counts a read whose answer began and did not arrive within its time, and answers the
     * sentence for the run's closing line.
     *
     * A media manager answers only everything since a moment, so a history that took longer than
     * the limit to arrive takes as long on every later run and grows with every import, which
     * would hold the connection's cursor for good. The first such read keeps the cursor, because
     * a manager that was only slow that once answers in time on the next run. After
     * {@see SettingsRegistry::RECENT_CHANGES_TIMED_OUT_READS_BEFORE_MOVE} in a row the cursor is
     * placed where a first read places it, an hour before the run, and the changes before it are
     * left to the next library scan, which finds every file on the disk without them.
     */
    private function afterTimedOutRead(Connection $connection, ConnectionChangeCursor $cursor, int $count, int $now): string
    {
        $limit = DurationFormatter::words(SettingsRegistry::RECENT_CHANGES_CONNECTION_READ_LIMIT_SECONDS);
        if ($count < SettingsRegistry::RECENT_CHANGES_TIMED_OUT_READS_BEFORE_MOVE) {
            $this->saveTimedOutReads($connection, $cursor, $count);

            return sprintf(
                'The recent changes of %s took longer than %s to arrive, so the next run asks for them again, and if they take as long again, Tabularr reads its changes from an hour before that run on and leaves the earlier ones to the next library scan.',
                $connection->name,
                $limit,
            );
        }

        $this->saveTaking($connection, new ConnectionChangeCursor($now - SettingsRegistry::RECENT_CHANGES_FIRST_READ_LOOKBACK_SECONDS, [], $cursor->state, $cursor->taken), []);
        $this->logger->notice(sprintf(
            'The recent changes of %s took longer than %s to arrive in %d runs in a row, so they are read from an hour ago on.',
            LogText::name($connection->name),
            $limit,
            $count,
        ), LogCategory::forClass(self::class));

        return sprintf(
            'The recent changes of %s took longer than %s to arrive in %s runs in a row, so Tabularr now reads its changes from an hour ago on, and the earlier changes are left to the next library scan.',
            $connection->name,
            $limit,
            CountFormatter::format($count),
        );
    }

    /**
     * Saves the count of a connection's reads in a row that ran out of time on its stored cursor as
     * it is now, and changes nothing else in it, because a read that failed moves the cursor no
     * further, and a scan that read the same server while this read's request was in flight may
     * have moved the cursor and recorded queued changes, which the cursor this read began with
     * would take back. A stored cursor that cannot be read leaves the one this read began with.
     */
    private function saveTimedOutReads(Connection $connection, ConnectionChangeCursor $began, int $count): void
    {
        $this->cursors->change(
            $connection->id,
            static fn(?ConnectionChangeCursor $stored): ConnectionChangeCursor => ($stored ?? $began)->withTimedOutReads($count),
        )->log($this->resultHandler, __METHOD__);
    }

    /**
     * The cursor after an answer: the newest moment it covers, and the keys inside the overlap
     * before that moment, so a change stamped there is taken in once.
     *
     * A part of a read that is not finished keeps the moment and the seen keys, so the next part
     * asks for the same changes, and adds the changes it took in to the cursor's `$taken`. The
     * finished read then moves the cursor to the newest change of all its parts and counts every
     * one of them inside the overlap as seen, because its last part holds only some of them. On
     * lab guest 650 on 2026-12-01 a cursor built from the last part alone stayed for ten hours at
     * a bulk add of 20,000 episodes, past the new episode the first part held, and each read
     * named again the 316 shows of the earlier parts. A feed that gives the moment its answer
     * covers keeps it, because only the feed knows how far a read in parts reached.
     *
     * The changes `$left` names, those of a library this run walked that came after the walk
     * began or that carry no stamp to tell, are not taken in, and `$walkedThrough` is the moment the
     * cursor moves to at most, so the next read lists them again. A part that is not finished keeps that moment in its state,
     * and keeps the changes it took in within the overlap before it, which the next read lists
     * again.
     *
     * @param array<string, string> $left the keys of the changes left to the next read, each with its title folder
     */
    private static function advance(ConnectionChangeCursor $cursor, ConnectionChangePage $answer, int $overlap, array $left = [], ?int $walkedThrough = null): ConnectionChangeCursor
    {
        $taken = $cursor->taken;
        foreach ($answer->changes as $change) {
            if (!isset($left[$change->key])) {
                $taken[$change->key] = $change->stamp;
            }
        }
        $newest = self::newestStamp(array_values($taken));
        if (!$answer->complete) {
            $keptFrom = $newest ?? $cursor->since;
            if ($walkedThrough !== null) {
                $keptFrom = min($keptFrom, $walkedThrough);
            }

            return (new ConnectionChangeCursor($cursor->since, $cursor->seen, $answer->state, self::within($taken, $keptFrom, $overlap), $cursor->queued))->withWalkedThrough($walkedThrough);
        }
        $through = $answer->through ?? $newest;
        $since = max($cursor->since, $through ?? $cursor->since);
        if ($walkedThrough !== null) {
            $since = max($cursor->since, min($since, $walkedThrough));
        }

        return new ConnectionChangeCursor($since, array_map(strval(...), array_keys(self::within($taken, $since, $overlap))), $answer->state, [], $cursor->queued);
    }

    /**
     * The newest of `$stamps`, or null when none is a stamp.
     *
     * @param list<int|null> $stamps
     */
    private static function newestStamp(array $stamps): ?int
    {
        $known = array_values(array_filter($stamps, 'is_int'));

        return $known === [] ? null : max($known);
    }

    /**
     * Splits the titles a part names to read again into those a walk earlier in the run answered
     * and those it did not. A title in a walked library is answered when each change that names it
     * has no stamp or was stamped before the walk's moment, because the walk began after the read
     * had taken a change of that moment, and an item saved before the walk began was read by it as
     * it is now. A change stamped in the moment's own second is not answered, because a stamp
     * counts whole seconds, so the item may have been saved in that second after the walk passed it. A change with no stamp comes from a feed whose cursor moves no further than
     * the moment its read began, which was before the walk, so a change after that moment is listed
     * again by the next read. A title with a change stamped later is left whole to the next read, and
     * the moment is the furthest the cursor moves. A title of a library walked with no stamp to
     * compare with, which only a feed whose changes carry no stamp leaves, is answered as well, and
     * one whose changes do carry stamps is read as any other.
     *
     * A change with no stamp that a walk answered is counted as seen only when `$readKeys` holds
     * its key, because Jellyfin and Emby key a change by the item's id and etag, which every save
     * changes, so a held key says the walk read the item as the change names it. A change whose key
     * the walk did not read was saved after the walk passed the item, or the walk kept no key for
     * it, and is not counted as seen. The next read asks from the server's clock at this read's
     * first page, so it lists such a change again when the server saved it after that moment, and
     * reads it.
     *
     * @param list<string> $titles the title folders to read again
     * @param array<string, array<string, int|null>> $titleChanges each title folder's changes, key to stamp
     * @param array<string, int|null> $walked the walked libraries' folders, each with its moment
     * @param MediaServerReadKeys $readKeys the change keys of the items the run's reads of titles read
     * @return array{0: list<string>, 1: int, 2: array<string, string>, 3: int|null, 4: list<string>, 5: array<string, string>} the titles to read, how many the walks answered, the keys of the changes left to the next read with their title folders, the earliest moment of a walk that left one, the walked folders the titles lie in, and the keys of the changes with no stamp that a walk answered with their title folders, which are not counted as seen
     */
    private static function answeredByWalks(array $titles, array $titleChanges, array $walked, MediaServerReadKeys $readKeys): array
    {
        if ($walked === []) {
            return [$titles, 0, [], null, [], []];
        }
        /** @var array<string, true> $named */
        $named = [];
        $read = [];
        $answered = 0;
        $left = [];
        /** @var array<string, string> $unseen */
        $unseen = [];
        $through = null;
        foreach ($titles as $title) {
            $inWalked = false;
            $moment = null;
            foreach ($walked as $folder => $walkMoment) {
                if (PathNormalizer::isAncestorOrEqualOnDisk((string) $folder, $title)) {
                    $inWalked = true;
                    $moment = $walkMoment;
                    $named[(string) $folder] = true;
                    break;
                }
            }
            if (!$inWalked) {
                $read[] = $title;
                continue;
            }
            $later = array_filter($titleChanges[$title] ?? [], static fn(?int $stamp): bool => $stamp !== null && ($moment === null || $stamp >= $moment));
            if ($later === []) {
                $answered++;
                foreach ($titleChanges[$title] ?? [] as $key => $stamp) {
                    if ($stamp === null && !$readKeys->holds((string) $key)) {
                        $unseen[(string) $key] = $title;
                    }
                }
                continue;
            }
            if ($moment === null) {
                $read[] = $title;
                continue;
            }
            foreach (array_keys($later) as $key) {
                $left[(string) $key] = $title;
            }
            $through = $through === null ? $moment : min($through, $moment);
        }

        return [$read, $answered, $left, $through, array_map(strval(...), array_keys($named)), $unseen];
    }

    /**
     * The changes of `$taken` with no stamp or a stamp inside the overlap before `$moment`, which
     * a read from that moment less the overlap can list again.
     *
     * @param array<array-key, int|null> $taken
     * @return array<string, int|null>
     */
    private static function within(array $taken, int $moment, int $overlap): array
    {
        $kept = [];
        foreach ($taken as $key => $stamp) {
            if ($stamp === null || $stamp >= $moment - $overlap) {
                $kept[(string) $key] = $stamp;
            }
        }

        return $kept;
    }

    /**
     * Splits the title folders the changes name into those a scan must walk and those the
     * library holds and only reads again. A folder needs a scan when a change left a file the
     * library holds no live row for, or took away a file the library still holds. The third list
     * holds, by title folder, every id the changes gave a title, because a movie folder that holds
     * two release files is two movie items on Jellyfin and Emby, and a read of one of them leaves
     * the other file with no row.
     *
     * The fourth list holds, by title folder, the key and stamp of each change that names it.
     *
     * @param list<ConnectionChange> $changes
     * @return array{0: list<string>, 1: list<string>, 2: array<string, list<string>>, 3: array<string, array<string, int|null>>}|null
     */
    private function sortTitles(PathMapper $mapper, array $changes): ?array
    {
        /** @var array<string, array<string, int|null>> $titleChanges title folder => change key => stamp */
        $titleChanges = [];
        /** @var array<string, string> $present local file path => title folder */
        $present = [];
        /** @var array<string, string> $gone */
        $gone = [];
        /** @var array<string, array<string, true>> $itemIds title folder => the server's ids of the title */
        $itemIds = [];
        foreach ($changes as $change) {
            foreach ($change->present as $remote) {
                $local = $this->localPath($mapper, $remote);
                if ($local !== null) {
                    $present[$local[0]] = $local[1];
                    $titleChanges[$local[1]][$change->key] = $change->stamp;
                    if ($change->titleItemId !== null) {
                        $itemIds[$local[1]][$change->titleItemId] = true;
                    }
                }
            }
            foreach ($change->gone as $remote) {
                $local = $this->localPath($mapper, $remote);
                if ($local !== null) {
                    $gone[$local[0]] = $local[1];
                    $titleChanges[$local[1]][$change->key] = $change->stamp;
                }
            }
        }
        if ($present === [] && $gone === []) {
            return [[], [], [], []];
        }

        $live = $this->targets->liveFilePaths(array_keys($present + $gone))->log($this->resultHandler, __METHOD__);
        $titles = array_values(array_unique([...array_values($present), ...array_values($gone)]));
        $held = $this->targets->heldTitlePaths($titles)->log($this->resultHandler, __METHOD__);
        if ($live->isFailure() || $held->isFailure()) {
            return null;
        }
        $liveFiles = $live->getValue();

        /** @var array<string, true> $scan */
        $scan = [];
        foreach ($present as $file => $title) {
            if (!isset($liveFiles[$file])) {
                $scan[$title] = true;
            }
        }
        foreach ($gone as $file => $title) {
            if (isset($liveFiles[$file]) && !isset($present[$file])) {
                $scan[$title] = true;
            }
        }
        $read = [];
        foreach ($titles as $title) {
            if (!isset($scan[$title]) && isset($held->getValue()[$title])) {
                $read[] = $title;
            }
        }

        return [array_map(strval(...), array_keys($scan)), $read, array_map(static fn(array $ids): array => array_map(strval(...), array_keys($ids)), $itemIds), $titleChanges];
    }

    /**
     * The local spelling of a path the service reported, and its title folder, or null when
     * no library holds it.
     *
     * @return array{0: string, 1: string}|null
     */
    private function localPath(PathMapper $mapper, string $remote): ?array
    {
        foreach ($mapper->toLocalCandidates($remote) as $candidate) {
            $title = $this->titlePaths->getTitlePath($candidate);
            if ($title !== '') {
                return [$candidate, $title];
            }
        }

        return null;
    }

    /**
     * Whether a folder as a service names it overlaps one of the library paths `$roots`: one of its
     * local paths overlaps a library path, or one of a library path's paths on the service lies
     * inside it or holds it. The second covers a path mapping that names only a folder deep inside
     * a library of the service, which maps none of the library's own folder.
     *
     * @param list<string> $roots
     */
    private static function overlapsALibrary(PathMapper $mapper, array $roots, string $remote): bool
    {
        foreach ($mapper->toLocalCandidates($remote) as $local) {
            foreach ($roots as $root) {
                if (PathNormalizer::pathsOverlap($local, $root)) {
                    return true;
                }
            }
        }
        foreach ($roots as $root) {
            foreach ($mapper->toRemoteCandidates($root) as $remoteRoot) {
                if (PathNormalizer::pathsOverlap($remoteRoot, $remote)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return list<string> */
    private function libraryRoots(): array
    {
        $roots = [];
        foreach ($this->libraryRegistry->getLibraries() as $library) {
            foreach ($library->paths as $libraryPath) {
                $roots[] = $libraryPath->path;
            }
        }

        return $roots;
    }

    /**
     * Queues one scan of `$folders`, folders a read's changes left unwalked, and answers the
     * folders it queued. A folder of a library whose first scan has not started is left to that
     * scan. Null means the queue refused them, and the connection that reported them keeps its
     * cursor.
     *
     * The scan carries every id a media server's changes gave each folder, by connection, so it
     * fetches the folder's title by them, because this read took the change and the scan's own
     * read of the feed then names nothing. A media manager's ids are its own and go with none.
     *
     * @param list<string> $folders
     * @return list<string>|null
     */
    private function queueScans(RecentChangeRead $read, array $folders, RecentChangesOutcome $outcome): ?array
    {
        $folders = $this->scanQueue->foldersToScan(array_values(array_unique($folders)));
        if ($folders === []) {
            return [];
        }
        $feedItemIds = [];
        if (ConnectionRole::forType(strtolower($read->connection->type)) !== ConnectionRole::MediaManager) {
            $ids = array_intersect_key($read->titleItemIds, array_fill_keys($folders, true));
            if ($ids !== []) {
                $feedItemIds[$read->connection->id] = $ids;
            }
        }

        $queued = $this->scanQueue->queue($folders, $feedItemIds)->log($this->resultHandler, __METHOD__);
        if ($queued->isFailure()) {
            return null;
        }
        $outcome->scannedFolders = count($folders);
        $outcome->scanJobId = $queued->getValue();

        return $folders;
    }

    /**
     * Reads each held title from the connection that reported it, one pass per media manager
     * type and one per media server. A media manager title is owed one more read first, so a
     * title already settled as not listed is answered or settles again, and the owed read stands
     * in for a read that fails. A media server read that fails a page owes nothing, so its
     * connection keeps its cursor and the next run reads the same changes again, and so does a
     * media server read that `$mayGoOn` stopped between two of its libraries or batches. A media
     * server read walks a library its titles fall in even when the library's stamp is unchanged,
     * and it carries the id each change gave its title, as a scan's read does, so a title with no
     * stored id, or whose stored id the server no longer holds, is fetched by that id rather than
     * searched for by name, which finds nothing when the server names the title otherwise than its
     * folder. `$progress` hears how far each pass has come, which puts the count on the task's line.
     *
     * @param list<RecentChangeRead> $reads
     * @param ?\Closure(): bool $mayGoOn asked by a media server's read between its libraries and batches
     * @return array<string, MediaServerSyncStats> what each media server connection's read did, by key, which says whether it failed a page, stopped early, or walked a library
     */
    private function readTitles(array $reads, RecentChangesOutcome $outcome, ?WorkProgressListener $progress = null, ?\Closure $mayGoOn = null): array
    {
        /** @var array<string, array<string, true>> $managerTitles type => title folders */
        $managerTitles = [];
        /** @var array<string, array<string, list<string>>> $serverTitles type => connection key => title folders */
        $serverTitles = [];
        /** @var array<string, array<string, MediaServerWalkCover>> $covers type => connection key => cover */
        $covers = [];
        /** @var array<string, array<string, MediaServerFeedTitles>> $feedTitles type => connection key => the titles with the ids the changes gave */
        $feedTitles = [];
        foreach ($reads as $read) {
            if ($read->readTitles === []) {
                continue;
            }
            $type = strtolower($read->connection->type);
            if (ConnectionRole::forType($type) === ConnectionRole::MediaManager) {
                $managerTitles[$type] = ($managerTitles[$type] ?? []) + array_fill_keys($read->readTitles, true);
            } else {
                $serverTitles[$type][$read->connection->id] = $read->readTitles;
                // The id each change gave its title is read as a scan's read reads it, so a title
                // the server names otherwise than its folder, which a search by name cannot find,
                // is fetched by that id rather than left without a row.
                $itemIds = array_intersect_key($read->titleItemIds, array_fill_keys($read->readTitles, true));
                if ($itemIds !== []) {
                    $feedTitles[$type][$read->connection->id] = new MediaServerFeedTitles($read->readTitles, $itemIds);
                }
                // A part that took every change up to the present names every title the server
                // saved, so a new file whose title it did not name is not on the server yet.
                if ($read->asked && $read->complete && $read->savedAgain === null) {
                    $covers[$type][$read->connection->id] = new MediaServerWalkCover([...$read->readTitles, ...$read->scanTitles]);
                }
            }
        }

        foreach ($managerTitles as $type => $titles) {
            $sync = $this->mediaManagerSyncs->forType($type);
            if ($sync === null) {
                continue;
            }
            $paths = array_map(strval(...), array_keys($titles));
            $this->owedReads->reopen($paths);
            $sync->syncChangedTitles($type, $paths, $progress);
            $outcome->titlesRead += count($paths);
        }

        $byKey = [];
        foreach ($serverTitles as $type => $byConnection) {
            $service = MediaServerService::tryFrom($type);
            if ($service === null) {
                continue;
            }
            // The read heeds no library stamp, because Jellyfin and Emby stamp a library with
            // its newest item, which an edit of an item already there leaves as it was, so a
            // library walked for the changed titles would be skipped as unchanged.
            $stats = $this->mediaServerSync->syncScopedForPaths($service, [], new MediaServerSyncRequest(
                sweep: false,
                respectWatermark: false,
                fullWalk: false,
                progress: $progress,
                pendingTitlePaths: $byConnection,
                mayGoOn: $mayGoOn,
                sweepsAfterCountCheck: true,
                feedTitles: $feedTitles[$type] ?? [],
                walkCovers: $covers[$type] ?? [],
                keepsReadKeys: true,
            ));
            foreach ($byConnection as $key => $titles) {
                $connectionStats = $stats[$key] ?? null;
                if ($connectionStats !== null) {
                    $byKey[$key] = $connectionStats;
                }
                if ($connectionStats !== null && ($connectionStats->getPagesFailed() > 0 || $connectionStats->stoppedEarly())) {
                    continue;
                }
                $outcome->titlesRead += count($titles);
            }
        }

        return $byKey;
    }

    /**
     * Reads the owed media manager titles that are due, so the reads an hour and a day after a
     * change happen then rather than at the next scan. A run with nothing due costs one query.
     */
    /**
     * Reads the titles whose read from a media manager is due, and returns how many of them were
     * read. `$progress` hears the line that says so, from which media managers, before the read.
     *
     * @param ?\Closure(string, bool=): void $progress
     */
    private function readOwedTitles(?\Closure $progress = null): int
    {
        // With no usable media manager nothing reads the owed titles, so none is counted as read.
        $types = [];
        $names = [];
        foreach ($this->connectionRegistry->getEnabledConnections() as $connection) {
            if (ConnectionRole::forType($connection->type) === ConnectionRole::MediaManager && $connection->isUsable()) {
                $types[strtolower($connection->type)] = true;
                $names[] = $connection->name;
            }
        }
        $due = $types === [] ? [] : $this->owedReads->due();
        if ($due === []) {
            return 0;
        }
        $progress?->__invoke(sprintf('Reading %s again from %s.', CountFormatter::withNoun(count($due), 'title', 'titles'), ListWords::joined($names)), true);

        foreach (array_keys($types) as $type) {
            $this->mediaManagerSyncs->forType((string) $type)?->syncOwedTitles((string) $type, ScanFence::everyLibrary());
        }

        // A title whose read is still due was not read, because its media manager did not answer.
        return count(array_diff($due, $this->owedReads->due()));
    }
}

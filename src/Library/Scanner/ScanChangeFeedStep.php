<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Library\RecentChanges\RecentChangesSync;
use App\Library\RecentChanges\ScanFeedRead;
use App\MediaServer\MediaServerScanCoverage;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerSyncStats;
use App\MediaServer\Sync\MediaServerFeedTitles;
use App\MediaServer\Sync\MediaServerWalkCover;

/**
 * A scan's read of what each media server it asks says changed, before the scan reads that
 * server. See docs/LIBRARY_SCAN_CONTRACT.md "A scan reads what each media server says changed
 * before it reads the server".
 *
 * For each media server type the scan plans, it reads one part of the change feed of each
 * connection a library path over the scan's folders names, once per scan, through
 * {@see RecentChangesSync::readForScan()}, which is the code and the cursor that Get Recent
 * Changes from Managers and Servers uses. The titles it names join that connection's scope in
 * the scan's passes. Each pass that carries them reports through {@see noteRead()} whether it
 * read them, and {@see finish()} then saves the cursor of each connection every such pass read,
 * so a change is acted on once, whichever reads it first, and a scan that stops in the middle
 * leaves the part for the next reader.
 *
 * A scan that Get Recent Changes from Managers and Servers, or another scan's read of the feed,
 * queued for a folder Tabularr did not hold carries the ids each server's change gave the folder,
 * because that read took the change
 * and the scan's own read of the feed names nothing. {@see begin()} takes them, and they join the
 * connection's titles and the titles its feed named as the feed's own would, with no cursor of
 * their own to save.
 *
 * One instance serves one scan at a time: {@see begin()} forgets what the last scan read, as a
 * long-lived worker runs many scans.
 */
class ScanChangeFeedStep
{
    /** @var array<string, list<ScanFeedRead>> the reads of each media server type, by its value */
    private array $reads = [];

    /** @var array<string, bool> whether every pass that carried a connection's titles read them, by config key */
    private array $readInFull = [];

    /** @var array<string, true> the media server types whose cursors were settled */
    private array $finished = [];

    private ScanFence $fence;

    /** @var array<string, MediaServerFeedTitles> the titles the scan carries ids for, by config key */
    private array $carried = [];

    public function __construct(
        private readonly RecentChangesSync $sync,
        private readonly MediaServerScanCoverage $coverage,
    ) {
        $this->fence = ScanFence::everyLibrary();
    }

    /**
     * Starts a scan inside `$fence`, and forgets what the last scan read. A fence over selected
     * paths hands on only the feed's titles inside it, and keeps the saved position of a feed
     * that named a title outside it, see {@see RecentChangesSync::readForScan()}.
     *
     * @param array<string, array<string, list<string>>> $feedItemIds the ids the scan carries for the folders it was queued for, by config key and then by title folder
     */
    public function begin(ScanFence $fence, array $feedItemIds = []): void
    {
        $this->reads = [];
        $this->readInFull = [];
        $this->finished = [];
        $this->fence = $fence;
        $this->carried = [];
        foreach ($feedItemIds as $key => $byTitle) {
            $titles = new MediaServerFeedTitles(array_map(strval(...), array_keys($byTitle)), $byTitle);
            $kept = $titles->inside($fence);
            if ($kept->titlePaths !== []) {
                $this->carried[$key] = $kept;
            }
        }
    }

    /**
     * Reads the change feed of each connection of `$service` the scan asks, once per scan. A
     * connection that no library path over the scan's folders names is not asked, so it is not
     * read either.
     */
    public function read(MediaServerService $service): void
    {
        if (isset($this->reads[$service->value])) {
            return;
        }
        $this->reads[$service->value] = [];
        foreach ($this->sync->feedConnections() as $connection) {
            if (strtolower($connection->type) !== $service->value) {
                continue;
            }
            if (!$this->fence->coversEveryLibrary() && !$this->coverage->serves($connection, $this->fence->paths() ?? [])) {
                continue;
            }
            $this->reads[$service->value][] = $this->sync->readForScan($connection, $this->fence);
        }
    }

    /**
     * The titles each connection's feed named, keyed by connection config key, for the scan's
     * pass over `$service`. A type the scan has not read gives none.
     *
     * @return array<string, MediaServerFeedTitles>
     */
    public function titlesFor(MediaServerService $service): array
    {
        $titles = [];
        foreach ($this->reads[$service->value] ?? [] as $read) {
            $carried = $this->carried[$read->connection->id] ?? new MediaServerFeedTitles();
            $titlePaths = array_values(array_unique([...$read->titlePaths, ...$carried->titlePaths]));
            if ($titlePaths === []) {
                continue;
            }
            $itemIds = $read->titleItemIds;
            foreach ($carried->itemIds as $titlePath => $ids) {
                $itemIds[$titlePath] = array_values(array_unique([...($itemIds[$titlePath] ?? []), ...$ids]));
            }
            $titles[$read->connection->id] = new MediaServerFeedTitles($titlePaths, $itemIds);
        }

        return $titles;
    }

    /**
     * The title folders each connection's feed named, keyed by connection config key, for each
     * connection of `$service` whose feed the scan read up to the present, which decide the owed
     * reads that wait on a library scan, see
     * {@see \App\MediaServer\Sync\MediaServerOwedReads::heedFeeds()}. A connection whose feed
     * the scan did not read up to the present is not named.
     *
     * @return array<string, list<string>>
     */
    public function namedUpToPresent(MediaServerService $service): array
    {
        $named = [];
        foreach ($this->reads[$service->value] ?? [] as $read) {
            if ($read->upToPresent) {
                $named[$read->connection->id] = $this->namedBy($read);
            }
        }

        return $named;
    }

    /**
     * What each connection of `$service` whose feed the scan read up to the present lets that
     * connection's walk leave out of its checks for new files, keyed by connection config key:
     * a file whose title the feed did not name, see {@see MediaServerWalkCover}. A connection
     * whose feed the scan did not read up to the present has no cover, so its checks stay whole.
     *
     * @return array<string, MediaServerWalkCover>
     */
    public function coversFor(MediaServerService $service): array
    {
        $covers = [];
        foreach ($this->reads[$service->value] ?? [] as $read) {
            if ($read->upToPresent) {
                $covers[$read->connection->id] = new MediaServerWalkCover($this->namedBy($read));
            }
        }

        return $covers;
    }

    /**
     * Every title folder the connection's changes named, the ones the scan carries ids for among
     * them, because those changes were read before the scan and named the folders then.
     *
     * @return list<string>
     */
    private function namedBy(ScanFeedRead $read): array
    {
        $carried = $this->carried[$read->connection->id] ?? null;

        return $carried === null ? $read->namedTitlePaths : array_values(array_unique([...$read->namedTitlePaths, ...$carried->titlePaths]));
    }

    /**
     * Notes whether a pass over `$service` that carried the feed's titles read them, which a
     * connection's stats say when the pass failed no page, was not stopped, and was not paused.
     * Null means the pass failed as a whole, which read none of them.
     *
     * @param array<string, MediaServerSyncStats>|null $statsByConnection
     */
    public function noteRead(MediaServerService $service, ?array $statsByConnection): void
    {
        foreach ($this->reads[$service->value] ?? [] as $read) {
            if ($read->titlePaths === []) {
                continue;
            }
            $key = $read->connection->id;
            $stats = $statsByConnection[$key] ?? null;
            $wasRead = $stats !== null && $stats->getPagesFailed() === 0 && !$stats->stoppedEarly() && $stats->pausedBecause() === '';
            $this->readInFull[$key] = ($this->readInFull[$key] ?? true) && $wasRead;
        }
    }

    /**
     * Saves the cursor of each connection of `$service` whose titles every pass read, once the
     * scan's passes over that type are done. A connection whose titles no pass read keeps its
     * cursor, so the next reader reads the same changes again.
     */
    public function finish(MediaServerService $service): void
    {
        if (isset($this->finished[$service->value])) {
            return;
        }
        $this->finished[$service->value] = true;
        foreach ($this->reads[$service->value] ?? [] as $read) {
            $this->sync->finishScanRead($read, $this->readInFull[$read->connection->id] ?? false);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\MediaServer\Sync;

use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionsNotRead;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\ListWords;
use App\Library\Identity\ChangedRows;
use App\MediaServer\MediaServerService;

/**
 * Reads due title scopes without discovery, then settles them.
 * Each connection reads only the titles its own rows name, and a connection whose read failed
 * counts no read.
 *
 * A read of a title the server lists under no known item, and of every music title, walks that
 * title's Jellyfin or Emby library, and when the library's count differs, a TV library is
 * checked show by show and any other library is walked in full. Such a read asks for
 * `sweepsAfterCountCheck`, as a plain library scan does, so the shows read again, or a full walk
 * that saw every item the server counts, lose their stale rows and the library stores the
 * server's count. Without it the stored count stayed wrong, and every later count check read the
 * library again. docs/LIBRARY_SCAN_CONTRACT.md "A differing count reads only the shows that
 * differ" and "A plain scan removes the stale rows of a library its count check walked in full"
 * hold the rules.
 */
class MediaServerOwedReadRunner
{
    public function __construct(
        private readonly MediaServerOwedReads $owedReads,
        private readonly MediaServerSync $sync,
        private readonly ConnectionRegistry $connectionRegistry,
    ) {}

    /**
     * Returns the number of title scopes read across the due connections.
     *
     * @param ChangedRows|null $changes Takes every row the reads changed.
     * @param ConnectionsNotRead|null $notRead Takes each server that did not answer, or that the
     *        connection monitor holds unavailable, and none of whose titles count as read.
     */
    public function run(?ChangedRows $changes = null, ?ConnectionsNotRead $notRead = null): int
    {
        $batch = $this->owedReads->due();

        return $batch->rows === [] ? 0 : $this->read($batch, $changes, $notRead);
    }

    /** When the next batch of titles whose reads are owed falls due, as a Unix time, or null while none waits. */
    public function nextStart(): ?int
    {
        return $this->owedReads->nextFollowUp()?->startsAt;
    }

    /**
     * Reads the titles whose files wait on a library scan of a server that has scanned that
     * library since, and settles them, which counts the scan toward the server's answer, and
     * returns the number of title scopes read. Get Recent Changes from Managers and Servers runs
     * it, so a server's scans count between two Library Scans. It takes no row a timed read owes.
     *
     * @param ChangedRows|null $changes Takes every row the reads changed.
     * @param ?\Closure(string, int): WorkProgressListener $listenerFor Gives the listener that
     *        hears how far the read of one media server type has come, from the names of the
     *        connections it reads, joined as a sentence names them, and the number of titles it
     *        reads from them, so the task that runs it says what it reads.
     * @param ?\Closure(string, string, int): void $unanswered Hears the config key and the name of
     *        each connection that did not answer some of the requests for its titles, such as a 5xx
     *        twice, a timeout, or a server that stopped during the reads, with the number of those
     *        requests. Its titles are not marked read and do not count in the number returned, so
     *        the task that runs it ends with errors and says the next run reads them again.
     */
    public function runLibraryWaits(?ChangedRows $changes = null, ?\Closure $listenerFor = null, ?\Closure $unanswered = null): int
    {
        $batch = $this->owedReads->due(libraryScans: true, timed: false);

        return $batch->libraryRows === [] ? 0 : $this->read($batch, $changes, null, $listenerFor, $unanswered);
    }

    /**
     * Reads each connection's titles of the batch and settles the batch.
     *
     * @param ?\Closure(string, int): WorkProgressListener $listenerFor
     * @param ?\Closure(string, string, int): void $unanswered
     */
    private function read(MediaServerOwedReadBatch $batch, ?ChangedRows $changes, ?ConnectionsNotRead $notRead, ?\Closure $listenerFor = null, ?\Closure $unanswered = null): int
    {
        $titles = 0;
        $readKeys = [];
        foreach (MediaServerService::cases() as $service) {
            $pathsByConnection = $batch->titlePathsByConnection($service);
            if ($pathsByConnection === []) {
                continue;
            }
            $names = [];
            foreach (array_keys($pathsByConnection) as $connectionId) {
                $names[] = $this->connectionRegistry->getConnection((string) $connectionId)->name ?? (string) $connectionId;
            }
            $stats = $this->sync->syncScopedForPaths($service, [], new MediaServerSyncRequest(
                sweep: false,
                respectWatermark: true,
                fullWalk: false,
                pendingTitlePaths: $pathsByConnection,
                sweepsAfterCountCheck: true,
                progress: $listenerFor?->__invoke(ListWords::joined($names), array_sum(array_map(count(...), $pathsByConnection))),
            ));
            $unread = [];
            foreach ($stats as $connectionId => $read) {
                $changes?->absorb($read->changedRows());
                $connection = $notRead === null ? null : $this->connectionRegistry->getConnection((string) $connectionId);
                if ($notRead !== null && $connection !== null) {
                    $before = $notRead->count();
                    $read->noteNotRead($connection, $notRead);
                    if ($notRead->count() > $before) {
                        $unread[(string) $connectionId] = true;
                    }
                }
                if ($unanswered !== null && $read->getPagesFailed() > 0) {
                    $unread[(string) $connectionId] = true;
                    $unanswered((string) $connectionId, $this->connectionRegistry->getConnection((string) $connectionId)->name ?? (string) $connectionId, $read->getPagesFailed());
                }
            }
            $readKeys = [...$readKeys, ...MediaServerOwedReads::readKeysOf($stats)];
            foreach ($pathsByConnection as $connectionId => $paths) {
                $titles += isset($unread[$connectionId]) ? 0 : count($paths);
            }
        }
        $this->owedReads->settle($batch, $readKeys);

        return $titles;
    }
}

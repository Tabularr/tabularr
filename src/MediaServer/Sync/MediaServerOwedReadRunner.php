<?php

declare(strict_types=1);

namespace App\MediaServer\Sync;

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
    ) {}

    /**
     * Returns the number of title scopes read across the due connections.
     *
     * @param ChangedRows|null $changes Takes every row the reads changed.
     */
    public function run(?ChangedRows $changes = null): int
    {
        $batch = $this->owedReads->due();

        return $batch->rows === [] ? 0 : $this->read($batch, $changes);
    }

    /**
     * Reads the titles whose files wait on a library scan of a server that has scanned that
     * library since, and settles them, which counts the scan toward the server's answer, and
     * returns the number of title scopes read. Get Recent Changes from Managers and Servers runs
     * it, so a server's scans count between two Library Scans. It takes no row a timed read owes.
     *
     * @param ChangedRows|null $changes Takes every row the reads changed.
     */
    public function runLibraryWaits(?ChangedRows $changes = null): int
    {
        $batch = $this->owedReads->due(libraryScans: true, timed: false);

        return $batch->libraryRows === [] ? 0 : $this->read($batch, $changes);
    }

    /** Reads each connection's titles of the batch and settles the batch. */
    private function read(MediaServerOwedReadBatch $batch, ?ChangedRows $changes): int
    {
        $titles = 0;
        $readKeys = [];
        foreach (MediaServerService::cases() as $service) {
            $pathsByConnection = $batch->titlePathsByConnection($service);
            if ($pathsByConnection === []) {
                continue;
            }
            $stats = $this->sync->syncScopedForPaths($service, [], new MediaServerSyncRequest(
                sweep: false,
                respectWatermark: true,
                fullWalk: false,
                pendingTitlePaths: $pathsByConnection,
                sweepsAfterCountCheck: true,
            ));
            foreach ($stats as $read) {
                $changes?->absorb($read->changedRows());
            }
            $readKeys = [...$readKeys, ...MediaServerOwedReads::readKeysOf($stats)];
            foreach ($pathsByConnection as $paths) {
                $titles += count($paths);
            }
        }
        $this->owedReads->settle($batch, $readKeys);

        return $titles;
    }
}

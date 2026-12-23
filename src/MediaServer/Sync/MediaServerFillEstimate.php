<?php

declare(strict_types=1);

namespace App\MediaServer\Sync;

use App\Library\Scanner\ScanFence;
use App\MediaServer\MediaServerService;

/**
 * The time each media server will spend reading the libraries an earlier scan left unsettled,
 * which a plain scan's progress bar adds to that server's wave-2 pass.
 *
 * A scan stopped after its first write into a library leaves that library open, and the next
 * plain scan reads the title folders of the files it added there on each media server that had
 * settled it, and a library a server never settled whole, as after the server was added. A server's dispatch walks the library when that is cheaper, and
 * such a walk can be most of a repeat scan: a large library's plain scan of 2026-11-17 spent 11 of
 * its 14 minutes walking one library for 20 files.
 */
// Not final: the scan's progress tests double it.
class MediaServerFillEstimate
{
    public function __construct(
        private readonly MediaServerLibraryFills $fills,
        private readonly MediaServerSyncPipeline $pipeline,
    ) {}

    /**
     * Seconds each service's pass over the unsettled libraries is expected to take, keyed by
     * service value, with no entry for a service that reads none. Call it before the scan's
     * first write. `$fence` is the fence the scan opens, and `$walkRoots` the folders its walk
     * reads, null for every library. See {@see MediaServerLibraryFills::unsettledScopePaths()}.
     *
     * @param list<MediaServerService> $services
     * @param list<string>|null $walkRoots
     * @return array<string, float>
     */
    public function secondsByService(array $services, ScanFence $fence, ?array $walkRoots = null): array
    {
        if ($services === []) {
            return [];
        }
        $scopeByConnection = $this->fills->unsettledScopePaths($walkRoots, $fence);
        if ($scopeByConnection === []) {
            return [];
        }
        $seconds = [];
        foreach ($services as $service) {
            $estimate = $this->pipeline->estimateScopedSeconds($service, $scopeByConnection);
            if ($estimate > 0.0) {
                $seconds[$service->value] = $estimate;
            }
        }

        return $seconds;
    }

    /**
     * The files each service of `$services` will be asked about for the libraries an earlier scan
     * left unsettled, summed over its connections and keyed by service value, with no entry for a
     * service that owes none. The unlisted-file check asks each connection about each of its owed
     * files. See {@see MediaServerLibraryFills::owedFileCounts()}.
     *
     * @param list<MediaServerService> $services
     * @param list<string>|null $walkRoots
     * @return array<string, int>
     */
    public function owedFilesByService(array $services, ScanFence $fence, ?array $walkRoots = null): array
    {
        if ($services === []) {
            return [];
        }
        $byType = $this->fills->owedFileCounts($walkRoots, $fence);
        $owed = [];
        foreach ($services as $service) {
            if (($byType[$service->value] ?? 0) > 0) {
                $owed[$service->value] = $byType[$service->value];
            }
        }

        return $owed;
    }
}

<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Clients;

/**
 * Run-wide counter of Servarr fetches that failed on transport, HTTP status, JSON or
 * shape. It is the Servarr analog of
 * {@see \App\MediaServer\Support\MediaServerSyncStats::getPagesFailed()}.
 *
 * Every Servarr client collapses a failed fetch to an empty array:
 * {@see AbstractServarrClient::getJsonArray()} returns null and each caller turns that
 * into `[]`. An empty list is an ordinary answer for a series with no episodes or an
 * artist with no track files, so without this counter a sync cannot tell "Sonarr said
 * nothing" from "Sonarr did not answer". {@see \App\Connections\Servarr\Services\ServarrSyncService}
 * stamps `mediamanager_titles.remote_updated_at` for the title before fetching its episodes,
 * files and tracks, so a transient failure leaves the title looking freshly synced with
 * its entries missing. The quick sync picks up only titles with no satellite row or a
 * withdrawn stamp, so it never revisits such a title, and only a manual Force Update closes
 * the gap.
 *
 * Rather than change every client's return type, the failure is recorded here and the sync
 * brackets a title's component fetches with {@see count()}, exactly as the Plex section
 * walk brackets a section with its failed-page counter. A non-zero delta means that
 * title's satellite data is incomplete, so the sync withholds its freshness stamp and the
 * next quick sync retries it.
 *
 * The counter is monotonic and never reset. Only deltas are ever read, so a long-lived
 * FrankenPHP worker accumulating counts across requests is harmless, and one shared
 * instance across all clients is what the bracketing needs.
 */
class ServarrFetchFailureTracker
{
    private int $failures = 0;

    /** Records one failed fetch. Called by {@see AbstractServarrClient::getJsonArray()}. */
    public function recordFailure(): void
    {
        $this->failures++;
    }

    /**
     * Total failures so far this process. Meaningful only as a delta: snapshot it before
     * a unit of work and compare after.
     */
    public function count(): int
    {
        return $this->failures;
    }
}

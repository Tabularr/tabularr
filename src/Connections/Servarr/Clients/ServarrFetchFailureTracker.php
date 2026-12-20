<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Clients;

use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionRunWatch;
use App\Connections\Servarr\Models\ServarrContext;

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
 *
 * Every client also tells the tracker the kind of each failed request, which it hands to the
 * {@see ConnectionRunWatch} of the run over files that is open, if any, so the run asks a
 * connection that did not answer nothing more and its closing line names it.
 */
class ServarrFetchFailureTracker
{
    private int $failures = 0;

    /** @var array<string, array{nothing: int, answered: int}> how many requests to each connection gave nothing to read, and how many met an error of its own, by config key */
    private array $kinds = [];

    /** The run watch is optional for the tests that build a client without one, and the container names it. */
    public function __construct(private readonly ?ConnectionRunWatch $runWatch = null) {}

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

    /**
     * Counts a request to the context's connection that failed this way, and tells the open run, if
     * any, about it.
     */
    public function connectionFailed(ServarrContext $context, ConnectionFailure $failure): void
    {
        $key = $context->getConnectionKey();
        $this->kinds[$key] ??= ['nothing' => 0, 'answered' => 0];
        $this->kinds[$key][$failure->gaveNothing() ? 'nothing' : 'answered']++;
        $this->runWatch?->failed($key, $failure);
    }

    /**
     * How many requests to the context's connection gave nothing to read so far in this process, and
     * how many met an error of its own, which a caller compares with a later call as it does
     * {@see count()}.
     *
     * @return array{nothing: int, answered: int}
     */
    public function kindsOf(ServarrContext $context): array
    {
        return $this->kinds[$context->getConnectionKey()] ?? ['nothing' => 0, 'answered' => 0];
    }

    /**
     * Whether requests to the context's connection failed since `$before`, {@see kindsOf()}'s answer
     * then, and every one of them gave nothing to read.
     *
     * @param array{nothing: int, answered: int} $before
     */
    public function onlyNothingSince(ServarrContext $context, array $before): bool
    {
        $now = $this->kindsOf($context);

        return $now['nothing'] > $before['nothing'] && $now['answered'] === $before['answered'];
    }
}

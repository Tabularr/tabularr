<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Config\Model\PathMapper;
use App\Config\SettingsRegistry;
use App\Core\Utils\PathNormalizer;

/**
 * The local paths a remote service last reported busy, refreshed on its caller's TTL.
 *
 * A fetch failure and an empty set are different answers. A failed refresh keeps the last
 * known-good set and retries after a doubling backoff rather than a full TTL, and
 * {@see lastRefreshFailed()} says so, so a caller can answer unknown rather than free.
 * Storing an outage as an empty set with a full TTL makes every file read as free for a
 * whole cache window.
 *
 * Every remote path is translated through the source's {@see PathMapper}, so a service in a
 * container that sees another mount path still matches the local file. The caller does the
 * I/O and passes the time in, which keeps this class free of services and testable alone.
 */
final class RemotePathSnapshot
{
    /** @var array<string, true> Local paths keyed by {@see PathNormalizer::remoteMatchKey()}. */
    private array $paths = [];

    /** @var array<string, true> Basenames without extension of those keys, for the prefix fallback. */
    private array $basenames = [];

    /**
     * The monotonic time after which the next call refreshes, or null before the first
     * fetch. A good refresh sets it to `now + ttl` and a failed one to `now + backoff`.
     */
    private ?float $nextRefreshAt = null;

    private bool $lastRefreshFailed = false;

    /**
     * Consecutive failed refreshes, which drive the backoff. Each failed attempt can block
     * the batch thread for the full HTTP timeout, so the wait doubles per failure up to
     * {@see SettingsRegistry::FILE_USE_REMOTE_RETRY_MAX_SECONDS}. A blip recovers in seconds
     * while a dead service decays to one attempt every couple of minutes.
     */
    private int $consecutiveFailures = 0;

    /**
     * @param int|null $basenamePrefixMinimum The shortest basename the prefix fallback
     *        matches, or null for exact matches only. On a short stem a prefix match is
     *        coincidence, as "ep" matching "episode" is.
     */
    public function __construct(private readonly ?int $basenamePrefixMinimum = null) {}

    /**
     * Refreshes the set when the previous answer has expired.
     *
     * `$fetch` returns the remote paths, or null when the source did not answer in full.
     * `$mapper` is asked only after a good fetch.
     *
     * @param \Closure(): (list<string>|null) $fetch
     * @param \Closure(): PathMapper $mapper
     */
    public function refreshIfDue(float $now, int $ttlSeconds, \Closure $fetch, \Closure $mapper): RemotePathRefresh
    {
        if (!$this->isDue($now)) {
            return RemotePathRefresh::NotDue;
        }

        $remotePaths = $fetch();
        if ($remotePaths === null) {
            // The last known-good set stays, because a set that cannot be read is not an
            // empty set. The backoff ignores the TTL in both directions: a TTL of 0 must not
            // retry a dead service on every file, and a long TTL must not stretch a blip
            // into a whole cache window.
            $this->lastRefreshFailed = true;
            $this->consecutiveFailures++;
            $exponent = min($this->consecutiveFailures - 1, 4);
            $this->nextRefreshAt = $now + min(
                (float) SettingsRegistry::FILE_USE_REMOTE_RETRY_MAX_SECONDS,
                (float) (SettingsRegistry::FILE_USE_REMOTE_RETRY_SECONDS * (2 ** $exponent)),
            );

            return $this->consecutiveFailures === 1 ? RemotePathRefresh::OutageStarted : RemotePathRefresh::Failed;
        }

        $pathMapper = $mapper();
        $paths = [];
        foreach ($remotePaths as $remotePath) {
            foreach ($pathMapper->toLocalCandidates($remotePath) as $localPath) {
                $paths[PathNormalizer::remoteMatchKey($localPath)] = true;
            }
        }
        $this->store($paths, $now, $ttlSeconds);

        return RemotePathRefresh::Refreshed;
    }

    /**
     * Empties the set as a complete answer, for a caller with no connection to ask. No
     * connection means nothing is busy, so callers get free rather than unknown.
     */
    public function clearIfDue(float $now, int $ttlSeconds): void
    {
        if ($this->isDue($now)) {
            $this->store([], $now, $ttlSeconds);
        }
    }

    /** Whether the last answer holds this local path, by exact match or the prefix fallback. */
    public function contains(string $localPath): bool
    {
        $normalized = PathNormalizer::remoteMatchKey($localPath);
        if (isset($this->paths[$normalized])) {
            return true;
        }

        if ($this->basenamePrefixMinimum === null) {
            return false;
        }
        $baseName = pathinfo(basename($normalized), PATHINFO_FILENAME);
        if (strlen($baseName) < $this->basenamePrefixMinimum) {
            return false;
        }
        foreach ($this->basenames as $remoteBase => $_) {
            if (str_starts_with((string) $remoteBase, $baseName)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the most recent refresh failed. True means the set is stale, or empty because
     * no first answer arrived, so a miss from {@see contains()} means unknown.
     */
    public function lastRefreshFailed(): bool
    {
        return $this->lastRefreshFailed;
    }

    /** How many local paths the last good answer holds. */
    public function count(): int
    {
        return count($this->paths);
    }

    private function isDue(float $now): bool
    {
        return $this->nextRefreshAt === null || $now >= $this->nextRefreshAt;
    }

    /** @param array<string, true> $paths */
    private function store(array $paths, float $now, int $ttlSeconds): void
    {
        $basenames = [];
        if ($this->basenamePrefixMinimum !== null) {
            foreach (array_keys($paths) as $path) {
                $basenames[pathinfo(basename((string) $path), PATHINFO_FILENAME)] = true;
            }
        }

        $this->paths = $paths;
        $this->basenames = $basenames;
        $this->lastRefreshFailed = false;
        $this->consecutiveFailures = 0;
        $this->nextRefreshAt = $now + max(0, $ttlSeconds);
    }
}

<?php

declare(strict_types=1);

namespace App\Core\Cache;

use App\Core\Database\DatabaseEpoch;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;

/**
 * The cache coordinator shared across all workers.
 *
 * It holds a per-request version-map memo, loaded once from the database, and cached entries
 * keyed by namespace and key. A consumer reads through {@see get()} and a writer invalidates
 * through {@see bump()}.
 *
 * Every web request and CLI iteration calls {@see beginRequest()}, which flushes the version
 * memo so the next {@see get()} re-reads the counter. That is what keeps one worker from
 * serving a cache another worker invalidated. It is also where a cache learns that its whole
 * database was replaced.
 *
 * An entry goes stale two ways: a version {@see bump()}, or age, where
 * {@see CacheNamespace::ttlSeconds()} declares the TTL. They compose, so a namespace can
 * carry a TTL as its backstop and still be bumped at a coarse boundary known to change a lot
 * of it at once.
 *
 * A bump never happens per row. It costs a `cache_versions` upsert on the shared library
 * database, and calling {@see bump()} once per scanned file drove the `field_population`
 * counter past 2.1M against a 700k-file library while contending for the writer lock the
 * scan needed. A coalescing `bumpDeferred()` did not help either, because
 * {@see beginRequest()} flushed unconditionally on every worker-loop iteration and collapsed
 * the deferred bump back to about one write per iteration. Invalidate where the data changes
 * wholesale rather than by one row, and let a TTL cover what is in between.
 *
 * A restore invalidates everything, and a version number cannot say so. It swaps the whole
 * database file through {@see \App\Core\Database\SqliteFileSwap}, so every entry cached from
 * the old one is wrong, while the counters guarding them came out of the replaced database
 * and the restored file carries counters of its own that can sit at the same numbers. A
 * stale entry then compares equal to the current version and is served as fresh indefinitely
 * on a process that has otherwise reopened correctly.
 *
 * The incarnation is therefore tracked here, off the same {@see DatabaseEpoch} token the
 * connection uses, and every entry is dropped when it changes. It is not a `flushOnRestore()`
 * for the five unit-of-work boundaries to remember, because this class already depends on
 * them remembering {@see beginRequest()} and a sixth boundary would forget a second
 * obligation. It costs one 17-byte read on a path the OS has cached, at a boundary that
 * already performs that read.
 */
class VersionedCache
{
    /** @var array<string,int> Loaded once per request through getAllVersions(). */
    private array $versionMemo = [];

    /** @var array<string,array{version:int,storedAt:float,data:mixed}> */
    private array $entries = [];

    /** @var array<string,array{stamp:string,data:mixed}> One entry per key of {@see getWhileUnchanged()}. */
    private array $stampedEntries = [];

    /** Whether the version memo has been loaded this request, successfully or degraded. */
    private bool $memoLoaded = false;

    /**
     * The database incarnation {@see $entries} were loaded from, or null before the first
     * {@see beginRequest()}.
     *
     * Null means the epoch is not established yet rather than that it is empty. An
     * installation that has never restored reads `''` as a real token, and treating that as
     * a mismatch would purge on the first boundary of every process.
     */
    private ?string $entriesEpoch = null;

    public function __construct(
        private readonly CacheVersionRepository $versions,
        private readonly LoggerInterface        $logger,
        private readonly DatabaseEpoch          $databaseEpoch,
    ) {}

    /**
     * Returns cached data for a namespace and key, running `$loader` and storing its result
     * when the entry is missing, superseded by a bump, or aged out.
     *
     * `$shouldStore` gates storage alone, and the loaded value is returned either way. It is
     * for a TTL namespace, where nothing evicts a bad entry and a transient failure cached
     * under a one-hour TTL is pinned for an hour. A caller caching a {@see Result} passes
     * `fn($r) => $r->isSuccess()`.
     *
     * @template T
     * @param callable(): T $loader
     * @param (callable(T): bool)|null $shouldStore
     * @return T
     * @phpstan-impure
     */
    public function get(string $namespace, string $key, callable $loader, ?callable $shouldStore = null): mixed
    {
        // The version map loads once per request.
        $this->ensureMemoLoaded();

        $version = $this->versionMemo[$namespace] ?? 0;
        $fullKey = "{$namespace}::{$key}";

        $entry = $this->entries[$fullKey] ?? null;
        if ($entry !== null && $entry['version'] === $version && !$this->hasAgedOut($namespace, $entry['storedAt'])) {
            /** @var T */
            return $entry['data'];
        }

        /** @var T $data */
        $data = $loader();
        if ($shouldStore !== null && !$shouldStore($data)) {
            $this->logger->debug("Not storing '{$fullKey}' — the caller declined it.", LogCategory::forClass(self::class));
            unset($this->entries[$fullKey]);

            return $data;
        }

        $this->entries[$fullKey] = ['version' => $version, 'storedAt' => $this->now(), 'data' => $data];

        $this->logger->debug(
            "Stored '{$fullKey}' (v{$version}) in local cache.",
            LogCategory::forClass(self::class),
        );

        return $data;
    }

    /**
     * Returns cached data that several namespaces and something outside them shape, running
     * `$loader` again once any of those namespaces was bumped or `$state` changed.
     *
     * `$state` says what no bump announces, such as which tools the disk holds, so it has to be
     * cheap to work out at every read. One entry is held per key, and a changed one takes its
     * place, so a state that keeps changing never fills the memory. A namespace with a TTL is not
     * for this method, because an entry here goes stale by a change and never by age.
     *
     * @template T
     * @param non-empty-list<string> $namespaces
     * @param callable(): T $loader
     * @return T
     * @phpstan-impure
     */
    public function getWhileUnchanged(array $namespaces, string $key, string $state, callable $loader): mixed
    {
        $this->ensureMemoLoaded();

        $stamp = $state;
        foreach ($namespaces as $namespace) {
            $stamp .= "\n" . $namespace . '=' . ($this->versionMemo[$namespace] ?? 0);
        }

        $entry = $this->stampedEntries[$key] ?? null;
        if ($entry !== null && $entry['stamp'] === $stamp) {
            /** @var T */
            return $entry['data'];
        }

        $data = $loader();
        $this->stampedEntries[$key] = ['stamp' => $stamp, 'data' => $data];
        $this->logger->debug("Stored '{$key}' in local cache.", LogCategory::forClass(self::class));

        return $data;
    }

    /**
     * Whether an entry stored at `$storedAt` has outlived its namespace's TTL. A namespace
     * for which {@see CacheNamespace::ttlSeconds()} returns null never ages out.
     */
    private function hasAgedOut(string $namespace, float $storedAt): bool
    {
        $ttl = CacheNamespace::ttlSeconds($namespace);

        return $ttl !== null && ($this->now() - $storedAt) >= $ttl;
    }

    /**
     * Increments the namespace counter, refreshes the local memo, and drops local entries in
     * that namespace so the writer reloads on its next get().
     *
     * @return Result<int>
     */
    public function bump(string $namespace): Result
    {
        $result = $this->versions->bump($namespace);
        if ($result->isFailure()) {
            return $result;
        }

        // The writer sees its own write: the local memo updates and this namespace's
        // entries are flushed.
        $newVersion = $result->getValue();
        $this->versionMemo[$namespace] = $newVersion;

        $purged = $this->purgeNamespace($namespace);

        $this->logger->debug(
            "Purged {$purged} local entries in namespace '{$namespace}' (→ v{$newVersion}).",
            LogCategory::forClass(self::class),
        );

        return $result;
    }

    /**
     * Clears the per-request version memo, so the next get() re-reads the counter from the
     * database once.
     *
     * Every web request calls it from WebKernel, and every CLI iteration of a long-running
     * loop calls it too. It also drops every cached entry when the database file has been
     * replaced since the last call. The class docblock says why a version counter cannot
     * detect that.
     */
    public function beginRequest(): void
    {
        $this->memoLoaded = false;
        $this->versionMemo = [];

        $epoch = $this->databaseEpoch->current();
        if ($this->entriesEpoch !== null && $epoch !== $this->entriesEpoch) {
            $purged = count($this->entries) + count($this->stampedEntries);
            $this->entries = [];
            $this->stampedEntries = [];
            $this->logger->debug(
                'The database was replaced by a restore; dropped all '
                . $purged . ' cached entries.',
                LogCategory::forClass(self::class),
            );
        }
        $this->entriesEpoch = $epoch;
    }

    /** Drops every local entry in a namespace, and returns how many were purged. */
    private function purgeNamespace(string $namespace): int
    {
        $prefix = "{$namespace}::";
        $purged = 0;
        foreach ($this->entries as $fullKey => $_) {
            if (str_starts_with($fullKey, $prefix)) {
                unset($this->entries[$fullKey]);
                $purged++;
            }
        }

        return $purged;
    }

    /**
     * Monotonic seconds, which a wall-clock adjustment during a long run cannot move.
     *
     * It is `protected` so a test can drive TTL expiry without sleeping out a real hour.
     * Production has one implementation and nothing overrides it.
     */
    protected function now(): float
    {
        return hrtime(true) / 1e9;
    }

    /**
     * Loads the version map once per request.
     *
     * A database read failure logs the error and treats every namespace as version 0, so the
     * caller still operates and every get() re-runs its loader.
     */
    private function ensureMemoLoaded(): void
    {
        if ($this->memoLoaded) {
            return;
        }

        $this->memoLoaded = true;

        $result = $this->versions->getAllVersions();
        if ($result->isFailure()) {
            $this->logger->error(
                'Failed to load version map. All caches reload on every get().',
                LogCategory::forClass(self::class),
            );
            $this->versionMemo = [];
            return;
        }

        /** @var array<string,int> $map */
        $map = $result->getValue();
        $this->versionMemo = $map;
    }
}

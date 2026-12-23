<?php

declare(strict_types=1);

namespace App\Core\Cache;

/**
 * A fixed-capacity per-process memo for fetched payloads.
 *
 * It is the bounded counterpart to {@see VersionedCache}, which memoizes config and is
 * invalidated by a version bump rather than by size. A config cache holds a handful of
 * entries whose keys are known in advance, so an unbounded array is fine there. A response
 * cache is keyed by whatever the caller walks, one entry per series, movie or album, so on a
 * library-sized walk an unbounded array becomes a copy of the remote API held in RAM until
 * the process dies. A full Servarr refresh reached the 1 GB worker ceiling that way, holding
 * the episode records at 1.1 GB and the file records at 1.9 GB on a large library, each read once.
 *
 * Entries are stored in a plain PHP hashtable whose insertion order is the recency order. A
 * read re-appends its key, so the least recently used entry is always `array_key_first()`
 * and eviction is O(1). Size the cache to the caller's working set, meaning how many
 * distinct keys are in flight at once, rather than to the size of the walk. A walk that
 * visits each key once hits every time with a capacity of one.
 *
 * `null` is not storable, because `get()` returns `null` for a miss. A caller caches an
 * absent answer as an empty array or collection, or not at all.
 *
 * @template TValue
 */
final class LruMemoryCache
{
    /** @var array<string, TValue> Insertion-ordered, so the first key is the least recently used. */
    private array $entries = [];

    private readonly int $maxEntries;

    public function __construct(int $maxEntries)
    {
        // A capacity of zero or less would evict every write at once and turn every read
        // into a fetch. The floor keeps a misconfigured knob useless rather than harmful.
        $this->maxEntries = max(1, $maxEntries);
    }

    /**
     * @return TValue|null null means a miss.
     */
    public function get(string $key): mixed
    {
        if (!array_key_exists($key, $this->entries)) {
            return null;
        }

        // Re-append so recency is insertion order and eviction takes the coldest key.
        $value = $this->entries[$key];
        unset($this->entries[$key]);
        $this->entries[$key] = $value;

        return $value;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->entries);
    }

    /**
     * @param TValue $value
     */
    public function put(string $key, mixed $value): void
    {
        unset($this->entries[$key]);
        $this->entries[$key] = $value;

        while (count($this->entries) > $this->maxEntries) {
            $coldest = array_key_first($this->entries);
            if ($coldest === null) {
                break;
            }
            unset($this->entries[$coldest]);
        }
    }

    /**
     * Drops one entry, for a caller that knows a payload went stale, such as a PUT that
     * mutated the remote record. Capacity already handles memory.
     */
    public function forget(string $key): void
    {
        unset($this->entries[$key]);
    }

    public function clear(): void
    {
        $this->entries = [];
    }

    public function count(): int
    {
        return count($this->entries);
    }

    public function capacity(): int
    {
        return $this->maxEntries;
    }
}

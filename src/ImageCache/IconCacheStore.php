<?php

declare(strict_types=1);

namespace App\ImageCache;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Cache\CachePaths;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\CountFormatter;

/**
 * On-disk cache for the icons and searches {@see \App\Web\Controllers\IconProxyController}
 * fetches, and the one place that knows whether a catalog has already been asked.
 *
 * It caches misses as well as hits. A misspelled icon name is entered once and rendered on
 * every row of every page afterwards, so without a remembered miss each of those rows is
 * an upstream round trip on the request path.
 *
 * Hits and misses are separate `.cache` and `.miss` files rather than one file with a
 * sentinel, so an empty body means one thing, each kind carries its own expiry in its
 * mtime, and the kind of every entry is visible in the directory. The name is a digest
 * and is not, which is the trade {@see iconKey()} makes. It is deliberately
 * the same shape as {@see ArtworkCacheStore} and not shared with it: the two have
 * different lifetimes and different sweepers, and one directory holding both would make
 * either sweep the other's entries.
 *
 * Beside the two it also holds four files per catalog host. A `.down` marker is how a fetch
 * tells the next one that the host answered nothing, and an `.up` marker that it answered.
 * A `.probe` file is the lock one request holds while it finds out, and a `.probing` stamp
 * says when it took it. One `.marker` file records that an icon request went unanswered,
 * which is what {@see \App\Web\Services\IconCatalogHealthCheck} reads.
 * Every marker is overwritten in place, so the sweeper does not look at any of them.
 */
final class IconCacheStore
{
    public function __construct(
        private readonly Config          $config,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * The cache key for one catalog icon.
     *
     * It is a digest of the three parts rather than the three joined by a separator. A
     * joined key leaves collision freedom resting on `_` being absent from every
     * collection and every name, which is true of the six collections in
     * {@see \App\Web\Services\IconProxyUrls::COLLECTIONS} today and is not a property
     * either catalog promises. The cost is that the directory no longer says which icon a
     * file holds.
     *
     * `$collection` is '' for a catalog that has none.
     */
    public static function iconKey(string $catalog, string $collection, string $name): string
    {
        return sha1($catalog . '|' . $collection . '|' . $name);
    }

    /**
     * The cached answer for a key, or null when the caller must ask the catalog.
     *
     * A returned entry may itself be a miss. See {@see IconCacheEntry::isMiss()}. Nothing
     * cached and a cached "the catalog does not have this" are different answers.
     */
    public function read(string $key, int $hitTtlSeconds, int $missTtlSeconds): ?IconCacheEntry
    {
        $hitPath = $this->pathFor($key, 'cache');
        if ($hitPath !== '' && $this->isFresh($hitPath, $hitTtlSeconds)) {
            $data = @file_get_contents($hitPath);
            if ($data !== false && $data !== '') {
                // The first line is the content type and the rest is the body. Binary
                // safe, because a content type never carries a newline.
                $newline = strpos($data, "\n");
                if ($newline !== false) {
                    return IconCacheEntry::body(
                        substr($data, $newline + 1),
                        substr($data, 0, $newline),
                    );
                }
            }
        }

        if ($this->isFresh($this->pathFor($key, 'miss'), $missTtlSeconds)) {
            return IconCacheEntry::miss();
        }

        return null;
    }

    /**
     * Whether a fresh body is cached under this key, without reading it.
     *
     * A renderer asks this once per distinct icon on a page, to decide whether a mask it
     * is about to emit would have anything to draw. It costs one `stat` where {@see read()}
     * costs the whole SVG, and the bytes are the browser's business rather than the
     * renderer's.
     */
    public function hasFreshBody(string $key, int $hitTtlSeconds): bool
    {
        return $this->isFresh($this->pathFor($key, 'cache'), $hitTtlSeconds);
    }

    /** Whether a fresh "the catalog has no such icon" is recorded under this key. */
    public function hasFreshMiss(string $key, int $missTtlSeconds): bool
    {
        return $this->isFresh($this->pathFor($key, 'miss'), $missTtlSeconds);
    }

    public function storeBody(string $key, string $body, string $contentType): void
    {
        $path = $this->pathFor($key, 'cache');
        if ($path === '' || !$this->ensureDirectory($path)) {
            return;
        }

        // Written beside the entry and renamed over it, so a reader never opens a file
        // that is half an icon. The rename is within one directory by construction, which
        // is what makes it atomic. The temporary name carries random hex rather than the
        // key alone, because two workers may be fetching the same icon at the same moment
        // and neither may rename the other's half-written file into place.
        $temp = CachePaths::temporaryFile($path, bin2hex(random_bytes(4)));
        $data = $contentType . "\n" . $body;
        if (@file_put_contents($temp, $data, LOCK_EX) !== strlen($data)) {
            @unlink($temp);

            return;
        }
        if (!@rename($temp, $path)) {
            @unlink($temp);

            return;
        }

        // The icon exists now, so a miss recorded earlier is stale. It would not be served,
        // because a hit is preferred, and it would sit in the directory until its TTL.
        @unlink($this->pathFor($key, 'miss'));
    }

    /**
     * Records that the catalog has no icon under this key. The mtime is the whole payload.
     *
     * This one is written in place rather than renamed over, because there is no content
     * to tear: a reader only asks whether the file exists and how old it is.
     */
    public function storeMiss(string $key): void
    {
        $path = $this->pathFor($key, 'miss');
        if ($path === '' || !$this->ensureDirectory($path)) {
            return;
        }

        @file_put_contents($path, '', LOCK_EX);
    }

    /**
     * Deletes every entry past the TTL it was written under, and returns how many went.
     *
     * Read-side expiry alone bounds a key that is still asked for and leaks every key that
     * stops being asked: a renamed extension icon, a style rule that was deleted, a
     * search typed once. The caller passes the same TTLs {@see read()} checks, so an entry
     * can never be deleted while a read would still serve it.
     */
    public function sweepExpired(int $hitTtlSeconds, int $missTtlSeconds): int
    {
        $dir = $this->directory();
        if ($dir === '' || !is_dir($dir)) {
            return 0;
        }

        $now = time();
        $deleted = 0;
        // A `.tmp` is a write that did not finish, so nothing reads one and nothing
        // renames it later. It is expired under the miss TTL for want of a better clock,
        // which bounds an orphan to hours rather than forever.
        foreach (['cache' => $hitTtlSeconds, 'miss' => $missTtlSeconds, 'tmp' => $missTtlSeconds] as $extension => $ttl) {
            foreach ((array) glob(CachePaths::file($dir, '*.' . $extension)) as $path) {
                if (!is_string($path) || !is_file($path)) {
                    continue;
                }
                $mtime = @filemtime($path);
                if ($mtime === false || ($now - $mtime) <= $ttl) {
                    continue;
                }
                if (@unlink($path)) {
                    $deleted++;
                }
            }
        }

        if ($deleted > 0) {
            $this->logger->debug('Swept ' . CountFormatter::withNoun($deleted, 'expired icon cache file', 'expired icon cache files') . '.', LogCategory::forClass(self::class));
        }

        return $deleted;
    }

    /**
     * Whether a catalog host failed to answer recently enough that asking it again is
     * waiting rather than fetching.
     *
     * The marker is per host and not per icon on purpose. A page showing dozens of icons
     * on a box with no outbound network pays one timeout instead of dozens, and nothing
     * is recorded about any of those icons, so they arrive on their own once the network
     * does.
     */
    public function isHostDown(string $host, int $ttlSeconds): bool
    {
        return $this->isFresh($this->hostPath($host, 'down'), $ttlSeconds);
    }

    /**
     * Whether the last fetch from this host that finished was one it never answered.
     *
     * This outlives {@see isHostDown()}. The `.down` file stays after its TTL until an
     * answer removes it, so its presence alone is the host's last known state.
     */
    public function wasHostDownWhenLastAsked(string $host): bool
    {
        $path = $this->hostPath($host, 'down');

        return $path !== '' && is_file($path);
    }

    /**
     * Whether a catalog host answered recently enough that its next fetch is not a probe.
     *
     * Any answer counts, a 404 as much as an icon, because the question is whether a
     * connection completes and not whether the icon exists.
     */
    public function isHostAnswering(string $host, int $ttlSeconds): bool
    {
        return $this->isFresh($this->hostPath($host, 'up'), $ttlSeconds);
    }

    /** Records that a catalog host did not answer. The mtime is the whole payload. */
    public function markHostDown(string $host): void
    {
        $this->replaceHostMarker($host, 'down', 'up');
    }

    /** Records that a catalog host answered, which makes a `.down` marker stale. */
    public function markHostAnswered(string $host): void
    {
        $this->replaceHostMarker($host, 'up', 'down');
    }

    /**
     * Claims the right to connect to a host whose state is in doubt, without waiting.
     *
     * A held claim keeps an exclusive lock on the host's `.probe` file and stamps the time
     * it was taken, which a refused request reads to bound its own wait. `flock()` is per
     * open file, so two FrankenPHP threads in one process refuse each other as two
     * processes do.
     *
     * A store that cannot open the lock file returns a free claim. A gate it cannot keep
     * must not stop every icon from being fetched.
     */
    public function claimHostProbe(string $host): IconHostProbe
    {
        $path = $this->hostPath($host, 'probe');
        if ($path === '' || !$this->ensureDirectory($path)) {
            return IconHostProbe::free();
        }

        $handle = @fopen($path, 'c');
        if ($handle === false) {
            return IconHostProbe::free();
        }

        if (!@flock($handle, LOCK_EX | LOCK_NB)) {
            @fclose($handle);

            return IconHostProbe::heldElsewhere($this->probeStartedAt($host));
        }

        // The stamp is a file of its own rather than the locked one's content, because
        // Windows locks are mandatory and a waiting request could not read it there.
        @file_put_contents($this->hostPath($host, 'probing'), (string) hrtime(true));

        return IconHostProbe::held($handle);
    }

    /**
     * When the request holding a host's probe took it, as an `hrtime(true)` reading.
     *
     * The monotonic clock is one per host rather than one per process, so a reading taken
     * by another worker compares with this one.
     *
     * A stamp that is missing, unreadable or older than any fetch may last belongs to an
     * earlier claim, because the holder had not stamped its own yet. It reads as now, so
     * the waiting request waits its full budget rather than none of it.
     */
    private function probeStartedAt(string $host): int
    {
        // An int on every 64-bit build, which is every build this app ships.
        $now = (int) hrtime(true);
        $stamp = @file_get_contents($this->hostPath($host, 'probing'));
        if ($stamp === false || !ctype_digit($stamp)) {
            return $now;
        }

        $since = (int) $stamp;
        $oldest = $now - SettingsRegistry::ICON_PROXY_TIMEOUT_SECONDS * 1_000_000_000;

        return $since < $oldest || $since > $now ? $now : $since;
    }

    /** Writes one host marker and removes the one it contradicts. */
    private function replaceHostMarker(string $host, string $write, string $remove): void
    {
        $path = $this->hostPath($host, $write);
        if ($path === '' || !$this->ensureDirectory($path)) {
            return;
        }

        @file_put_contents($path, '', LOCK_EX);
        @unlink($this->hostPath($host, $remove));
    }

    /** One of a host's files, or '' when the app has no writable data location. */
    private function hostPath(string $host, string $extension): string
    {
        return $this->pathFor('host_' . $host, $extension);
    }

    /**
     * Records that a page asked for an icon and the proxy had nothing to send back.
     *
     * It is one marker for the whole install rather than one per icon, because
     * {@see \App\Web\Services\IconCatalogHealthCheck} asks whether this happened at all
     * and never which icon it was. A health row naming one icon out of dozens is not a
     * better row, and a marker that could name one would have to be a list.
     *
     * Nothing clears it. One icon arriving says nothing about the next, so a success that
     * cleared the marker would hide an icon that is still missing until the browser asked
     * for it again, which its own cached 404 defers for hours. The marker ages out instead.
     */
    public function markIconUndelivered(): void
    {
        $path = $this->undeliveredPath();
        if ($path === '' || !$this->ensureDirectory($path)) {
            return;
        }

        @file_put_contents($path, '', LOCK_EX);
    }

    /** Whether an icon request went unanswered within the TTL. */
    public function hadUndeliveredIcon(int $ttlSeconds): bool
    {
        return $this->isFresh($this->undeliveredPath(), $ttlSeconds);
    }

    /** The undelivered marker path, or '' when the app has no writable data location. */
    private function undeliveredPath(): string
    {
        return $this->pathFor('undelivered', 'marker');
    }

    private function isFresh(string $path, int $ttlSeconds): bool
    {
        if ($path === '' || !is_file($path)) {
            return false;
        }
        $mtime = @filemtime($path);

        return $mtime !== false && (time() - $mtime) <= $ttlSeconds;
    }

    private function ensureDirectory(string $path): bool
    {
        $dir = dirname($path);
        if (is_dir($dir)) {
            return true;
        }
        if (@mkdir($dir, 0775, true) || is_dir($dir)) {
            return true;
        }

        $this->logger->debug('Cannot create icon cache dir: ' . LogText::path($dir), LogCategory::forClass(self::class));

        return false;
    }

    /** The cache file path for a key, or '' when the app has no writable data location. */
    private function pathFor(string $key, string $extension): string
    {
        $dir = $this->directory();

        return CachePaths::file($dir, $this->safeKey($key) . '.' . $extension);
    }

    /** The cache directory, or '' when the app has no writable data location. */
    private function directory(): string
    {
        return CachePaths::directory($this->config->getDataDir(), $this->config->getDbDir(), 'icons');
    }

    /**
     * A filename that cannot escape the cache directory and cannot collide once flattened.
     *
     * A search key folds a whole query into one name, which passes the filesystem's
     * limit, so an oversized key carries a hash of the original instead. That is still
     * one to one.
     *
     * An icon key arrives hashed by {@see iconKey()} already. This stays as the store's
     * own floor, because it is also what a host marker's name passes through.
     */
    private function safeKey(string $key): string
    {
        $safe = preg_replace('/[^A-Za-z0-9._-]/', '_', $key) ?? '';

        return strlen($safe) <= 100 ? $safe : substr($safe, 0, 60) . '_' . sha1($key);
    }
}

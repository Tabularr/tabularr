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
use Throwable;

/**
 * On-disk cache for proxied artwork, and the one home for whether upstream has already
 * been asked for an image. {@see \App\Web\Controllers\MediaArtworkController} uses it.
 *
 * It caches misses as well as hits, which is why it exists. Writing a cache file only on
 * success re-runs the full upstream walk for an artwork-less title on every page load.
 * {@see \App\Connections\Servarr\Cover\ServarrCoverClient} tries up to 3 filename candidates
 * across 2 path variants, which is 6 GETs, and sends a request again with the key in the query
 * only on a 401 or 403. Then Plex is tried, then a 404 comes back. Two artwork-less titles on a
 * page are over a dozen serialized upstream requests per refresh, on every refresh. A miss is
 * the expensive answer, so it is the one most worth remembering.
 *
 * Hits and misses are separate `.cache` and `.miss` files rather than one file with a
 * sentinel. That keeps an empty body from meaning two things, lets each kind carry its own
 * TTL through its mtime, and makes the cache directory self-describing to someone looking
 * at it.
 *
 * A hit's mtime is when its source last gave or confirmed the image, and its atime is when the
 * image was last looked at, which {@see enforceLimit()} reads. docs/CACHING.md "The artwork
 * cache" holds the lifetimes.
 */
final class ArtworkCacheStore
{
    /**
     * How the key of every metadata provider's image starts. Such an image is never asked about
     * again, because its path names it, and is never kept past the providers' limit.
     */
    public const string PROVIDER_PREFIX = 'provider';

    /**
     * How the key of an album's cover from its own folder starts. Its origin names the file and the
     * stamp the library holds for it, so the same file is not read again while the image is kept,
     * and a changed file is read at once.
     */
    public const string FOLDER_PREFIX = 'folder_';

    /** The part of the limit a trim leaves, so the next writes do not trim again at once. */
    private const float TRIM_TO = 0.9;

    /**
     * When an image saved ahead of the pages counts as looked at until a page first shows it,
     * 2000-01-01. It is older than any look, so such an image is dropped before every image a
     * person looked at, and no file system fails to keep it, as FAT does a time before 1980.
     */
    private const int NEVER_OPENED = 946_684_800;

    /** The file name of a title's poster from any of its sources, whose number is the title's id. */
    private const string TITLE_POSTER = '/^(?:v\d+|' . self::PROVIDER_PREFIX . '|folder)_(\d+)_poster\.cache$/';

    /** How old a recorded look gets before a read records another. */
    private const int LOOK_RECORD_SECONDS = 86_400;

    /**
     * How far in the future a file's time may lie before it counts as past every lifetime. A clock
     * that jumped ahead and back leaves such times, which would otherwise keep a file for as long.
     */
    private const int CLOCK_SKEW_SECONDS = 300;

    /** How old a temporary file of an interrupted write gets before the sweep deletes it. */
    private const int TEMPORARY_FILE_SECONDS = 3_600;

    /**
     * @param (\Closure(string): array{float|false, float|false})|null $diskRoom the free bytes and the
     *        size of the disk a folder is on, for a test
     * @param (\Closure(): void)|null $trimListed what runs once a trim has listed the cache and before
     *        it deletes, for a test that runs another trim at that moment
     * @param TitlesNewestFirst|null $titles how new each title is, for the order in which the posters
     *        nobody opened are dropped. Without it, a title with a lower id counts as older.
     */
    public function __construct(
        private readonly Config          $config,
        private readonly LoggerInterface $logger,
        private readonly ?\Closure       $diskRoom = null,
        private readonly ?\Closure       $trimListed = null,
        private readonly ?TitlesNewestFirst $titles = null,
    ) {}

    /**
     * Returns the cached outcome for a key, or null when nothing usable is cached
     * (never written, expired, or unreadable) and the caller must ask upstream.
     *
     * A returned entry may itself be a miss. See {@see ArtworkCacheEntry::isMiss()}. No
     * entry and an entry recording no artwork are different answers, and collapsing them
     * is the bug this class fixes.
     *
     * @param (\Closure(): string)|null $origin What the image would come from now, as
     *        {@see storeImage()} took it. It is asked only of an image young enough to serve, and
     *        one from elsewhere is not fresh.
     * @param string $dueKey The key of {@see markDue()} the image belongs to. One older than the
     *        mark is not fresh.
     */
    public function read(string $key, ?\Closure $origin = null, string $dueKey = ''): ?ArtworkCacheEntry
    {
        $hitPath = $this->pathFor($key, 'cache');
        if ($hitPath === '') {
            return null;
        }

        $due = $this->dueSince($dueKey);
        if ($this->isFresh($hitPath, self::lifetimeOf($key))) {
            $stored = $this->readImage($hitPath);
            if ($stored !== null && $stored['asked'] > $due && ($origin === null || $stored['origin'] === $origin())) {
                $this->recordLook($hitPath);

                return ArtworkCacheEntry::image($stored['image']);
            }
        }

        $missPath = $this->pathFor($key, 'miss');
        if ($this->isFresh($missPath, SettingsRegistry::MEDIA_ARTWORK_MISS_CACHE_TTL_SECONDS) && (int) @filemtime($missPath) > $due
            && ($origin === null || @file_get_contents($missPath) === $origin())) {
            return ArtworkCacheEntry::miss();
        }

        return null;
    }

    /**
     * A name of what a key answers now, which a page puts into the image's address so a browser keeps
     * that answer until it changes: when the image was given or confirmed, or `n` and when the source
     * said it had none. '' is an image whose source is asked at the next look, and null one the
     * request waits for, or none at all.
     *
     * @param (\Closure(): string)|null $origin What the image would come from now, as {@see read()}
     *        takes it. An image of another item of its sources is waited for.
     */
    public function versionOf(string $key, string $dueKey = '', ?\Closure $origin = null): ?string
    {
        $path = $this->pathFor($key, 'cache');
        $mtime = $path === '' ? false : @filemtime($path);
        $due = $this->dueSince($dueKey);
        if ($mtime === false) {
            $missPath = $this->pathFor($key, 'miss');
            $missed = $this->freshMissSince($missPath);

            return $missed !== null && $missed > $due && ($origin === null || @file_get_contents($missPath) === $origin()) ? 'n' . $missed : null;
        }
        $fresh = self::ageOf($mtime) <= self::lifetimeOf($key);
        if (!$fresh && self::isProviderKey($key)) {
            return null;
        }
        $stored = $origin === null ? null : $this->storedOrigin($path);
        $now = $origin === null ? null : $origin();
        if ($stored !== null && $now !== null && explode('.', $stored)[0] !== explode('.', $now)[0]) {
            return null;
        }

        return $fresh && $mtime > $due && $stored === $now ? (string) $mtime : '';
    }

    /**
     * Whether the key holds a miss that is still fresh, newer than the due key's mark, and recorded
     * for the origin given, and no image. Only the miss is read, so a caller asks about a list of
     * keys without opening the images.
     */
    public function holdsMiss(string $key, string $dueKey, string $origin): bool
    {
        $path = $this->pathFor($key, 'cache');
        if ($path === '' || @filemtime($path) !== false) {
            return false;
        }
        $missPath = $this->pathFor($key, 'miss');
        $missed = $this->freshMissSince($missPath);

        return $missed !== null && $missed > $this->dueSince($dueKey) && @file_get_contents($missPath) === $origin;
    }

    /**
     * The origin an image was stored with, read from its first line alone. Linux records a read as
     * a look, so the time of an image nobody opened yet is set back, because this read is none.
     */
    private function storedOrigin(string $path): ?string
    {
        $looked = @fileatime($path);
        $mtime = @filemtime($path);
        $handle = @fopen($path, 'rb');
        $line = $handle === false ? false : fgets($handle, 4096);
        if ($handle !== false) {
            fclose($handle);
        }
        if ($looked === self::NEVER_OPENED && $mtime !== false) {
            clearstatcache(true, $path);
            if (@fileatime($path) !== $looked) {
                @touch($path, $mtime, $looked);
            }
        }

        return $line === false ? null : explode("\t", rtrim($line, "\n"))[1] ?? '';
    }

    /**
     * The image a key still holds whatever its age, for a caller about to ask its source whether
     * it changed. A metadata provider's image is never held past its lifetime, so it has none.
     */
    public function held(string $key): ?CoverImage
    {
        return $this->heldEntry($key)['image'] ?? null;
    }

    /**
     * {@see held()} with the origin the image was stored with.
     *
     * @return array{image: CoverImage, origin: string, asked: int}|null
     */
    public function heldEntry(string $key): ?array
    {
        $path = self::isProviderKey($key) ? '' : $this->pathFor($key, 'cache');
        $entry = $path === '' || !is_file($path) ? null : $this->readImage($path);
        if ($entry !== null) {
            $this->recordLook($path);
        }

        return $entry;
    }

    /**
     * Says that the images and the misses under each key are to be asked about at their next look.
     *
     * @param list<string> $dueKeys
     */
    public function markDue(array $dueKeys): void
    {
        foreach ($dueKeys as $key) {
            $path = $this->pathFor($key, 'due');
            if ($path !== '' && $this->ensureDirectory($path)) {
                @touch($path);
            }
        }
    }

    /** When a key was marked, or -1. A mark from the future is made again now. */
    private function dueSince(string $dueKey): int
    {
        $path = $dueKey === '' ? '' : $this->pathFor($dueKey, 'due');
        $marked = $path === '' ? false : @filemtime($path);
        if ($marked !== false && self::ageOf($marked) === PHP_INT_MAX) {
            $marked = time();
            @touch($path, $marked);
        }

        return $marked === false ? -1 : $marked;
    }

    /**
     * Installs a complete image with a rename from a unique file beside the entry. Storing the
     * image a key holds already starts its lifetime again.
     *
     * @param string $origin What the image came from, which {@see read()} compares.
     * @param int|null $askAgainSeconds A shorter time until the source is asked again, for an image
     *                                  its source did not answer for.
     * @param bool $neverOpened Whether nobody opened the image yet, because it is saved ahead of the
     *                          pages, so a trim drops it before any image a person looked at.
     */
    public function storeImage(string $key, CoverImage $image, string $origin = '', ?int $askAgainSeconds = null, bool $neverOpened = false): void
    {
        $path = $this->pathFor($key, 'cache');
        if ($path === '' || !$this->ensureDirectory($path)) {
            return;
        }

        $temp = '';
        try {
            $temp = CachePaths::temporaryFile($path, bin2hex(random_bytes(8)));
            // The first line is the content type, the origin, the validator, and when a source that
            // did not answer was asked, none of which holds a tab or a line break. The rest is the
            // raw image.
            $now = time();
            $asked = $askAgainSeconds === null ? '' : (string) $now;
            $data = implode("\t", [$image->contentType, $origin, $image->validator?->toLine() ?? '', $asked]) . "\n" . $image->body;
            if (!$this->hasRoomFor($path, strlen($data))) {
                return;
            }
            if (@file_put_contents($temp, $data, LOCK_EX) !== strlen($data)) {
                $this->logger->debug('Cannot write complete artwork cache entry: ' . LogText::path($path), LogCategory::forClass(self::class));

                return;
            }
            if ($neverOpened) {
                @touch($temp, $now, self::NEVER_OPENED);
            }
            if (!@rename($temp, $path)) {
                $this->logger->debug('Cannot install artwork cache entry: ' . LogText::path($path), LogCategory::forClass(self::class));

                return;
            }
            if ($askAgainSeconds !== null) {
                @touch($path, $now - max(0, self::lifetimeOf($key) - $askAgainSeconds), $now);
            }

            @unlink($this->pathFor($key, 'miss'));
            if (random_int(1, SettingsRegistry::MEDIA_ARTWORK_WRITES_PER_LIMIT_CHECK) === 1) {
                $this->enforceLimit();
            }
        } catch (Throwable $e) {
            $this->logger->logThrowable($e);
        } finally {
            if ($temp !== '' && is_file($temp)) {
                @unlink($temp);
            }
        }
    }

    /**
     * Records "upstream has no artwork for this key". The mtime is when, and the content what it was
     * asked of, which {@see read()} compares, so a new match is asked at once. A miss recorded because
     * no source answered gives `$askAgainSeconds`, and its mtime is set back so it ends that long
     * after now rather than after the miss's whole lifetime, because the image may be there once the
     * source answers.
     */
    public function storeMiss(string $key, string $origin = '', ?int $askAgainSeconds = null): void
    {
        $path = $this->pathFor($key, 'miss');
        if ($path === '' || !$this->ensureDirectory($path)) {
            return;
        }

        if (@file_put_contents($path, $origin, LOCK_EX) !== false && $askAgainSeconds !== null) {
            $now = time();
            @touch($path, $now - max(0, SettingsRegistry::MEDIA_ARTWORK_MISS_CACHE_TTL_SECONDS - $askAgainSeconds), $now);
        }
    }

    /** Drops the record that a key has no image, so the next look asks its source. */
    public function forgetMiss(string $key): void
    {
        $path = $this->pathFor($key, 'miss');
        if ($path !== '' && is_file($path)) {
            @unlink($path);
        }
    }

    /**
     * How long a key's image is served before its source is asked again. A provider's image is
     * dropped a browser's day before the providers' limit, so no browser serves it past it. An
     * album's folder cover is served as long as it is kept, because its origin changes with its file.
     */
    private static function lifetimeOf(string $key): int
    {
        return match (true) {
            self::isProviderKey($key) => SettingsRegistry::METADATA_PROVIDER_KEEP_DAYS * 86_400 - SettingsRegistry::MEDIA_ARTWORK_BROWSER_CACHE_SECONDS,
            str_starts_with($key, self::FOLDER_PREFIX) => SettingsRegistry::MEDIA_ARTWORK_KEEP_SECONDS,
            default => SettingsRegistry::MEDIA_ARTWORK_ASK_AGAIN_SECONDS,
        };
    }

    private static function isProviderKey(string $key): bool
    {
        return str_starts_with($key, self::PROVIDER_PREFIX);
    }

    /** @return array{image: CoverImage, origin: string, asked: int}|null */
    private function readImage(string $path): ?array
    {
        $data = @file_get_contents($path);
        $end = $data === false ? false : strpos($data, "\n");
        if ($data === false || $end === false || $end + 1 >= strlen($data)) {
            return null;
        }
        $parts = explode("\t", substr($data, 0, $end));

        return [
            'image'  => new CoverImage(substr($data, $end + 1), $parts[0], ImageValidator::fromLine($parts[2] ?? '')),
            'origin' => $parts[1] ?? '',
            'asked'  => max((int) @filemtime($path), (int) ($parts[3] ?? 0)),
        ];
    }

    /**
     * Whether an entry may be written, which a disk nearly full refuses once it would make the
     * cache larger. The entry it would have replaced goes, because its picture is the old one.
     */
    private function hasRoomFor(string $path, int $bytes): bool
    {
        if ($bytes <= (int) @filesize($path)) {
            return true;
        }
        if (!$this->isDiskNearlyFull(dirname($path))) {
            return true;
        }
        @unlink($path);
        $this->logger->debug('The artwork cache keeps no new image, because its disk is nearly full.', LogCategory::forClass(self::class));

        return false;
    }

    /** Whether the disk the folder is on has less room left than the cache leaves on it. */
    private function isDiskNearlyFull(string $directory): bool
    {
        [$free, $total] = $this->diskRoom === null ? [@disk_free_space($directory), @disk_total_space($directory)] : ($this->diskRoom)($directory);
        $least = min(SettingsRegistry::MEDIA_ARTWORK_MIN_FREE_BYTES, $total === false ? PHP_INT_MAX : $total * SettingsRegistry::MEDIA_ARTWORK_MIN_FREE_PART);

        return $free !== false && $free < $least;
    }

    /**
     * The room for posters saved ahead of the pages. It is free up to the size a trim leaves, so a
     * poster stored in it never makes a trim drop an image.
     *
     * The poster of one of the newest titles is stored also when no room is free, and then the
     * images that may be dropped for it go in this order: the posters nobody opened, the oldest title
     * first, and then the images looked at longest ago. The poster of one of the newest titles is
     * never among them.
     *
     * @param list<int> $newestTitles the titles whose posters are always saved
     */
    public function saveAheadRoom(array $newestTitles, int $maxBytes = SettingsRegistry::MEDIA_ARTWORK_CACHE_MAX_BYTES): SaveAheadRoom
    {
        $dir = $this->directory();
        if ($dir === '') {
            return new SaveAheadRoom(0, []);
        }
        $images = self::imagesIn($dir);
        $free = self::trimmedSize($maxBytes) - array_sum(array_column($images, 'size'));
        $kept = array_fill_keys($newestTitles, true);
        $droppable = [];
        foreach ($this->inDropOrder($images) as $path => $image) {
            if (!isset($kept[self::posterTitleOf($path)])) {
                $droppable[] = ['path' => $path, ...$image];
            }
        }

        return new SaveAheadRoom($free, $droppable);
    }

    /**
     * Whether a poster may be saved ahead without dropping an image. It adds up the sizes and keeps
     * no list, because the background runner asks it.
     */
    public function hasFreeRoomToSaveAhead(int $maxBytes = SettingsRegistry::MEDIA_ARTWORK_CACHE_MAX_BYTES): bool
    {
        $dir = $this->directory();
        if ($dir === '') {
            return false;
        }
        $total = 0;
        foreach (self::eachImageIn($dir) as $image) {
            $total += $image['size'];
        }

        return SaveAheadRoom::isEnough(self::trimmedSize($maxBytes) - $total);
    }

    /** The size a trim leaves, of a cache with this limit. */
    private static function trimmedSize(int $maxBytes): int
    {
        return (int) ($maxBytes * self::TRIM_TO);
    }

    /** The title whose poster the file holds, or 0 for any other image. */
    private static function posterTitleOf(string $path): int
    {
        return preg_match(self::TITLE_POSTER, basename($path), $found) === 1 ? (int) $found[1] : 0;
    }

    /**
     * The images in the order in which they are dropped to make room. The posters nobody opened go
     * first, from the oldest title to the newest, and then the images looked at longest ago. A
     * title that is no longer in the library counts as the oldest.
     *
     * @param array<string, array{looked: int, size: int}> $images
     * @param int $newestKept how many of the newest titles keep the posters nobody opened, which are
     *        then not in the order. None does when the titles' ages cannot be read, so a trim still
     *        frees its room.
     * @return array<string, array{looked: int, size: int}>
     */
    private function inDropOrder(array $images, int $newestKept = 0): array
    {
        $unopened = array_filter($images, static fn(array $image): bool => $image['looked'] === self::NEVER_OPENED);
        $viewed = array_diff_key($images, $unopened);
        uasort($viewed, static fn(array $a, array $b): int => $a['looked'] <=> $b['looked']);
        if ($unopened === []) {
            return $viewed;
        }
        $read = $this->titles?->newestFirst();
        if ($read !== null && $read->isFailure()) {
            $this->logger->debug('The artwork cache could not read how new its titles are: ' . $read->getMessage(), LogCategory::forClass(self::class));
        }
        $places = $read !== null && $read->isSuccess() ? array_flip($read->getValue()) : null;
        $age = [];
        foreach (array_keys($unopened) as $path) {
            $title = self::posterTitleOf($path);
            $place = $places === null ? -$title : $places[$title] ?? PHP_INT_MAX;
            if ($places === null || $place >= $newestKept) {
                $age[$path] = $place;
            }
        }
        arsort($age);
        $ordered = [];
        foreach (array_keys($age) as $path) {
            $ordered[$path] = $unopened[$path];
        }

        return [...$ordered, ...$viewed];
    }

    /** Whether the cache's disk is nearly full, when {@see storeImage()} stores no new image. */
    public function hasNearlyFullDisk(): bool
    {
        $dir = $this->directory();

        return is_dir($dir) && $this->isDiskNearlyFull($dir);
    }

    /**
     * Every image the folder holds, with when it was last looked at and its size, by its path.
     *
     * @return array<string, array{looked: int, size: int}>
     */
    private static function imagesIn(string $dir): array
    {
        return iterator_to_array(self::eachImageIn($dir));
    }

    /** @return \Generator<string, array{looked: int, size: int}> as {@see imagesIn()} */
    private static function eachImageIn(string $dir): \Generator
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \FilesystemIterator($dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_PATHNAME) as $path) {
            // Another process may delete the file between the listing and the look.
            $stat = is_string($path) && str_ends_with($path, '.cache') ? @stat($path) : false;
            if (is_string($path) && $stat !== false) {
                yield $path => ['looked' => $stat['atime'], 'size' => $stat['size']];
            }
        }
    }

    /** Records that an image was looked at, once a day, and leaves its age as it is. */
    private function recordLook(string $path): void
    {
        $now = time();
        $looked = @fileatime($path);
        $mtime = @filemtime($path);
        if ($looked !== false && $mtime !== false && $now - $looked > self::LOOK_RECORD_SECONDS) {
            @touch($path, $mtime, $now);
        }
    }

    private function isFresh(string $path, int $ttlSeconds): bool
    {
        if ($path === '' || !is_file($path)) {
            return false;
        }
        $mtime = @filemtime($path);

        return $mtime !== false && self::ageOf($mtime) <= $ttlSeconds;
    }

    /** When a miss was recorded, or null for one past its time and for none, so neither reads as a miss. */
    private function freshMissSince(string $missPath): ?int
    {
        $missed = $this->isFresh($missPath, SettingsRegistry::MEDIA_ARTWORK_MISS_CACHE_TTL_SECONDS) ? @filemtime($missPath) : false;

        return $missed === false ? null : $missed;
    }

    /** How long ago a file's time was, past every lifetime for one in the future. */
    private static function ageOf(int $mtime): int
    {
        $age = time() - $mtime;

        return $age < -self::CLOCK_SKEW_SECONDS ? PHP_INT_MAX : max(0, $age);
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

        $this->logger->debug('Cannot create artwork cache dir: ' . LogText::path($dir), LogCategory::forClass(self::class));

        return false;
    }

    /**
     * Cache file path for a key. Returns '' when the app has no writable data
     * location, which the callers treat as "caching is off" rather than an error.
     */
    private function pathFor(string $key, string $extension): string
    {
        $dir = $this->directory();

        return CachePaths::file($dir, $this->safeKey($key) . '.' . $extension);
    }

    /**
     * The cache directory, or '' when the app has no writable data location.
     *
     * {@see sweepExpired()} reads the layout from the place {@see pathFor()} writes it. A
     * sweeper resolving this on its own keeps working until the fallback below changes,
     * and then cleans an empty directory while the real one grows.
     */
    private function directory(): string
    {
        // data_dir is optional in config; fall back to the always-resolved db dir
        // (same app-owned, writable location the SQLite files live in).
        return CachePaths::directory($this->config->getDataDir(), $this->config->getDbDir(), 'artwork');
    }

    /**
     * Deletes every entry past its time and trims the cache to its limit. Returns how many files
     * were removed.
     *
     * A miss goes when a read stops serving it, and a provider's image likewise. Any other image
     * outlives its freshness, so its source can be asked whether it changed, and goes
     * {@see SettingsRegistry::MEDIA_ARTWORK_KEEP_SECONDS} after its source last answered for it.
     *
     * Read-side expiry alone is not enough. {@see isFresh()} returns false and the caller
     * re-fetches, overwriting the file, which bounds a live key and leaks every key that
     * stops being asked for: a renamed title, a deleted movie, a library that was
     * re-pointed. On a large library that is eventually the whole cache, none of it
     * reachable.
     *
     * It is scoped by extension to `.cache`, `.miss`, and `.due`, the names this class writes.
     * The directory is app-owned, and matching what this class creates keeps the sweeper
     * honest if `data_dir` is later pointed somewhere shared.
     */
    public function sweepExpired(): int
    {
        $dir = $this->directory();
        if ($dir === '' || !is_dir($dir)) {
            return 0;
        }

        $deleted = 0;
        foreach (['cache', 'miss', 'due'] as $extension) {
            foreach ((array) glob(CachePaths::file($dir, '*.' . $extension)) as $path) {
                if (!is_string($path) || !is_file($path)) {
                    continue;
                }
                $ttl = match (true) {
                    $extension === 'miss' => SettingsRegistry::MEDIA_ARTWORK_MISS_CACHE_TTL_SECONDS,
                    // Past it every image of an older look is asked about anyway.
                    $extension === 'due' => SettingsRegistry::MEDIA_ARTWORK_ASK_AGAIN_SECONDS,
                    self::isProviderKey(basename($path)) => self::lifetimeOf(basename($path)),
                    default => SettingsRegistry::MEDIA_ARTWORK_KEEP_SECONDS,
                };
                $mtime = @filemtime($path);
                if ($mtime === false || self::ageOf($mtime) <= $ttl) {
                    continue;
                }
                if (@unlink($path)) {
                    $deleted++;
                }
            }
        }
        // A write a kill interrupted leaves its temporary file, which nothing else counts or reads.
        foreach ((array) glob(CachePaths::file($dir, '*.tmp')) as $path) {
            $mtime = is_string($path) ? @filemtime($path) : false;
            if (is_string($path) && $mtime !== false && self::ageOf($mtime) > self::TEMPORARY_FILE_SECONDS && @unlink($path)) {
                $deleted++;
            }
        }
        $deleted += $this->enforceLimit();

        if ($deleted > 0) {
            $this->logger->debug('Swept ' . CountFormatter::withNoun($deleted, 'expired artwork cache file', 'expired artwork cache files') . '.', LogCategory::forClass(self::class));
        }

        return $deleted;
    }

    /**
     * Deletes images once the cache passes its limit, down to {@see TRIM_TO} of it, in the order
     * {@see inDropOrder()} gives, which leaves out the posters of the newest titles that nobody opened.
     * Returns how many files were removed.
     */
    public function enforceLimit(int $maxBytes = SettingsRegistry::MEDIA_ARTWORK_CACHE_MAX_BYTES): int
    {
        $dir = $this->directory();
        if ($dir === '' || !is_dir($dir)) {
            return 0;
        }
        $images = self::imagesIn($dir);
        $total = array_sum(array_column($images, 'size'));
        if ($total <= $maxBytes) {
            return 0;
        }

        $images = $this->inDropOrder($images, SettingsRegistry::SAVE_POSTERS_ALWAYS_TITLES);
        if ($this->trimListed !== null) {
            ($this->trimListed)();
        }
        $deleted = 0;
        foreach ($images as $path => $image) {
            if ($total <= $maxBytes * self::TRIM_TO) {
                break;
            }
            // A trim running at the same time, such as the sweep beside a write's, may have deleted
            // the file first. It is gone either way, so it counts against the total, and this trim
            // stops where one trim alone would.
            if (@unlink($path)) {
                $total -= $image['size'];
                $deleted++;
            } elseif (!file_exists($path)) {
                $total -= $image['size'];
            }
        }
        $this->logger->debug('Trimmed ' . CountFormatter::withNoun($deleted, 'artwork cache file', 'artwork cache files') . ', because the cache passed its limit.', LogCategory::forClass(self::class));

        return $deleted;
    }

    /**
     * Deletes every entry, image or miss, whose key starts with `$keyPrefix` and whose file is
     * older than `$olderThanSeconds`, whatever the lifetimes {@see read()} applies. Returns how
     * many files were removed. A metadata provider's terms cap how long its images may be kept,
     * and this enforces the cap even where Clean Up Tabularr Data does not run.
     */
    public function deleteKeysOlderThan(string $keyPrefix, int $olderThanSeconds): int
    {
        $dir = $this->directory();
        $prefix = $this->safeKey($keyPrefix);
        if ($dir === '' || !is_dir($dir) || $prefix === '') {
            return 0;
        }

        $deleted = 0;
        foreach (['cache', 'miss'] as $extension) {
            foreach ((array) glob(CachePaths::file($dir, $prefix . '*.' . $extension)) as $path) {
                if (!is_string($path) || !is_file($path)) {
                    continue;
                }
                $mtime = @filemtime($path);
                if ($mtime !== false && self::ageOf($mtime) > $olderThanSeconds && @unlink($path)) {
                    $deleted++;
                }
            }
        }

        return $deleted;
    }

    /**
     * Deletes every entry, image or miss, whose key starts with one of the prefixes, in one walk of the
     * directory however many there are. Returns how many files were removed.
     *
     * @param list<string> $keyPrefixes Each ends with the `_` that closes it.
     */
    public function deleteKeysUnder(array $keyPrefixes): int
    {
        $dir = $this->directory();
        $wanted = array_fill_keys(array_filter(array_map($this->safeKey(...), $keyPrefixes), static fn(string $prefix): bool => str_ends_with($prefix, '_')), true);
        if ($wanted === [] || $dir === '' || !is_dir($dir)) {
            return 0;
        }
        $deleted = 0;
        foreach (new \FilesystemIterator($dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::KEY_AS_FILENAME | \FilesystemIterator::CURRENT_AS_PATHNAME) as $name => $path) {
            if (!is_string($path) || !in_array(pathinfo($name, PATHINFO_EXTENSION), ['cache', 'miss'], true)) {
                continue;
            }
            for ($end = strpos($name, '_'); $end !== false; $end = strpos($name, '_', $end + 1)) {
                if (isset($wanted[substr($name, 0, $end + 1)])) {
                    $deleted += @unlink($path) ? 1 : 0;
                    break;
                }
            }
        }

        return $deleted;
    }

    /**
     * Keys come from callers that build them out of upstream ids and filenames, so
     * they are constrained to characters that cannot escape the cache directory or
     * collide once flattened.
     */
    private function safeKey(string $key): string
    {
        $safe = preg_replace('/[^A-Za-z0-9._-]/', '_', $key) ?? '';

        // A long key would pass the filesystem's name limit, so an oversized key carries a hash of the
        // original instead, which is still one to one and shorter.
        return strlen($safe) <= 100 ? $safe : substr($safe, 0, 60) . '_' . sha1($key);
    }
}

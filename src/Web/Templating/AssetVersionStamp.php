<?php

declare(strict_types=1);

namespace App\Web\Templating;

use App\Core\Utils\Cast;

/**
 * Stamps asset URLs from the server root or the source tree's web directory with a hash of each
 * file's own bytes, so an update that leaves a file as it was leaves its URL as it was, and a
 * browser fetches again only the files that changed.
 *
 * A stamp of the file's modification time, which the URLs carried before, changed with every
 * update, because a package writes every file anew, so the first page in each browser after an
 * update fetched about 580 files again: 2.5 s more than with a warm cache over a LAN.
 *
 * Each process hashes a file once and keeps the hash beside the file's modification time and
 * size, so a server hashes its assets as its first page is drawn, about 25 ms for 580 files, and
 * a file edited while it runs gets a new hash at its next page. The memo holds only what a file's
 * bytes decide, so it is the same for every request and every person.
 *
 * The web root is DOCUMENT_ROOT when it holds the stylesheets, else the web directory three
 * levels above this folder. A layout emits each stylesheet only when its file exists, so a
 * wrong root fails without an error and renders unstyled text. The gate page shows that when
 * the app is already in trouble, when an operator can least tell a broken page from a broken app.
 */
final class AssetVersionStamp
{
    /** How many hexadecimal digits of the hash a URL carries, 64 bits, which no two versions of a file share by chance. */
    private const int STAMP_DIGITS = 16;

    public readonly string $webRoot;

    /**
     * The hash of each file this process stamped, by its path, with the modification time and the
     * size it was read at.
     *
     * @var array<string, array{mtime: int, size: int, hash: string}>
     */
    private static array $hashes = [];

    public function __construct(string $documentRoot)
    {
        $this->webRoot = is_dir($documentRoot . '/assets/css/app')
            ? $documentRoot
            : dirname(__DIR__, 3) . '/web';
    }

    /** Resolves the root for this render without retaining request state in the container. */
    public static function fromServer(): self
    {
        return new self(Cast::toString($_SERVER['DOCUMENT_ROOT'] ?? ''));
    }

    /**
     * Missing files stay unstamped so they cannot claim Caddy's immutable year.
     *
     * @phpstan-impure
     */
    public function url(string $assetPath): string
    {
        $file = $this->webRoot . $assetPath;
        clearstatcache(true, $file);
        if (!is_file($file)) {
            return $assetPath;
        }
        $hash = self::hashOf($file);

        return $hash === null ? $assetPath : $assetPath . '?v=' . $hash;
    }

    /**
     * Stamps every URL in a set of named pools, keeping each pool's key and order.
     *
     * @param array<string, list<string>> $pools
     * @return array<string, list<string>>
     */
    public function urlPools(array $pools): array
    {
        return array_map(fn(array $urls): array => array_map($this->url(...), $urls), $pools);
    }

    /**
     * The hash of the file's bytes, read again only when its modification time or size moved
     * since this process read it, or null when it cannot be read.
     */
    private static function hashOf(string $file): ?string
    {
        $modified = @filemtime($file);
        $size = @filesize($file);
        if ($modified === false || $size === false) {
            return null;
        }
        $known = self::$hashes[$file] ?? null;
        if ($known !== null && $known['mtime'] === $modified && $known['size'] === $size) {
            return $known['hash'];
        }
        $hash = @hash_file('xxh128', $file);
        if ($hash === false) {
            return null;
        }
        $hash = substr($hash, 0, self::STAMP_DIGITS);
        self::$hashes[$file] = ['mtime' => $modified, 'size' => $size, 'hash' => $hash];

        return $hash;
    }
}

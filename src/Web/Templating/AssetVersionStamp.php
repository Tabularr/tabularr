<?php

declare(strict_types=1);

namespace App\Web\Templating;

use App\Core\Utils\Cast;

/**
 * Stamps asset URLs from the server root or the source tree's web directory.
 *
 * The web root is DOCUMENT_ROOT when it holds the stylesheets, else the web directory three
 * levels above this folder. A layout emits each stylesheet only when its file exists, so a
 * wrong root fails without an error and renders unstyled text. The gate page shows that when
 * the app is already in trouble, when an operator can least tell a broken page from a broken app.
 */
final readonly class AssetVersionStamp
{
    public string $webRoot;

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

    /** Missing files stay unstamped so they cannot claim Caddy's immutable year. */
    public function url(string $assetPath): string
    {
        $file = $this->webRoot . $assetPath;
        clearstatcache(true, $file);
        if (!is_file($file)) {
            return $assetPath;
        }

        $modified = @filemtime($file);

        return $modified === false ? $assetPath : $assetPath . '?v=' . $modified;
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
}

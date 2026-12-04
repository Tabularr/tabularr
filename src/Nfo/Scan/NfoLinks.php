<?php

declare(strict_types=1);

namespace App\Nfo\Scan;

use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;
use App\Library\Access\LinkedFileRoots;
use App\Library\Access\LinkedFileRule;

/**
 * Where an NFO file that is itself a symbolic link leads, by the rule playback has. It lives for one
 * walk or one read pass, and asks nothing until it meets a link.
 */
final class NfoLinks
{
    private LinkedFileRoots|false|null $roots = null;

    public function __construct(private readonly LinkedFileRule $rule) {}

    /**
     * The real path of the link's file, false when the rule refuses it, or null when the library
     * paths cannot be read, so nothing is known of it.
     */
    public function target(string $path): string|false|null
    {
        $this->roots ??= $this->rule->roots(
            static fn(array $roots): array => array_map(PathNormalizer::landingPath(...), $roots),
        ) ?? false;
        if ($this->roots === false) {
            return null;
        }
        // PHP remembers where a path led for two minutes, and a link may lead elsewhere since.
        clearstatcache(true, WindowsLongPath::forPhp($path));
        $real = PathNormalizer::landingPath($path);

        return $real !== false && $this->roots->allows(PathNormalizer::collapseTraversal($path), $real, PathNormalizer::landingPath(dirname($path))) ? $real : false;
    }
}

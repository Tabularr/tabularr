<?php

declare(strict_types=1);

namespace App\Library\Libraries;

/**
 * One library path that is itself a root folder of a Sonarr, Radarr or Lidarr connection
 * keeping its titles at `$titleDepth`, while the path's Title Folders reads them at
 * `$readDepth`. Both count from the path as its Title Folders does. `$source` names the
 * connection and `$itemLabel` its items, such as `artists`.
 */
final readonly class LibraryPathDepthFinding
{
    public function __construct(
        public string $libraryPath,
        public string $mediaType,
        public int    $titleDepth,
        public int    $readDepth,
        public string $source,
        public string $itemLabel,
    ) {}
}

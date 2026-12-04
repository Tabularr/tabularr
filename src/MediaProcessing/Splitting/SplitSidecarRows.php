<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

use App\Library\Paths\TitlePathResolver;
use App\Library\Services\LiveFileRegistrar;

/**
 * Gives each sidecar file beside a video that is about to be split, its subtitle files and the
 * other files named after it such as its NFO file and thumbnail, its `media_files` row, as a scan
 * would, when Tabularr holds none of it yet.
 *
 * A split sends these files to the trash with its original, and its event names them by their
 * rows, which is how a Restore of the original brings them back. A file with no row, such as a
 * subtitle a download put there since the last scan, would be named by nothing, so the Restore
 * would bring the video back without it.
 */
class SplitSidecarRows
{
    public function __construct(
        private readonly LiveFileRegistrar $registrar,
        private readonly TitlePathResolver $titlePaths,
    ) {}

    /**
     * Registers each of the files that has no row. One outside every library has no title to
     * belong to and is left as it is, and so is one whose row cannot be written, which
     * {@see LiveFileRegistrar::register()} logs, because the split sends it to the trash either
     * way.
     *
     * @param list<string> $paths
     */
    public function track(array $paths): void
    {
        foreach ($paths as $path) {
            $titlePath = $this->titlePaths->getTitlePath($path);
            if ($titlePath !== '') {
                $this->registrar->register($path, $titlePath);
            }
        }
    }
}

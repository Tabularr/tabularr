<?php

declare(strict_types=1);

namespace App\Library\Rename;

/**
 * One sidecar move that follows its video, from the sidecar's path to its new path. A sidecar may be a
 * folder of the video's own, see {@see SidecarFiles::folderMoves()}.
 */
final readonly class SidecarMove
{
    public function __construct(
        public string $oldPath,
        public string $newPath,
        public bool $isFolder = false,
    ) {}
}

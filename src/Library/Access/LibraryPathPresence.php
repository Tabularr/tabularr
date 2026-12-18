<?php

declare(strict_types=1);

namespace App\Library\Access;

use App\Core\Files\UnreachableRootGuard;
use App\Core\Utils\MountMapResolver;

/**
 * Whether this machine has the folder a library path names, asked without writing into it.
 *
 * It is the question an import and a restore ask about every library path they carry. Neither
 * is a person naming a path, so neither may write a test file the way
 * {@see \App\Library\Services\LibrariesAndConnectionsSave::verifyLibraryPath()} does. A file
 * created in a library folder wakes every watcher on it, and a watcher such as Plex Autoscan
 * then queues a scan of the folder.
 */
final readonly class LibraryPathPresence
{
    public function __construct(
        private MountMapResolver     $mountMapResolver,
        private UnreachableRootGuard $unreachableRootGuard,
    ) {}

    /**
     * Whether the folder exists here. A share that gives no answer reads as absent, because
     * the caller reports it to the user as a path this machine lacks.
     */
    public function exists(string $path): bool
    {
        $resolved = $this->mountMapResolver->resolveForMatch($path);

        return $resolved !== '' && $this->unreachableRootGuard->directoryExists($resolved) === true;
    }
}

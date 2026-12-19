<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

/**
 * A processor that runs on some files outside every library, which the run asks about each such
 * file it would otherwise skip as outside every library.
 *
 * A task that runs on any file outside every library declares
 * {@see \App\Tasks\Contracts\Task::$acceptsOutsideLibraryPaths} instead. This is for a
 * task that runs on a few known files there, as Edit Subtitle Files runs on an SRT file that waits
 * in Staged Files in a Custom Folder, because Save in Edit Cues writes it where it waits. Such a
 * file is an item with no library identity, so nothing registers it.
 */
interface TakesFilesOutsideLibrariesInterface
{
    /** Whether the run takes this file outside every library as an item. */
    public function takesFileOutsideLibraries(string $path): bool;
}

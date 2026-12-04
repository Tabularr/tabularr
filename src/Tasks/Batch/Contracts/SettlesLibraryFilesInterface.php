<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

use App\Tasks\Batch\Results\SettledFile;

/**
 * A processor that settles provided paths as library files it read from the database, each
 * under its media_files row, a removed one included.
 *
 * The run records such a path's row against the named file and stores its result values,
 * still without reading the disk or calling processItem(). It exists for a report built from
 * the library's history, whose files may have left the disk.
 */
interface SettlesLibraryFilesInterface extends ProvidesOwnFilesInterface
{
    /**
     * The library file a settled path stands for, or null for a path with no file to name.
     *
     * The run asks right after {@see settledOutcome()} returned an outcome for the path.
     */
    public function settledFile(string $path): ?SettledFile;
}

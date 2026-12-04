<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

use App\Tasks\Batch\Results\ProcessOutcome;

/**
 * A processor that does its work on some of its run's paths itself, because they are no media files.
 *
 * {@see \App\Tasks\Batch\Processors\BatchItemProcessor} asks about each path of a library that no
 * safety policy protects, at its turn in the run, and records the answer with no library identity, so
 * the path is never registered as a file. A processor that has its files found and adds such a path
 * through {@see NarrowsFoundFilesInterface} is the case.
 */
interface SettlesFoundPathsInterface extends NarrowsFoundFilesInterface
{
    /** What became of the path, or null for one the run processes. */
    public function settlePath(string $path): ?ProcessOutcome;
}

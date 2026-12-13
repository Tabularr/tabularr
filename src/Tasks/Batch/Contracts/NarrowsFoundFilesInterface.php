<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

/**
 * A processor that takes other files than the run found, as Write NFO Files takes a series' file
 * before its episodes and an album's file in place of its tracks, and Remove .plexmatch Files adds
 * the files of folders no video is left in.
 *
 * {@see \App\Tasks\Batch\Processors\BatchFileDiscoverer} asks it once, after the run's search and
 * before its files are counted, so the run counts what the processor takes. The processor learns
 * the whole run from it before the first file. A task that works once for each season or title
 * declares its report unit on `#[Task]` instead of taking one file for each, so the runner gives the
 * unit one row and its files their own reports.
 */
interface NarrowsFoundFilesInterface
{
    /**
     * @param list<string> $files Every file the run found, in its order.
     * @return list<string> The ones it processes, in the same order.
     */
    public function narrowFoundFiles(array $files): array;
}

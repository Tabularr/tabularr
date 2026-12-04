<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

/**
 * A processor that takes fewer files than the run found, such as one for each title.
 *
 * {@see \App\Tasks\Batch\Processors\BatchFileDiscoverer} asks it once, after the run's search and
 * before its files are counted, so the run counts what the processor takes. The processor learns
 * the whole run from it before the first file.
 */
interface NarrowsFoundFilesInterface
{
    /**
     * @param list<string> $files Every file the run found, in its order.
     * @return list<string> The ones it processes, in the same order.
     */
    public function narrowFoundFiles(array $files): array;
}

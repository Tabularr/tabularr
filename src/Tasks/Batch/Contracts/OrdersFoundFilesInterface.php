<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

/**
 * A processor that takes the run's files in another order than the run found them, such as
 * each video before the files that are renamed with it.
 *
 * {@see \App\Tasks\Batch\Processors\BatchFileDiscoverer} asks it once, after the run's search and
 * before the first batch is built, so the batches follow the order it gives. It neither adds
 * nor drops a file, which is what {@see NarrowsFoundFilesInterface} is for.
 */
interface OrdersFoundFilesInterface
{
    /**
     * @param list<string> $files Every file the run found, in its order.
     * @return list<string> The same files, in the order the processor takes them.
     */
    public function orderFoundFiles(array $files): array;
}

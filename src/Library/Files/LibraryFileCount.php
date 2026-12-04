<?php

declare(strict_types=1);

namespace App\Library\Files;

use App\Core\Database\Changes\SharedCounts;
use App\Core\Database\Changes\SharedCountSource;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use Override;

/**
 * How many live files the libraries hold, leaving out work folders, which the Schedules section
 * of the Tasks page, the Setup page, and the scheduler read to size Scan & Update's automatic
 * interval.
 *
 * Counting reads every live file, which takes a second or more on a large library once the
 * database pages have left memory, so the count is stored once for every process and counted
 * again by the process that changed the files or the libraries, as {@see SharedCounts} describes.
 *
 * Not final, because the tests of the schedule interval double it.
 */
class LibraryFileCount implements SharedCountSource
{
    public function __construct(
        private readonly MediaFileScopeRepository $files,
        private readonly SharedCounts $kept,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** @return Result<int> */
    public function count(): Result
    {
        return $this->kept->remember('library-files', fn(): Result => $this->files->countLibraryFiles());
    }

    /** Counts again, when a write left it stale, the count {@see count()} reads. */
    #[Override]
    public function refreshSharedCounts(): void
    {
        $this->count()->log($this->resultHandler, __METHOD__);
    }
}

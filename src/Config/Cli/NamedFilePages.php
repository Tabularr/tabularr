<?php

declare(strict_types=1);

namespace App\Config\Cli;

use App\Core\Models\Result;

/**
 * The files a run names, read a page at a time rather than held as one list, such as the files a
 * dry run found, which a real run of it takes, or the files of the titles a run's tags pick.
 *
 * The walk reads the pages in place of the run's list of named files
 * ({@see \App\Library\Scanner\FileSearch::search()}), and a run that names its files by pages names
 * no other file or folder. A page that cannot be read ends the pages, and the run's listing stops
 * with {@see failure()}.
 */
final class NamedFilePages
{
    /** @var Result<mixed>|null */
    private ?Result $failure = null;

    /** @param \Closure(self): iterable<list<string>> $pages Yields each page of paths, and calls {@see fail()} when one cannot be read. */
    public function __construct(private readonly \Closure $pages) {}

    /** @return iterable<list<string>> */
    public function each(): iterable
    {
        $this->failure = null;

        return ($this->pages)($this);
    }

    /** @param Result<mixed> $failure */
    public function fail(Result $failure): void
    {
        $this->failure = $failure;
    }

    /** @return Result<mixed>|null The failure that ended the last read of the pages, or null. */
    public function failure(): ?Result
    {
        return $this->failure;
    }
}

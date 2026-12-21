<?php

declare(strict_types=1);

namespace App\Library\Cleanup;

/**
 * What {@see MissingFilesMarkedInTurns} marked: the number of rows it marked deleted and the paths of
 * the gone files whose pieces committed, which the scan reports as removed.
 */
final readonly class MissingFilesMarked
{
    /** @param list<string> $paths */
    public function __construct(
        public int   $rows,
        public array $paths,
    ) {}
}

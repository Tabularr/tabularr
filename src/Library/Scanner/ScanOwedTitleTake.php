<?php

declare(strict_types=1);

namespace App\Library\Scanner;

/**
 * The owed title reads one scan entered in its ledger, and the number of the owed work ledger's
 * last write when it took them, which {@see ScanOwedTitleReads::settle()} ends once the scan
 * finished.
 */
final readonly class ScanOwedTitleTake
{
    /** @param list<string> $titlePaths */
    public function __construct(
        public array $titlePaths,
        public int $takenSeq,
    ) {}

    public static function none(): self
    {
        return new self([], 0);
    }
}

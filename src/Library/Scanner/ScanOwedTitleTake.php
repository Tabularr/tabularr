<?php

declare(strict_types=1);

namespace App\Library\Scanner;

/**
 * The owed title reads one scan entered in its ledger, and when it took them, which
 * {@see ScanOwedTitleReads::settle()} ends once the scan finished.
 */
final readonly class ScanOwedTitleTake
{
    /** @param list<string> $titlePaths */
    public function __construct(
        public array $titlePaths,
        public string $takenAt,
    ) {}

    public static function none(): self
    {
        return new self([], '');
    }
}

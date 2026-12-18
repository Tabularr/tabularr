<?php

declare(strict_types=1);

namespace App\Library\Scanner;

/**
 * One folder a waiting scan owes, as a running scan read it: its row, the queued job it waits in,
 * and the number of the write that last touched it, which the take compares.
 */
final readonly class OwedFolder
{
    public function __construct(
        public int $id,
        public int $jobId,
        public string $folder,
        public int $writtenSeq,
    ) {}
}

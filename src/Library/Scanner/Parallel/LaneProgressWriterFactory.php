<?php

declare(strict_types=1);

namespace App\Library\Scanner\Parallel;

use App\Core\Utils\ResultHandler;
use App\Library\ValueObjects\ScanPhase;

/** Builds per-lane progress writers with the shared Result logging policy. */
final class LaneProgressWriterFactory
{
    public function __construct(private readonly ResultHandler $resultHandler) {}

    public function create(string $path, ScanPhase $phase): LaneProgressWriter
    {
        return new LaneProgressWriter($path, $phase, $this->resultHandler);
    }
}

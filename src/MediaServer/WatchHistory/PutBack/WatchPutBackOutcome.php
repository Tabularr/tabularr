<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory\PutBack;

use App\MediaServer\WatchHistory\WatchRestoreReport;

/** What one task put back, what it could not, and whether it is tried again. */
final readonly class WatchPutBackOutcome
{
    /**
     * @param list<array{connection: string, server: string, report: WatchRestoreReport}> $reports
     * @param list<string> $problems
     */
    public function __construct(public array $reports, public array $problems, public bool $again) {}
}

<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory\PutBack;

use App\MediaServer\WatchHistory\WatchRestoreReport;

/** What one task put back, what it could not, whether it is tried again, and what a person should know besides. */
final readonly class WatchPutBackOutcome
{
    /**
     * @param list<array{connection: string, server: string, report: WatchRestoreReport}> $reports
     * @param list<string> $problems
     * @param list<string> $notes Sentences about what was put back that are no problem, such as which library shows a series in another episode order.
     */
    public function __construct(public array $reports, public array $problems, public bool $again, public array $notes = []) {}
}

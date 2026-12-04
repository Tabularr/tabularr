<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Support;

use App\Library\Contracts\ScanProgressListener;
use App\Library\ValueObjects\ScanPhase;
use Override;

/**
 * Bridges a library scan's phase progress onto a running task job.
 *
 * The scanner computes the percent and the wording, because it is the only thing that
 * knows what a scan is doing. This adapter decides only how that lands on a job: as a
 * `running` progress emit whose message becomes `jobs.latest_log_line`, the "Log" line the
 * task dashboard shows under each active card.
 *
 * `$currentPath` is the single-target path when a scan was scoped to exactly one, so the
 * monitor keeps showing the scan's scope.
 */
final class TaskScanProgressListener implements ScanProgressListener
{
    public function __construct(
        private readonly TaskProgressReporter $reporter,
        private readonly ?string              $currentPath = null,
    ) {}

    #[Override]
    public function onScanProgress(ScanPhase $phase, int $percent, string $message): void
    {
        $this->reporter->emit(
            'running',
            max(0, min(100, $percent)),
            $message,
            $this->currentPath,
            'info',
            ['scan_phase' => $phase->value],
        );
    }
}

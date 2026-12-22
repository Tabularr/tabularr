<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Support;

use App\Core\Progress\LineChangeListener;
use App\Core\Progress\ProgressCount;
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
 *
 * The walk's count of the files it has checked goes to the run's results bar through
 * {@see TaskProgressReporter::systemCount()}, which reads it as "2,550 of 3,181 checked", as a
 * running system task's count reads, so the line beside the bar says only which step runs.
 */
final class TaskScanProgressListener implements ScanProgressListener, LineChangeListener
{
    public function __construct(
        private readonly TaskProgressReporter $reporter,
        private readonly ?string              $currentPath = null,
    ) {}

    #[Override]
    public function writeNextLine(): void
    {
        $this->reporter->writeNextLine();
    }

    public function onScanProgress(ScanPhase $phase, int $percent, string $message, ?ProgressCount $checked = null): void
    {
        if ($checked !== null && $checked->total > 0) {
            $this->reporter->systemCount($checked->done, $checked->total);
        }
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

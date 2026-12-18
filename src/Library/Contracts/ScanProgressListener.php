<?php

declare(strict_types=1);

namespace App\Library\Contracts;

use App\Core\Progress\ProgressCount;
use App\Library\ValueObjects\ScanPhase;

/**
 * Receives a scan's computed progress, an overall percent and the line describing what the
 * scan is doing.
 *
 * It has the same shape as {@see \App\Library\Scanner\RowUpdatePublisher}: an
 * interface owned by the library domain, a Null implementation for unobserved runs, and
 * an adapter in the task engine, {@see \App\Tasks\Execution\Support\TaskScanProgressListener},
 * that forwards to the job's progress reporter. That keeps `App\Library` free of any
 * dependency on `App\Tasks` while a task drives the dashboard.
 *
 * The percent arithmetic and message composition happen upstream in
 * {@see \App\Library\Scanner\ScanProgressReporter}, and an implementation of this
 * interface delivers what it is handed.
 */
interface ScanProgressListener
{
    /**
     * @param ScanPhase          $phase   The phase the scan is currently executing.
     * @param int                $percent Overall scan progress, 0–100.
     * @param string             $message One-line description of the current work, already
     *                                    formatted for display, such as
     *                                    "Reading MediaInfo 12,000 of 366,000 files, step 3 of 6".
     *                                    It reads left to right in falling importance, because
     *                                    the dashboard chip shows about its first 45 characters
     *                                    and hides the rest behind a hover title.
     * @param ProgressCount|null $checked The files the walk has checked of the files it walks,
     *                                    which the run's results bar shows as "12,000 of 366,000
     *                                    checked", so the message leaves that count out, as
     *                                    "Scanning files, step 1 of 6". It is null for every
     *                                    other step, whose message keeps its count.
     */
    public function onScanProgress(ScanPhase $phase, int $percent, string $message, ?ProgressCount $checked = null): void;
}

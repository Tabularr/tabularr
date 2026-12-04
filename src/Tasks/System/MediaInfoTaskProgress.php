<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Progress\ProgressCount;
use App\Core\Progress\WorkProgressListener;
use App\MediaInfo\Services\MediaInfoCheckProgress;
use App\Tasks\Execution\Support\TaskProgressReporter;
use Override;

/**
 * Moves a media info task's progress as its files are checked: Re-read MediaInfo, which reads
 * them in process, and Read Missing MediaInfo, whose child writes {@see MediaInfoCheckProgress::line()}.
 *
 * Each count is handed to the reporter, which writes and publishes at most once per
 * {@see \App\Config\SettingsRegistry::TASK_PROGRESS_EMIT_INTERVAL_SECONDS}, so a call per file
 * costs a formatted line and the reporter's clock read. The files fill the bar from
 * {@see FIRST_PERCENT} to {@see LAST_PERCENT}, and the task's own steps take the rest.
 */
final class MediaInfoTaskProgress implements WorkProgressListener
{
    public const int FIRST_PERCENT = 20;
    public const int LAST_PERCENT = 95;

    /** The highest percent reported, which the bar never drops below. */
    private int $percent = self::FIRST_PERCENT;

    public function __construct(private readonly TaskProgressReporter $reporter) {}

    #[Override]
    public function advance(int $done, int $total, string $detail = ''): void
    {
        $this->percent = max($this->percent, self::percent($done, $total));
        $this->reporter->emit('running', $this->percent, MediaInfoCheckProgress::line($done, $total), null, 'info');
    }

    #[Override]
    public function note(string $detail, float $unitFraction = 0.0, ?ProgressCount $count = null): void
    {
        // Empty because a media info run reports counts alone.
    }

    /** The task's percent once `$done` files of `$total` are checked. */
    public static function percent(int $done, int $total): int
    {
        if ($total <= 0) {
            return self::FIRST_PERCENT;
        }
        $share = min(1.0, max(0.0, $done / $total));

        return self::FIRST_PERCENT + (int) floor($share * (self::LAST_PERCENT - self::FIRST_PERCENT));
    }
}

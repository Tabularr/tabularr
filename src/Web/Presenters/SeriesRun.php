<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\NameMark;

/**
 * A run that changes the file names of a series, or its `.plexmatch` file, and has not ended, which
 * the series' Episode Matching card and its Order tab say in a line of its own.
 *
 * The line comes from the run's own record, so each redraw, a reload, and a second open page show
 * it, and partials/series-runs.php draws it.
 */
final readonly class SeriesRun
{
    /**
     * @param string $task The task's name, such as Rename Files in Media Manager.
     * @param bool $waits Whether the run has not started yet.
     */
    public function __construct(
        public int $jobId,
        public string $task,
        public bool $waits,
    ) {}

    public function sentence(): string
    {
        return NameMark::fromStars('*' . $this->task . '*') . ($this->waits ? ' is queued for this series.' : ' is running for this series.');
    }
}

<?php

declare(strict_types=1);

namespace App\Tasks\TrackSelection;

use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\TaskSkip;

/** Carries selected subtitles and the source track decisions for a file report. */
final readonly class SubtitleTrackSelection
{
    /**
     * @param list<FileReportDetail> $details
     * @param array<int, string> $cleanedBesideConversion the name of each track picked only to be
     *        cleaned beside a conversion, keyed by the index of its line in `$details`, which
     *        {@see SubtitleTrackSelectionFactory::withoutConversion()} rewrites
     */
    public function __construct(public SubtitleTrackCollection $tracks, public array $details, public array $cleanedBesideConversion = []) {}

    /** Adds source selection reasons after the task's processing details. */
    public function report(FileReport|string $report): FileReport
    {
        $report = is_string($report) ? FileReport::summary($report) : $report;
        return new FileReport($report->summary, [...$report->details, ...$this->details], $report->code);
    }

    /** Adds source selection reasons after a task's declared reason and its details. */
    public function skip(TaskSkip $skip): TaskSkip
    {
        foreach ($this->details as $detail) {
            $skip = $skip->withDetail($detail);
        }

        return $skip;
    }
}

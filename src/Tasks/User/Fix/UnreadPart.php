<?php

declare(strict_types=1);

namespace App\Tasks\User\Fix;

use App\Core\Utils\DurationFormatter;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;

/** What a repair says of a source it could not read whole. A repair keeps what could be read. */
final class UnreadPart
{
    /**
     * The report with what is missing, or as it is for a source that was read whole.
     *
     * @param string $unread From `RemuxProcessorInterface::remux()`, and '' for a whole source.
     * @param float|null $stated How long the source says it is, in seconds.
     * @param float|null $kept How long the output is, in seconds.
     */
    public static function reported(FileReport $report, string $unread, ?float $stated = null, ?float $kept = null): FileReport
    {
        if ($unread === '') {
            return $report;
        }
        $said = new FileReport($report->summary . '; part of the source could not be read', [
            ...$report->details,
            FileReportDetail::text(implode('. ', explode("\n", $unread)) . '.'),
        ]);

        return $stated === null || $kept === null || $stated - $kept < 1.0
            ? $said
            : $said->withDetail(FileReportDetail::text(sprintf('The source is %s long and the new file %s', DurationFormatter::position($stated), DurationFormatter::position($kept))));
    }
}

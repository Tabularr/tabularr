<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

use App\Core\Utils\NameMark;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ProcessOutcome;

/**
 * The reports an Accept or a Reject in Staged Files writes, each built on the report the
 * task staged with, so the run's row keeps saying what the task did to the file.
 *
 * An accepted row keeps the task's report and adds the decision. A rejected row leads with
 * the decision, because the change never landed, and names the staged change as text so
 * its tags do not read as done.
 */
final class StagedDecisionReport
{
    public const string ACCEPTED = 'Accepted in Staged Files';
    public const string REJECTED = 'Rejected in Staged Files';
    public const string REJECTED_AND_SKIPPED = 'Rejected in ' . NameMark::OPEN . 'Staged Files' . NameMark::CLOSE . ', and skipped on later runs';
    public const string INSTALLED = 'Installed the staged output';
    public const string REPLACED = 'Replaced by the output of a later run';

    /** The staging run's row after Accept installed its output. */
    public static function accepted(?FileReport $staged): FileReport
    {
        if ($staged === null || $staged->summary === '') {
            return FileReport::summary(self::ACCEPTED);
        }

        return $staged->withDetail(FileReportDetail::text(self::ACCEPTED));
    }

    /**
     * The staging run's row after Reject deleted its output, or after a later run of the task
     * replaced it with `$replaced`, which no person rejected.
     */
    public static function rejected(?FileReport $staged, bool $skipOnLaterRuns, bool $replaced = false): FileReport
    {
        $report = FileReport::summary($replaced ? self::REPLACED : ($skipOnLaterRuns ? self::REJECTED_AND_SKIPPED : self::REJECTED));

        return $staged === null || $staged->summary === ''
            ? $report
            : $report->withDetail(FileReportDetail::text('Staged change: ' . $staged->summary));
    }

    /** A report with what an install could not finish added, such as a part that stayed in the folder. */
    public static function withInstallNotes(FileReport $report, ProcessOutcome $installed): FileReport
    {
        foreach ($installed->report->details ?? [] as $note) {
            $report = $report->withDetail($note);
        }

        return $report;
    }

    /** The Accept Staged Output run's own row: the install, then what the task had staged. */
    public static function installed(?FileReport $staged): FileReport
    {
        $report = FileReport::summary(self::INSTALLED);
        if ($staged === null || $staged->summary === '') {
            return $report;
        }
        $report = $report->withDetail(FileReportDetail::text($staged->summary));
        foreach ($staged->details as $detail) {
            $report = $report->withDetail($detail);
        }

        return $report;
    }
}

<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

use App\Core\Utils\NameMark;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\JobFileEffect;
use App\Tasks\Batch\Results\ProcessOutcome;

/**
 * The reports an Accept or a Reject in Staged Files writes, each built on the report the
 * task staged with, so the run's row keeps saying what the task did to the file.
 *
 * An accepted row keeps the task's report and adds the decision. A rejected row leads with
 * the decision, because the change never landed, and names the staged change as text so
 * its tags do not read as done. A decision writes only what stays true, so it leaves out that
 * the output waits in Staged Files, which a split or a join says while it waits, and it does not
 * write whether the task skips the file on later runs, because Allow Again or Return to Staged
 * Files can lift the skip later. {@see shown()} adds that while the skip stands.
 */
final class StagedDecisionReport
{
    public const string ACCEPTED = 'Accepted in Staged Files';
    public const string REJECTED = 'Rejected in Staged Files';
    /** What the task monitor shows for {@see REJECTED} while the task skips the file. */
    public const string REJECTED_AND_SKIPPED = 'Rejected in ' . NameMark::OPEN . 'Staged Files' . NameMark::CLOSE . ', and skipped on later runs';
    /** What a split's or a join's report adds while its output waits for a decision. */
    public const string WAITING = ', waiting in ' . NameMark::OPEN . 'Staged Files' . NameMark::CLOSE;
    public const string INSTALLED = 'Installed the staged output';
    public const string REPLACED = 'Replaced by the output of a later run';

    /** The staging run's row after Accept installed its output. */
    public static function accepted(?FileReport $staged): FileReport
    {
        if ($staged === null || $staged->summary === '') {
            return FileReport::summary(self::ACCEPTED);
        }

        return self::decided($staged)->withDetail(FileReportDetail::text(self::ACCEPTED));
    }

    /**
     * The staging run's row after Reject deleted its output, or after a later run of the task
     * replaced it with `$replaced`, which no person rejected.
     */
    public static function rejected(?FileReport $staged, bool $replaced = false): FileReport
    {
        $report = FileReport::summary($replaced ? self::REPLACED : self::REJECTED);

        return $staged === null || $staged->summary === ''
            ? $report
            : $report->withDetail(FileReportDetail::text('Staged change: ' . self::decided($staged)->summary));
    }

    /**
     * The report a task monitor row shows. A row a person rejected, `$effect` `rejected`, says the
     * task skips the file on later runs while `$skipStands`, which the monitor reads from the skip,
     * as it reads whether to offer Allow Again. A row whose output no longer waits, any effect but
     * `staged`, leaves out {@see WAITING}. A version before this one wrote both into the stored
     * report, so the stored words are read as either and shown as the row stands now.
     */
    public static function shown(FileReport $report, ?string $effect, bool $skipStands): FileReport
    {
        if ($effect === JobFileEffect::Staged->value) {
            return $report;
        }
        $report = self::decided($report);
        $details = array_map(
            static fn(FileReportDetail $detail): FileReportDetail => $detail->kind === FileReportDetail::TEXT && str_ends_with($detail->text, self::WAITING)
                ? FileReportDetail::text(substr($detail->text, 0, -strlen(self::WAITING)))
                : $detail,
            $report->details,
        );
        $report = $report->withDetails($details);
        if ($effect !== JobFileEffect::Rejected->value || !in_array($report->summary, [self::REJECTED, self::REJECTED_AND_SKIPPED], true)) {
            return $report;
        }

        return $report->withSummary($skipStands ? self::REJECTED_AND_SKIPPED : self::REJECTED);
    }

    /** The task's report with {@see WAITING} left out, for a row that no longer waits. */
    private static function decided(FileReport $staged): FileReport
    {
        return str_ends_with($staged->summary, self::WAITING)
            ? $staged->withSummary(substr($staged->summary, 0, -strlen(self::WAITING)))
            : $staged;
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
        $report = $report->withDetail(FileReportDetail::text(self::decided($staged)->summary));
        foreach ($staged->details as $detail) {
            $report = $report->withDetail($detail);
        }

        return $report;
    }
}

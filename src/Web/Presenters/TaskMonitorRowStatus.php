<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\NameMark;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Execution\History\ReportUnitState;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Web\Config\Icon;

/**
 * The status of one row of the task monitor, which is the one place that chooses the row's icon,
 * the color of that icon and of the result line under the file name, and the class the row's CSS
 * reads.
 *
 * Every status a row can take is a case here, so a new status cannot reach the monitor without an
 * icon chosen for it. The docblock of each case says what its row means, and
 * docs/TASK_OUTCOMES.md lists the icons with the reason each one fits its row.
 *
 * A result line takes one of four looks: a good result, such as a change made or a check that
 * found nothing wrong, is in the accent color; a warning or a failure keeps its own color; a
 * neutral result, such as a file that needed nothing, is in the strong text color; and a row that
 * is not a result yet, or no longer counts, is in the muted color.
 */
enum TaskMonitorRowStatus: string
{
    /** The file waits for its turn in the run. */
    case Queued = 'queued';

    /** The run is working on the file now. */
    case Processing = 'processing';

    /** The task made its change to the file. */
    case Changed = 'changed';

    /** A dry run says the task would change the file, and nothing was changed. */
    case WouldChange = 'would-change';

    /** A Find task found what it looks for in the file. */
    case Found = 'found';

    /** A Check task looked at the file and found nothing wrong. */
    case Passed = 'passed';

    /** A Check task found a problem in the file. */
    case Flagged = 'flagged';

    /** The run made its output, which waits in Staged Files for Accept or Reject. */
    case Staged = 'staged';

    /** The run left the file because the output of an earlier run still waits in Staged Files. */
    case WaitingInStaged = 'waiting-in-staged';

    /** The task looked at the file, which needed nothing. */
    case Unchanged = 'unchanged';

    /** The run left the file out, for a reason such as an earlier run having done it already. */
    case Skipped = 'skipped';

    /** The run put the file off, because another program was using it, and a retry can take it. */
    case Deferred = 'deferred';

    /** The task could not do its work on the file, for a reason the file or the setup holds. */
    case Blocked = 'blocked';

    /** The run's output for the file was rejected in Staged Files, so the original stays. */
    case Rejected = 'rejected';

    /** The original file this run replaced was put back. */
    case Restored = 'restored';

    /** The task failed on the file. */
    case Failed = 'failed';

    /**
     * The status of a row, from what the run recorded about its file.
     *
     * @param string $status The row's resolution: queued, processing, failed, skipped, and so on.
     * @param string $effect The `job_files.effect` the run recorded, '' for none.
     * @param bool $changed Whether the run changed the file or a Find task matched it.
     * @param string $category The task's category, such as check or find.
     * @param bool $blocked Whether the row's reason is one the task declares as blocking its work.
     * @param bool $restored Whether the original file this run replaced was put back afterward.
     */
    public static function of(
        string $status,
        string $effect,
        bool $changed,
        TaskResultProfile $profile,
        string $category,
        ?FileReport $report,
        bool $blocked,
        bool $restored,
    ): self {
        $isCheck = strtolower($category) === 'check';
        $resolved = match (true) {
            $status === 'queued'                                           => self::Queued,
            in_array($status, ['processing', 'running', 'starting'], true) => self::Processing,
            in_array($status, ['failed', 'errored'], true)                 => self::Failed,
            $effect === 'deferred'                                         => self::Deferred,
            // A run stored the reason plain before it marked its name, so the words alone are compared.
            $status === 'skipped' && NameMark::plain($report->summary ?? '') === NameMark::plain(FileReport::REASON_STAGED) => self::WaitingInStaged,
            $status === 'skipped' && $report?->code === FileReport::CODE_STAGED_BY_OTHER_TASK => self::WaitingInStaged,
            $status === 'skipped' && $report?->code === FileReport::CODE_REJECTED    => self::Rejected,
            $status === 'skipped'                                          => self::Skipped,
            $effect === 'staged'                                           => self::Staged,
            $effect === 'rejected'                                         => self::Rejected,
            $effect === 'would_change'                                     => $isCheck ? self::Flagged : self::WouldChange,
            $changed && $isCheck                                           => self::Flagged,
            $changed && $profile === TaskResultProfile::Finder             => self::Found,
            $changed                                                       => self::Changed,
            $isCheck                                                       => self::Passed,
            default                                                        => self::Unchanged,
        };
        if ($blocked && in_array($resolved, [self::Skipped, self::Unchanged, self::Passed], true)) {
            return self::Blocked;
        }
        if ($restored && in_array($resolved, [self::Changed, self::Staged], true)) {
            return self::Restored;
        }

        return $resolved;
    }

    /**
     * The status of a season's or title's row, from the state its worst file gave it, in the look a
     * file in that state has.
     */
    public static function ofUnit(ReportUnitState $state, TaskResultProfile $profile, string $category, bool $dryRun): self
    {
        $isCheck = strtolower($category) === 'check';

        return match ($state) {
            ReportUnitState::Queued     => self::Queued,
            ReportUnitState::Processing => self::Processing,
            ReportUnitState::Failed     => self::Failed,
            ReportUnitState::Blocked    => self::Blocked,
            ReportUnitState::Deferred   => self::Deferred,
            ReportUnitState::Staged     => self::Staged,
            ReportUnitState::Skipped    => self::Skipped,
            ReportUnitState::Unchanged  => $isCheck ? self::Passed : self::Unchanged,
            ReportUnitState::Changed    => match (true) {
                $isCheck                                  => self::Flagged,
                $profile === TaskResultProfile::Finder    => self::Found,
                $dryRun                                   => self::WouldChange,
                default                                   => self::Changed,
            },
        };
    }

    /** The icon at the start of the row. */
    public function icon(): Icon
    {
        return match ($this) {
            self::Queued          => Icon::Time,
            self::Processing      => Icon::BusySpinner,
            self::Changed         => Icon::StatusSuccess,
            self::WouldChange     => Icon::RunDry,
            self::Found           => Icon::TaskCategoryFind,
            self::Passed          => Icon::StatusSuccess,
            self::Flagged         => Icon::StatusWarning,
            self::Staged          => Icon::StagedFiles,
            self::WaitingInStaged => Icon::StagedFiles,
            self::Unchanged       => Icon::StatusUnchanged,
            self::Skipped         => Icon::StatusSkipped,
            self::Deferred        => Icon::StatusDeferred,
            self::Blocked         => Icon::StatusBlocked,
            self::Rejected        => Icon::StagedReject,
            self::Restored        => Icon::Undo,
            self::Failed          => Icon::StatusFailed,
        };
    }

    /** The icon's classes, with the spin a row in progress turns with. */
    public function iconClasses(): string
    {
        return $this === self::Processing ? $this->icon()->classes() . ' fa-spin' : $this->icon()->classes();
    }

    /**
     * The row's class, which colors its icon. Each is written out, so the stylesheet's class
     * ownership check finds the rule's consumer here.
     */
    public function rowClass(): string
    {
        return match ($this) {
            self::Queued          => 'tmr-queued',
            self::Processing      => 'tmr-processing',
            self::Changed         => 'tmr-changed',
            self::WouldChange     => 'tmr-would-change',
            self::Found           => 'tmr-found',
            self::Passed          => 'tmr-passed',
            self::Flagged         => 'tmr-flagged',
            self::Staged          => 'tmr-staged',
            self::WaitingInStaged => 'tmr-waiting-in-staged',
            self::Unchanged       => 'tmr-unchanged',
            self::Skipped         => 'tmr-skipped',
            self::Deferred        => 'tmr-deferred',
            self::Blocked         => 'tmr-blocked',
            self::Rejected        => 'tmr-rejected',
            self::Restored        => 'tmr-restored',
            self::Failed          => 'tmr-failed',
        };
    }

    /** Whether the run is still to settle the row. */
    public function isPending(): bool
    {
        return $this === self::Queued || $this === self::Processing;
    }
}

<?php

declare(strict_types=1);

namespace App\Tasks\Execution\History;

/**
 * Where one season or title of a run stands, as `runtime.job_data_groups.state` stores it on a
 * unit row.
 *
 * The codes are stored, so a case never changes its number. The first seven match
 * {@see JobFileState}, and Blocked and Deferred are a unit's own, because a unit row's tab is its
 * state alone, while a file's Blocked and Deferred tabs read its reason and its detail row too. A
 * resolved unit takes the state of its worst file, in the order of {@see WORST_FIRST}, so a title
 * with one failed file reads Failed and a title that only skipped files reads Skipped.
 */
enum ReportUnitState: int
{
    case Queued = 0;
    case Processing = 1;
    case Changed = 2;
    case Unchanged = 3;
    case Skipped = 4;
    case Failed = 5;
    case Staged = 6;
    case Blocked = 7;
    case Deferred = 8;

    /**
     * The task monitor tabs from the worst to the mildest: Failed, Blocked, Deferred, Staged,
     * Changed or Would Change, Unchanged, Skipped.
     */
    public const array WORST_FIRST = [
        TaskMonitorTab::Failed,
        TaskMonitorTab::Blocked,
        TaskMonitorTab::Deferred,
        TaskMonitorTab::Staged,
        TaskMonitorTab::Changed,
        TaskMonitorTab::Unchanged,
        TaskMonitorTab::Skipped,
    ];

    /** The state of a unit whose files ended in these tabs, or Skipped for a unit with none counted. */
    public static function worstOf(OutcomeTally $counts): self
    {
        foreach (self::WORST_FIRST as $tab) {
            if ($counts->of($tab) > 0) {
                return self::ofTab($tab);
            }
        }

        return self::Skipped;
    }

    /** The resolved state a unit in this tab has. */
    public static function ofTab(TaskMonitorTab $tab): self
    {
        return match ($tab) {
            TaskMonitorTab::All, TaskMonitorTab::Changed => self::Changed,
            TaskMonitorTab::Unchanged, TaskMonitorTab::Related => self::Unchanged,
            TaskMonitorTab::Staged    => self::Staged,
            TaskMonitorTab::Skipped   => self::Skipped,
            TaskMonitorTab::Deferred  => self::Deferred,
            TaskMonitorTab::Blocked   => self::Blocked,
            TaskMonitorTab::Failed    => self::Failed,
        };
    }

    /** The monitor tab a unit in this state belongs to, or null for one still in the run. */
    public function tab(): ?TaskMonitorTab
    {
        return match ($this) {
            self::Queued, self::Processing => null,
            self::Changed   => TaskMonitorTab::Changed,
            self::Unchanged => TaskMonitorTab::Unchanged,
            self::Skipped   => TaskMonitorTab::Skipped,
            self::Failed    => TaskMonitorTab::Failed,
            self::Staged    => TaskMonitorTab::Staged,
            self::Blocked   => TaskMonitorTab::Blocked,
            self::Deferred  => TaskMonitorTab::Deferred,
        };
    }

    /** Whether the run has finished with the unit. */
    public function isResolved(): bool
    {
        return $this !== self::Queued && $this !== self::Processing;
    }
}

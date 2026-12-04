<?php

declare(strict_types=1);

namespace App\Tasks\Results;

use App\Tasks\Execution\History\JobFileState;
use App\Tasks\Execution\Models\TaskResultWording;

/**
 * What a finder run says about one file, read from its place in the run's file list and its
 * `job_files` row. The list's state outranks the match, so a skipped or failed file never
 * reads as a match or a miss. A file the run does not list reads NotChecked. A finished file
 * with no `job_files` row matched nothing, because a match always keeps one, so it reads
 * NotMatch. An evaluated row from before `matched` was recorded reads NotRecorded.
 */
enum TaskResultState: string
{
    case Match = 'match';
    case Related = 'related';
    case NotMatch = 'not_match';
    case Skipped = 'skipped';
    case Failed = 'failed';
    case NotChecked = 'not_checked';
    case NotRecorded = 'not_recorded';

    /**
     * @param bool $kept Whether the file has a `job_files` row.
     * @param bool $recorded Whether that row carries task data or a group link.
     */
    public static function fromListed(JobFileState $state, bool $kept, ?bool $matched, bool $recorded): self
    {
        return match ($state) {
            JobFileState::Failed  => self::Failed,
            JobFileState::Skipped => self::Skipped,
            JobFileState::Queued, JobFileState::Processing => self::NotChecked,
            default => match (true) {
                !$kept             => self::NotMatch,
                $matched === true  => self::Match,
                $matched === false => $recorded ? self::Related : self::NotMatch,
                default            => self::NotRecorded,
            },
        };
    }

    /**
     * The SQL twin of {@see fromListed()} over a list row under `$list` and its `job_files`
     * row under `$wide`, yielding the state's value. A query with no list row for the file
     * reads it as NotChecked itself.
     */
    public static function storedSql(string $list, string $wide): string
    {
        return "CASE
            WHEN {$list}.state = 5 THEN 'failed'
            WHEN {$list}.state = 4 THEN 'skipped'
            WHEN {$list}.state IN (0, 1) THEN 'not_checked'
            WHEN {$wide}.id IS NULL THEN 'not_match'
            WHEN {$wide}.matched = 1 THEN 'match'
            WHEN {$wide}.matched IS NULL THEN 'not_recorded'
            WHEN {$wide}.data_group_id IS NOT NULL OR {$wide}.data_json IS NOT NULL THEN 'related'
            ELSE 'not_match' END";
    }

    /** Where the state sorts in the Result column, ascending: matches first, files outside the run last. */
    public function sortRank(): int
    {
        return match ($this) {
            self::Match       => 0,
            self::Related     => 1,
            self::NotMatch    => 2,
            self::Skipped     => 3,
            self::Failed      => 4,
            self::NotRecorded => 5,
            self::NotChecked  => 6,
        };
    }

    /** The cell label, in the task's words where the task names the state. */
    public function label(TaskResultWording $wording): string
    {
        return match ($this) {
            self::Match       => $wording->match,
            self::Related     => $wording->related,
            self::NotMatch    => $wording->notMatch,
            self::Skipped     => 'Skipped',
            self::Failed      => 'Failed',
            self::NotChecked  => 'Not checked',
            self::NotRecorded => 'Not recorded',
        };
    }
}

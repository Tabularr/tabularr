<?php

declare(strict_types=1);

namespace App\Tasks\Execution\History;

use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultWording;

/**
 * The task monitor's outcome tabs, each one resolved {@see JobFileState} of the run's file list.
 *
 * Blocked takes the skipped and unchanged files whose reason says the task could not do its work
 * ({@see \App\Tasks\Batch\Results\BlockedReasons}) out of those two tabs, Related takes a Finder's
 * files that it recorded as context, such as a season peer or a file changed since its checksum,
 * out of its not-match tab, and Deferred takes
 * the skipped files the run put off, which Retry Deferred runs again, out of Skipped and Blocked,
 * so the tabs are disjoint and the list and the counts read the same rows. A file still queued or in flight
 * shows only under All.
 */
enum TaskMonitorTab: string
{
    case All = 'all';
    case Changed = 'changed';
    case Unchanged = 'unchanged';
    case Related = 'related';
    case Staged = 'staged';
    case Skipped = 'skipped';
    case Deferred = 'deferred';
    case Blocked = 'blocked';
    case Failed = 'failed';

    /**
     * Whether the listed file `l` is one the run put off, which its `job_files` row records as
     * the effect `deferred`. A file with no such row was never put off.
     */
    public const string DEFERRED = "EXISTS (SELECT 1 FROM \"runtime\".\"job_files\" d WHERE d.id = l.job_file_id AND d.effect = 'deferred')";

    /**
     * Whether the listed file `l` is one a Finder recorded as context rather than found, which
     * its `job_files` row records as not matched with task data or a group link, as
     * {@see \App\Tasks\Results\TaskResultState::storedSql()} reads it for the results grid.
     */
    public const string RELATED = 'EXISTS (SELECT 1 FROM "runtime"."job_files" r WHERE r.id = l.job_file_id AND r.matched = 0 AND (r.data_group_id IS NOT NULL OR r.data_json IS NOT NULL))';

    /** The tab a query string names, or All for anything else. */
    public static function fromQuery(string $value): self
    {
        return self::tryFrom(strtolower(trim($value))) ?? self::All;
    }

    /**
     * The WHERE term for this tab over `job_listed_files` aliased `l`, or null for All. The text
     * is a literal with no value in it, so it is safe to concatenate. It names the states and,
     * for a skipped file, whether the run put it off, and {@see splitsBlocked()} says whether the
     * reason divides them further. `$relatedApart` is true for a Finder's run, whose files it
     * recorded as context leave its not-match tab for Related, and false for every other run,
     * whose task data says nothing of a match.
     */
    public function predicate(bool $relatedApart = false): ?string
    {
        return match ($this) {
            self::All       => null,
            self::Changed   => 'l.state = 2',
            self::Unchanged => $relatedApart ? 'l.state = 3 AND NOT ' . self::RELATED : 'l.state = 3',
            self::Related   => 'l.state = 3 AND ' . self::RELATED,
            self::Staged    => 'l.state = 6',
            self::Skipped   => 'l.state = 4 AND NOT ' . self::DEFERRED,
            self::Deferred  => 'l.state = 4 AND ' . self::DEFERRED,
            self::Blocked   => 'l.state IN (3, 4) AND NOT ' . self::DEFERRED,
            self::Failed    => 'l.state = 5',
        };
    }

    /** Whether the tab takes the blocked files of its states or leaves them out, or null where no file is blocked. */
    public function splitsBlocked(): ?bool
    {
        return match ($this) {
            self::Blocked                  => true,
            self::Unchanged, self::Related, self::Skipped => false,
            default                        => null,
        };
    }

    /**
     * The tab's name in the task's own wording, or null when the tab does not apply. An
     * Inspection task changes nothing, so it has no Changed tab and its Unchanged tab is
     * named for what it did. A Finder task's tabs are its match, related, and not-match words,
     * and only a Finder records a file as related.
     */
    public function label(TaskResultProfile $profile, TaskResultWording $wording, bool $dryRun): ?string
    {
        return match ($this) {
            self::All       => 'All',
            self::Changed   => match (true) {
                $profile === TaskResultProfile::Inspection, $profile === TaskResultProfile::System => null,
                $profile === TaskResultProfile::Finder => $wording->match,
                $dryRun   => 'Would Change',
                default   => ucfirst($wording->changed),
            },
            self::Unchanged => match ($profile) {
                TaskResultProfile::Finder     => $wording->notMatch,
                TaskResultProfile::Inspection => ucfirst($wording->processed),
                default                       => 'Unchanged',
            },
            self::Related   => $profile === TaskResultProfile::Finder ? $wording->related : null,
            self::Staged    => 'Staged',
            self::Skipped   => 'Skipped',
            self::Deferred  => 'Deferred',
            self::Blocked   => 'Blocked',
            self::Failed    => 'Failed',
        };
    }
}

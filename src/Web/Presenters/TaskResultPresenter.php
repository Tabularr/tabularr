<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\CountFormatter;
use App\Tasks\Execution\History\BlockedFileCounts;
use App\Tasks\Execution\History\TaskMonitorTab;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultWording;
use App\Tasks\Jobs\TaskJob;

/**
 * Single authority for profile-aware task-result wording on the dashboard, monitor,
 * activity and history surfaces. It turns a job's typed result counters, meaning
 * evaluated, failed, skipped, changed, matched and would-change, plus its declared
 * {@see TaskResultProfile}, into one plain sentence.
 *
 * Call this rather than rendering an unlabeled terminal `X/Y` ratio anywhere.
 *
 * The counters are engine vocabulary and the sentence is not. Three rules govern every
 * string below:
 *
 * 1. Reader vocabulary rather than engine vocabulary. The internal names describe the
 *    engine's bookkeeping, and the reader wants to know what happened to their files. The
 *    default words are "processed", meaning examined, and "modified", meaning the intended
 *    change landed. A task may declare friendlier participles through
 *    {@see TaskResultWording}, so a copy says "copied" rather than "modified", and a
 *    finder names its matches, as "12 untracked of 3,600 checked".
 * 2. Compress to the shortest sentence that is still complete. A run that modified
 *    everything it touched says "3 files modified" rather than
 *    "3 processed; 3 modified; 0 unchanged". A run that modified nothing says "3 files
 *    processed", because "processed" already means looked at and left alone. Only a
 *    partial result needs both numbers, as "3 of 10 files modified".
 *    A file counts once. A clause that only says files were looked at leaves out the ones
 *    another clause names, so three files that were all staged read "3 staged".
 * 3. Never claim success or failure the counters do not support. There is no
 *    "successfully" anywhere, because it invites the reader to ask which of the other rows
 *    were unsuccessful. A failure is stated as a count or not at all.
 *
 * A System-profile task reports its {@see SystemTaskCount} in the same words, as "1 of 12
 * titles changed", or lifecycle only, as "Completed", when it counted nothing. It carries no
 * duration, because every surface showing this sentence shows the run's duration next to it.
 *
 * On vocabulary: total is evaluated plus skipped plus failed, and "processed" here means
 * attempted, which is evaluated plus failed. A skipped file was not examined and is
 * surfaced separately.
 */
final class TaskResultPresenter
{
    /**
     * What joins two independent clauses of one summary, and the token
     * {@see summaryParts()} splits a finished sentence back apart on. Every clause boundary
     * in this class goes through it, including the ones written as a suffix, such as
     * `; none untracked` and `; no changes needed`, which are clauses and are meant to land
     * on their own line.
     */
    private const string SEPARATOR = '; ';

    /**
     * One-line, profile-aware result summary for a job row. Active jobs render
     * progress ("42,000 of 366,000 processed"); finished jobs render the terminal
     * sentence for their profile.
     */
    public function summaryForJob(TaskJob $job, TaskResultProfile $profile, ?TaskResultWording $wording = null, int $staged = 0, ?BlockedFileCounts $blocked = null): string
    {
        [$job, $wording, $staged, $blocked] = self::inReportedUnits($job, $profile, $wording, $staged, $blocked);

        return $this->summary(
            $profile,
            $job->status,
            $job->resultTotal,
            $job->resultEvaluated,
            $job->resultFailed,
            $job->resultSkipped,
            $job->resultChanged,
            $job->resultMatched,
            $job->resultWouldChange,
            $wording,
            $job->resultDeferred,
            $staged,
            $blocked,
        );
    }

    /**
     * The same sentence, as its independent clauses.
     *
     * The clauses are independent. "3 of 10 files modified; 2 failed; 1 skipped" is
     * three separate facts that {@see summary()} joins with a semicolon, and it is not a
     * sentence that reads well wrapped. The dashboard's results column is narrow, so a long
     * one ellipsizes as "1 file processed; no changes ne…" and the reader loses the half
     * that says what happened. Handing the caller the clauses lets a narrow column stack
     * them one per line, and a wide column, or a `title` tooltip, rejoin them.
     *
     * Each clause comes back in sentence case, capitalized where it starts with a word and
     * untouched where it starts with a figure, because on their own lines they are no
     * longer mid-sentence fragments.
     *
     * @return list<string> Never empty: the lifecycle-only answers ("Completed",
     *                      "Canceled") are a single clause.
     */
    public function summaryPartsForJob(TaskJob $job, TaskResultProfile $profile, ?TaskResultWording $wording = null, int $staged = 0, ?BlockedFileCounts $blocked = null): array
    {
        [$job, $wording, $staged, $blocked] = self::inReportedUnits($job, $profile, $wording, $staged, $blocked);

        return $this->summaryParts(
            $profile,
            $job->status,
            $job->resultTotal,
            $job->resultEvaluated,
            $job->resultFailed,
            $job->resultSkipped,
            $job->resultChanged,
            $job->resultMatched,
            $job->resultWouldChange,
            $wording,
            $job->resultDeferred,
            $staged,
            $blocked,
        );
    }

    /**
     * The run's outcome as badges, one per count: what it found or changed, then what failed
     * and what it set aside. A finder's badge leaves out how many files it checked, which its
     * hint carries as the whole sentence.
     *
     * @return list<array{text: string, tone: BadgeTone, hint: string}>
     */
    public function outcomesForJob(TaskJob $job, TaskResultProfile $profile, TaskResultWording $wording, int $staged = 0, ?BlockedFileCounts $blocked = null): array
    {
        $clauses = $this->summaryPartsForJob($job, $profile, $wording, $staged, $blocked);
        [$job, $unitWording, $staged, $blocked] = self::inReportedUnits($job, $profile, $wording, $staged, $blocked);
        $wording = $unitWording ?? $wording;
        $hint = implode(self::SEPARATOR, $clauses);
        $status = strtolower(trim($job->status));
        $processed = max(0, $job->resultEvaluated) + max(0, $job->resultFailed);
        if ($processed <= 0 || $status === 'canceled' || $profile === TaskResultProfile::System || JobLifecycle::isUnfinishedStatus($status)) {
            $tone = $status === 'failed' ? BadgeTone::Danger : BadgeTone::Muted;

            return array_map(static fn(string $clause): array => ['text' => $clause, 'tone' => $tone, 'hint' => ''], $clauses);
        }

        if ($profile === TaskResultProfile::Finder) {
            $matched = min(max(0, $job->resultMatched), $processed);
            $finding = match (true) {
                $matched > 0 => $this->found($matched, $wording),
                $wording->match === TaskResultWording::DEFAULT_MATCH => 'Nothing found',
                default => $wording->noneClause(),
            };
            // The sentence is one clause when the run matched, and "checked" and "none" otherwise.
            // A run whose every file is in another clause has no sentence.
            $hasSentence = $matched > 0 || \in_array($wording->noneClause(), $clauses, true);
            $clauses = $hasSentence ? [$finding, ...array_slice($clauses, $matched > 0 ? 1 : 2)] : $clauses;
        }
        $accomplished = max($job->resultMatched, $job->resultChanged, $job->resultWouldChange) > 0;
        $failed = $job->resultFailed > 0 ? $this->n($job->resultFailed) . ' failed' : '';

        $blockedText = ($blocked?->total() ?? 0) > 0 ? $this->n($blocked->total()) . ' blocked' : '';

        $outcomes = [];
        foreach ($clauses as $index => $clause) {
            $outcomes[] = [
                'text' => $clause,
                'tone' => match (true) {
                    $clause === $failed => BadgeTone::Danger,
                    $clause === $blockedText => BadgeTone::Warning,
                    $index === 0 && $accomplished => BadgeTone::Accent,
                    default => BadgeTone::Muted,
                },
                'hint' => $index === 0 && $hint !== $clause ? $hint : '',
            ];
        }

        return $outcomes;
    }

    /**
     * A season or title run counted in its units, with its words, staged count and blocked count in
     * them, so its summary says "12 title folders renamed" where its file counts would count every
     * file of the titles. A file run is given back as it is.
     *
     * @return array{TaskJob, TaskResultWording|null, int, BlockedFileCounts|null}
     */
    private static function inReportedUnits(TaskJob $job, TaskResultProfile $profile, ?TaskResultWording $wording, int $staged, ?BlockedFileCounts $blocked): array
    {
        if (!$job->reportUnit->groupsFiles()) {
            return [$job, $wording, $staged, $blocked];
        }
        $units = $job->unitCounts;

        return [
            $job->inReportedUnits(),
            ($wording ?? TaskResultWording::forProfile($profile))->forUnit($job->reportUnit),
            $units->of(TaskMonitorTab::Staged),
            new BlockedFileCounts(0, $units->of(TaskMonitorTab::Blocked)),
        ];
    }

    /**
     * Clause list from raw counters. {@see summaryPartsForJob()} for why this shape
     * exists.
     *
     * @return list<string>
     */
    public function summaryParts(
        TaskResultProfile  $profile,
        string             $status,
        int                $total,
        int                $evaluated,
        int                $failed,
        int                $skipped,
        int                $changed,
        int                $matched,
        int                $wouldChange,
        ?TaskResultWording $wording = null,
        int                $deferred = 0,
        int                $staged = 0,
        ?BlockedFileCounts $blocked = null,
    ): array {
        $sentence = $this->summary(
            $profile,
            $status,
            $total,
            $evaluated,
            $failed,
            $skipped,
            $changed,
            $matched,
            $wouldChange,
            $wording,
            $deferred,
            $staged,
            $blocked,
        );

        return array_values(array_map(
            // ucfirst rather than a title-caser, so only the first character moves.
            // "no changes needed" becomes "No changes needed" while "3 of 10 files
            // modified" and a task's own verb stay as declared.
            static fn(string $part): string => ucfirst(trim($part)),
            explode(self::SEPARATOR, $sentence),
        ));
    }

    /**
     * The profile-aware summary from raw counters, which is the testable core.
     *
     * @param string $status Raw jobs.status ('completed', 'completed_with_errors',
     *                       'failed', 'running', 'queued', 'starting',
     *                       'cancel_requested', 'canceled').
     * @param int $deferred The part of `$skipped` a file-use check put off, which reads as
     *                      its own count because a retry can still reach those files.
     * @param int $staged The run's outputs that still wait in Staged Files.
     * @param BlockedFileCounts|null $blocked The files the task could not do its work on.
     */
    public function summary(
        TaskResultProfile  $profile,
        string             $status,
        int                $total,
        int                $evaluated,
        int                $failed,
        int                $skipped,
        int                $changed,
        int                $matched,
        int                $wouldChange,
        ?TaskResultWording $wording = null,
        int                $deferred = 0,
        int                $staged = 0,
        ?BlockedFileCounts $blocked = null,
    ): string {
        $wording ??= TaskResultWording::forProfile($profile);
        $processed = max(0, $evaluated) + max(0, $failed);
        $status = strtolower(trim($status));
        // A job that is still queued or executing shows progress, not a terminal tally.
        $active = JobLifecycle::isUnfinishedStatus($status);
        if ($status === 'queued') {
            return JobLifecycle::Queued->label();
        }
        if ($status === 'starting') {
            return JobLifecycle::Starting->label();
        }

        // A terminated-but-not-completed run reads from its lifecycle, never a
        // fabricated tally: a canceled job is "Canceled", not "No matching files",
        // and a run-level failure with nothing counted is "Failed".
        if (!$active) {
            if ($status === 'canceled') {
                return JobLifecycle::Canceled->label();
            }
            if ($status === 'failed' && $processed <= 0) {
                return JobLifecycle::Failed->label();
            }
        }

        // A system task reports its count as a user task does, "3 of 12 checked" while it runs
        // toward a whole it knows and "1 of 12 titles changed" once it has finished, through
        // SystemTaskCount. A run that counted nothing, and a run that finished before system
        // tasks counted, whose words name no noun, report lifecycle only. None reports a 0/0
        // item tally, or a duration, because the surrounding UI shows how long the run took.
        if ($profile === TaskResultProfile::System) {
            if ($active) {
                return $total > 0 ? $this->n($processed) . ' of ' . $this->n($total) . ' ' . $wording->processed : 'Running…';
            }
            if (self::countsSystemRun($wording) && $status !== 'failed') {
                // A System run keeps the new items of its count in the matched column, as a
                // library scan's added files.
                return implode(self::SEPARATOR, SystemTaskCount::clauses($changed, $total, $failed, $wording, $matched));
            }
            if ($status === 'completed_with_errors') {
                return JobLifecycle::CompletedWithErrors->label();
            }
            if ($status === 'failed') {
                return JobLifecycle::Failed->label();
            }
            return JobLifecycle::Completed->label();
        }

        // Active item-accounting tasks show attempted-of-total progress.
        if ($active) {
            if ($total > 0) {
                return $this->n($processed) . ' of ' . $this->n($total) . ' ' . $wording->processed;
            }
            return $this->files($processed, $wording->processed, $wording);
        }

        $blocked ??= new BlockedFileCounts();
        $aside = $this->asideClauses($failed, $skipped, $deferred, $staged, $blocked, $wording);
        // A line of these clauses alone names what it counts in its first, as "1,100 title folders
        // blocked", for a task that counts in its own noun, so the line reads as a sentence.
        $namedAside = $this->asideClauses($failed, $skipped, $deferred, $staged, $blocked, $wording, ($wording->noun !== '' && $wording->profile !== TaskResultProfile::Finder) || $wording->unit->groupsFiles());

        // Terminal: nothing was examined at all.
        if ($processed <= 0) {
            // "No matching files" is true only when nothing was set aside. A run whose
            // every candidate was skipped had matching files and never got to them, and
            // reporting that as "no matching files" makes an import-webhook run that
            // skipped its own target file read as an empty afternoon.
            return $aside === [] ? 'No matching files' : implode(self::SEPARATOR, ['Nothing checked', ...$namedAside]);
        }

        $leftAlone = max(0, $evaluated - $staged - $blocked->unchanged);
        $sentence = match ($profile) {
            TaskResultProfile::Finder     => $this->finderSummary($processed, $leftAlone, $matched, $wording),
            TaskResultProfile::Inspection => $this->files($leftAlone, $wording->processed, $wording),
            TaskResultProfile::Metadata   => $this->metadataSummary($processed, $leftAlone, $changed, $wouldChange, $wording),
            TaskResultProfile::Mutation   => $this->mutationSummary($processed, $leftAlone, $changed, $wouldChange, $wording),
        };
        $accomplished = match ($profile) {
            TaskResultProfile::Finder     => $matched > 0,
            TaskResultProfile::Inspection => false,
            TaskResultProfile::Metadata, TaskResultProfile::Mutation => max($changed, $wouldChange) > 0,
        };
        // With no file left over, the other clauses say all that happened.
        if ($leftAlone === 0 && !$accomplished) {
            return implode(self::SEPARATOR, $namedAside);
        }

        return implode(self::SEPARATOR, [$sentence, ...$aside]);
    }

    /**
     * The closing message of a finished system task's run without the count its results bar
     * shows, which is what the Task Dashboard writes under the task's name, as "Plex did not
     * answer." from "Plex did not answer. 1 of 12 titles changed.", or '' where the message said
     * nothing more. A run that counted nothing keeps its message whole.
     */
    public function lineWithoutCount(TaskJob $job, TaskResultProfile $profile, TaskResultWording $wording, string $message): string
    {
        if ($profile !== TaskResultProfile::System || !self::countsSystemRun($wording) || JobLifecycle::isUnfinishedStatus($job->status)) {
            return $message;
        }
        $count = SystemTaskCount::sentenceOf(SystemTaskCount::clauses($job->resultChanged, $job->resultTotal, $job->resultFailed, $wording, $job->resultMatched));
        if (!str_ends_with($message, $count)) {
            return $message;
        }

        return trim(substr($message, 0, -strlen($count)));
    }

    /** Whether a system task's run stored a count, whose words name what it counted. */
    private static function countsSystemRun(TaskResultWording $wording): bool
    {
        return $wording->row !== '';
    }

    /**
     * The counts beside the headline, with the deferred and the blocked files apart from the
     * rest of the skipped ones. With `$nameFirst`, the first count names what it counts, as "1,100
     * title folders blocked".
     *
     * @return list<string>
     */
    private function asideClauses(int $failed, int $skipped, int $deferred, int $staged, BlockedFileCounts $blocked, ?TaskResultWording $wording = null, bool $nameFirst = false): array
    {
        $skipped = max(0, $skipped);
        $deferred = min(max(0, $deferred), $skipped);
        $counts = [
            'failed'   => $failed,
            'blocked'  => $blocked->total(),
            'skipped'  => $skipped - $deferred - $blocked->skipped,
            'deferred' => $deferred,
            'staged'   => $staged,
        ];
        $clauses = [];
        foreach ($counts as $word => $count) {
            if ($count > 0) {
                // A task may say what happened to its blocked rows in its own words, as "not rescanned".
                $counted = $nameFirst && $clauses === [] && $wording !== null ? $wording->items($count) : $this->n($count);
                $clauses[] = $counted . ' ' . ($word === 'blocked' && $wording !== null ? $wording->blockedWords() : $word);
            }
        }
        return $clauses;
    }

    /**
     * A finder counts in its own words, as "12 untracked of 3,600 checked", and a run that
     * found nothing says so, as "3,600 checked; none untracked".
     */
    private function finderSummary(int $processed, int $leftAlone, int $matched, TaskResultWording $wording): string
    {
        // A season or title run names what it counted, as "3 mixed of 40 seasons checked".
        $whole = $wording->unit->groupsFiles() ? $wording->items($processed) : $this->n($processed);
        if ($matched <= 0) {
            return ($wording->unit->groupsFiles() ? $wording->items($leftAlone) : $this->n($leftAlone)) . ' ' . $wording->processed . self::SEPARATOR . $wording->noneWords();
        }

        return $this->found(min($matched, $processed), $wording) . ' of ' . $whole . ' ' . $wording->processed;
    }

    /**
     * What a finder found, in the singular or plural it declares when its match word is a noun,
     * as "1 skip" or "3 long tracks", else beside its match word, as "12 untracked".
     */
    private function found(int $matched, TaskResultWording $wording): string
    {
        $counted = $wording->counted($this->n($matched), $matched);

        return $counted !== '' ? $counted : $this->n($matched) . ' ' . $wording->changed;
    }

    /**
     * A metadata task's change is invisible, because nothing about the file on disk
     * differs, so this profile says both halves out loud: what was done, in the task's own
     * verb, or that the run looked and found nothing to do.
     *
     * The `; no changes needed` suffix is the departure from Mutation, where bare
     * "processed" implies examined and left alone. Here the reader cannot see the
     * difference between a run that tagged nothing because everything was tagged and one
     * that never reached Sonarr, so the sentence states it, for the reason a finder says
     * `; none untracked`.
     */
    private function metadataSummary(int $processed, int $leftAlone, int $changed, int $wouldChange, TaskResultWording $wording): string
    {
        // Dry run: nothing was written, so report the projection.
        if ($changed <= 0 && $wouldChange > 0) {
            return $this->partOfWhole($wouldChange, $processed, 'would be ' . $wording->changed, $wording);
        }

        if ($changed <= 0) {
            return $this->files($leftAlone, $wording->processed, $wording) . self::SEPARATOR . 'no changes needed';
        }

        return $this->partOfWhole($changed, $processed, $wording->changed, $wording);
    }

    private function mutationSummary(int $processed, int $leftAlone, int $changed, int $wouldChange, TaskResultWording $wording): string
    {
        // Dry run: nothing was actually written, so report the projection.
        if ($changed <= 0 && $wouldChange > 0) {
            return $this->partOfWhole($wouldChange, $processed, 'would be ' . $wording->changed, $wording);
        }

        // Nothing changed, and "processed" already carries examined and left alone, so a
        // trailing "no changes" would add noise.
        if ($changed <= 0) {
            return $this->files($leftAlone, $wording->processed, $wording);
        }

        return $this->partOfWhole($changed, $processed, $wording->changed, $wording);
    }

    /**
     * "3 of 10 files modified", collapsing to "10 files modified" when the part is the
     * whole, through {@see TaskResultWording::partOfWhole()}, which words a system task's count
     * the same way.
     */
    private function partOfWhole(int $part, int $whole, string $verb, ?TaskResultWording $wording = null): string
    {
        return ($wording ?? TaskResultWording::forProfile(TaskResultProfile::Mutation))->partOfWhole($part, $whole, $verb);
    }

    /**
     * What a canceled run did before it stopped, as the line under its task's name says it, such
     * as "Canceled after going through 40 files, and 3 files were modified." or "Canceled before
     * any file was modified.", or '' for a system task, which counts no files. A task that changes
     * files counts its changes, or in a dry run the files it found that would change, in its own
     * noun and change verb. A finder or an inspection counts the files it checked, because what it
     * found is no change. The line counts the files the run went through, the skipped ones too,
     * where they are more than what it counts, because a run that skipped every file it went
     * through still went through them.
     */
    public function canceledSentence(TaskJob $job, TaskResultProfile $profile, TaskResultWording $wording): string
    {
        if ($profile === TaskResultProfile::System) {
            return '';
        }
        [$job, $unitWording] = self::inReportedUnits($job, $profile, $wording, 0, null);
        $wording = $unitWording ?? $wording;
        $goneThrough = max(0, $job->resultEvaluated) + max(0, $job->resultFailed) + max(0, $job->resultSkipped);
        if ($profile === TaskResultProfile::Finder || $profile === TaskResultProfile::Inspection) {
            $checked = max(0, $job->resultEvaluated) + max(0, $job->resultFailed);

            return self::canceledAfter(
                $goneThrough,
                $checked,
                $wording,
                'before any ' . $wording->unit->noun() . ' was ' . $wording->processed,
                $wording->items($checked) . ' ' . ($checked === 1 ? 'was' : 'were') . ' ' . $wording->processed,
            );
        }
        $dryRun = $job->isDryRun();
        $count = max(0, $dryRun ? $job->resultWouldChange : $job->resultChanged);
        $one = $wording->noun !== '' ? $wording->noun : $wording->unit->noun();
        $counted = $wording->counted($this->n($count), $count);
        if ($counted === '') {
            $counted = $wording->items($count);
        }
        if ($dryRun) {
            return self::canceledAfter(
                $goneThrough,
                $count,
                $wording,
                'before it found any ' . $one . ' that would be ' . $wording->changed,
                'it found ' . $counted . ' that would be ' . $wording->changed,
            );
        }

        return self::canceledAfter(
            $goneThrough,
            $count,
            $wording,
            'before any ' . $one . ' was ' . $wording->changed,
            $counted . ' ' . ($count === 1 ? 'was' : 'were') . ' ' . $wording->changed,
        );
    }

    /**
     * The canceled line from what the run did, `$did` such as "3 files were modified", or `$none`
     * when it did nothing, led by how many files it went through where those are more than what
     * it did: "Canceled after going through 40 files, and 3 files were modified."
     */
    private static function canceledAfter(int $goneThrough, int $count, TaskResultWording $wording, string $none, string $did): string
    {
        if ($goneThrough <= $count) {
            return 'Canceled ' . ($count === 0 ? $none : 'after ' . $did) . '.';
        }
        $after = 'Canceled after going through ' . $wording->items($goneThrough);

        return $count === 0 ? $after . ', ' . $none . '.' : $after . ', and ' . $did . '.';
    }

    /**
     * A count-aware noun plus the verb, as "1 file modified" or "9 files modified", or in a season
     * or title run's own noun, as "9 title folders renamed".
     */
    private function files(int $count, string $verb, ?TaskResultWording $wording = null): string
    {
        return ($wording ?? TaskResultWording::forProfile(TaskResultProfile::Mutation))->itemsDone($count, $verb);
    }

    /** A thousands-separated integer, so 366447 renders as "366,447". */
    private function n(int $value): string
    {
        return CountFormatter::format($value);
    }
}

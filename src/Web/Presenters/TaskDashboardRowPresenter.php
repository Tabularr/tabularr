<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\RunSentence;
use App\Scheduling\ScheduledTaskLauncher;
use App\Tasks\Execution\History\BlockedFileCounts;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultSnapshot;
use App\Tasks\Jobs\ReviewSource;
use App\Tasks\Jobs\TaskHistorySummary;
use App\Tasks\Jobs\TaskJob;
use App\Web\Config\Icon;
use App\Web\Models\TaskFailureReasons;
use App\Web\Models\TaskRunGroup;
use App\Web\Models\TaskRunLinks;

/** Presents dashboard runs without retaining per-render data. */
final class TaskDashboardRowPresenter
{
    /**
     * Reads the run's stored snapshot, then its task's current snapshot, then the defaults.
     * @param array<string, TaskResultSnapshot> $resultSnapshots
     */
    public function snapshotForJob(TaskJob $job, array $resultSnapshots): TaskResultSnapshot
    {
        return TaskResultSnapshot::ofJob($job, $resultSnapshots[$job->taskKey] ?? null);
    }

    /**
     * Treats an unknown task as writing files so library access fails closed.
     * @param array<string, bool> $writingTasks
     */
    public function jobWritesFiles(string $taskKey, array $writingTasks): bool
    {
        return (bool) ($writingTasks[$taskKey] ?? true);
    }

    /**
     * Refuses a retry when the library is read only and the task writes files.
     * @param array<string, bool> $writingTasks
     */
    public function retryRefused(string $taskKey, bool $readOnlyNow, array $writingTasks): bool
    {
        return $readOnlyNow && $this->jobWritesFiles($taskKey, $writingTasks);
    }

    /**
     * Summarizes the run using the profile and wording it ran with.
     * @param array<string, TaskResultSnapshot> $resultSnapshots
     */
    public function resultSummary(TaskJob $job, array $resultSnapshots, TaskResultPresenter $resultPresenter, int $staged = 0, ?BlockedFileCounts $blocked = null): string
    {
        $snapshot = $this->snapshotForJob($job, $resultSnapshots);
        return $resultPresenter->summaryForJob($job, $snapshot->profile, $snapshot->wording, $staged, $blocked);
    }

    /**
     * The word a running card's count under its results bar ends in, as "checked" in "2,550 of 3,181
     * checked" or "processed" in "20 of 40 processed", which the page writes again from each push
     * of the run, or null for a run whose results only the server writes. A finished run's results
     * say what it did, and a run that reports by season or title counts other things than the
     * files a push counts, so neither is written by the page.
     * @param array<string, TaskResultSnapshot> $resultSnapshots
     */
    public function liveTallyWord(TaskJob $job, array $resultSnapshots): ?string
    {
        $snapshot = $this->snapshotForJob($job, $resultSnapshots);
        if (!JobLifecycle::isUnfinishedStatus($job->status) || $job->reportUnit->groupsFiles() || $snapshot->wording->processed === '') {
            return null;
        }

        return $snapshot->wording->processed;
    }

    /**
     * Which count the first part of a running card's results bar shows, which the page reads to draw
     * the bar again from each push of the run as {@see breakdown()} draws it: "matched" for a task
     * that finds files, "changed" for one that changes them, its dry run's would-change files
     * included, and "none" for one whose bar shows no such part. Null for a run whose bar only the
     * server draws, as {@see liveTallyWord()} decides.
     * @param array<string, TaskResultSnapshot> $resultSnapshots
     */
    public function liveBar(TaskJob $job, array $resultSnapshots): ?string
    {
        if ($this->liveTallyWord($job, $resultSnapshots) === null) {
            return null;
        }

        return match ($this->profileForJob($job, $resultSnapshots)) {
            TaskResultProfile::Finder => 'matched',
            TaskResultProfile::Metadata, TaskResultProfile::Mutation => 'changed',
            TaskResultProfile::Inspection, TaskResultProfile::System => 'none',
        };
    }

    /**
     * Splits the result summary into clauses for the narrow results column.
     * @param array<string, TaskResultSnapshot> $resultSnapshots
     * @return list<string>
     */
    public function resultSummaryLines(TaskJob $job, array $resultSnapshots, TaskResultPresenter $resultPresenter, int $staged = 0, ?BlockedFileCounts $blocked = null): array
    {
        $snapshot = $this->snapshotForJob($job, $resultSnapshots);
        return $resultPresenter->summaryPartsForJob($job, $snapshot->profile, $snapshot->wording, $staged, $blocked);
    }

    /**
     * Returns the status class and label, including a pending cancellation.
     * @return array{string, string}
     */
    public function normalizeStatus(string $raw, ?string $cancelRequestedAt): array
    {
        if ($cancelRequestedAt !== null && $raw === 'running') {
            return ['cancel_requested', JobLifecycle::CancelRequested->label()];
        }
        return [$raw, JobLifecycle::tryFrom($raw)?->label() ?? ucfirst($raw)];
    }

    /**
     * Builds outcome segments, with neutral empty terminal runs and full successful system runs.
     * @return list<array{class: string, percent: float}>
     */
    public function breakdown(
        int $total,
        int $evaluated,
        int $changed,
        int $matched,
        int $wouldChange,
        int $fail,
        int $skip,
        string $jobStatus,
        TaskResultProfile $profile,
        BlockedFileCounts $blocked = new BlockedFileCounts(),
    ): array {
        $total = max(0, $total);
        $isTerminal = !JobLifecycle::isUnfinishedStatus($jobStatus);

        // System-profile tasks have no per-item accounting, so their success is not a
        // tally and a completed run shows a full accent bar rather than the neutral
        // "empty" track item-accounting tasks get or the all-neutral bar the general
        // path would build from their incidental discovery counts. This holds whether
        // or not the run discovered files: a completed system scan that walked 120k
        // files is still a success, not 120k neutral items. A run that completed with
        // errors has no count that says how much of its work it did, and a run whose
        // only connection did not answer did none, so its full bar takes the color of
        // its status rather than the color of success. Failed and canceled system runs
        // fall through to the per-item path below, which yields the neutral empty track
        // for them.
        if ($isTerminal && $profile === TaskResultProfile::System && $jobStatus === 'completed') {
            return [['class' => 'td-breakdown-ok', 'percent' => 100.0]];
        }
        if ($isTerminal && $profile === TaskResultProfile::System && $jobStatus === 'completed_with_errors') {
            return [['class' => 'td-breakdown-errors', 'percent' => 100.0]];
        }

        if ($total === 0) {
            return $isTerminal ? [['class' => 'td-breakdown-none', 'percent' => 100.0]] : [];
        }

        $positive = match ($profile) {
            TaskResultProfile::Finder => $matched,
            // Metadata counts like Mutation. `changed` is the same column and means the
            // same thing, that the intended change was accomplished, and only the wording
            // of the sentence beside the bar differs.
            TaskResultProfile::Metadata,
            TaskResultProfile::Mutation => $changed + $wouldChange,
            TaskResultProfile::Inspection,
            TaskResultProfile::System => 0,
        };
        $positive = min($total, max(0, $positive));
        $failed = min($total - $positive, max(0, $fail));
        $skipped = min($total - $positive - $failed, max(0, $skip));
        // The evaluated files leave the failed ones out, so the files checked and left as they
        // were are the evaluated files less the changed or matched ones, and the parts add up to
        // the files settled with no empty share where the failed files would be counted twice.
        $neutral = min(
            $total - $positive - $failed - $skipped,
            max(0, $evaluated - $positive),
        );
        $blockedSkipped = min($skipped, $blocked->skipped);
        $blockedUnchanged = min($neutral, $blocked->unchanged);
        $blockedTotal = $blockedSkipped + $blockedUnchanged;
        $pct = static fn(int $n): float => ($n / $total) * 100;

        return [
            ['class' => 'td-breakdown-ok', 'percent' => $pct($positive)],
            ['class' => 'td-breakdown-neutral', 'percent' => $pct($neutral - $blockedUnchanged)],
            ['class' => 'td-breakdown-fail', 'percent' => $pct($failed)],
            ...($blockedTotal > 0 ? [['class' => 'td-breakdown-blocked', 'percent' => $pct($blockedTotal)]] : []),
            ['class' => 'td-breakdown-skip', 'percent' => $pct($skipped - $blockedSkipped)],
        ];
    }

    /** Formats elapsed time between persisted timestamps, using the current time for an unfinished run. */
    public function duration(?string $started, ?string $finished): string
    {
        $secs = $this->seconds($started, $finished);
        if ($secs === null) {
            return '-';
        }

        return DurationFormatter::elapsed($secs);
    }

    /**
     * How many seconds a run took, or has run so far when it has not finished, or null for a run
     * with no readable start.
     *
     * The running card renders it so the browser counts on from it, which keeps the count right
     * when the browser's clock and the server's differ.
     */
    public function seconds(?string $started, ?string $finished): ?int
    {
        if ($started === null || $started === '') {
            return null;
        }
        $start = DbClock::parse($started);
        $end = ($finished !== null && $finished !== '') ? DbClock::parse($finished) : time();
        if ($start === null || $end === null) {
            return null;
        }
        return max(0, $end - $start);
    }

    /** Removes verbose lines and display prefixes from a log line. */
    public function cleanLog(?string $line): string
    {
        if ($line === null || $line === '') {
            return '';
        }
        if (preg_match('/^\s*\[(VERBOSE|DEBUG)\]/i', $line)) {
            return '';
        }
        // The prefix rule itself lives in TaskMessageText, shared with the error message
        // below, so both strip the same `[LibraryScanSystemTask] [LibraryScanner]` prefixes.
        return TaskMessageText::forDisplay($line);
    }

    /**
     * The line a finished system task or a run that waits shows above its folders, or '' when the row
     * shows none there.
     *
     * A system task such as a targeted scan says how it ended only in its closing line, which
     * can read "Completed, but the Bulk Delete Guard stopped this scan", so its row shows that
     * line first and its folders after it. A file task's closing line repeats the Results
     * column, a running task's line is its progress, and a line the status or the notice
     * already says would be said twice, so none of those is shown here. A run of any task that
     * went back to the queue to wait shows the line that says why and when it looks again. A
     * system task's count is left out, because the results bar shows it.
     *
     * @param array<string, TaskResultSnapshot> $resultSnapshots
     */
    public function closingLineBeforeFolders(TaskJob $job, string $statusLabel, bool $systemTask, string $notice, ?TaskResultPresenter $resultPresenter = null, array $resultSnapshots = []): string
    {
        // A run that went back to the queue to wait has started before, and its line says what
        // it waits for and when it looks again, which its row shows whatever the task.
        if ($job->status === JobLifecycle::Queued->value && $job->startedAt !== null) {
            return $this->cleanLog($job->latestLogLine);
        }
        if (!$systemTask || $job->targetPaths === [] || JobLifecycle::isUnfinishedStatus($job->status)) {
            return '';
        }
        $line = $this->withoutCount($job, $this->cleanLog($job->latestLogLine), $resultPresenter, $resultSnapshots);

        return self::repeats($line, $statusLabel, $notice) ? '' : $line;
    }

    /**
     * The line under the task's name on the row of a canceled run, which says what the run did
     * before it stopped, or '' for any other run and for a system task. "Canceled" alone does
     * not tell a person whether the run changed anything, and the run's last log line only
     * repeats it.
     *
     * @param array<string, TaskResultSnapshot> $resultSnapshots
     */
    public function canceledLine(TaskJob $job, array $resultSnapshots, TaskResultPresenter $resultPresenter): string
    {
        if ($job->status !== JobLifecycle::Canceled->value) {
            return '';
        }
        $snapshot = $this->snapshotForJob($job, $resultSnapshots);

        return $resultPresenter->canceledSentence($job, $snapshot->profile, $snapshot->wording);
    }

    /**
     * The gray line under the title of a row with no folders to list: a running run's last
     * line, which is its progress, or a finished run's closing line, or '' when that closing
     * line says only what the status or the notice above it already says. A run that completed
     * with errors keeps its closing line as the notice, so the gray line under it said the same
     * sentence a second time. A finished system task's count is left out, because the results
     * bar shows it.
     *
     * @param array<string, TaskResultSnapshot> $resultSnapshots
     */
    public function lastLine(TaskJob $job, string $statusLabel, string $notice, ?TaskResultPresenter $resultPresenter = null, array $resultSnapshots = []): string
    {
        $line = $this->cleanLog($job->latestLogLine);
        if (JobLifecycle::isUnfinishedStatus($job->status)) {
            return $line;
        }
        $line = $this->withoutCount($job, $line, $resultPresenter, $resultSnapshots);

        return self::repeats($line, $statusLabel, $notice) ? '' : $line;
    }

    /**
     * A finished system task's line without the count its results bar shows, so the line under
     * the task's name never repeats the bar.
     *
     * @param array<string, TaskResultSnapshot> $resultSnapshots
     */
    private function withoutCount(TaskJob $job, string $line, ?TaskResultPresenter $resultPresenter, array $resultSnapshots): string
    {
        if ($resultPresenter === null || $line === '') {
            return $line;
        }
        $snapshot = $this->snapshotForJob($job, $resultSnapshots);

        return $resultPresenter->lineWithoutCount($job, $snapshot->profile, $snapshot->wording, $line);
    }

    /** Whether a closing line is empty or says only what the status or the notice says. */
    private static function repeats(string $line, string $statusLabel, string $notice): bool
    {
        $bare = static fn(string $text): string => mb_strtolower(rtrim(trim($text), '.'));

        return $line === '' || $bare($line) === $bare($statusLabel) || ($notice !== '' && $bare($line) === $bare($notice));
    }

    /** Returns the catch-up badge when a missed schedule launched the run. */
    public function catchUpBadge(TaskJob $job): string
    {
        if ($job->origin !== ScheduledTaskLauncher::TRIGGER_CATCHUP) {
            return '';
        }

        return Badge::html('Catch-up', attributes: ['data-tooltip' => 'A scheduled run that was missed while Tabularr was not running.']);
    }

    /** Returns the dry run badge when the run was launched in dry run mode. */
    public function dryRunBadge(TaskJob $job): string
    {
        if (!$job->isDryRun()) {
            return '';
        }

        return Badge::html('Dry run', BadgeTone::Info, icon: Icon::RunDry, attributes: ['data-tooltip' => 'This run reported what it would do and changed no file.']);
    }

    /**
     * Reads the result profile from the run's resolved snapshot.
     * @param array<string, TaskResultSnapshot> $resultSnapshots
     */
    public function profileForJob(TaskJob $job, array $resultSnapshots): TaskResultProfile
    {
        return $this->snapshotForJob($job, $resultSnapshots)->profile;
    }

    /** Returns the reviewed badge with the review source, timestamp and retry link. */
    public function reviewedBadge(TaskJob $job, ?DateFormatter $dateFormatter, TaskRunLinks $runLinks): string
    {
        if (!$job->isReviewed()) {
            return '';
        }
        $source = $job->reviewSource ?? ReviewSource::Manual;
        $firstRetry = $runLinks->firstRetryOf($job->id);
        $title = $source->badgeTitle($job->reviewedAt, $dateFormatter, $firstRetry, $firstRetry !== null && $runLinks->ranAgain($firstRetry));

        return Badge::html('Reviewed', icon: Icon::Reviewed, attributes: ['data-tooltip' => $title]);
    }

    /** Returns a button that opens another run in the monitor. */
    public function runLink(int $jobId): string
    {
        return '<button class="btn btn--link" type="button" data-tooltip="Open run #' . (int) $jobId . '"'
        . ' data-action="task-monitor.open-task" data-job-id="' . (int) $jobId . '">#' . (int) $jobId . '</button>';
    }

    /**
     * Returns the cleaned error or notice, substituting a file failure reason when available. A
     * system task's notice leaves out the count its results bar shows.
     * @param array<string, TaskResultSnapshot> $resultSnapshots
     * @return array{error: string, notice: string}
     */
    public function rowMessages(TaskJob $job, TaskFailureReasons $failureReasons, ?TaskResultPresenter $resultPresenter = null, array $resultSnapshots = []): array
    {
        [$jobStatus] = $this->normalizeStatus($job->status, $job->cancelRequestedAt);
        $error = $jobStatus === 'failed' ? TaskMessageText::forDisplay($job->errorMessage) : '';
        $notice = $error === '' && $jobStatus !== 'canceled' ? $this->withoutCount($job, TaskMessageText::forDisplay($job->errorMessage), $resultPresenter, $resultSnapshots) : '';
        $failureReason = $failureReasons->describe($job->id);
        if ($failureReason !== null) {
            $error = $error !== '' ? $failureReason : '';
            $notice = $notice !== '' ? $failureReason : '';
        }

        return ['error' => $error, 'notice' => $notice];
    }

    /**
     * Why a run skipped files whose new version waited for a person, as "Skipped 3 files, because
     * outputs of Convert to MKV were waiting in Staged Files", or '' for a run that skipped none.
     * It stands in the past tense because the person may have accepted those outputs since.
     *
     * @param array<string, int> $waiting The files by the task that made the output, '' for the run's own task.
     */
    public function waitingInStagedFilesLine(array $waiting): string
    {
        $files = array_sum($waiting);
        if ($files === 0) {
            return '';
        }
        $tasks = array_values(array_filter(array_keys($waiting), static fn(string $task): bool => $task !== ''));
        if (isset($waiting[''])) {
            $tasks[] = 'this task';
        }

        return 'Skipped ' . CountFormatter::withNoun($files, 'file', 'files') . ', because ' . ($files === 1 ? 'an output' : 'outputs')
            . ' of ' . ListWords::joined($tasks) . ' ' . ($files === 1 ? 'was' : 'were')
            . ' waiting in ' . NameMark::OPEN . 'Staged Files' . NameMark::CLOSE;
    }

    /**
     * A failed run's message as its history row shows it: whole, because a scan that stopped says
     * at its end which library's first scan did not finish, or cut with an ellipsis past
     * {@see RunSentence::SHOWN} characters, far past the few sentences a failed run writes, so only
     * a dump of a tool's output is cut. The row's title and its Copy button hold all of it.
     */
    public function errorLine(string $error): string
    {
        return RunSentence::shown($error);
    }

    /**
     * Groups adjacent error runs by their displayed message.
     * @param array<int, TaskJob> $jobs
     * @return list<TaskRunGroup>
     */
    public function historyRows(array $jobs, TaskFailureReasons $failureReasons): array
    {
        return TaskRunGroup::adjacent($jobs, function (TaskJob $job) use ($failureReasons): string {
            $messages = $this->rowMessages($job, $failureReasons);

            return $messages['error'] !== '' ? $messages['error'] : $messages['notice'];
        });
    }

    /** Returns the summary count for a lifecycle or filter key. */
    public function summaryCount(string $key, TaskHistorySummary $summary): int
    {
        return $summary->count($key);
    }
}

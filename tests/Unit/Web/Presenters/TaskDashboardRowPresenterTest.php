<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\DateFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\RunSentence;
use App\Tasks\Execution\History\BlockedFileCounts;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultSnapshot;
use App\Tasks\Jobs\TaskHistorySummary;
use App\Tasks\Jobs\TaskJob;
use App\Web\Models\TaskFailureReasons;
use App\Web\Models\TaskRunLinks;
use App\Web\Presenters\TaskDashboardRowPresenter;
use App\Web\Presenters\TaskResultPresenter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/** Covers each dashboard presentation method with explicit per-render inputs. */
final class TaskDashboardRowPresenterTest extends TestCase
{
    use AssertsResults;

    public function testStatusLabelsAndCancellationKeepTheirClass(): void
    {
        $presenter = new TaskDashboardRowPresenter();
        foreach (JobLifecycle::cases() as $status) {
            self::assertSame([$status->value, $status->label()], $presenter->normalizeStatus($status->value, null));
        }
        self::assertSame(['cancel_requested', 'Cancel requested'], $presenter->normalizeStatus('running', '2026-10-20 10:00:00'));
        self::assertSame(['cancel_requested', 'Cancel requested'], $presenter->normalizeStatus('running', ''));
        self::assertSame(['queued', 'Queued'], $presenter->normalizeStatus('queued', '2026-10-20 10:00:00'));
        self::assertSame(['canceled', 'Canceled'], $presenter->normalizeStatus('canceled', '2026-10-20 10:00:00'));
        self::assertSame(['unknown_status', 'Unknown_status'], $presenter->normalizeStatus('unknown_status', null));
    }

    /**
     * @param array{int, int, int, int, int, int, int} $counts
     * @param list<array{class: string, percent: float}> $expected
     */
    #[DataProvider('breakdowns')]
    public function testOutcomeSegments(array $counts, string $status, TaskResultProfile $profile, array $expected): void
    {
        $segments = (new TaskDashboardRowPresenter())->breakdown(...[...$counts, $status, $profile]);
        self::assertSame($expected, $segments);
    }

    /** @return iterable<string, array{array{int, int, int, int, int, int, int}, string, TaskResultProfile, list<array{class: string, percent: float}>}> */
    public static function breakdowns(): iterable
    {
        $segments = static fn(float $ok, float $neutral, float $fail, float $skip): array => [
            ['class' => 'td-breakdown-ok', 'percent' => $ok],
            ['class' => 'td-breakdown-neutral', 'percent' => $neutral],
            ['class' => 'td-breakdown-fail', 'percent' => $fail],
            ['class' => 'td-breakdown-skip', 'percent' => $skip],
        ];
        yield 'mutation effects' => [[10, 6, 2, 0, 1, 1, 2], 'completed', TaskResultProfile::Mutation, $segments(30.0, 30.0, 10.0, 20.0)];
        yield 'metadata effects' => [[10, 6, 2, 0, 1, 1, 2], 'completed', TaskResultProfile::Metadata, $segments(30.0, 30.0, 10.0, 20.0)];
        yield 'finder matches' => [[10, 6, 8, 3, 8, 1, 2], 'running', TaskResultProfile::Finder, $segments(30.0, 30.0, 10.0, 20.0)];
        yield 'inspection neutral' => [[10, 6, 8, 8, 8, 1, 2], 'completed', TaskResultProfile::Inspection, $segments(0.0, 60.0, 10.0, 20.0)];
        // The evaluated count leaves the failed files out, so the files checked and left as they
        // were are the evaluated files less the changed ones, and the parts add up to the files
        // settled: run #6 on guest 1477 checked 120 files, evaluated 118, changed 78, and failed 2.
        yield 'failed files beside unchanged ones' => [[120, 118, 78, 0, 0, 2, 0], 'completed', TaskResultProfile::Mutation, $segments((78 / 120) * 100, (40 / 120) * 100, (2 / 120) * 100, 0.0)];
        yield 'failed files beside unchanged ones, running' => [[120, 60, 30, 0, 0, 2, 0], 'running', TaskResultProfile::Mutation, $segments(25.0, 25.0, (2 / 120) * 100, 0.0)];
        yield 'unchanged evaluated' => [[10, 10, 0, 0, 0, 0, 0], 'completed', TaskResultProfile::Mutation, $segments(0.0, 100.0, 0.0, 0.0)];
        yield 'unfinished empty' => [[0, 0, 0, 0, 0, 0, 0], 'running', TaskResultProfile::Mutation, []];
        yield 'terminal empty' => [[0, 0, 0, 0, 0, 0, 0], 'completed', TaskResultProfile::Mutation, [['class' => 'td-breakdown-none', 'percent' => 100.0]]];
        yield 'negative total' => [[-1, 4, 2, 0, 0, 1, 1], 'failed', TaskResultProfile::Mutation, [['class' => 'td-breakdown-none', 'percent' => 100.0]]];
        foreach ([0, 600000] as $total) {
            yield 'system completed ' . $total => [[$total, 0, 0, 0, 0, 0, 0], 'completed', TaskResultProfile::System, [['class' => 'td-breakdown-ok', 'percent' => 100.0]]];
            // A system run that ended with errors, such as one whose connection did not answer and
            // that read nothing, has no count to show how much it did, so its bar never reads as success.
            yield 'system completed_with_errors ' . $total => [[$total, 0, 0, 0, 0, 0, 0], 'completed_with_errors', TaskResultProfile::System, [['class' => 'td-breakdown-errors', 'percent' => 100.0]]];
        }
        foreach (['failed', 'canceled'] as $status) {
            yield 'system ' . $status => [[0, 0, 0, 0, 0, 0, 0], $status, TaskResultProfile::System, [['class' => 'td-breakdown-none', 'percent' => 100.0]]];
            yield 'system discovered ' . $status => [[600000, 0, 0, 0, 0, 0, 0], $status, TaskResultProfile::System, $segments(0.0, 0.0, 0.0, 0.0)];
        }
        yield 'system running' => [[10, 6, 8, 8, 8, 1, 2], 'running', TaskResultProfile::System, $segments(0.0, 60.0, 10.0, 20.0)];
        yield 'clamped positive' => [[10, 20, 12, 0, 4, 9, 9], 'completed', TaskResultProfile::Mutation, $segments(100.0, 0.0, 0.0, 0.0)];
        yield 'clamped failures' => [[10, 20, 2, 0, 0, 9, 9], 'failed', TaskResultProfile::Mutation, $segments(20.0, 0.0, 80.0, 0.0)];
        yield 'clamped skips' => [[10, 20, 2, 0, 0, 1, 9], 'completed', TaskResultProfile::Mutation, $segments(20.0, 0.0, 10.0, 70.0)];
        yield 'negative counters' => [[10, -3, -2, -2, -1, -1, -1], 'completed', TaskResultProfile::Mutation, $segments(0.0, 0.0, 0.0, 0.0)];
    }

    /** The blocked files come out of the skipped and the unchanged shares of the bar. */
    public function testTheBarShowsTheBlockedFiles(): void
    {
        self::assertSame([
            ['class' => 'td-breakdown-ok', 'percent' => 20.0],
            ['class' => 'td-breakdown-neutral', 'percent' => 30.0],
            ['class' => 'td-breakdown-fail', 'percent' => 0.0],
            ['class' => 'td-breakdown-blocked', 'percent' => 30.0],
            ['class' => 'td-breakdown-skip', 'percent' => 20.0],
        ], (new TaskDashboardRowPresenter())->breakdown(10, 6, 2, 0, 0, 0, 4, 'completed', TaskResultProfile::Mutation, new BlockedFileCounts(2, 1)));
    }

    #[DataProvider('durations')]
    public function testDuration(?string $started, ?string $finished, string $expected): void
    {
        self::assertSame($expected, (new TaskDashboardRowPresenter())->duration($started, $finished));
    }

    /** @return iterable<string, array{?string, ?string, string}> */
    public static function durations(): iterable
    {
        foreach ([0 => '0s', 1 => '1s', 59 => '59s', 60 => '1m 0s', 61 => '1m 1s', 3599 => '59m 59s', 3600 => '1h 00m', 3660 => '1h 01m', 7200 => '2h 00m'] as $seconds => $expected) {
            yield $expected => ['2026-10-20 10:00:00', gmdate('Y-m-d H:i:s', (new \DateTimeImmutable('2026-10-20 10:00:00', new \DateTimeZone('UTC')))->getTimestamp() + $seconds), $expected];
        }
        yield 'missing start' => [null, '2026-10-20 10:00:00', '-'];
        yield 'empty start' => ['', null, '-'];
        yield 'invalid start' => ['invalid', '2026-10-20 10:00:00', '-'];
        yield 'invalid end' => ['2026-10-20 10:00:00', 'invalid', '-'];
        yield 'end before start' => ['2026-10-20 10:00:01', '2026-10-20 10:00:00', '0s'];
        yield 'minute rollover' => ['2026-10-20 10:00:59', '2026-10-20 10:01:00', '1s'];
        yield 'hour rollover' => ['2026-10-20 10:59:59', '2026-10-20 11:00:00', '1s'];
    }

    #[RunInSeparateProcess]
    public function testMissingEndUsesTheCurrentTime(): void
    {
        require dirname(__DIR__, 3) . '/Support/Web/Presenters/dashboard-clock.php';
        $presenter = new TaskDashboardRowPresenter();
        self::assertSame('1h 00m', $presenter->duration('2026-10-20 09:00:00', null));
        self::assertSame('1h 00m', $presenter->duration('2026-10-20 09:00:00', ''));
    }

    public function testLogCleaning(): void
    {
        $presenter = new TaskDashboardRowPresenter();
        foreach ([null, '', '[VERBOSE] details', ' [debug] details'] as $line) {
            self::assertSame('', $presenter->cleanLog($line));
        }
        self::assertSame('Permission <denied>', $presenter->cleanLog('[ERROR] [Worker] Permission <denied>'));
        self::assertSame('plain text', $presenter->cleanLog('plain text'));
    }

    public function testEachBadgeIsShownOnlyWhenApplicable(): void
    {
        $presenter = new TaskDashboardRowPresenter();
        $plain = self::job();
        self::assertSame('', $presenter->catchUpBadge($plain));
        self::assertSame('', $presenter->dryRunBadge($plain));
        self::assertSame('', $presenter->reviewedBadge($plain, null, TaskRunLinks::none()));
        self::assertStringContainsString('Catch-up', $presenter->catchUpBadge(self::job(['trigger_source' => 'schedule-catchup'])));
        self::assertSame('', $presenter->catchUpBadge(self::job(['trigger_source' => 'schedule-catchup', 'origin' => 'external'])));
        self::assertStringContainsString('Dry run', $presenter->dryRunBadge(self::job(['options_json' => '{"dry_run":true}'])));
        $reviewed = self::job(['reviewed_at' => '2026-10-20 10:00:00', 'review_source' => 'retry']);
        self::assertStringContainsString('Reviewed when it was retried as #12', $presenter->reviewedBadge($reviewed, null, new TaskRunLinks([1 => [12]])));
        self::assertStringContainsString('2026-10-20 10:00:00', $presenter->reviewedBadge(self::job(['reviewed_at' => '2026-10-20 10:00:00']), new DateFormatter('iso', 'UTC'), TaskRunLinks::none()));
        self::assertStringContainsString('Reviewed when the Health alert was dismissed', $presenter->reviewedBadge(self::job(['reviewed_at' => '2026-10-20 10:00:00', 'review_source' => 'health']), null, TaskRunLinks::none()));
        $unsafe = $presenter->reviewedBadge(self::job(['reviewed_at' => '\"><img src=x onerror=alert(1)> &']), null, TaskRunLinks::none());
        self::assertStringNotContainsString('<img', $unsafe);
        self::assertStringContainsString('&quot;&gt;&lt;img', $unsafe);
        self::assertStringContainsString('&amp;', $unsafe);
    }

    public function testSnapshotsProfilesAndSummariesUseStoredThenCurrentThenDefault(): void
    {
        $presenter = new TaskDashboardRowPresenter();
        $system = TaskResultSnapshot::forProfile(TaskResultProfile::System);
        $finder = TaskResultSnapshot::forProfile(TaskResultProfile::Finder);
        $stored = self::job(['result_snapshot_json' => '{"profile":"finder","words":{},"layout":[]}']);
        self::assertSame(TaskResultProfile::Finder, $presenter->snapshotForJob($stored, ['fixture' => $system])->profile);
        self::assertSame($system, $presenter->snapshotForJob(self::job(), ['fixture' => $system]));
        self::assertSame(TaskResultProfile::Mutation, $presenter->profileForJob(self::job(), []));
        self::assertSame(TaskResultProfile::Finder, $presenter->profileForJob(self::job(), ['fixture' => $finder]));
        $result = new TaskResultPresenter();
        self::assertSame('Completed', $presenter->resultSummary(self::job(), ['fixture' => $system], $result));
        self::assertSame(['Completed'], $presenter->resultSummaryLines(self::job(), ['fixture' => $system], $result));
        $counted = self::job(['result_total' => 5, 'result_evaluated' => 4, 'result_changed' => 2, 'result_failed' => 1]);
        self::assertSame('2 of 5 files modified; 1 failed', $presenter->resultSummary($counted, [], $result));
        self::assertSame(['2 of 5 files modified', '1 failed'], $presenter->resultSummaryLines($counted, [], $result));
    }

    public function testWritePolicyAndCountsDoNotPersistBetweenCalls(): void
    {
        $presenter = new TaskDashboardRowPresenter();
        self::assertTrue($presenter->jobWritesFiles('unknown', []));
        self::assertFalse($presenter->jobWritesFiles('fixture', ['fixture' => false]));
        self::assertTrue($presenter->jobWritesFiles('fixture', ['fixture' => true]));
        self::assertTrue($presenter->retryRefused('unknown', true, []));
        self::assertFalse($presenter->retryRefused('fixture', true, ['fixture' => false]));
        self::assertFalse($presenter->retryRefused('fixture', false, ['fixture' => true]));
        self::assertTrue($presenter->retryRefused('fixture', true, ['fixture' => true]));
        self::assertSame(3, $presenter->summaryCount('failed', new TaskHistorySummary(['failed' => 3])));
        self::assertSame(0, $presenter->summaryCount('failed', new TaskHistorySummary()));
    }

    public function testRowMessagesAndAdjacentGroups(): void
    {
        $presenter = new TaskDashboardRowPresenter();
        $failed = self::job(['status' => 'failed', 'error_message' => '[ERROR] [Worker] Failure']);
        $notice = self::job(['status' => 'completed_with_errors', 'error_message' => '[WARNING] [Worker] Notice']);
        self::assertSame(['error' => 'Failure', 'notice' => ''], $presenter->rowMessages($failed, TaskFailureReasons::none()));
        self::assertSame(['error' => '', 'notice' => 'Notice'], $presenter->rowMessages($notice, TaskFailureReasons::none()));
        $reasons = new TaskFailureReasons([1 => ['reason' => 'Disk <full>', 'others' => 0]]);
        self::assertSame(['error' => 'Disk <full>', 'notice' => ''], $presenter->rowMessages($failed, $reasons));
        self::assertSame(['error' => '', 'notice' => 'Disk <full>'], $presenter->rowMessages($notice, $reasons));
        self::assertSame(['error' => '', 'notice' => ''], $presenter->rowMessages(self::job(['status' => 'canceled', 'error_message' => 'Canceled']), $reasons));
        self::assertSame(['error' => '', 'notice' => ''], $presenter->rowMessages(self::job(), $reasons));
        $other = self::job(['id' => 2, 'status' => 'failed', 'error_message' => 'Failure']);
        $rows = $presenter->historyRows([$failed, $other, $notice], TaskFailureReasons::none());
        self::assertCount(2, $rows);
        self::assertSame([1, 2], $rows[0]->jobIds());
        self::assertSame([], $presenter->historyRows([], TaskFailureReasons::none()));
        self::assertCount(3, $presenter->historyRows([$failed, self::job(), $other], TaskFailureReasons::none()));
    }

    /**
     * A finished system task with folders says how it ended before its folders, because a
     * targeted scan the Bulk Delete Guard stopped otherwise read as a plain "Completed" until
     * its log was opened.
     */
    public function testAFinishedSystemTaskShowsItsClosingLineBeforeItsFolders(): void
    {
        $presenter = new TaskDashboardRowPresenter();
        $guarded = '[INFO] [LibraryScanSystemTask] Completed, but the Bulk Delete Guard stopped this scan before it marked 27 files missing.';
        $scan = self::job(['latest_log_line' => $guarded, 'target_paths_json' => '["/mnt/nfs/Show A","/mnt/nfs/Show B"]']);

        self::assertSame(
            'Completed, but the Bulk Delete Guard stopped this scan before it marked 27 files missing.',
            $presenter->closingLineBeforeFolders($scan, 'Completed', true, ''),
        );
    }

    /** @return iterable<string, array{array<string, mixed>, bool, string}> */
    public static function rowsThatShowNoClosingLineBeforeTheirFolders(): iterable
    {
        $paths = '["/mnt/nfs/Show A"]';
        yield 'a file task, whose closing line repeats the Results column' => [['latest_log_line' => 'Completed: 1 checked of 1.', 'target_paths_json' => $paths], false, ''];
        yield 'a running system task, whose line is its progress' => [['status' => 'running', 'latest_log_line' => 'Scanning files', 'target_paths_json' => $paths], true, ''];
        yield 'a line that only repeats the status' => [['latest_log_line' => '[INFO] Completed.', 'target_paths_json' => $paths], true, ''];
        yield 'a line the notice already shows' => [['latest_log_line' => 'Completed, but one path was skipped.', 'target_paths_json' => $paths], true, 'Completed, but one path was skipped.'];
        yield 'a verbose line' => [['latest_log_line' => '[DEBUG] probing', 'target_paths_json' => $paths], true, ''];
        yield 'a system task without folders, which shows its line in their place' => [['latest_log_line' => 'Completed: 4 titles refreshed.', 'target_paths_json' => '[]'], true, ''];
    }

    /** @param array<string, mixed> $row */
    #[DataProvider('rowsThatShowNoClosingLineBeforeTheirFolders')]
    public function testARowShowsNoClosingLineBeforeItsFoldersWhenTheLineAddsNothing(array $row, bool $systemTask, string $notice): void
    {
        $job = self::job($row);
        [, $label] = (new TaskDashboardRowPresenter())->normalizeStatus($job->status, null);

        self::assertSame('', (new TaskDashboardRowPresenter())->closingLineBeforeFolders($job, $label, $systemTask, $notice));
    }

    /**
     * A run that completed with errors keeps its closing line as the notice, and the gray line
     * under the title said the same sentence again, so the gray line shows only what the row
     * does not already say.
     *
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function lastLines(): iterable
    {
        $closing = 'No change on 2 connections. The request for the recent changes of Jellyfin failed, so the next run asks again from the same place.';
        yield 'a line the notice already shows' => [['status' => 'completed_with_errors', 'latest_log_line' => '[WARNING] ' . $closing], $closing, ''];
        yield 'a line the notice already shows, without its period' => [['status' => 'completed_with_errors', 'latest_log_line' => rtrim($closing, '.')], $closing, ''];
        yield 'a line that only repeats the status' => [['latest_log_line' => '[INFO] Completed.'], '', ''];
        yield 'a finished line with no notice' => [['latest_log_line' => '[INFO] No change on 6 connections.'], '', 'No change on 6 connections.'];
        yield 'a line that says more than the notice' => [['status' => 'completed_with_errors', 'latest_log_line' => 'Completed: 4 titles refreshed.'], 'One page failed.', 'Completed: 4 titles refreshed.'];
        yield 'a running line, which is its progress' => [['status' => 'running', 'latest_log_line' => 'Completed'], '', 'Completed'];
        yield 'a verbose line' => [['latest_log_line' => '[DEBUG] probing'], '', ''];
    }

    /** @param array<string, mixed> $row */
    #[DataProvider('lastLines')]
    public function testTheGrayLineShowsOnlyWhatTheRowDoesNotAlreadySay(array $row, string $notice, string $expected): void
    {
        $job = self::job($row);
        [, $label] = (new TaskDashboardRowPresenter())->normalizeStatus($job->status, null);

        self::assertSame($expected, (new TaskDashboardRowPresenter())->lastLine($job, $label, $notice));
    }

    /**
     * A failed run's message is read in full in its history row, because a scan that stopped
     * says which library's first scan did not finish at its end, and only a message far longer
     * than a sentence, such as a dump of a tool's output, is cut, with the whole of it on hover.
     */
    public function testAFailedRunsMessageShowsWholeAndOnlyADumpIsCut(): void
    {
        $presenter = new TaskDashboardRowPresenter();
        $scan = 'The task stopped unexpectedly. Its worker process is no longer running. The first scan of the Anime Shows library did not finish, so Tabularr scans it again from the start the next time a Library Scan runs, and the Media page says so until it has finished.';
        $dump = str_repeat('mkvmerge reported an error while it read the file header. ', 40);

        self::assertSame($scan, $presenter->errorLine($scan));
        self::assertLessThanOrEqual(RunSentence::SHOWN + 1, mb_strlen($presenter->errorLine($dump)));
        self::assertStringEndsWith('…', $presenter->errorLine($dump));
        self::assertGreaterThan(mb_strlen($scan), RunSentence::SHOWN);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function canceledRuns(): iterable
    {
        $canceled = ['status' => 'canceled'];
        $series = ['result_snapshot_json' => '{"profile":"metadata","words":{"changed":"set","noun":"series","nouns":"series"},"layout":[]}'];
        $finder = ['result_snapshot_json' => '{"profile":"finder","words":{},"layout":[]}'];
        $inspection = ['result_snapshot_json' => '{"profile":"inspection","words":{},"layout":[]}'];
        yield 'a task that changes files, before its first change' => [$canceled + ['result_evaluated' => 40], 'Canceled after going through 40 files, before any file was modified.'];
        yield 'a task that changes files, after one change' => [$canceled + ['result_evaluated' => 40, 'result_changed' => 1], 'Canceled after going through 40 files, and 1 file was modified.'];
        yield 'a task that changes files, after three changes' => [$canceled + ['result_evaluated' => 40, 'result_changed' => 3], 'Canceled after going through 40 files, and 3 files were modified.'];
        yield 'a task that counts in its own noun, before its first change' => [$canceled + $series, 'Canceled before any series was set.'];
        yield 'a task that counts in its own noun, after two changes' => [$canceled + $series + ['result_evaluated' => 5, 'result_changed' => 2], 'Canceled after going through 5 files, and 2 series were set.'];
        yield 'a dry run, before it found a file to change' => [$canceled + ['options_json' => '{"dry_run":true}', 'result_evaluated' => 9], 'Canceled after going through 9 files, before it found any file that would be modified.'];
        yield 'a dry run, after it found four files to change' => [$canceled + ['options_json' => '{"dry_run":true}', 'result_evaluated' => 9, 'result_would_change' => 4], 'Canceled after going through 9 files, and it found 4 files that would be modified.'];
        yield 'a finder, before its first file' => [$canceled + $finder, 'Canceled before any file was checked.'];
        yield 'a finder, after it checked files' => [$canceled + $finder + ['result_evaluated' => 118, 'result_failed' => 2, 'result_matched' => 7], 'Canceled after going through 120 files, and 118 files were checked.'];
        yield 'a finder, after each file it went through failed' => [$canceled + $finder + ['result_failed' => 2], 'Canceled after going through 2 files, before any file was checked.'];
        yield 'a task that changes files, when each file it went through changed' => [$canceled + ['result_evaluated' => 3, 'result_changed' => 3], 'Canceled after 3 files were modified.'];
        yield 'a finder that skipped every file it went through' => [$canceled + $finder + ['result_skipped' => 12603], 'Canceled after going through 12,603 files, before any file was checked.'];
        yield 'a finder that skipped some of the files it went through' => [$canceled + $finder + ['result_evaluated' => 10, 'result_skipped' => 5], 'Canceled after going through 15 files, and 10 files were checked.'];
        yield 'a task that changes files, after it skipped the files it went through' => [$canceled + ['result_skipped' => 7], 'Canceled after going through 7 files, before any file was modified.'];
        yield 'an inspection, after one file' => [$canceled + $inspection + ['result_evaluated' => 1], 'Canceled after 1 file was processed.'];
    }

    /**
     * A canceled run's row says under the task's name what the run did before it stopped, in the
     * task's own words, because "Canceled" alone does not tell whether any file was changed.
     *
     * @param array<string, mixed> $row
     */
    #[DataProvider('canceledRuns')]
    public function testACanceledRunSaysWhatItDidBeforeItStopped(array $row, string $expected): void
    {
        $presenter = new TaskDashboardRowPresenter();

        self::assertSame($expected, $presenter->canceledLine(self::job($row), [], new TaskResultPresenter()));
    }

    /** A run that was not canceled, and a system task, which counts no files, have no such line. */
    public function testOnlyACanceledRunOfAFileTaskHasACanceledLine(): void
    {
        $presenter = new TaskDashboardRowPresenter();
        $result = new TaskResultPresenter();
        $system = TaskResultSnapshot::forProfile(TaskResultProfile::System);

        self::assertSame('', $presenter->canceledLine(self::job(['result_changed' => 3]), [], $result));
        self::assertSame('', $presenter->canceledLine(self::job(['status' => 'running', 'cancel_requested_at' => '2026-12-08 10:00:00']), [], $result));
        self::assertSame('', $presenter->canceledLine(self::job(['status' => 'canceled']), ['fixture' => $system], $result));
    }

    /** @param array<string, int> $waiting */
    #[\PHPUnit\Framework\Attributes\TestWith([[], ''])]
    #[\PHPUnit\Framework\Attributes\TestWith([['Convert to MKV' => 1], 'Skipped 1 file, because an output of Convert to MKV was waiting in Staged Files'])]
    #[\PHPUnit\Framework\Attributes\TestWith([['' => 2], 'Skipped 2 files, because outputs of this task were waiting in Staged Files'])]
    #[\PHPUnit\Framework\Attributes\TestWith([['' => 1, 'Convert to MKV' => 1200, 'Fix Audio Sync Delay' => 2], 'Skipped 1,203 files, because outputs of Convert to MKV, Fix Audio Sync Delay, and this task were waiting in Staged Files'])]
    public function testARunSaysWhoseWaitingOutputsMadeItSkipFiles(array $waiting, string $expected): void
    {
        self::assertSame($expected, NameMark::plain((new TaskDashboardRowPresenter())->waitingInStagedFilesLine($waiting)));
    }

    public function testRunLinkKeepsItsActionAndIntegerId(): void
    {
        self::assertSame('<button class="btn btn--link" type="button" data-tooltip="Open run #12" data-action="task-monitor.open-task" data-job-id="12">#12</button>', (new TaskDashboardRowPresenter())->runLink(12));
    }

    /** @param array<string, mixed> $overrides */
    private static function job(array $overrides = []): TaskJob
    {
        return self::assertSucceeded(TaskJob::fromRow($overrides + ['id' => 1, 'task_key' => 'fixture', 'status' => 'completed']));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Tasks\Batch\Models\ReportUnit;
use App\Tasks\Execution\History\BlockedFileCounts;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultWording;
use App\Tasks\Jobs\TaskJob;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\TaskResultPresenter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/**
 * Locks the profile-aware wording of docs/TASK_OUTCOMES.md "Result profiles and words".
 *
 * The three rules under test: "processed"/"modified" instead of the engine's
 * "checked"/"changed"; compression to the shortest complete sentence; and no
 * claim of success ("successfully") the counters do not support.
 */
final class TaskResultPresenterTest extends TestCase
{
    use AssertsResults;

    private TaskResultPresenter $presenter;

    public function testTasksWithoutAWorkerShowTheirLifecycleInsteadOfProcessing(): void
    {
        foreach (TaskResultProfile::cases() as $profile) {
            foreach (['queued' => 'Queued', 'starting' => 'Starting'] as $status => $label) {
                self::assertSame($label, $this->presenter->summary($profile, $status, 30_256, 0, 0, 0, 0, 0, 0));
            }
        }
    }

    protected function setUp(): void
    {
        $this->presenter = new TaskResultPresenter();
    }

    /**
     * @param array{
     *   status?: string, total?: int, evaluated?: int, failed?: int,
     *   skipped?: int, changed?: int, matched?: int, wouldChange?: int,
     *   changeVerb?: string, processedVerb?: string, deferred?: int,
     *   resultWords?: array<string, string>
     * } $c
     */
    #[DataProvider('cases')]
    public function testSummary(TaskResultProfile $profile, array $c, string $expected): void
    {
        $wording = TaskResultWording::forProfile(
            $profile,
            $c['changeVerb'] ?? '',
            $c['processedVerb'] ?? '',
            $c['resultWords'] ?? [],
        );
        $out = $this->presenter->summary(
            $profile,
            $c['status'] ?? 'completed',
            $c['total'] ?? 0,
            $c['evaluated'] ?? 0,
            $c['failed'] ?? 0,
            $c['skipped'] ?? 0,
            $c['changed'] ?? 0,
            $c['matched'] ?? 0,
            $c['wouldChange'] ?? 0,
            $wording,
            $c['deferred'] ?? 0,
        );

        self::assertSame($expected, $out);
    }

    /**
     * The clause list the dashboard stacks, one per line.
     *
     * The results column is narrow and this sentence is not, so the long ones
     * ellipsized. "1 file processed; no changes ne…". Losing precisely the half that
     * says what the run concluded. Split, each clause fits.
     *
     * Two properties matter and both are pinned here: the split is on EVERY clause
     * boundary, including the ones written inline as a suffix ("; no changes needed",
     * "; no matches") rather than appended as a part; and each clause comes back in
     * sentence case, since on its own line it is no longer a mid-sentence fragment.
     *
     * @param array{
     *   status?: string, total?: int, evaluated?: int, failed?: int,
     *   skipped?: int, changed?: int, matched?: int, wouldChange?: int,
     *   changeVerb?: string, processedVerb?: string, deferred?: int
     * } $c
     * @param list<string> $expected
     */
    #[DataProvider('clauseCases')]
    public function testSummaryPartsSplitsOnEveryClauseBoundaryInSentenceCase(
        TaskResultProfile $profile,
        array $c,
        array $expected,
    ): void {
        $wording = TaskResultWording::forProfile(
            $profile,
            $c['changeVerb'] ?? '',
            $c['processedVerb'] ?? '',
        );
        $parts = $this->presenter->summaryParts(
            $profile,
            $c['status'] ?? 'completed',
            $c['total'] ?? 0,
            $c['evaluated'] ?? 0,
            $c['failed'] ?? 0,
            $c['skipped'] ?? 0,
            $c['changed'] ?? 0,
            $c['matched'] ?? 0,
            $c['wouldChange'] ?? 0,
            $wording,
            $c['deferred'] ?? 0,
        );

        self::assertSame($expected, $parts);
    }

    /** @return iterable<string, array{0: TaskResultProfile, 1: array<string, mixed>, 2: list<string>}> */
    public static function clauseCases(): iterable
    {
        // The reported case, verbatim.
        yield 'metadata no-change suffix becomes its own capitalized line' => [
            TaskResultProfile::Metadata,
            ['total' => 1, 'evaluated' => 1, 'changed' => 0],
            ['1 file processed', 'No changes needed'],
        ];
        // A deferred file is part of the skip count and reads apart, since a retry still
        // reaches it.
        yield 'a run that deferred every file names the deferral' => [
            TaskResultProfile::Mutation,
            ['total' => 3, 'skipped' => 3, 'deferred' => 3],
            ['Nothing checked', '3 deferred'],
        ];
        yield 'deferred files leave the rest of the skips as skipped' => [
            TaskResultProfile::Mutation,
            ['total' => 6, 'evaluated' => 2, 'changed' => 2, 'skipped' => 4, 'deferred' => 1],
            ['2 files modified', '3 skipped', '1 deferred'],
        ];
        yield 'appended failure and skip counts each get a line' => [
            TaskResultProfile::Mutation,
            ['total' => 10, 'evaluated' => 7, 'failed' => 2, 'skipped' => 1, 'changed' => 5],
            ['5 of 9 files modified', '2 failed', '1 skipped'],
        ];
        yield 'a finder that matched nothing splits its suffix too' => [
            TaskResultProfile::Finder,
            ['total' => 4, 'evaluated' => 4, 'matched' => 0],
            ['4 checked', 'None found'],
        ];
        yield 'nothing checked but something skipped' => [
            TaskResultProfile::Mutation,
            ['total' => 3, 'evaluated' => 0, 'skipped' => 3],
            ['Nothing checked', '3 skipped'],
        ];
        // A single-clause sentence is a one-element list, not an empty one. The
        // dashboard renders the list unconditionally.
        yield 'lifecycle-only answers stay one line' => [
            TaskResultProfile::System,
            ['status' => 'completed'],
            ['Completed'],
        ];
        // ucfirst, not a title-caser: a clause that starts with a figure is untouched,
        // and a task's declared verb keeps the case it declared.
        yield 'a clause starting with a figure is left alone' => [
            TaskResultProfile::Mutation,
            ['total' => 3, 'evaluated' => 3, 'changed' => 3],
            ['3 files modified'],
        ];
    }

    /** @return iterable<string, array{0: TaskResultProfile, 1: array<string, mixed>, 2: string}> */
    public static function cases(): iterable
    {
        // Canonical Target UI language examples
        yield 'mutation partial result keeps both numbers' => [
            TaskResultProfile::Mutation,
            ['total' => 73289, 'evaluated' => 73289, 'changed' => 9],
            '9 of 73,289 files modified',
        ];
        yield 'finder partial result keeps both numbers' => [
            TaskResultProfile::Finder,
            ['total' => 73289, 'evaluated' => 73289, 'matched' => 9],
            '9 found of 73,289 checked',
        ];
        yield 'dry run reports the projection' => [
            TaskResultProfile::Mutation,
            ['total' => 500, 'evaluated' => 500, 'wouldChange' => 27],
            '27 of 500 files would be modified',
        ];
        yield 'zero candidates mutation' => [
            TaskResultProfile::Mutation,
            ['total' => 0, 'evaluated' => 0],
            'No matching files',
        ];
        yield 'zero candidates finder' => [
            TaskResultProfile::Finder,
            ['total' => 0, 'evaluated' => 0],
            'No matching files',
        ];
        // The production shape behind docs/FILE_USE.md "Writer handover": a
        // Sonarr import webhook launches a run against the file it just imported,
        // the file reads as still-being-written, and the single candidate is set
        // aside. There WERE matching files. The run never got to them. So the
        // "no matching files" wording was simply false.
        yield 'every candidate set aside is not "no matching files"' => [
            TaskResultProfile::Mutation,
            ['total' => 1, 'evaluated' => 0, 'skipped' => 1],
            'Nothing checked; 1 skipped',
        ];
        yield 'every candidate set aside, finder profile' => [
            TaskResultProfile::Finder,
            ['total' => 1200, 'evaluated' => 0, 'skipped' => 1200],
            'Nothing checked; 1,200 skipped',
        ];
        yield 'active progress' => [
            TaskResultProfile::Mutation,
            ['status' => 'running', 'total' => 73289, 'evaluated' => 8400, 'failed' => 130],
            '8,530 of 73,289 processed',
        ];

        // Compression: the part IS the whole, so say it once
        yield 'every processed file modified collapses to one number' => [
            TaskResultProfile::Mutation,
            ['total' => 3, 'evaluated' => 3, 'changed' => 3],
            '3 files modified',
        ];
        yield 'single file modified' => [
            TaskResultProfile::Mutation,
            ['total' => 1, 'evaluated' => 1, 'changed' => 1],
            '1 file modified',
        ];
        yield 'single file examined and left alone' => [
            TaskResultProfile::Mutation,
            ['total' => 1, 'evaluated' => 1, 'changed' => 0],
            '1 file processed',
        ];
        yield 'nothing modified says processed, not "no changes"' => [
            TaskResultProfile::Mutation,
            ['total' => 10, 'evaluated' => 10, 'changed' => 0],
            '10 files processed',
        ];
        yield 'a finder that matched every file still names both counts' => [
            TaskResultProfile::Finder,
            ['total' => 1, 'evaluated' => 1, 'matched' => 1],
            '1 found of 1 checked',
        ];
        yield 'finder with no matches states that outright' => [
            TaskResultProfile::Finder,
            ['total' => 10, 'evaluated' => 10, 'matched' => 0],
            '10 checked; none found',
        ];
        yield 'a finder counts in its own match word' => [
            TaskResultProfile::Finder,
            ['total' => 3600, 'evaluated' => 3600, 'matched' => 12, 'resultWords' => ['match' => 'Untracked']],
            '12 untracked of 3,600 checked',
        ];
        yield 'a finder that found nothing says so in its own word' => [
            TaskResultProfile::Finder,
            ['total' => 3800, 'evaluated' => 3600, 'skipped' => 200, 'resultWords' => ['match' => 'Untracked']],
            '3,600 checked; none untracked; 200 skipped',
        ];
        yield 'a running finder shows checked progress' => [
            TaskResultProfile::Finder,
            ['status' => 'running', 'total' => 3600, 'evaluated' => 42, 'resultWords' => ['match' => 'Untracked']],
            '42 of 3,600 checked',
        ];

        // Inspection: no "successfully" anywhere
        yield 'inspection clean run' => [
            TaskResultProfile::Inspection,
            ['total' => 20, 'evaluated' => 20],
            '20 files processed',
        ];
        yield 'inspection with failures' => [
            TaskResultProfile::Inspection,
            ['total' => 20, 'evaluated' => 17, 'failed' => 3],
            '17 files processed; 3 failed',
        ];

        // Failures and skips are their own counts, never fused in
        yield 'mutation with failures' => [
            TaskResultProfile::Mutation,
            ['status' => 'completed_with_errors', 'total' => 100, 'evaluated' => 98, 'failed' => 2, 'changed' => 40],
            '40 of 100 files modified; 2 failed',
        ];
        yield 'mutation with skips appended' => [
            TaskResultProfile::Mutation,
            ['total' => 100, 'evaluated' => 90, 'skipped' => 10, 'changed' => 5],
            '5 of 90 files modified; 10 skipped',
        ];
        yield 'finder singular failure' => [
            TaskResultProfile::Finder,
            ['total' => 5, 'evaluated' => 4, 'failed' => 1, 'matched' => 2],
            '2 found of 5 checked; 1 failed',
        ];

        // System tasks: lifecycle only, and never a duration
        yield 'system completed carries no duration' => [
            TaskResultProfile::System,
            [],
            'Completed',
        ];
        yield 'system active' => [
            TaskResultProfile::System,
            ['status' => 'running'],
            'Running…',
        ];
        yield 'system completed with errors' => [
            TaskResultProfile::System,
            ['status' => 'completed_with_errors'],
            'Completed with errors',
        ];
        yield 'system failed' => [
            TaskResultProfile::System,
            ['status' => 'failed'],
            'Failed',
        ];

        // Metadata: the change is invisible, so the verb carries it
        // Job #283's exact shape: one file, one title tagged. Under the old
        // Inspection profile this rendered "1 file processed". The whole reason
        // this profile exists.
        yield 'metadata all changed uses the task verb' => [
            TaskResultProfile::Metadata,
            ['total' => 1, 'evaluated' => 1, 'changed' => 1, 'changeVerb' => 'tagged'],
            '1 file tagged',
        ];
        yield 'metadata partial keeps both numbers' => [
            TaskResultProfile::Metadata,
            ['total' => 10, 'evaluated' => 10, 'changed' => 3, 'changeVerb' => 'tagged'],
            '3 of 10 files tagged',
        ];
        // Unlike Mutation, silence is not enough here: nothing on disk differs
        // either way, so the run must say it looked and found nothing to do.
        yield 'metadata none changed says so explicitly' => [
            TaskResultProfile::Metadata,
            ['total' => 10, 'evaluated' => 10, 'changed' => 0, 'changeVerb' => 'tagged'],
            '10 files processed; no changes needed',
        ];
        yield 'metadata dry run reports the projection with the verb' => [
            TaskResultProfile::Metadata,
            ['total' => 10, 'evaluated' => 10, 'wouldChange' => 2, 'changeVerb' => 'tagged'],
            '2 of 10 files would be tagged',
        ];
        yield 'metadata falls back to "updated" when no verb is declared' => [
            TaskResultProfile::Metadata,
            ['total' => 4, 'evaluated' => 4, 'changed' => 4],
            '4 files updated',
        ];
        yield 'metadata blank verb still reads' => [
            TaskResultProfile::Metadata,
            ['total' => 4, 'evaluated' => 4, 'changed' => 4, 'changeVerb' => '   '],
            '4 files updated',
        ];
        yield 'metadata appends failures and skips like every other profile' => [
            TaskResultProfile::Metadata,
            [
                'total' => 10, 'evaluated' => 6, 'changed' => 4,
                'failed' => 2, 'skipped' => 2, 'changeVerb' => 'tagged',
            ],
            '4 of 8 files tagged; 2 failed; 2 skipped',
        ];
        // Mutation now reads changeVerb the same way Metadata does. A copy is
        // not a modification.
        yield 'mutation uses a declared change verb' => [
            TaskResultProfile::Mutation,
            ['total' => 3, 'evaluated' => 3, 'changed' => 3, 'changeVerb' => 'copied'],
            '3 files copied',
        ];
        yield 'mutation partial uses a declared change verb' => [
            TaskResultProfile::Mutation,
            ['total' => 10, 'evaluated' => 10, 'changed' => 3, 'changeVerb' => 'moved'],
            '3 of 10 files moved',
        ];
        yield 'mutation dry run uses a declared change verb' => [
            TaskResultProfile::Mutation,
            ['total' => 10, 'evaluated' => 10, 'wouldChange' => 4, 'changeVerb' => 'renamed'],
            '4 of 10 files would be renamed',
        ];
        yield 'mutation none-changed keeps processed, not the change verb' => [
            TaskResultProfile::Mutation,
            ['total' => 10, 'evaluated' => 10, 'changed' => 0, 'changeVerb' => 'copied'],
            '10 files processed',
        ];
        yield 'mutation processed verb only affects the examined half' => [
            TaskResultProfile::Mutation,
            ['total' => 10, 'evaluated' => 10, 'changed' => 0, 'processedVerb' => 'examined'],
            '10 files examined',
        ];
        yield 'active progress uses the processed verb' => [
            TaskResultProfile::Mutation,
            [
                'status' => 'running', 'total' => 100, 'evaluated' => 40,
                'processedVerb' => 'examined',
            ],
            '40 of 100 examined',
        ];
        yield 'a finder ignores a change verb' => [
            TaskResultProfile::Finder,
            ['total' => 10, 'evaluated' => 10, 'matched' => 3, 'changeVerb' => 'flagged'],
            '3 found of 10 checked',
        ];

        // Terminated-but-not-completed lifecycles read from status
        yield 'canceled system reads lifecycle not completion' => [
            TaskResultProfile::System,
            ['status' => 'canceled'],
            'Canceled',
        ];
        yield 'canceled mutation is not "no matching files"' => [
            TaskResultProfile::Mutation,
            ['status' => 'canceled', 'total' => 0, 'evaluated' => 0],
            'Canceled',
        ];
        yield 'failed run with nothing counted' => [
            TaskResultProfile::Mutation,
            ['status' => 'failed', 'total' => 0, 'evaluated' => 0],
            'Failed',
        ];
        yield 'failed run that did partial work still tallies' => [
            TaskResultProfile::Mutation,
            ['status' => 'failed', 'total' => 50, 'evaluated' => 30, 'failed' => 20, 'changed' => 30],
            '30 of 50 files modified; 20 failed',
        ];
    }

    public function testStatusesNormalizeAndNegativeCountersCannotSubtractAttempts(): void
    {
        self::assertSame('Canceled', $this->presenter->summary(\App\Tasks\Execution\Models\TaskResultProfile::Mutation, ' CANCELED ', 0, 0, 0, 0, 0, 0, 0));
        self::assertSame('1 failed', $this->presenter->summary(\App\Tasks\Execution\Models\TaskResultProfile::Inspection, 'completed', 1, -1, 1, 0, 0, 0, 0));
        self::assertSame('1 file processed', $this->presenter->summary(\App\Tasks\Execution\Models\TaskResultProfile::Inspection, 'completed', 1, 1, -1, 0, 0, 0, 0));
        self::assertSame('0 files processed', $this->presenter->summary(\App\Tasks\Execution\Models\TaskResultProfile::Inspection, 'running', 0, 0, 0, 0, 0, 0, 0));
    }

    /** A file counts in one clause, so a clause that names every file stands alone. */
    public function testNoFileCountsTwice(): void
    {
        $summary = fn(TaskResultProfile $profile, int $evaluated, int $failed, int $skipped, int $changed = 0, int $matched = 0, int $staged = 0, ?BlockedFileCounts $blocked = null, int $deferred = 0): string
            => $this->presenter->summary($profile, 'completed', 0, $evaluated, $failed, $skipped, $changed, $matched, 0, null, $deferred, $staged, $blocked);

        self::assertSame('3 staged', $summary(TaskResultProfile::Mutation, 3, 0, 0, staged: 3));
        self::assertSame('2 files processed; 3 staged', $summary(TaskResultProfile::Mutation, 5, 0, 0, staged: 3));
        self::assertSame('1 of 5 files modified; 3 staged', $summary(TaskResultProfile::Mutation, 5, 0, 0, changed: 1, staged: 3));
        self::assertSame('2 failed', $summary(TaskResultProfile::Metadata, 0, 2, 0));
        self::assertSame('4 files processed; no changes needed; 2 failed', $summary(TaskResultProfile::Metadata, 4, 2, 0));
        self::assertSame('2 failed', $summary(TaskResultProfile::Finder, 0, 2, 0));
        self::assertSame('4 checked; none found; 2 failed', $summary(TaskResultProfile::Finder, 4, 2, 0));
        self::assertSame('11 files processed; 3 blocked', $summary(TaskResultProfile::Mutation, 11, 0, 3, blocked: new BlockedFileCounts(3)));
        self::assertSame('8 files processed; 3 blocked', $summary(TaskResultProfile::Mutation, 11, 0, 0, blocked: new BlockedFileCounts(0, 3)));
        self::assertSame('1 failed; 2 blocked; 1 skipped; 1 deferred; 1 staged', $summary(TaskResultProfile::Mutation, 2, 1, 3, staged: 1, blocked: new BlockedFileCounts(1, 1), deferred: 1));
        self::assertSame('Nothing checked; 2 blocked', $summary(TaskResultProfile::Mutation, 0, 0, 2, blocked: new BlockedFileCounts(2)));
    }

    /** A task names what happened to its blocked rows in its own words, as Ask Connections to Rescan's "not rescanned". */
    public function testATaskNamesItsBlockedRowsInItsOwnWords(): void
    {
        $words = TaskResultWording::forProfile(TaskResultProfile::Inspection, resultWords: [TaskResultWording::WORD_BLOCKED => 'not rescanned']);

        self::assertSame('Nothing checked; 18 not rescanned', $this->presenter->summary(TaskResultProfile::Inspection, 'completed', 18, 0, 0, 18, 0, 0, 0, $words, 0, 0, new BlockedFileCounts(18)));
        self::assertSame('4 failed; 957 left unchanged', $this->presenter->summary(TaskResultProfile::Metadata, 'completed', 961, 0, 4, 957, 0, 0, 0, TaskResultWording::forProfile(TaskResultProfile::Metadata, 'locked', resultWords: [TaskResultWording::WORD_BLOCKED => 'left unchanged']), 0, 0, new BlockedFileCounts(957)));
    }

    /**
     * A row of a task that counts in its own noun names what it counts when its counts beside the
     * headline are all it has, as "1,100 title folders blocked", so it reads as a sentence. A task
     * that counts plain files keeps its short counts.
     */
    public function testARowOfCountsAloneNamesWhatItCounts(): void
    {
        $folders = TaskResultWording::forProfile(TaskResultProfile::Mutation, 'renamed', resultWords: ['noun' => 'title folder', 'nouns' => 'title folders'])->forUnit(ReportUnit::Title);

        self::assertSame('1,100 title folders blocked', $this->presenter->summary(TaskResultProfile::Mutation, 'completed', 1100, 1100, 0, 0, 0, 0, 0, $folders, 0, 0, new BlockedFileCounts(0, 1100)));
        self::assertSame('Nothing checked; 3 title folders deferred', $this->presenter->summary(TaskResultProfile::Mutation, 'completed', 3, 0, 0, 3, 0, 0, 0, $folders, 3));
        self::assertSame('2 of 3 title folders renamed; 1 blocked', $this->presenter->summary(TaskResultProfile::Mutation, 'completed', 3, 3, 0, 0, 2, 0, 0, $folders, 0, 0, new BlockedFileCounts(0, 1)));
        self::assertSame('Nothing checked; 2 blocked', $this->presenter->summary(TaskResultProfile::Mutation, 'completed', 0, 0, 0, 2, 0, 0, 0, null, 0, 0, new BlockedFileCounts(2)));
    }

    public function testBlockedAndStagedFilesHaveBadgesOfTheirOwn(): void
    {
        $finder = TaskResultWording::forProfile(TaskResultProfile::Finder);
        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 1, 'task_key' => 'task', 'status' => 'completed', 'result_evaluated' => 2, 'result_failed' => 1]));
        $texts = fn(?BlockedFileCounts $blocked, int $staged = 0): array => array_map(
            static fn(array $outcome): array => [$outcome['text'], $outcome['tone']],
            $this->presenter->outcomesForJob($job, TaskResultProfile::Finder, $finder, $staged, $blocked),
        );
        self::assertSame([['1 failed', BadgeTone::Danger], ['2 blocked', BadgeTone::Warning]], $texts(new BlockedFileCounts(0, 2)));
        self::assertSame([['Nothing found', BadgeTone::Muted], ['1 failed', BadgeTone::Danger], ['1 staged', BadgeTone::Muted]], $texts(null, 1));
    }

    public function testOutcomesAreOneBadgePerCountWithTheFailuresInRed(): void
    {
        $finder = TaskResultWording::forProfile(TaskResultProfile::Finder, resultWords: ['match' => 'Untracked']);
        self::assertSame([
            ['568 untracked', BadgeTone::Accent, '568 untracked of 3,602 checked; 2 failed; 195 skipped'],
            ['2 failed', BadgeTone::Danger, ''],
            ['195 skipped', BadgeTone::Muted, ''],
        ], $this->outcomes(TaskResultProfile::Finder, $finder, ['result_evaluated' => 3600, 'result_failed' => 2, 'result_skipped' => 195, 'result_matched' => 568]));
        self::assertSame(
            [['None untracked', BadgeTone::Muted, '3,600 checked; None untracked'], ['5 skipped', BadgeTone::Muted, '']],
            array_map(
                static fn(array $outcome): array => [$outcome[0], $outcome[1], str_replace('; 5 skipped', '', $outcome[2])],
                $this->outcomes(TaskResultProfile::Finder, $finder, ['result_evaluated' => 3600, 'result_skipped' => 5]),
            ),
        );
        $plain = TaskResultWording::forProfile(TaskResultProfile::Finder);
        self::assertSame('Nothing found', $this->outcomes(TaskResultProfile::Finder, $plain, ['result_evaluated' => 4])[0][0]);

        // A finder whose match word is a noun declares how a run that found none reads.
        $skips = TaskResultWording::forProfile(TaskResultProfile::Finder, resultWords: ['match' => 'Skips', 'none' => 'No skips']);
        self::assertSame(
            [['No skips', BadgeTone::Muted, '3,600 checked; No skips']],
            $this->outcomes(TaskResultProfile::Finder, $skips, ['result_evaluated' => 3600]),
        );

        $mutation = TaskResultWording::forProfile(TaskResultProfile::Mutation);
        self::assertSame(
            [['3 of 10 files modified', BadgeTone::Accent, '']],
            $this->outcomes(TaskResultProfile::Mutation, $mutation, ['result_evaluated' => 10, 'result_changed' => 3]),
        );
        self::assertSame(
            [['10 files processed', BadgeTone::Muted, '']],
            $this->outcomes(TaskResultProfile::Mutation, $mutation, ['result_evaluated' => 10]),
        );
    }

    public function testOutcomesOfARunWithNoCountsNameItsLifecycle(): void
    {
        $wording = TaskResultWording::forProfile(TaskResultProfile::Mutation);
        self::assertSame([['Canceled', BadgeTone::Muted, '']], $this->outcomes(TaskResultProfile::Mutation, $wording, ['status' => 'canceled', 'result_evaluated' => 4]));
        self::assertSame([['Failed', BadgeTone::Danger, '']], $this->outcomes(TaskResultProfile::Mutation, $wording, ['status' => 'failed']));
        self::assertSame(
            [['Nothing checked', BadgeTone::Muted, ''], ['7 skipped', BadgeTone::Muted, '']],
            $this->outcomes(TaskResultProfile::Mutation, $wording, ['result_skipped' => 7]),
        );
        self::assertSame(
            [['Completed', BadgeTone::Muted, '']],
            $this->outcomes(TaskResultProfile::System, $wording, ['result_evaluated' => 4]),
        );
    }

    /**
     * A task that works once per title counts the titles its run changed in the noun it declares,
     * and leaves out the files it read, because a title of 40 episodes is one rename.
     */
    public function testATaskThatWorksOncePerTitleCountsInItsOwnNoun(): void
    {
        $folders = TaskResultWording::forProfile(TaskResultProfile::Mutation, 'renamed', resultWords: ['noun' => 'title folder', 'nouns' => 'title folders']);
        self::assertSame('2 title folders would be renamed', $this->outcomes(TaskResultProfile::Mutation, $folders, ['result_evaluated' => 80, 'result_would_change' => 2])[0][0]);
        self::assertSame('1 title folder renamed', $this->outcomes(TaskResultProfile::Mutation, $folders, ['result_evaluated' => 80, 'result_changed' => 1])[0][0]);
        self::assertSame('2 title folders renamed', $this->outcomes(TaskResultProfile::Metadata, TaskResultWording::forProfile(TaskResultProfile::Metadata, 'renamed', resultWords: ['noun' => 'title folder', 'nouns' => 'title folders']), ['result_evaluated' => 80, 'result_changed' => 2])[0][0]);
        self::assertSame('80 files processed', $this->outcomes(TaskResultProfile::Mutation, $folders, ['result_evaluated' => 80])[0][0]);
        $series = TaskResultWording::forProfile(TaskResultProfile::Mutation, 'renamed', resultWords: ['noun' => 'series', 'nouns' => 'series']);
        self::assertSame('2 series renamed', $this->outcomes(TaskResultProfile::Mutation, $series, ['result_evaluated' => 80, 'result_changed' => 2])[0][0], 'The plural is the one declared, not the noun with an s.');
    }

    /**
     * A run that counts title folders says of how many it looked at, in a dry run and in a real one,
     * from the counts of its titles, which every run by title stores. A task whose noun names what it
     * wrote rather than its titles, such as a .plexmatch file, still counts that alone.
     */
    public function testARunThatCountsTitleFoldersSaysOfHowMany(): void
    {
        $words = static fn(string $noun, string $nouns, string $verb): TaskResultWording => TaskResultWording::forProfile(TaskResultProfile::Mutation, $verb, resultWords: ['noun' => $noun, 'nouns' => $nouns]);
        $folders = $words('title folder', 'title folders', 'renamed');

        self::assertSame('2 of 2 title folders would be renamed', $this->titleRunSummary($folders, '{"changed":2}', ['result_would_change' => 80, 'options_json' => '{"dry_run":true}']));
        self::assertSame('2 of 12 title folders would be renamed', $this->titleRunSummary($folders, '{"changed":2,"unchanged":10}', ['result_would_change' => 9, 'options_json' => '{"dry_run":true}']));
        self::assertSame('2 of 12 title folders renamed; 3 skipped', $this->titleRunSummary($folders, '{"changed":2,"unchanged":10,"skipped":3}', ['result_changed' => 9]));
        self::assertSame('1 of 1 title folder renamed', $this->titleRunSummary($folders, '{"changed":1}', ['result_changed' => 9]));
        self::assertSame('2 .plexmatch files written', $this->titleRunSummary($words('.plexmatch file', '.plexmatch files', 'written'), '{"changed":2,"unchanged":10}', ['result_changed' => 9]));
    }

    /** @param array<string, mixed> $files The run's counts of files, beside the counts of its titles in $units. */
    private function titleRunSummary(TaskResultWording $words, string $units, array $files): string
    {
        $row = ['id' => 1, 'task_key' => 'task', 'status' => 'completed', 'report_unit' => 'title', 'unit_counts_json' => $units, 'result_total' => 80, 'result_evaluated' => 80];

        return $this->presenter->summaryForJob(self::assertSucceeded(TaskJob::fromRow([...$row, ...$files])), TaskResultProfile::Mutation, $words);
    }

    /**
     * A finder whose match word is a noun counts in the singular and plural it declares, so a
     * run reads "1 skip" and "3 skips" rather than "1 skips", and "1 long track" and "3 long
     * tracks" rather than "3 long track", in its badge and in the sentence the badge's hint holds.
     */
    public function testAFinderThatCountsANounReadsItsSingularAndPlural(): void
    {
        $skips = TaskResultWording::forProfile(TaskResultProfile::Finder, resultWords: ['match' => 'Skips', 'none' => 'No skips', 'noun' => 'skip', 'nouns' => 'skips']);
        $tracks = TaskResultWording::forProfile(TaskResultProfile::Finder, resultWords: ['match' => 'Long track', 'none' => 'No long tracks', 'noun' => 'long track', 'nouns' => 'long tracks']);

        self::assertSame([['1 skip', BadgeTone::Accent, '1 skip of 3,600 checked']], $this->outcomes(TaskResultProfile::Finder, $skips, ['result_evaluated' => 3600, 'result_matched' => 1]));
        self::assertSame([['3 skips', BadgeTone::Accent, '3 skips of 3,600 checked']], $this->outcomes(TaskResultProfile::Finder, $skips, ['result_evaluated' => 3600, 'result_matched' => 3]));
        self::assertSame([['1 long track', BadgeTone::Accent, '1 long track of 12 checked']], $this->outcomes(TaskResultProfile::Finder, $tracks, ['result_evaluated' => 12, 'result_matched' => 1]));
        self::assertSame([['3 long tracks', BadgeTone::Accent, '3 long tracks of 12 checked']], $this->outcomes(TaskResultProfile::Finder, $tracks, ['result_evaluated' => 12, 'result_matched' => 3]));
        self::assertSame([['No long tracks', BadgeTone::Muted, '12 checked; No long tracks']], $this->outcomes(TaskResultProfile::Finder, $tracks, ['result_evaluated' => 12]));
    }

    /**
     * The text, tone, and hint of each outcome badge the presenter gives a job with `$row`.
     *
     * @param array<string, mixed> $row
     * @return list<array{string, BadgeTone, string}>
     */
    private function outcomes(TaskResultProfile $profile, TaskResultWording $wording, array $row): array
    {
        $job = self::assertSucceeded(TaskJob::fromRow($row + ['id' => 1, 'task_key' => 'task', 'status' => 'completed']));

        return array_map(
            static fn(array $outcome): array => [$outcome['text'], $outcome['tone'], $outcome['hint']],
            $this->presenter->outcomesForJob($job, $profile, $wording),
        );
    }
}

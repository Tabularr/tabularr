<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\Config;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\FailureCause;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Notices\NoticeKind;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\FailedTaskHealthCheck;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\System\InstallExternalToolsSystemTask;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Health\AssertsNotChecked;
use Tests\Support\InMemoryNoticeRepository;
use Tests\Support\Tasks\TaskKeys;

/**
 * Aggregated warning for failed / completed-with-errors jobs newer than the
 * stored dismissal cursor. Off setting and empty snapshots stay silent.
 */
#[AllowMockObjectsWithoutExpectations]
final class FailedTaskHealthCheckTest extends TestCase
{
    use AssertsNotChecked;

    public function testIncompleteSnapshotsProduceNoIssue(): void
    {
        $this->jobs->method('alertableFailureSnapshot')->willReturnCallback($this->localOnly(
            $this->snapshot(0, 0, 0, 0, $this->latest(1, 't', 'failed', 'Error')),
            $this->snapshot(1, 1, 1, 0, null),
        ));
        self::assertSame([], $this->check()->issues());
        self::assertSame([], $this->check()->issues());
    }

    /** The count joins the sentence without leaving its period inside the text. */
    public function testTheCountReplacesThePeriodOfTheLatestSentence(): void
    {
        $this->jobs->method('alertableFailureSnapshot')->willReturnCallback($this->localOnly($this->snapshot(
            17,
            45811,
            17,
            0,
            $this->latest(45811, 'Scan & Update', 'failed', 'Nothing to scan. None of these paths could be opened: /media/a.'),
        )));
        $this->registry->method('get')->willReturn(null);

        self::assertSame('Scan & Update: Nothing to scan, and 16 more', $this->check()->issues()[0]->message);
    }

    public function testPluralCompletedErrorsKeepTheCountAndLatestDetail(): void
    {
        $this->jobs->method('alertableFailureSnapshot')->willReturnCallback($this->localOnly($this->snapshot(
            3,
            9,
            0,
            3,
            $this->latest(9, 't', 'completed_with_errors', '  First sentence! Another sentence.  '),
        )));
        $this->registry->method('get')->willReturn(null);
        $issue = $this->check()->issues()[0];
        self::assertSame('3 tasks completed with errors', $issue->title);
        self::assertSame('t: First sentence, and 2 more', $issue->message, 'The count replaces the closing mark of the sentence.');
    }

    public function testSnippetPreservesTheBoundaryAndTruncatesLongerMessages(): void
    {
        $this->jobs->method('alertableFailureSnapshot')->willReturnCallback($this->localOnly(
            $this->snapshot(1, 1, 1, 0, $this->latest(1, 't', 'failed', str_repeat('x', 160))),
            $this->snapshot(1, 2, 1, 0, $this->latest(2, 't', 'failed', str_repeat('x', 161))),
            $this->snapshot(1, 3, 1, 0, $this->latest(3, 't', 'failed', "  No punctuation \nTrace line")),
            $this->snapshot(1, 4, 1, 0, $this->latest(4, 't', 'failed', null, 0, 8)),
        ));
        $this->registry->method('get')->willReturn(null);
        self::assertSame('t: ' . str_repeat('x', 160), $this->check()->issues()[0]->message);
        self::assertSame('t: ' . str_repeat('x', 157) . '...', $this->check()->issues()[0]->message);
        self::assertSame('t: No punctuation', $this->check()->issues()[0]->message);
        self::assertSame('t: 0 of 8 files failed', $this->check()->issues()[0]->message);
    }

    private TaskJobRepository&MockObject $jobs;
    private InMemoryNoticeRepository $dismissals;
    private TaskRegistry&MockObject $registry;
    private Config&Stub $config;

    protected function setUp(): void
    {
        $this->jobs = $this->createMock(TaskJobRepository::class);
        $this->dismissals = new InMemoryNoticeRepository();
        $this->registry = $this->createMock(TaskRegistry::class);
        $this->config = self::createStub(Config::class);
        $this->config->method('settingBool')->willReturnCallback(
            static fn(string $key): bool => $key === 'tasks.alert_on_failure',
        );
    }

    public function testOffSettingReturnsNothingWithoutTouchingTheDatabase(): void
    {
        $this->config = self::createStub(Config::class);
        $this->config->method('settingBool')->willReturn(false);
        $this->jobs->expects($this->never())->method('alertableFailureSnapshot');
        $this->registry->expects($this->never())->method('get');

        self::assertSame([], $this->check()->issues());
    }

    public function testNoRowsReturnsNothingAndDoesNotAskTheRegistry(): void
    {
        $this->jobs->method('alertableFailureSnapshot')->willReturnCallback($this->localOnly($this->snapshot(0, 0, 0, 0, null)));
        $this->registry->expects($this->never())->method('get');

        self::assertSame([], $this->check()->issues());
    }

    public function testOneFailedJobTitleAndFingerprint(): void
    {
        $this->jobs->method('alertableFailureSnapshot')->willReturnCallback($this->localOnly($this->snapshot(
            count: 1,
            maxId: 7,
            failed: 1,
            withErrors: 0,
            latest: $this->latest(7, TaskKeys::of(CleanSubtitleFiles::class), 'failed', 'ffmpeg missing'),
        )));
        $this->registry->expects($this->atLeastOnce())->method('get')->with(TaskKeys::of(CleanSubtitleFiles::class))->willReturn($this->definition(TaskKeys::of(CleanSubtitleFiles::class), 'Subtitle Cleaner'));

        $issues = $this->check()->issues();
        self::assertCount(1, $issues);
        $this->assertWarning($issues[0], 'A task failed', '7');
        self::assertSame('Subtitle Cleaner: ffmpeg missing', $issues[0]->message);
    }

    public function testOneCompletedWithErrorsTitle(): void
    {
        $this->jobs->method('alertableFailureSnapshot')->willReturnCallback($this->localOnly($this->snapshot(
            count: 1,
            maxId: 8,
            failed: 0,
            withErrors: 1,
            latest: $this->latest(8, TaskKeys::of(CleanSubtitleFiles::class), 'completed_with_errors', null, 3, 10),
        )));
        $this->registry->method('get')->willReturn(null);

        $issues = $this->check()->issues();
        self::assertCount(1, $issues);
        self::assertSame('A task completed with errors', $issues[0]->title);
        self::assertSame(TaskKeys::of(CleanSubtitleFiles::class) . ': 3 of 10 files failed', $issues[0]->message);
    }

    public function testMixedTitleUsesTheCombinedWording(): void
    {
        $this->jobs->method('alertableFailureSnapshot')->willReturnCallback($this->localOnly($this->snapshot(
            count: 5,
            maxId: 50,
            failed: 2,
            withErrors: 3,
            latest: $this->latest(50, TaskKeys::of(CleanSubtitleFiles::class), 'failed', 'boom'),
        )));
        $this->registry->method('get')->willReturn(null);

        $issues = $this->check()->issues();
        self::assertSame('5 tasks failed or completed with errors', $issues[0]->title);
        self::assertStringEndsWith(': boom, and 4 more', $issues[0]->message);
    }

    public function testPluralFailedAndPluralWithErrorsTitles(): void
    {
        $this->jobs->method('alertableFailureSnapshot')->willReturnCallback($this->localOnly($this->snapshot(
            count: 3,
            maxId: 9,
            failed: 3,
            withErrors: 0,
            latest: $this->latest(9, 'a', 'failed', 'x'),
        )));
        $this->registry->method('get')->willReturn(null);

        self::assertSame('3 tasks failed', $this->check()->issues()[0]->title);
    }

    public function testCountsOnlyJobsNewerThanTheStoredCursor(): void
    {
        $this->dismissals->seed(NoticeKind::Health, FailedTaskHealthCheck::KEY, '100');
        $this->dismissals->seed(NoticeKind::Health, FailedTaskHealthCheck::INTERNET_KEY, '40');
        $asked = [];
        $this->jobs->expects($this->exactly(2))
            ->method('alertableFailureSnapshot')
            ->willReturnCallback(function (int $sinceId, ?FailureCause $cause = null) use (&$asked): Result {
                $asked[] = [$sinceId, $cause];

                return $cause !== null ? $this->snapshot(0, 0, 0, 0, null) : $this->snapshot(
                    count: 1,
                    maxId: 101,
                    failed: 1,
                    withErrors: 0,
                    latest: $this->latest(101, TaskKeys::of(CleanSubtitleFiles::class), 'failed', 'new failure'),
                );
            });
        $this->registry->method('get')->willReturn(null);

        $issues = $this->check()->issues();
        self::assertCount(1, $issues);
        self::assertSame('A task failed', $issues[0]->title);
        self::assertSame('101', $issues[0]->fingerprint);
        self::assertStringContainsString('new failure', $issues[0]->message);
        self::assertStringNotContainsString('53', $issues[0]->title);
        self::assertSame([[100, null], [40, FailureCause::Internet]], $asked, 'Each item reads past its own cursor.');
    }

    /** A run only the internet failed is its own item, with its own key and cursor, and is not "A task failed". */
    public function testAnInternetFailureIsItsOwnItem(): void
    {
        $this->jobs->method('alertableFailureSnapshot')->willReturnCallback(
            fn(int $sinceId, ?FailureCause $cause = null): Result => $cause === FailureCause::Internet
                ? $this->snapshot(1, 12, 1, 0, $this->latest(12, TaskKeys::of(InstallExternalToolsSystemTask::class), 'failed', 'FFmpeg cannot be installed because the download server cannot be reached.'))
                : $this->snapshot(1, 11, 1, 0, $this->latest(11, TaskKeys::of(CleanSubtitleFiles::class), 'failed', 'ffmpeg missing')),
        );
        $this->registry->method('get')->willReturnCallback(fn(string $id): TaskDefinition => $this->definition($id, $id === TaskKeys::of(InstallExternalToolsSystemTask::class) ? 'Install Media Tools' : 'Subtitle Cleaner'));

        $issues = $this->check()->issues();

        self::assertCount(2, $issues);
        $this->assertWarning($issues[0], 'A task failed', '11');
        self::assertSame(FailedTaskHealthCheck::INTERNET_KEY, $issues[1]->key);
        self::assertSame('A task could not reach the internet', $issues[1]->title);
        self::assertSame(
            'Install Media Tools: FFmpeg cannot be installed because the download server cannot be reached. Check that this machine can reach the internet, then run the task again.',
            $issues[1]->message,
        );
        self::assertSame('12', $issues[1]->fingerprint);
        self::assertTrue($issues[1]->dismissable);
    }

    public function testOnlyInternetFailuresLeaveNoTaskFailedItem(): void
    {
        $this->jobs->method('alertableFailureSnapshot')->willReturnCallback(
            fn(int $sinceId, ?FailureCause $cause = null): Result => $cause === FailureCause::Internet
                ? $this->snapshot(2, 14, 2, 0, $this->latest(14, TaskKeys::of(InstallExternalToolsSystemTask::class), 'failed', 'MediaInfo cannot be installed because the download server cannot be reached.'))
                : $this->snapshot(0, 0, 0, 0, null),
        );
        $this->registry->method('get')->willReturn(null);

        $issues = $this->check()->issues();

        self::assertCount(1, $issues);
        self::assertSame('2 tasks could not reach the internet', $issues[0]->title);
        self::assertStringStartsWith(TaskKeys::of(InstallExternalToolsSystemTask::class) . ': MediaInfo cannot be installed because the download server cannot be reached, and 1 more.', $issues[0]->message);
        self::assertStringEndsWith('Check that this machine can reach the internet, then run the task again.', $issues[0]->message);
    }

    public function testEmptyErrorMessageFallsBackToFileCounters(): void
    {
        $this->jobs->method('alertableFailureSnapshot')->willReturnCallback($this->localOnly($this->snapshot(
            count: 1,
            maxId: 4,
            failed: 1,
            withErrors: 0,
            latest: $this->latest(4, TaskKeys::of(CleanSubtitleFiles::class), 'failed', '', 2, 8),
        )));
        $this->registry->method('get')->willReturn(null);

        self::assertSame(TaskKeys::of(CleanSubtitleFiles::class) . ': 2 of 8 files failed', $this->check()->issues()[0]->message);
    }

    public function testZeroCountersLeaveTheTitleStandingAlone(): void
    {
        $this->jobs->method('alertableFailureSnapshot')->willReturnCallback($this->localOnly($this->snapshot(
            count: 1,
            maxId: 4,
            failed: 1,
            withErrors: 0,
            latest: $this->latest(4, TaskKeys::of(CleanSubtitleFiles::class), 'failed', null, 0, 0),
        )));
        $this->registry->method('get')->willReturn($this->definition(TaskKeys::of(CleanSubtitleFiles::class), 'Subtitle Cleaner'));

        self::assertSame('Subtitle Cleaner', $this->check()->issues()[0]->message);
    }

    public function testUnregisteredTaskKeyFallsBackToTheSlug(): void
    {
        $this->jobs->method('alertableFailureSnapshot')->willReturnCallback($this->localOnly($this->snapshot(
            count: 1,
            maxId: 4,
            failed: 1,
            withErrors: 0,
            latest: $this->latest(4, 'retired-task', 'failed', 'gone'),
        )));
        $this->registry->expects($this->atLeastOnce())->method('get')->with('retired-task')->willReturn(null);

        self::assertSame('retired-task: gone', $this->check()->issues()[0]->message);
    }

    /** A read that fails gives one muted row for both items, so Status never says No problems detected. */
    public function testAFailedQueryGivesOneNotCheckedRow(): void
    {
        $this->jobs->method('alertableFailureSnapshot')->willReturnCallback($this->localOnly(
            Result::databaseFailure('jobs unavailable')->withCategory('TaskJobRepository'),
        ));
        $this->registry->expects($this->never())->method('get');

        self::assertNotChecked($this->check()->issues(), FailedTaskHealthCheck::KEY);
    }

    public function testTruncatesALongErrorSnippetAndDropsAStackTrace(): void
    {
        $stack = "Something exploded.\n#0 /app/foo.php(1): boom()\n#1 {main}";
        $this->jobs->method('alertableFailureSnapshot')->willReturnCallback($this->localOnly($this->snapshot(
            count: 1,
            maxId: 1,
            failed: 1,
            withErrors: 0,
            latest: $this->latest(1, 't', 'failed', $stack),
        )));
        $this->registry->method('get')->willReturn(null);

        $message = $this->check()->issues()[0]->message;
        self::assertStringContainsString('Something exploded.', $message);
        self::assertStringNotContainsString('#0', $message);
    }

    /**
     * A snapshot callback that answers the local-failure query with these results in turn, the
     * last one repeating, and the internet query with no rows.
     *
     * @param Result<array{count: int, max_id: int, failed: int, completed_with_errors: int, latest: ?array{id: int, task_key: string, status: string, error_message: ?string, result_failed: int, result_total: int}}> ...$results
     */
    private function localOnly(Result ...$results): \Closure
    {
        return function (int $sinceId, ?FailureCause $cause = null) use (&$results): Result {
            if ($cause !== null) {
                return $this->snapshot(0, 0, 0, 0, null);
            }

            return count($results) > 1 ? array_shift($results) : $results[0];
        };
    }

    /** @phpstan-impure */
    private function check(): FailedTaskHealthCheck
    {
        return new FailedTaskHealthCheck(
            $this->jobs,
            $this->dismissals,
            $this->registry,
            $this->config,
            new ResultHandler(self::createStub(LoggerInterface::class)),
        );
    }

    /**
 * @param ?array{id: int, task_key: string, status: string, error_message: ?string, result_failed: int, result_total: int} $latest
 * @return Result<array{count: int, max_id: int, failed: int, completed_with_errors: int, latest: ?array{id: int, task_key: string, status: string, error_message: ?string, result_failed: int, result_total: int}}>
 */
    private function snapshot(int $count, int $maxId, int $failed, int $withErrors, ?array $latest): Result
    {
        return Result::successWithArray(
            [
                'count'                 => $count,
                'max_id'                => $maxId,
                'failed'                => $failed,
                'completed_with_errors' => $withErrors,
                'latest'                => $latest,
            ],
            'snapshot',
            LogLevel::Debug,
        );
    }

    /**
 * @return array{id: int, task_key: string, status: string, error_message: ?string, result_failed: int, result_total: int}
 */
    private function latest(
        int $id,
        string $taskKey,
        string $status,
        ?string $error,
        int $resultFailed = 0,
        int $resultTotal = 0,
    ): array {
        return [
            'id'            => $id,
            'task_key'       => $taskKey,
            'status'        => $status,
            'error_message' => $error,
            'result_failed' => $resultFailed,
            'result_total'  => $resultTotal,
        ];
    }

    private function definition(string $id, string $label): TaskDefinition
    {
        return new TaskDefinition(
            $id,
            'App\\Tasks\\User\\Stub',
            $label,
            'desc',
            false,
            false,
            1,
            TaskDefinition::SCOPE_USER,
            [],
            [],
        );
    }

    private function assertWarning(HealthIssue $issue, string $title, string $fingerprint): void
    {
        self::assertSame(FailedTaskHealthCheck::KEY, $issue->key);
        self::assertSame(HealthSeverity::Warning, $issue->severity);
        self::assertTrue($issue->dismissable);
        self::assertSame($title, $issue->title);
        self::assertSame($fingerprint, $issue->fingerprint);
        self::assertSame(FailedTaskHealthCheck::DASHBOARD_PATH, $issue->actionUrl);
        self::assertSame('Show Errors', $issue->actionLabel);
    }
}

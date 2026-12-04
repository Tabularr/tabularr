<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Models;

use App\Tasks\Jobs\TaskJob;
use App\Web\Models\TaskRunGroup;
use PHPUnit\Framework\TestCase;

final class TaskRunGroupTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    public function testAdjacentRunsThatFailedTheSameWayShareOneRowHeadedByTheNewest(): void
    {
        $groups = $this->group([
            $this->job(30, 'remove-subs', 'failed', 'Timed out'),
            $this->job(29, 'remove-subs', 'failed', 'Timed out'),
            $this->job(28, 'remove-subs', 'failed', 'Timed out'),
        ]);

        self::assertCount(1, $groups);
        self::assertTrue($groups[0]->isGroup());
        self::assertSame(3, $groups[0]->count());
        self::assertSame(30, $groups[0]->head()->id);
        self::assertSame([30, 29, 28], $groups[0]->jobIds());
        self::assertSame([29, 28], array_map(static fn(TaskJob $job): int => $job->id, $groups[0]->others()));
    }

    public function testARunThatDiffersInTaskStatusMessageOrDryRunStaysOnItsOwn(): void
    {
        $groups = $this->group([
            $this->job(10, 'remove-subs', 'failed', 'Timed out'),
            $this->job(9, 'remux', 'failed', 'Timed out'),
            $this->job(8, 'remux', 'completed_with_errors', 'Timed out'),
            $this->job(7, 'remux', 'completed_with_errors', 'Permission denied'),
            $this->job(6, 'remux', 'completed_with_errors', 'Permission denied', dryRun: true),
        ]);

        self::assertSame([[10], [9], [8], [7], [6]], $this->ids($groups));
    }

    public function testOnlyAdjacentRunsGroup(): void
    {
        $groups = $this->group([
            $this->job(5, 'remux', 'failed', 'Timed out'),
            $this->job(4, 'remux', 'failed', 'Timed out'),
            $this->job(3, 'scan', 'failed', 'Disk gone'),
            $this->job(2, 'remux', 'failed', 'Timed out'),
        ]);

        self::assertSame([[5, 4], [3], [2]], $this->ids($groups));
    }

    public function testRunsWithoutAnErrorOrAMessageNeverGroup(): void
    {
        $groups = $this->group([
            $this->job(5, 'scan', 'completed', ''),
            $this->job(4, 'scan', 'completed', ''),
            $this->job(3, 'scan', 'canceled', 'Canceled'),
            $this->job(2, 'scan', 'canceled', 'Canceled'),
            $this->job(1, 'scan', 'failed', ''),
            $this->job(0, 'scan', 'failed', ''),
        ]);

        self::assertSame([[5], [4], [3], [2], [1], [0]], $this->ids($groups));
    }

    public function testTheMessageComparedIsTheOneTheCallerShows(): void
    {
        $jobs = [
            $this->job(3, 'remove-subs', 'failed', '1 file failed (0 checked of 1).'),
            $this->job(2, 'remove-subs', 'failed', '2 files failed (0 checked of 2).'),
            $this->job(1, 'remove-subs', 'failed', '1 file failed (0 checked of 1).'),
        ];
        $reasons = [3 => 'Timed out', 2 => 'Timed out', 1 => 'Permission denied'];

        $groups = TaskRunGroup::adjacent($jobs, static fn(TaskJob $job): string => $reasons[$job->id]);

        self::assertSame([[3, 2], [1]], $this->ids($groups));
    }

    public function testAGroupReadsAsReviewedOnlyWhenEveryRunIs(): void
    {
        [$mixed] = $this->group([
            $this->job(2, 'remux', 'failed', 'Timed out', reviewed: true),
            $this->job(1, 'remux', 'failed', 'Timed out'),
        ]);
        [$reviewed] = $this->group([
            $this->job(2, 'remux', 'failed', 'Timed out', reviewed: true),
            $this->job(1, 'remux', 'failed', 'Timed out', reviewed: true),
        ]);

        self::assertFalse($mixed->allReviewed());
        self::assertTrue($reviewed->allReviewed());
    }

    public function testAnEmptyPageHasNoRows(): void
    {
        self::assertSame([], $this->group([]));
    }

    /**
     * @param list<TaskJob> $jobs
     * @return list<TaskRunGroup>
     */
    private function group(array $jobs): array
    {
        return TaskRunGroup::adjacent($jobs, static fn(TaskJob $job): string => (string) $job->errorMessage);
    }

    /**
     * @param list<TaskRunGroup> $groups
     * @return list<list<int>>
     */
    private function ids(array $groups): array
    {
        return array_map(static fn(TaskRunGroup $group): array => $group->jobIds(), $groups);
    }

    private function job(int $id, string $taskKey, string $status, string $message, bool $dryRun = false, bool $reviewed = false): TaskJob
    {
        return self::assertSucceeded(TaskJob::fromRow([
            'id' => $id,
            'task_key' => $taskKey,
            'status' => $status,
            'error_message' => $message === '' ? null : $message,
            'options_json' => $dryRun ? '{"dry_run":true}' : '{}',
            'reviewed_at' => $reviewed ? '2026-10-16 12:30:00' : null,
            'review_source' => $reviewed ? 'manual' : null,
        ]));
    }
}

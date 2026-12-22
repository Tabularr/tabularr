<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Housekeeping;

use App\Config\Config;
use App\Tasks\Housekeeping\TaskResultRetention;
use App\Tasks\Jobs\TaskJob;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/**
 * Pins when the monitor reads a run's skipped and unchanged files as cleared, and the counts it
 * shows for them then.
 *
 * Mirrors: src/Tasks/Housekeeping/TaskResultRetention.php
 */
final class TaskResultRetentionTest extends TestCase
{
    use AssertsResults;

    private const int NOW = 1_800_000_000;

    /** @return iterable<string, array{array<string, mixed>, bool, int, bool}> */
    public static function runs(): iterable
    {
        $daysAgo = static fn(int $days): string => gmdate('Y-m-d H:i:s', self::NOW - $days * 86400);
        yield 'finished past the cutoff' => [['status' => 'completed', 'finished_at' => $daysAgo(31)], true, 30, true];
        yield 'finished inside the cutoff' => [['status' => 'completed', 'finished_at' => $daysAgo(29)], true, 30, false];
        yield 'pruning turned off' => [['status' => 'completed', 'finished_at' => $daysAgo(90)], false, 30, false];
        yield 'terminal with no finished_at' => [['status' => 'failed', 'finished_at' => null, 'updated_at' => $daysAgo(31)], true, 30, true];
        yield 'still running' => [['status' => 'running', 'finished_at' => null, 'updated_at' => $daysAgo(90)], true, 30, false];
        yield 'a shorter period' => [['status' => 'canceled', 'finished_at' => $daysAgo(8)], true, 7, true];
    }

    /** @param array<string, mixed> $row */
    #[DataProvider('runs')]
    public function testARunsNoopsAreClearedOncePastTheCutoff(array $row, bool $enabled, int $days, bool $cleared): void
    {
        self::assertSame($cleared, $this->retention($enabled, $days)->noopsCleared($this->job($row), self::NOW));
    }

    public function testTheCutoffMatchesThePrunersTimestampText(): void
    {
        self::assertSame(gmdate('Y-m-d H:i:s', self::NOW - 30 * 86400), TaskResultRetention::cutoff(30, self::NOW));
        self::assertSame([30, 0], [$this->retention(true, 30)->noopDays(), $this->retention(false, 30)->noopDays()]);
    }

    /** The cleared tabs read the job's counts, and the tabs still listed keep their own. */
    public function testClearedTabsReadTheJobsCounts(): void
    {
        $job = $this->job([
            'status' => 'completed', 'result_total' => 100, 'result_evaluated' => 80,
            'result_skipped' => 15, 'result_failed' => 5,
        ]);

        self::assertSame(
            ['all' => 100, 'changed' => 6, 'unchanged' => 70, 'staged' => 4, 'skipped' => 15, 'failed' => 5],
            TaskResultRetention::countsAfterNoopPrune($job, ['all' => 15, 'changed' => 6, 'unchanged' => 0, 'staged' => 4, 'skipped' => 0, 'failed' => 5]),
        );
    }

    /**
     * A Finder's related files stay listed after the prune, as its changed files do, so they are
     * not counted a second time under Unchanged, and no file counts under two tabs.
     */
    public function testAFindersRelatedFilesAreNotCountedAgainAsUnchanged(): void
    {
        $job = $this->job(['status' => 'completed', 'result_total' => 10, 'result_evaluated' => 10]);

        $counts = TaskResultRetention::countsAfterNoopPrune($job, ['all' => 5, 'changed' => 2, 'related' => 3, 'unchanged' => 0]);

        self::assertSame([2, 3, 5], [$counts['changed'], $counts['related'], $counts['unchanged']]);
    }

    /** A job whose own counts lag behind its list keeps the larger count. */
    public function testAListedCountAboveTheJobsCountStands(): void
    {
        $counts = TaskResultRetention::countsAfterNoopPrune(
            $this->job(['status' => 'completed']),
            ['all' => 3, 'changed' => 1, 'unchanged' => 1, 'skipped' => 1],
        );

        self::assertSame([3, 1, 1], [$counts['all'], $counts['unchanged'], $counts['skipped']]);
    }

    private function retention(bool $enabled, int $days): TaskResultRetention
    {
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturnMap([['tasks.prune.enabled', $enabled]]);
        $config->method('settingInt')->willReturnMap([['tasks.prune.noop_age_days', $days]]);

        return new TaskResultRetention($config);
    }

    /** @param array<string, mixed> $row */
    private function job(array $row): TaskJob
    {
        return self::assertSucceeded(TaskJob::fromRow($row + [
            'id' => 1, 'task_key' => 'test', 'created_at' => '2020-01-01 00:00:00', 'updated_at' => '2020-01-01 00:00:00',
        ]));
    }
}

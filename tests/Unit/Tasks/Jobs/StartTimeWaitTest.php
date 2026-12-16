<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Jobs;

use App\Config\SettingsRegistry;
use App\Core\Utils\DbClock;
use App\Tasks\Jobs\StartTimeWait;
use App\Tasks\Jobs\TaskJob;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/**
 * Which queued runs wait for a start time set on them, which no place that shows what runs now
 * shows, and when the first of them starts.
 */
final class StartTimeWaitTest extends TestCase
{
    use AssertsResults;

    private const int NOW = 1_800_000_000;

    /** Only a queued run whose start time is still ahead, and not farther than any launch waits, waits for it. */
    public function testOnlyAQueuedRunWithAStartTimeStillAheadWaits(): void
    {
        self::assertSame(self::NOW + 600, StartTimeWait::startsAt($this->job(1, 'queued', self::NOW + 600), self::NOW));
        self::assertTrue(StartTimeWait::holds($this->job(1, 'queued', self::NOW + SettingsRegistry::TASK_LAUNCH_DELAY_LIMIT_SECONDS), self::NOW));

        self::assertFalse(StartTimeWait::holds($this->job(1, 'queued'), self::NOW), 'A run that waits behind another run has no start time.');
        self::assertFalse(StartTimeWait::holds($this->job(1, 'queued', self::NOW), self::NOW), 'A run whose start time has come is due.');
        self::assertFalse(StartTimeWait::holds($this->job(1, 'queued', self::NOW - 60), self::NOW));
        self::assertFalse(StartTimeWait::holds($this->job(1, 'queued', self::NOW + SettingsRegistry::TASK_LAUNCH_DELAY_LIMIT_SECONDS + 1), self::NOW), 'The queue starts a run the clock left far ahead at once.');
        self::assertFalse(StartTimeWait::holds($this->job(1, 'running', self::NOW + 600), self::NOW), 'A run that works waits for nothing.');
    }

    public function testTheRunsWithoutWaitsKeepTheirOrderAndTheNextStartIsTheFirst(): void
    {
        $jobs = [
            $this->job(1, 'queued', self::NOW + 900),
            $this->job(2, 'running'),
            $this->job(3, 'queued', self::NOW + 300),
            $this->job(4, 'queued'),
        ];

        self::assertSame([2, 4], array_map(static fn(TaskJob $job): int => $job->id, StartTimeWait::withoutWaits($jobs, self::NOW)));
        self::assertSame(300_000, StartTimeWait::msUntilNextStart($jobs, self::NOW));
        self::assertSame(0, StartTimeWait::msUntilNextStart([$this->job(2, 'running')], self::NOW));
    }

    /** The queue claims by the opposite of the condition every page leaves a waiting run out by, so the two never disagree. */
    public function testTheQueueAndThePagesShareOneCondition(): void
    {
        self::assertStringContainsString("not_before > CURRENT_TIMESTAMP AND not_before <= datetime('now', '+" . SettingsRegistry::TASK_LAUNCH_DELAY_LIMIT_SECONDS . " seconds')", StartTimeWait::aheadSql());
        self::assertSame("(not_before IS NULL OR not_before <= CURRENT_TIMESTAMP OR not_before > datetime('now', '+" . SettingsRegistry::TASK_LAUNCH_DELAY_LIMIT_SECONDS . " seconds'))", StartTimeWait::overSql());
    }

    private function job(int $id, string $status, ?int $notBefore = null): TaskJob
    {
        return self::assertSucceeded(TaskJob::fromRow([
            'id' => $id,
            'task_key' => 'abcd1234',
            'status' => $status,
            'not_before' => $notBefore === null ? null : DbClock::fromTimestamp($notBefore),
            'created_at' => DbClock::fromTimestamp(self::NOW - 3600),
        ]));
    }
}

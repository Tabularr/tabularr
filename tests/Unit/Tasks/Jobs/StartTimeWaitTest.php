<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Jobs;

use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;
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

    /**
     * The pages decide by PHP's clock and the queue by SQLite's CURRENT_TIMESTAMP, so the two must
     * agree to the second at each edge of a wait: the second before its start, the start itself,
     * the second after, and the same three seconds at the farthest start any launch waits for. The
     * stored start is naive UTC, so a time zone far from UTC, or one that changes for daylight
     * saving, changes neither side.
     *
     * The two clocks do not tick together. Windows gives SQLite a clock that it advances only every
     * few milliseconds, and gives PHP a precise one, so SQLite still reads the second before for a
     * moment after PHP's second has begun. The answers are therefore kept only when both clocks read
     * the same second before and after them, and are read again otherwise.
     */
    public function testTheDatabaseAndThePagesAgreeToTheSecondInEveryTimeZone(): void
    {
        $zone = date_default_timezone_get();
        $db = new \SQLite3(':memory:');
        try {
            foreach (['Pacific/Kiritimati', 'Pacific/Pago_Pago', 'America/St_Johns', 'Australia/Lord_Howe', 'UTC'] as $timeZone) {
                date_default_timezone_set($timeZone);
                foreach ([-2, -1, 0, 1, 2, 600, SettingsRegistry::TASK_LAUNCH_DELAY_LIMIT_SECONDS - 1, SettingsRegistry::TASK_LAUNCH_DELAY_LIMIT_SECONDS, SettingsRegistry::TASK_LAUNCH_DELAY_LIMIT_SECONDS + 1] as $offset) {
                    do {
                        $now = time();
                        $began = self::secondOf($db);
                        $notBefore = DbClock::fromTimestamp($now + $offset);
                        $sql = "SELECT CASE WHEN " . str_replace('not_before', "'{$notBefore}'", str_replace('status', "'queued'", StartTimeWait::aheadSql())) . " THEN 1 ELSE 0 END";
                        $ahead = $db->querySingle($sql) === 1;
                        $over = $db->querySingle('SELECT CASE WHEN ' . str_replace('not_before', "'{$notBefore}'", StartTimeWait::overSql()) . ' THEN 1 ELSE 0 END') === 1;
                        $due = $db->querySingle('SELECT CASE WHEN ' . str_replace('not_before', "'{$notBefore}'", str_replace('status', "'queued'", StartTimeWait::dueSql())) . ' THEN 1 ELSE 0 END') === 1;
                    } while ([$began, self::secondOf($db), time()] !== [$now, $now, $now]);

                    $holds = StartTimeWait::holds($this->job(1, 'queued', $now + $offset), $now);
                    self::assertSame($holds, $ahead, "{$timeZone}, {$offset} seconds ahead: the page and the database disagree.");
                    self::assertSame(!$holds, $over, "{$timeZone}, {$offset} seconds ahead: the queue claims what the page hides, or the reverse.");
                    self::assertSame(!$holds, $due, "{$timeZone}, {$offset} seconds ahead: a list of the runs due now disagrees with the page.");
                }
            }
        } finally {
            date_default_timezone_set($zone);
            $db->close();
        }
    }

    /**
     * A wait across a daylight saving change, read in a zone that changes, ends at the same second
     * as in UTC, because the stored start and both clocks are UTC: a run queued an hour before the
     * spring and the fall change of New York starts 3600 seconds later, neither an hour early nor late.
     */
    public function testAWaitAcrossADaylightSavingChangeEndsAtItsSecond(): void
    {
        $zone = date_default_timezone_get();
        try {
            date_default_timezone_set('America/New_York');
            foreach ([strtotime('2026-03-08 07:00:00 UTC'), strtotime('2026-11-01 06:00:00 UTC')] as $change) {
                self::assertIsInt($change);
                $queued = $change - 1800;
                $job = $this->job(1, 'queued', $queued + 3600);

                self::assertSame($queued + 3600, StartTimeWait::startsAt($job, $queued));
                self::assertTrue(StartTimeWait::holds($job, $queued + 3599));
                self::assertFalse(StartTimeWait::holds($job, $queued + 3600));
                self::assertSame(3_600_000, StartTimeWait::msUntilNextStart([$job], $queued));
            }
        } finally {
            date_default_timezone_set($zone);
        }
    }

    /** The second that SQLite's CURRENT_TIMESTAMP reads now, as a Unix timestamp. */
    private static function secondOf(\SQLite3 $db): int
    {
        return Cast::toInt($db->querySingle("SELECT CAST(strftime('%s', 'now') AS INTEGER)"));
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

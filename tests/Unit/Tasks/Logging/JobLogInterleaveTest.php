<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Logging;

use App\Tasks\Logging\JobLogInterleave;
use PHPUnit\Framework\TestCase;

/**
 * The background runner's lines and the worker's flush read as one log, in the order they
 * were written, with each side's own order kept.
 */
final class JobLogInterleaveTest extends TestCase
{
    private const string RUNNER_WAIT = '[NOTICE] 2026-10-11 14:05:10.500 +00:00: [TaskStallDuty] Task #16 is waiting for /media to answer.';
    private const string RUNNER_ANSWER = '[NOTICE] 2026-10-11 14:07:00.000 +00:00: [TaskStallDuty] /media answers again, so task #16 goes on.';

    public function testTheRunnersLinesSitAmongTheWorkersByTime(): void
    {
        $worker = implode("\n", [
            '[INFO] 2026-10-11 14:05:00.000 +00:00: Worker started.',
            '[NOTICE] 2026-10-11 14:06:33.006 +00:00: MediaInfo timed out on a.mkv.',
            '[INFO] 2026-10-11 14:07:01.000 +00:00: Completed: 24 checked.',
        ]);

        $merged = JobLogInterleave::merge(self::RUNNER_WAIT . "\n" . self::RUNNER_ANSWER, $worker);

        self::assertSame([
            '[INFO] 2026-10-11 14:05:00.000 +00:00: Worker started.',
            self::RUNNER_WAIT,
            '[NOTICE] 2026-10-11 14:06:33.006 +00:00: MediaInfo timed out on a.mkv.',
            self::RUNNER_ANSWER,
            '[INFO] 2026-10-11 14:07:01.000 +00:00: Completed: 24 checked.',
        ], explode("\n", $merged));
    }

    /** Times in different offsets compare as instants, and a fraction orders lines in one second. */
    public function testOffsetsAndFractionsCompareAsInstants(): void
    {
        $worker = "[INFO] 2026-10-11 07:05:10.400 -07:00: before\n[INFO] 2026-10-11 07:05:10.600 -07:00: after";

        self::assertSame(
            ['[INFO] 2026-10-11 07:05:10.400 -07:00: before', self::RUNNER_WAIT, '[INFO] 2026-10-11 07:05:10.600 -07:00: after'],
            explode("\n", JobLogInterleave::merge(self::RUNNER_WAIT, $worker)),
        );
    }

    /** A line with no timestamp, such as a file log, stays under the entry before it. */
    public function testALineWithoutATimeStaysWithItsEntry(): void
    {
        $worker = "[INFO] 2026-10-11 14:05:00.000 +00:00: file log follows\n  ffmpeg said this\n  and this\n[INFO] 2026-10-11 14:06:00.000 +00:00: next";

        self::assertSame(
            ['[INFO] 2026-10-11 14:05:00.000 +00:00: file log follows', '  ffmpeg said this', '  and this', self::RUNNER_WAIT, '[INFO] 2026-10-11 14:06:00.000 +00:00: next'],
            explode("\n", JobLogInterleave::merge(self::RUNNER_WAIT, $worker)),
        );
    }

    /** Each side keeps its own order, even where its times run backwards. */
    public function testEachSideKeepsItsOwnOrder(): void
    {
        $worker = "[INFO] 2026-10-11 14:09:00.000 +00:00: late first\n[INFO] 2026-10-11 14:01:00.000 +00:00: early second";

        $merged = explode("\n", JobLogInterleave::merge(self::RUNNER_WAIT, $worker));

        self::assertLessThan(array_search('[INFO] 2026-10-11 14:01:00.000 +00:00: early second', $merged, true), array_search('[INFO] 2026-10-11 14:09:00.000 +00:00: late first', $merged, true));
        self::assertCount(3, $merged);
    }

    public function testAnEmptySideLeavesTheOtherAsItIs(): void
    {
        self::assertSame("a\nb", JobLogInterleave::merge('', "a\nb"));
        self::assertSame("a\nb", JobLogInterleave::merge("a\nb", '  '));
    }

    public function testEntriesOfKeepsOnlyTheNamedCategory(): void
    {
        $stored = implode("\n", [
            '[INFO] 2026-10-11 14:00:00.000 +00:00: [job=16 pid=1 seq=1] [TaskWorkerService] an earlier attempt',
            self::RUNNER_WAIT,
            '[INFO] 2026-10-11 14:06:00.000 +00:00: mentions [TaskStallDuty] mid-line',
        ]);

        self::assertSame(self::RUNNER_WAIT, JobLogInterleave::entriesOf($stored, 'TaskStallDuty'));
    }
}

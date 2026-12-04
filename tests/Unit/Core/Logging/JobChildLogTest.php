<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use App\Core\Logging\JobChildLog;
use App\Core\Logging\LiveLogSink;
use App\Core\Logging\LogRecord;
use App\Core\Logging\TaskLogCapture;
use App\Core\Models\LogLevel;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\FullDiskStream;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A job's child processes keep their lines for its saved log in {@see JobChildLog}, and the
 * job's own process merges them in by time, through {@see TaskLogCapture}.
 */
final class JobChildLogTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testEntriesComeBackInOrderAndATakeEmptiesTheFile(): void
    {
        $log = new JobChildLog($this->createTemporaryDirectory('child-log'));
        $log->append(7, 1.5, 'first');
        $log->append(7, 2.5, "two\nlines");
        $log->append(8, 3.0, 'another job');

        self::assertSame([[1.5, 'first'], [2.5, "two\nlines"]], $log->take(7));
        self::assertSame([], $log->take(7));

        $log->append(7, 4.0, 'after the save');
        self::assertSame([[4.0, 'after the save']], $log->take(7));
        self::assertSame([[3.0, 'another job']], $log->take(8));
    }

    /** A second process appends through its own handle, as each child does. */
    public function testEveryChildAppendsToTheSameFile(): void
    {
        $directory = $this->createTemporaryDirectory('child-log');
        $lane = new JobChildLog($directory);
        $worker = new JobChildLog($directory);
        $lane->append(7, 1.0, 'lane');
        $worker->append(7, 2.0, 'worker');
        $lane->append(7, 3.0, 'lane again');

        self::assertSame([[1.0, 'lane'], [2.0, 'worker'], [3.0, 'lane again']], (new JobChildLog($directory))->take(7));
    }

    /**
     * A child takes its time before the lock, so a child that waited for the lock appends after
     * one that came later. The take puts them back in time order, and lines written at the same
     * moment keep the order they were appended in.
     */
    public function testATakeReturnsTheEntriesInTimeOrderWhateverOrderTheyWereAppendedIn(): void
    {
        $directory = $this->createTemporaryDirectory('child-log');
        $lane = new JobChildLog($directory);
        $worker = new JobChildLog($directory);
        $worker->append(7, 2.0, 'worker, which got the lock first');
        $lane->append(7, 1.0, 'lane, which waited for it');
        $lane->append(7, 2.0, 'lane at the same moment');
        $worker->append(7, 3.0, 'worker again');

        self::assertSame([
            [1.0, 'lane, which waited for it'],
            [2.0, 'worker, which got the lock first'],
            [2.0, 'lane at the same moment'],
            [3.0, 'worker again'],
        ], (new JobChildLog($directory))->take(7));
    }

    public function testLinesPastTheLimitAreLeftOutWithOneLineThatSaysSo(): void
    {
        $log = new JobChildLog($this->createTemporaryDirectory('child-log'), 400);
        for ($i = 1; $i <= 40; $i++) {
            $log->append(7, (float) $i, 'line ' . $i);
        }

        $entries = $log->take(7);
        $lines = array_column($entries, 1);
        $cut = array_values(array_filter($lines, static fn(string $line): bool => str_contains($line, 'left out')));
        self::assertCount(1, $cut, 'one closing line, however many lines were left out');
        self::assertSame(end($lines), $cut[0]);
        self::assertSame('line 1', $lines[0]);
        self::assertLessThan(40, count($lines));
    }

    /** A child's records for its job go to the file, and the rest stay with the process. */
    public function testAChildKeepsItsJobsLinesInTheFile(): void
    {
        $directory = $this->createTemporaryDirectory('child-log');
        $child = new TaskLogCapture();
        $child->useChildLog(new JobChildLog($directory), 7);
        $child->write($this->record('for the job', 7));
        $child->write($this->record('before any job', 0));

        self::assertSame(['[INFO] 2026-11-12 05:44:22.100 +00:00: [job=7 pid=0 seq=0] for the job'], array_column((new JobChildLog($directory))->take(7), 1));
        self::assertSame('[INFO] 2026-11-12 05:44:22.100 +00:00: before any job', $child->flushJobLogBuffer());
    }

    public function testAChildsAppendedLineGoesToTheFileWhileItRunsForItsJob(): void
    {
        $directory = $this->createTemporaryDirectory('child-log');
        $child = new TaskLogCapture();
        $child->useChildLog(new JobChildLog($directory), 7);
        $previous = getenv('TASK_JOB_ID');
        putenv('TASK_JOB_ID=7');
        try {
            $child->appendJobLogLine('a marker');
        } finally {
            putenv($previous === false ? 'TASK_JOB_ID' : 'TASK_JOB_ID=' . $previous);
        }

        self::assertSame([[ 'a marker']], array_map(static fn(array $entry): array => [$entry[1]], (new JobChildLog($directory))->take(7)));
        self::assertNull($child->flushJobLogBuffer());
    }

    /** A process started for no job keeps every line, even one that names a job. */
    public function testAProcessStartedForNoJobKeepsItsLines(): void
    {
        $directory = $this->createTemporaryDirectory('child-log');
        $worker = new TaskLogCapture();
        $worker->useChildLog(new JobChildLog($directory), 0);
        $worker->write($this->record('its own job', 7));

        self::assertSame('[INFO] 2026-11-12 05:44:22.100 +00:00: [job=7 pid=0 seq=0] its own job', $worker->flushJobLogBuffer(7));
    }

    /** The saved log holds the job's lines and its children's in the order they were written. */
    public function testTheSaveMergesTheChildrensLinesByTime(): void
    {
        $directory = $this->createTemporaryDirectory('child-log');
        $worker = new TaskLogCapture();
        $worker->useChildLog(new JobChildLog($directory), 0);
        $children = new JobChildLog($directory);

        $children->append(7, microtime(true), 'child first');
        usleep(2000);
        $worker->appendJobLogLine('worker second');
        usleep(2000);
        $children->append(7, microtime(true), 'child third');
        usleep(2000);
        $worker->appendJobLogLine('worker fourth');
        $children->append(7, microtime(true) + 60, 'child last');

        self::assertSame("child first\nworker second\nchild third\nworker fourth\nchild last", $worker->flushJobLogBuffer(7));
        self::assertNull($worker->flushJobLogBuffer(7), 'a save takes the lines it saved');
    }

    public function testASaveWithOnlyChildrensLinesStillSavesThem(): void
    {
        $directory = $this->createTemporaryDirectory('child-log');
        $worker = new TaskLogCapture();
        $worker->useChildLog(new JobChildLog($directory), 0);
        (new JobChildLog($directory))->append(7, 1.0, 'only a child wrote');

        self::assertSame('only a child wrote', $worker->flushJobLogBuffer(7));
    }

    /** The run's end removes the file with the live log, as the run that took it last leaves it empty. */
    public function testTheRunsEndRemovesTheFile(): void
    {
        $directory = $this->createTemporaryDirectory('child-log');
        $log = new JobChildLog($directory);
        $log->append(7, 1.0, 'a line');
        $log->take(7);
        self::assertFileExists($log->path(7));

        (new LiveLogSink(new SystemMonotonicClock(), $directory))->end(7);

        self::assertFileDoesNotExist($log->path(7));
    }

    /** A full disk loses the line, and no notice reaches the error handler that ends the child. */
    public function testAWriteToAFullDiskRaisesNothing(): void
    {
        $log = new JobChildLog(FullDiskStream::SCHEME . '://live');

        $reached = FullDiskStream::diagnosticsDuring(static function () use ($log): void {
            $log->append(7, 1.0, 'one');
            $log->append(7, 2.0, 'two');
        });

        self::assertSame([], $reached);
        self::assertFalse(FullDiskStream::locked());
    }

    private function record(string $message, int $jobId): LogRecord
    {
        return new LogRecord(LogLevel::Info, $message, '2026-11-12 05:44:22.100 +00:00', jobId: $jobId);
    }
}

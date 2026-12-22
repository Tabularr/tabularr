<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use App\Config\SettingsRegistry;
use App\Core\Logging\LiveLogSink;
use App\Core\Logging\LogRecord;
use App\Core\Models\LogLevel;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\FullDiskStream;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** The live file a viewer follows: one per job, debug while watched, gone when the run ends. */
final class LiveLogSinkTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = $this->createTemporaryDirectory('live-sink');
    }

    public function testAJobsRecordsGoToItsOwnFileAndOthersGoNowhere(): void
    {
        $sink = new LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->directory);
        $sink->write(self::record(5, 'first'));
        $sink->write(self::record(0, 'outside a job'));
        $sink->write(self::record(6, 'another job'));

        self::assertSame("[INFO] 2026-10-08 10:00:00.000 -07:00: [job=5 pid=42 seq=1] first" . PHP_EOL, (string) file_get_contents($sink->logFile(5)));
        self::assertStringContainsString('another job', (string) file_get_contents($sink->logFile(6)));
        self::assertSame(['job-5.log', 'job-6.log'], self::names($this->directory));
    }

    /** A cached detail answer expires at the elapsed recheck boundary. */
    public function testDetailRecheckUsesMonotonicElapsedTimeFromZero(): void
    {
        $clock = new \Tests\Support\Clock\SettableMonotonicClock(0.0);
        $sink = new LiveLogSink($clock, $this->directory, currentJobId: static fn(): int => 5);
        self::assertFalse($sink->detailActive());
        $sink->watch(5);
        $clock->advance(SettingsRegistry::LIVE_LOG_WATCH_RECHECK_SECONDS - 0.01);
        self::assertFalse($sink->detailActive());
        $clock->advance(0.01);
        self::assertTrue($sink->detailActive());
    }

    /**
     * The mark that a run works is touched at most once in its interval, because the logger
     * marks it for every line, and it is removed with the rest of the run's live files.
     */
    public function testTheActiveMarkIsTouchedOncePerIntervalAndEndsWithTheRun(): void
    {
        $clock = new \Tests\Support\Clock\SettableMonotonicClock(100.0);
        $sink = new LiveLogSink($clock, $this->directory, currentJobId: static fn(): int => 5);

        $sink->markActive();
        self::assertFileExists($sink->activeFile(5));
        self::assertTrue(touch($sink->activeFile(5), 1_000_000));
        $clock->advance(SettingsRegistry::RUN_WORKER_ACTIVITY_MARK_SECONDS - 0.01);
        $sink->markActive();
        clearstatcache();
        self::assertSame(1_000_000, filemtime($sink->activeFile(5)), 'a mark inside the interval touches nothing');
        $clock->advance(0.01);
        $sink->markActive();
        clearstatcache();
        self::assertGreaterThan(1_000_000, filemtime($sink->activeFile(5)));

        $sink->end(5);
        self::assertFileDoesNotExist($sink->activeFile(5));
        $clock->advance(SettingsRegistry::RUN_WORKER_ACTIVITY_MARK_SECONDS);
        $sink->markActive();
        self::assertFileDoesNotExist($sink->activeFile(5), 'an ended run is not marked again');
    }

    /**
     * The run's last active time, which the log viewer and the runner's check for a run that went
     * silent both read, is the latest of its row's last write, its mark, and its live file. A run
     * that writes only debug lines, which no file holds, reads as active by its mark, and a run that
     * writes nothing, its row and its files left alone for minutes, reads as quiet since the last of them.
     */
    public function testTheLastActiveTimeIsTheLatestOfTheRowTheMarkAndTheLiveFile(): void
    {
        $clock = new \Tests\Support\Clock\SettableMonotonicClock(100.0);
        $sink = new LiveLogSink($clock, $this->directory, currentJobId: static fn(): int => 5);
        $tenMinutesAgo = time() - 600;
        $rowWritten = gmdate('Y-m-d H:i:s', $tenMinutesAgo);

        self::assertSame(0, $sink->lastActiveAt(5, ''), 'nothing to read');
        self::assertSame($tenMinutesAgo, $sink->lastActiveAt(5, $rowWritten), 'a run that wrote only its row');

        // Debug lines reach no file, but each line logged marks the run.
        self::assertTrue(touch($sink->logFile(5), $tenMinutesAgo - 60));
        $sink->markActive();
        self::assertEqualsWithDelta(time(), $sink->lastActiveAt(5, $rowWritten), 2, 'a run that logs only debug lines is active');

        // Minutes without a line, a row write, or a write to the live file.
        self::assertTrue(touch($sink->activeFile(5), $tenMinutesAgo - 120));
        self::assertSame($tenMinutesAgo, $sink->lastActiveAt(5, $rowWritten), 'a run that wrote nothing is quiet since its row was last written');
        self::assertTrue(touch($sink->logFile(5), $tenMinutesAgo + 30));
        self::assertSame($tenMinutesAgo + 30, $sink->lastActiveAt(5, $rowWritten), 'or since its live file grew');
        self::assertSame(\App\Tasks\Jobs\RunWorkerPulse::WORKING, \App\Tasks\Jobs\RunWorkerPulse::read(5, \App\Core\Process\ProcessPresence::Running, $sink->lastActiveAt(5, $rowWritten), time())->state, 'ten minutes is short of the silent limit');
        self::assertSame(\App\Tasks\Jobs\RunWorkerPulse::SILENT, \App\Tasks\Jobs\RunWorkerPulse::read(5, \App\Core\Process\ProcessPresence::Running, $sink->lastActiveAt(5, $rowWritten), time() + SettingsRegistry::RUN_WORKER_SILENT_LIMIT_SECONDS)->state);
    }

    /**
     * A worker logs before it takes a run, so the run's first line marks the run at once rather
     * than after the interval. On guest 565 on 2026-11-28 a run's first 30 s had no mark.
     */
    public function testARunTakenWithinTheIntervalIsMarkedAtOnce(): void
    {
        $job = 0;
        $clock = new \Tests\Support\Clock\SettableMonotonicClock(100.0);
        $sink = new LiveLogSink($clock, $this->directory, currentJobId: static function () use (&$job): int {
            return $job;
        });

        $sink->markActive();
        $job = 7;
        $clock->advance(0.5);
        $sink->markActive();

        self::assertFileExists($sink->activeFile(7));
    }

    /** A process outside a job marks nothing. */
    public function testAProcessOutsideAJobMarksNothing(): void
    {
        $sink = new LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->directory, currentJobId: static fn(): int => 0);

        $sink->markActive();

        self::assertSame([], self::names($this->directory));
    }

    public function testALongLineIsCut(): void
    {
        $sink = new LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->directory);
        $sink->write(self::record(5, str_repeat('x', 5000)));

        $line = rtrim((string) file_get_contents($sink->logFile(5)), "\r\n");
        self::assertSame(SettingsRegistry::LIVE_LOG_MAX_LINE_CHARACTERS + 1, mb_strlen($line));
        self::assertStringEndsWith('x…', $line);
    }

    public function testDetailLastsWhileTheWatchFileIsFresh(): void
    {
        $job = 5;
        $sink = new LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->directory, currentJobId: static function () use (&$job): int {
            return $job;
        });
        self::assertFalse($sink->detailActive());

        $sink->watch(5);
        self::assertFalse($sink->detailActive(), 'the answer is kept between looks');
        self::assertTrue((new LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->directory, currentJobId: static fn(): int => 5))->detailActive());

        touch($sink->watchFile(5), time() - SettingsRegistry::LIVE_LOG_WATCH_SECONDS - 1);
        self::assertFalse((new LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->directory, currentJobId: static fn(): int => 5))->detailActive());
        self::assertFalse((new LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->directory, currentJobId: static fn(): int => 0))->detailActive());
    }

    /** A process logs before it creates its job, and that early answer is not kept for the job. */
    public function testAnAnswerFromBeforeTheJobIsNotKeptForIt(): void
    {
        $job = 0;
        $sink = new LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->directory, currentJobId: static function () use (&$job): int {
            return $job;
        });
        $sink->watch(5);
        self::assertFalse($sink->detailActive());

        $job = 5;

        self::assertTrue($sink->detailActive());
    }

    public function testEndingARunRemovesItsFilesAndKeepsItQuiet(): void
    {
        $sink = new LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->directory, currentJobId: static fn(): int => 5);
        $sink->write(self::record(5, 'working'));
        $sink->watch(5);
        file_put_contents($sink->logFile(5) . '.1', 'older');
        file_put_contents($sink->logFile(99), 'left from a crash');
        touch($sink->logFile(99), time() - 2 * 86400);

        $sink->end(5);
        $sink->write(self::record(5, 'a closing line'));
        $sink->write(self::record(6, 'the next job'));

        self::assertSame(['job-6.log'], self::names($this->directory));
        self::assertFalse($sink->detailActive());
    }

    public function testAFullFileKeepsOneOlderFile(): void
    {
        $sink = new LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->directory, 200);
        for ($i = 1; $i <= 6; $i++) {
            $sink->write(self::record(5, 'line ' . $i));
        }

        self::assertSame(['job-5.log', 'job-5.log.1'], self::names($this->directory));
        self::assertLessThanOrEqual(200, filesize($sink->logFile(5)));
        self::assertStringContainsString('line 6', (string) file_get_contents($sink->logFile(5)));
        $older = (string) file_get_contents($sink->logFile(5) . '.1');
        self::assertStringContainsString('line 4', $older);
        self::assertStringNotContainsString('line 1', $older, 'one older file is kept, not every one');
    }

    /**
     * Two processes of one job share the file. The one that finds it full moves it aside,
     * and the other, whose handle followed the file into `.1`, opens the new one rather
     * than moving that aside as well.
     */
    public function testAFileAnotherProcessRotatedIsFollowedRatherThanRotatedAgain(): void
    {
        $worker = new LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->directory, 200);
        $lane = new LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->directory, 200);
        $worker->write(self::record(5, 'line 1'));
        $lane->write(self::record(5, 'line 2'));
        $worker->write(self::record(5, 'line 3'));
        $lane->write(self::record(5, 'line 4'));

        $current = (string) file_get_contents($worker->logFile(5));
        $older = (string) file_get_contents($worker->logFile(5) . '.1');
        self::assertStringContainsString('line 3', $current);
        self::assertStringContainsString('line 4', $current);
        self::assertStringContainsString('line 1', $older);
        self::assertStringContainsString('line 2', $older);
    }

    /** A full disk loses the line, and no notice reaches the error handler that ends the run. */
    public function testAWriteToAFullDiskRaisesNothing(): void
    {
        $sink = new LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), FullDiskStream::SCHEME . '://live');

        $reached = FullDiskStream::diagnosticsDuring(static function () use ($sink): void {
            $sink->write(self::record(5, 'one'));
            $sink->write(self::record(5, 'two'));
        });

        self::assertSame([], $reached);
        self::assertFalse(FullDiskStream::locked());
    }

    private static function record(int $jobId, string $message): LogRecord
    {
        return new LogRecord(LogLevel::Info, $message, '2026-10-08 10:00:00.000 -07:00', 'worker', 42, jobId: $jobId, sequence: 1);
    }

    /** @return list<string> */
    private static function names(string $directory): array
    {
        $names = array_values(array_diff((array) scandir($directory), ['.', '..']));
        sort($names);

        return array_map(static fn(mixed $name): string => (string) $name, $names);
    }
}

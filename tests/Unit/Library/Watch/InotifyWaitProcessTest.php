<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Watch;

use App\Core\Files\TempDirectoryNames;
use App\Core\Logging\LogChannel;
use App\Core\Models\LogLevel;
use App\Library\Watch\InotifyWaitProcess;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Fences {@see InotifyWaitProcess}, the only place that touches inotifywait's pipes.
 *
 * The load-bearing behavior is line framing. `inotifywait -m` streams continuously and
 * a read lands wherever the kernel buffer happened to end. Mid-path more often than
 * not. Emitting a partial trailing line would hand the runner a truncated path, which
 * maps to the wrong title folder and enqueues a scan of somewhere else entirely. That
 * corrupts data silently: the scan succeeds, it just scanned the wrong place. So the
 * buffering across successive reads is asserted directly, by driving the real
 * `readLines()` over streams whose chunk boundaries this test controls.
 *
 * The spawned process itself is not exercised. Inotifywait is Linux-only and absent on
 * the development host, but every path that does not require a live child is.
 */
final class InotifyWaitProcessTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
     * The longest a read of a file fixture waits for the file to report ready. A ready file
     * returns at once, so a passing test never waits. On Windows `stream_select()` reports a
     * plain file ready only while its handle is signaled, and a zero timeout checks that once,
     * so a read that may not wait finds nothing if the handle is busy at that instant.
     */
    private const float READ_WAIT_SECONDS = 1.0;

    /**
     * The inotify backend keeps its log name and counts against the watch limit. It is never
     * restarted for new folders, because `inotifywait -m -r` watches a folder created or moved
     * in after it started, and a restart watches nothing until its watches are set up again.
     */
    public function testTheBackendKeepsTheInotifyNameAndLimitAndFollowsNewFolders(): void
    {
        $backend = new InotifyWaitProcess([]);

        self::assertSame(LogChannel::INOTIFYWAIT, $backend->name());
        self::assertSame('inotifywait', $backend->name(), 'Linux log lines keep the program name.');
        self::assertTrue($backend->hasWatchLimit());
        self::assertTrue($backend->watchesNewDirectories(), 'A restart would leave a window in which nothing is watched.');
    }

    // Line framing

    /** Complete lines come out whole, and the blank line at the end is not emitted. */
    public function testCompleteLinesAreReturnedAndTheTrailingBlankIsDropped(): void
    {
        $process = $this->processReading(
            "CREATE|/media/Movies/A/a.mkv\nDELETE|/media/Movies/B/b.mkv\n",
            '',
        );

        $out = $process->readLines(self::READ_WAIT_SECONDS);

        self::assertSame(
            ['CREATE|/media/Movies/A/a.mkv', 'DELETE|/media/Movies/B/b.mkv'],
            $out['events'],
        );
    }

    /**
     * The core property. A read that stops mid-path must hold that fragment back, and
     * the next read must rejoin it. Not emit `/media/Movies/Film (20` as a path.
     */
    public function testAPartialTrailingLineIsHeldBackUntilItsNewlineArrives(): void
    {
        [$stdout, $writer] = $this->growingFile("CREATE|/media/Movies/Done/x.mkv\nCREATE|/media/Movies/Film (20");
        $process = $this->processReadingStreams($stdout, $this->streamFile(''));

        $first = $process->readLines(self::READ_WAIT_SECONDS);
        self::assertSame(
            ['CREATE|/media/Movies/Done/x.mkv'],
            $first['events'],
            'The truncated second line must not be emitted.',
        );

        // The rest of the line arrives on the next read.
        $this->append($writer, "20)/film.mkv\n");
        $second = $process->readLines(self::READ_WAIT_SECONDS);

        self::assertSame(
            ['CREATE|/media/Movies/Film (2020)/film.mkv'],
            $second['events'],
            'The held fragment must be rejoined, not dropped and not doubled.',
        );
    }

    /** A line split across three reads still reassembles exactly once. */
    public function testALineSplitAcrossSeveralReadsIsEmittedOnceAndWhole(): void
    {
        [$stdout, $writer] = $this->growingFile('CLOSE_WRITE,CLOSE|/media/');
        $process = $this->processReadingStreams($stdout, $this->streamFile(''));

        self::assertSame([], $process->readLines(self::READ_WAIT_SECONDS)['events']);
        $this->append($writer, 'Movies/Some Film (1999)/');
        self::assertSame([], $process->readLines(self::READ_WAIT_SECONDS)['events']);
        $this->append($writer, "video.mkv\n");

        self::assertSame(
            ['CLOSE_WRITE,CLOSE|/media/Movies/Some Film (1999)/video.mkv'],
            $process->readLines(self::READ_WAIT_SECONDS)['events'],
        );
    }

    /** CRLF is normalized. A stray \r would become part of the path otherwise. */
    public function testCarriageReturnsAreStrippedFromLineEnds(): void
    {
        $process = $this->processReading("CREATE|/media/Movies/A/a.mkv\r\n", '');

        self::assertSame(['CREATE|/media/Movies/A/a.mkv'], $process->readLines(self::READ_WAIT_SECONDS)['events']);
    }

    /** Empty lines are skipped rather than surfacing as an event with no path. */
    public function testBlankLinesAreSkipped(): void
    {
        $process = $this->processReading("\n\nCREATE|/media/Movies/A/a.mkv\n\n", '');

        self::assertSame(['CREATE|/media/Movies/A/a.mkv'], $process->readLines(self::READ_WAIT_SECONDS)['events']);
    }

    /** Only the overflow event token is translated, leaving paths and diagnostics intact. */
    public function testQueueOverflowUsesTheSharedEventVocabulary(): void
    {
        $process = $this->processReading(
            "Q_OVERFLOW|\nQ_OVERFLOW,ISDIR|/media/Movies\n"
            . "CREATE|/media/Movies/Q_OVERFLOW|Title/a.mkv\nNOT_Q_OVERFLOW|/media/Movies\n",
            "Q_OVERFLOW|\n",
        );

        self::assertSame([
            'events' => [
                'OVERFLOW|',
                'OVERFLOW,ISDIR|/media/Movies',
                'CREATE|/media/Movies/Q_OVERFLOW|Title/a.mkv',
                'NOT_Q_OVERFLOW|/media/Movies',
            ],
            'errors' => ['Q_OVERFLOW|'],
        ], $process->readLines(self::READ_WAIT_SECONDS));
    }

    /** An overflow split across reads is translated only after its newline arrives. */
    public function testQueueOverflowRetainsLineFramingAcrossReads(): void
    {
        [$stdout, $writer] = $this->growingFile('Q_OVER');
        $process = $this->processReadingStreams($stdout, $this->streamFile(''));

        self::assertSame([], $process->readLines(self::READ_WAIT_SECONDS)['events']);
        $this->append($writer, "FLOW|\n");
        self::assertSame(['OVERFLOW|'], $process->readLines(self::READ_WAIT_SECONDS)['events']);
        self::assertSame([], $process->readLines(self::READ_WAIT_SECONDS)['events']);
    }

    /**
     * stdout and stderr are framed independently. Sharing one buffer would splice an
     * inotifywait warning into the middle of an event path.
     */
    public function testStdoutAndStderrAreBufferedSeparately(): void
    {
        $process = $this->processReading(
            "CREATE|/media/Movies/A/a.mkv\n",
            "Watches established.\n",
        );

        $out = $process->readLines(self::READ_WAIT_SECONDS);

        self::assertSame(['CREATE|/media/Movies/A/a.mkv'], $out['events']);
        self::assertSame(['Watches established.'], $out['errors']);
    }

    // Guards and lifecycle

    /**
     * An empty path list must fail rather than spawn. `inotifywait -m -r` with no
     * path argument does not error usefully. It would sit there watching nothing
     * while the runner believed it had a healthy child.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testStartingWithNoPathsFailsInsteadOfSpawning(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Watch/InotifyProcessBoundary.php';

        $result = (new InotifyWaitProcess([]))->start();

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('No paths to watch', $result->getMessage());
    }

    /** Before a successful start there is nothing to read and nothing running. */
    public function testAnUnstartedProcessReadsNothingAndIsNotRunning(): void
    {
        $process = new InotifyWaitProcess(['/media/Movies']);

        self::assertSame(['events' => [], 'errors' => []], $process->readLines(0.0));
        self::assertFalse($process->isRunning());
    }

    /**
     * stop() is documented idempotent, and the runner relies on it: several loop
     * branches call stop() before deciding what to do next, and the restart paths can
     * reach it twice. A fatal on the second call would kill the watcher outright.
     */
    public function testStopIsSafeBeforeStartAndSafeTwice(): void
    {
        $process = new InotifyWaitProcess(['/media/Movies']);

        $process->stop();
        $process->stop();

        self::assertFalse($process->isRunning());
    }

    /** After stop() the handles are released, so reads go quiet rather than erroring. */
    public function testReadingAfterStopReturnsNothing(): void
    {
        $process = $this->processReading("CREATE|/media/Movies/A/a.mkv\n", '');
        $process->stop();

        self::assertSame(['events' => [], 'errors' => []], $process->readLines(0.0));
    }

    // The spawn contract

    /**
     * The event set decides what the watcher can react to at all, and each entry
     * earns its place: without `moved_from`/`delete` a file leaving a folder never
     * triggers a rescan, so the library keeps showing a file that is gone. Pinned as
     * a set so a reordering is fine but a removal is not.
     */
    public function testTheWatchedEventSetCoversArrivalsAndDepartures(): void
    {
        $events = (new ReflectionClass(InotifyWaitProcess::class))->getConstant('EVENTS');

        self::assertIsArray($events);
        self::assertEqualsCanonicalizing(
            ['create', 'close_write', 'moved_to', 'moved_from', 'delete', 'q_overflow'],
            $events,
            'Dropping a departure event makes deletions invisible to the watcher.',
        );
    }

    /**
     * `close_write` rather than `modify` is deliberate and easy to "fix" wrongly:
     * `modify` fires repeatedly during a copy, so a large file would enqueue a scan
     * on every write instead of once when the writer closes it.
     */
    public function testItWaitsForCloseWriteRatherThanEveryModify(): void
    {
        $events = (new ReflectionClass(InotifyWaitProcess::class))->getConstant('EVENTS');

        self::assertIsArray($events);
        self::assertContains('close_write', $events);
        self::assertNotContains('modify', $events, 'modify fires on every write during a copy.');
    }

    /**
     *  The `.tmp/` a task writes its output into now sits beside the source file,
     * inside the very tree this watches, so a 40 GB remux generates thousands of
     * `create`/`close_write` events for a file no scan will ever look at.
     *
     * {@see \App\Library\Exclusions\ScanExclusionPolicy} drops them, and keeps doing
     * so, that is the guarantee. This is the cheaper half: an excluded event is never
     * formatted by inotifywait, never crosses the pipe and is never parsed. The pattern is
     * built from {@see TempDirectoryNames::OUTPUT} rather than written out, so the name has
     * exactly one spelling across the writer and its three readers.
     */
    public function testTheOutputTempDirectoryIsExcludedBeforeTheEventsReachThePipe(): void
    {
        $command = $this->commandFor('/media/Movies');
        $index = array_search('--exclude', $command, true);

        self::assertIsInt($index, 'inotifywait must be told to skip the app\'s own temp directory.');
        $pattern = $command[$index + 1];

        self::assertMatchesRegularExpression(
            '#' . $pattern . '#',
            '/media/Movies/Title/' . TempDirectoryNames::OUTPUT . '/Movie.a1b2c3d4.mkv',
            'a staged output must match the exclude pattern',
        );
        self::assertDoesNotMatchRegularExpression(
            '#' . $pattern . '#',
            '/media/Movies/' . TempDirectoryNames::OUTPUT . 'foo/Movie.mkv',
            'the pattern is segment-anchored: a title folder that merely starts with the name keeps its events',
        );
    }

    /**
     * The same single exclude drops a write probe's file, which the scan creates in the
     * library root. inotifywait keeps only the last `--exclude`, so a second one would
     * silently replace the output temp pattern rather than add to it.
     */
    public function testAWriteProbeIsExcludedByTheOnePatternAlongsideTheOutputTemp(): void
    {
        $command = $this->commandFor('/media/Movies');
        self::assertSame(1, count(array_keys($command, '--exclude', true)), 'inotifywait honors one exclude.');
        $pattern = $command[(int) array_search('--exclude', $command, true) + 1];

        self::assertMatchesRegularExpression(
            '#' . $pattern . '#',
            '/media/Movies/' . TempDirectoryNames::WRITE_PROBE_PREFIX . '1093034-360c10d5',
        );
        self::assertMatchesRegularExpression(
            '#' . $pattern . '#',
            '/media/Movies/Title/' . TempDirectoryNames::OUTPUT . '/Movie.a1b2c3d4.mkv',
        );
        self::assertDoesNotMatchRegularExpression(
            '#' . $pattern . '#',
            '/media/Movies/' . TempDirectoryNames::WRITE_PROBE_PREFIX . 'x/Movie.mkv',
            'only the final segment is a probe, so a folder with that name keeps its contents',
        );
        self::assertDoesNotMatchRegularExpression('#' . $pattern . '#', '/media/Movies/Film (2020)/film.mkv');
    }

    /** The paths still come last, after every option. Argv order inotifywait requires. */
    public function testTheWatchedPathsComeAfterTheOptions(): void
    {
        $command = $this->commandFor('/media/Movies', '/media/TV');

        self::assertSame('inotifywait', $command[0]);
        self::assertSame(['/media/Movies', '/media/TV'], array_slice($command, -2));
    }

    // Helpers

    /**
     * The argv the process would spawn. Read through reflection because building it is a
     * private detail of `start()`, and `start()` itself needs an `inotifywait` on PATH,
     * which the development host, being Windows, does not have.
     *
     * @return list<string>
     */
    private function commandFor(string ...$paths): array
    {
        $method = new ReflectionMethod(InotifyWaitProcess::class, 'command');

        /** @var list<string> $command */
        $command = $method->invoke(new InotifyWaitProcess(array_values($paths)));

        return $command;
    }

    /** A process whose pipes are pre-loaded with the given stdout/stderr content. */
    private function processReading(string $stdout, string $stderr): InotifyWaitProcess
    {
        return $this->processReadingStreams($this->streamFile($stdout), $this->streamFile($stderr));
    }

    /**
     * inotifywait is Linux-only, so the child cannot be spawned here. The pipes are
     * the part under test, and they are ordinary streams. Swap in ones this test
     * controls and the real readLines()/extractLines() run unmodified.
     *
     * @param resource $stdout
     * @param resource $stderr
     */
    private function processReadingStreams($stdout, $stderr): InotifyWaitProcess
    {
        $process = new InotifyWaitProcess(['/media/Movies']);
        foreach (['stdout' => $stdout, 'stderr' => $stderr] as $name => $stream) {
            $property = new ReflectionProperty(InotifyWaitProcess::class, $name);
            $property->setValue($process, $stream);
        }

        return $process;
    }

    /**
     * A real file holding the given contents, read from its start. The one handle that writes
     * the contents reads them back and stays open, and the write is asserted, so the contents
     * are in the file before any read. Reads of it still wait up to READ_WAIT_SECONDS, because
     * a zero timeout on Windows can find a file handle not ready.
     *
     * @return resource
     */
    private function streamFile(string $contents)
    {
        $handle = fopen($this->createTemporaryDirectory('inw') . '/inw.tmp', 'x+b');
        self::assertIsResource($handle);
        $this->append($handle, $contents);
        self::assertTrue(rewind($handle), 'The fixture could not rewind to its first line.');

        return $handle;
    }

    /**
     * A file the test keeps writing while readLines() reads it, as inotifywait writes its pipe.
     * The writer stays open for the whole test, so no other process can hold the file between
     * a close and a reopen, and a failed write cannot pass for a read that found nothing.
     *
     * @return array{resource, resource} The reader for the process, and the writer.
     */
    private function growingFile(string $contents): array
    {
        $path = $this->createTemporaryDirectory('inw') . '/inw.tmp';
        $writer = fopen($path, 'xb');
        self::assertIsResource($writer);
        $this->append($writer, $contents);

        return [$this->openRead($path), $writer];
    }

    /**
     * Writes the next part of a growing file, and fails at the write when it does not land.
     * A failed `fwrite()` raises a notice, which failOnNotice turns into a failed run, and the
     * assertion fails the test that made the write.
     *
     * @param resource $writer
     */
    private function append($writer, string $text): void
    {
        self::assertSame(strlen($text), fwrite($writer, $text), 'The fixture write did not land.');
        self::assertTrue(fflush($writer), 'The fixture write did not reach the file.');
    }

    /** @return resource */
    private function openRead(string $path)
    {
        $handle = fopen($path, 'rb');
        self::assertIsResource($handle);

        return $handle;
    }
    public function testTrashSharesTheOneSegmentAnchoredExclusion(): void
    {
        $command = $this->commandFor('/media/TV');
        self::assertSame(1, count(array_keys($command, '--exclude', true)));
        $pattern = $command[(int) array_search('--exclude', $command, true) + 1];
        self::assertMatchesRegularExpression('#' . $pattern . '#', '/media/TV/.trash/task/a.mkv.trashed');
        self::assertMatchesRegularExpression('#' . $pattern . '#', '/media/TV/.trash');
        self::assertDoesNotMatchRegularExpression('#' . $pattern . '#', '/media/TV/.trash-old/a.mkv');
    }
    /** The launcher receives separate pipes and releases each simulated handle once. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testLauncherDescriptorsNonblockingPipesAndStopAreHeldByTheBoundary(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Watch/InotifyProcessBoundary.php';
        $process = new InotifyWaitProcess(['/fixture/library']);
        $result = $process->start();
        self::assertTrue($result->isSuccess());
        self::assertSame(LogLevel::Info, $result->getLogLevel());
        self::assertSame('Filesystem monitoring started for 1 folder(s).', $result->getMessage());
        self::assertSame([
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], \Tests\Support\Watch\InotifyProcessBoundary::$descriptors);
        self::assertSame([false, false], \Tests\Support\Watch\InotifyProcessBoundary::$blocking);
        self::assertTrue($process->isRunning());
        \Tests\Support\Watch\InotifyProcessBoundary::$running = false;
        self::assertFalse($process->isRunning());

        $handles = [];
        foreach (['process', 'stdout', 'stderr'] as $name) {
            $handle = (new ReflectionProperty(InotifyWaitProcess::class, $name))->getValue($process);
            self::assertIsResource($handle);
            $handles[] = $handle;
        }

        $process->stop();
        $process->stop();
        self::assertSame(1, \Tests\Support\Watch\InotifyProcessBoundary::$stops);
        foreach ($handles as $handle) {
            self::assertSame('Unknown', get_resource_type($handle));
        }
    }

    /**
     * A child that outlives SIGTERM gets SIGKILL, and one that outlives both is left rather
     * than reaped. A child setting up watches on a share that does not answer waits in the
     * kernel, and a blocking reap would hold the background runner there with it.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testStopSendsSigkillToAChildThatOutlivesSigtermAndNeverWaitsForever(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Watch/InotifyProcessBoundary.php';
        \Tests\Support\Watch\InotifyProcessBoundary::$ignoredSignals = [15];
        $process = new InotifyWaitProcess(['/fixture/library']);
        self::assertTrue($process->start()->isSuccess());

        $process->stop();

        self::assertSame([15, 9], \Tests\Support\Watch\InotifyProcessBoundary::$signals);

        \Tests\Support\Watch\InotifyProcessBoundary::$signals = [];
        \Tests\Support\Watch\InotifyProcessBoundary::$ignoredSignals = [15, 9];
        $wedged = new InotifyWaitProcess(['/fixture/silent-share']);
        self::assertTrue($wedged->start()->isSuccess());
        $handle = (new ReflectionProperty(InotifyWaitProcess::class, 'process'))->getValue($wedged);
        $startedAt = hrtime(true);

        $wedged->stop();

        self::assertLessThan(5.0, (hrtime(true) - $startedAt) / 1e9);
        self::assertSame([15, 9], \Tests\Support\Watch\InotifyProcessBoundary::$signals);
        self::assertIsResource($handle, 'a child that has not exited is not reaped');
        self::assertFalse($wedged->isRunning());
    }

    /** A refused launch leaves no process or output handle behind. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testLauncherFailureLeavesNoReadableOrRunningProcess(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Watch/InotifyProcessBoundary.php';
        \Tests\Support\Watch\InotifyProcessBoundary::$openFails = true;
        $process = new InotifyWaitProcess(['/fixture/library']);

        self::assertTrue($process->start()->isCommandFailure());
        self::assertFalse($process->isRunning());
        self::assertSame(['events' => [], 'errors' => []], $process->readLines(0.0));
        $process->stop();
        self::assertSame(0, \Tests\Support\Watch\InotifyProcessBoundary::$stops);
    }

    /** Timeouts and interrupted waits retain unread output with fractional wait precision. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTimeoutAndInterruptedSelectKeepUnreadOutputForTheNextRead(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Watch/InotifyProcessBoundary.php';
        \Tests\Support\Watch\InotifyProcessBoundary::$events = "CREATE|/fixture/library/a.mkv\n";
        \Tests\Support\Watch\InotifyProcessBoundary::$errors = "Watches established.\n";
        $process = new InotifyWaitProcess(['/fixture/library']);
        self::assertTrue($process->start()->isSuccess());

        \Tests\Support\Watch\InotifyProcessBoundary::$ready = 0;
        self::assertSame(['events' => [], 'errors' => []], $process->readLines(1.25));
        \Tests\Support\Watch\InotifyProcessBoundary::$selectFails = true;
        self::assertSame(['events' => [], 'errors' => []], $process->readLines(1.25));
        \Tests\Support\Watch\InotifyProcessBoundary::$selectFails = false;
        \Tests\Support\Watch\InotifyProcessBoundary::$ready = null;
        self::assertSame([
            'events' => ['CREATE|/fixture/library/a.mkv'],
            'errors' => ['Watches established.'],
        ], $process->readLines(1.25));
        self::assertSame([[1, 250000], [1, 250000], [1, 250000]], \Tests\Support\Watch\InotifyProcessBoundary::$timeouts);
        $process->stop();
    }

    /** Incomplete stderr lines retain their earlier fragments until the newline arrives. */
    public function testStderrFragmentsSurviveSeveralReads(): void
    {
        [$stderr, $writer] = $this->growingFile('watch limit');
        $process = $this->processReadingStreams($this->streamFile(''), $stderr);

        self::assertSame([], $process->readLines(self::READ_WAIT_SECONDS)['errors']);
        $this->append($writer, " reached\n");
        self::assertSame(['watch limit reached'], $process->readLines(self::READ_WAIT_SECONDS)['errors']);
        $process->stop();
    }

}

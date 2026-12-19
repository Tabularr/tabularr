<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use App\Config\Config;
use App\Core\Events\EventBuffer;
use App\Core\Logging\ConsoleSink;
use App\Core\Logging\LiveLogSink;
use App\Core\Logging\LogClock;
use App\Core\Logging\Logger;
use App\Core\Logging\LogSink;
use App\Core\Logging\LogThreshold;
use App\Core\Logging\RequestLogContext;
use App\Core\Logging\TaskLogCapture;
use App\Core\Models\LogLevel;
use App\Core\Utils\NameMark;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\CollectingLogSink;
use Tests\Support\RunOptionsFactory;

/**
 * Covers Logger's record dispatch across its five independently-gated channels
 * (console / files / task-capture / events / live). Threshold *resolution* lives in
 * LoggerFactoryTest, file I/O in FileLogSinkTest, and capture buffering in
 * TaskLogCaptureTest.
 */
final class LoggerTest extends TestCase
{
    use \Tests\Support\Temp\CreatesTemporaryDirectories;

    public function testJobIdentityChangesBetweenRunsAndCaptureUsesTheSameSequence(): void
    {
        $jobId = 7;
        $file = new CollectingLogSink();
        $capture = new CollectingLogSink();
        $logger = new Logger(
            LogThreshold::Silent,
            LogThreshold::Info,
            new LogClock($this->makeConfig()),
            'worker',
            42,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [$file],
            $capture,
            LogThreshold::Info,
            jobIdProvider: static function () use (&$jobId): int {
                return $jobId;
            },
        );
        $logger->info('first job');
        $jobId = 8;
        $logger->info('second job');
        $jobId = 0;
        $logger->info('outside a job');
        self::assertSame([7, 8, 0], array_map(static fn($record): int => $record->jobId, $file->records));
        self::assertSame([1, 2, 3], array_map(static fn($record): int => $record->sequence, $file->records));
        self::assertSame($file->records, $capture->records);
    }

    /** The request id is read at each line, so a line written between requests carries none. */
    public function testRequestIdIsReadAtEachLine(): void
    {
        $context = new RequestLogContext();
        $file = new CollectingLogSink();
        $logger = new Logger(
            LogThreshold::Silent,
            LogThreshold::Info,
            new LogClock($this->makeConfig()),
            'web',
            42,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [$file],
            requestIdProvider: $context->requestId(...),
        );

        $context->open('aaaa000000000001');
        $logger->info('first request');
        $context->close();
        $logger->info('between requests');
        $context->open('bbbb000000000002');
        $logger->info('second request');

        self::assertSame(
            ['aaaa000000000001', '', 'bbbb000000000002'],
            array_map(static fn($record): string => $record->requestId, $file->records),
        );
    }
    //  single-gate behavior (console == persisted, file-sink observers)

    public function testDispatchesEveryPassingRecordToEverySink(): void
    {
        $sinkA = new CollectingLogSink();
        $sinkB = new CollectingLogSink();
        $logger = $this->makeLogger(LogThreshold::Info, $sinkA, $sinkB);

        $logger->info('shared line');

        $this->assertSame(['shared line'], $sinkA->messages());
        $this->assertSame(['shared line'], $sinkB->messages());
    }

    public function testThresholdGateSuppressesBelowLevelRecords(): void
    {
        $sink = new CollectingLogSink();
        $logger = $this->makeLogger(LogThreshold::Info, $sink);

        $logger->debug('suppressed');
        $logger->info('kept');

        $this->assertSame(['kept'], $sink->messages());
    }

    public function testEchoBypassesSinksAndThreshold(): void
    {
        $sink = new CollectingLogSink();
        // Silent threshold. Nothing normal would pass. Yet echo still isn't captured.
        $logger = $this->makeLogger(LogThreshold::Silent, $sink);

        $logger->echo('command output');

        $this->assertSame([], $sink->records);
    }

    /**
     * The CLI-runner path: echo() of a line array writes each line to stdout via an
     * *enabled* console (one PHP_EOL per line), even at the Silent console threshold.
     */
    public function testEchoOfArrayWritesEachLineToEnabledConsole(): void
    {
        $config = $this->makeConfig();
        $logger = new Logger(
            LogThreshold::Silent,
            LogThreshold::Silent,
            new LogClock($config),
            'test',
            0,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), true),
            [],
            new TaskLogCapture(),
        );

        $this->expectOutputString('Usage:' . PHP_EOL . '  --run <task>' . PHP_EOL);
        $logger->echo(['Usage:', '  --run <task>']);
    }

    /** The command line shows no markup, so a name a text marks is written as its words alone. */
    public function testEchoWritesAMarkedNameAsItsWordsAlone(): void
    {
        $logger = new Logger(
            LogThreshold::Silent,
            LogThreshold::Silent,
            new LogClock($this->makeConfig()),
            'test',
            0,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), true),
            [],
            new TaskLogCapture(),
        );

        $this->expectOutputString('Run Optimize Databases first.' . PHP_EOL);
        $logger->echo(NameMark::fromStars('Run *Optimize Databases* first.'));
    }

    public function testMultilineRecordEmitsOneRecordPerLine(): void
    {
        $sink = new CollectingLogSink();
        $logger = $this->makeLogger(LogThreshold::Debug, $sink);

        $logger->info("line one\nline two");

        $this->assertSame(['line one', '| line two'], $sink->messages());
    }

    public function testInfoRecordsReachTheTaskLogCapture(): void
    {
        $capture = new TaskLogCapture();
        $logger = $this->makeChannelLogger(
            LogThreshold::Info,
            LogThreshold::Info,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [],
            $capture,
        );

        $logger->info('captured');

        $this->assertStringContainsString('captured', (string) $capture->flushJobLogBuffer());
    }

    public function testPendingPreambleEmitsOnceBeforeNextRecordThenClears(): void
    {
        $sink = new CollectingLogSink();
        $logger = $this->makeLogger(LogThreshold::Info, $sink);

        $logger->setPendingPreamble(['=== header ===']);
        $logger->info('first');
        $logger->info('second');

        // The preamble prepends the first record only, then is consumed.
        $this->assertSame(['=== header ===', 'first', 'second'], $sink->messages());
    }

    public function testClearPendingPreambleDropsIt(): void
    {
        $sink = new CollectingLogSink();
        $logger = $this->makeLogger(LogThreshold::Info, $sink);

        $logger->setPendingPreamble(['orphan']);
        $logger->clearPendingPreamble();
        $logger->info('only');

        $this->assertSame(['only'], $sink->messages());
    }

    public function testLinePrefixIsAppliedWhenFormatting(): void
    {
        $sink = new CollectingLogSink();
        $config = self::createStub(Config::class);
        $config->method('getStringSetting')->willReturnArgument(1);
        $logger = new Logger(
            LogThreshold::Info,
            LogThreshold::Info,
            new LogClock($config),
            'test',
            0,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => true]), false),
            [$sink],
            new TaskLogCapture(),
        );

        $logger->setLinePrefix('  ');
        $logger->info('indented');
        $logger->setLinePrefix('');
        $logger->info('flush');

        $this->assertSame(['  indented', 'flush'], $sink->messages());
    }

    //  split-channel routing (distinct console vs persisted thresholds)

    /**
     * console=Info, persisted=Debug: a debug record reaches the file sink, the console
     * prints nothing, and an OPEN progress counter is NOT cleared (a file-only record
     * must not touch console presentation). Kills: swapped gate booleans; the old
     * unconditional clearProgress().
     */
    public function testFileOnlyDebugRecordDoesNotTouchTheConsoleOrProgress(): void
    {
        $console = new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), true);
        $file = new CollectingLogSink();
        $logger = $this->makeChannelLogger(LogThreshold::Info, LogThreshold::Debug, $console, [$file]);

        // Only the progress line reaches stdout. The debug record must not. The counter is
        // still open afterwards, so clearing it blanks its eight characters.
        $this->expectOutputString("\rProg 1/5\r" . str_repeat(' ', 8) . "\r");

        $logger->writeProgressCounter('Prog 1/5');
        $logger->debug('detail');

        $this->assertSame(['detail'], $file->messages());
        $console->clearProgress();
    }

    /** console=Debug, persisted=Info: a debug record prints to the console but no file sink sees it. */
    public function testConsoleOnlyDebugRecordDoesNotReachFileSinks(): void
    {
        $console = new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), true);
        $file = new CollectingLogSink();
        $logger = $this->makeChannelLogger(LogThreshold::Debug, LogThreshold::Info, $console, [$file]);

        $this->expectOutputString('detail' . PHP_EOL);

        $logger->debug('detail');

        $this->assertSame([], $file->messages());
    }

    /**
     * persisted=Warning + capture at its independent Info: an info record is kept by
     * the capture but dropped by the file sinks. Kills: wiring capture to the
     * persisted threshold (which would drag it up to Warning).
     */
    public function testCaptureAtInfoKeepsRecordingWhenFilesAreQuietedToWarning(): void
    {
        $file = new CollectingLogSink();
        $capture = new TaskLogCapture();
        $logger = $this->makeChannelLogger(
            LogThreshold::Info,
            LogThreshold::Warning,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [$file],
            $capture,
        );

        $logger->info('narrative');

        $this->assertSame([], $file->messages(), 'files at warning drop info');
        $this->assertStringContainsString('narrative', (string) $capture->flushJobLogBuffer());
    }

    /**
     * The regression pin for the task_log_level split: `minimum_log_level = debug`
     * (persisted=Debug) with capture left at its default Info must fill the FILES with
     * debug while the task DB records nothing below Info. Dev-time debug logging no
     * longer bloats runtime.db. Kills: re-deriving the capture gate from persisted.
     */
    public function testDebugStaysOutOfCaptureWhenOnlyPersistedIsDebug(): void
    {
        $file = new CollectingLogSink();
        $capture = new TaskLogCapture();
        $logger = $this->makeChannelLogger(
            LogThreshold::Info,
            LogThreshold::Debug,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [$file],
            $capture,
        );

        $logger->debug('debug detail');

        $this->assertSame(['debug detail'], $file->messages(), 'files at debug keep the record');
        $this->assertNull($capture->flushJobLogBuffer(), 'capture at info must drop debug');
    }

    /**
     * The inverse: capture=Debug (task_log_level lowered) with persisted=Info admits
     * debug into the task history without touching the files. Kills: gating capture on
     * the persisted threshold instead of its own.
     */
    public function testDebugReachesCaptureWhenCaptureThresholdIsDebug(): void
    {
        $file = new CollectingLogSink();
        $capture = new TaskLogCapture();
        $logger = $this->makeChannelLogger(
            LogThreshold::Info,
            LogThreshold::Info,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [$file],
            $capture,
            LogThreshold::Debug,
        );

        $logger->debug('debug detail');

        $this->assertSame([], $file->messages(), 'files at info drop debug');
        $this->assertStringContainsString('debug detail', (string) $capture->flushJobLogBuffer());
    }

    /**
     * persisted=Silent + capture at its independent Info: an info record still records
     * into the capture while the file sink is silent.
     */
    public function testCaptureStillRecordsWhenFilesAreSilent(): void
    {
        $file = new CollectingLogSink();
        $capture = new TaskLogCapture();
        $logger = $this->makeChannelLogger(
            LogThreshold::Info,
            LogThreshold::Silent,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [$file],
            $capture,
        );

        $logger->info('floored');

        $this->assertSame([], $file->messages());
        $this->assertStringContainsString('floored', (string) $capture->flushJobLogBuffer());
    }

    /**
     * Per-channel preamble split (console=Info, persisted=Debug): a debug record
     * consumes the preamble into the durable channels only; the next info record still
     * carries the header to the console. Kills: a single shared preamble copy (which
     * would swallow the header into the files and never show it on the console).
     */
    public function testPreambleIsConsumedIndependentlyPerChannel(): void
    {
        $console = new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), true);
        $file = new CollectingLogSink();
        $logger = $this->makeChannelLogger(LogThreshold::Info, LogThreshold::Debug, $console, [$file]);

        // Console sees the header before 'summary'; the debug 'detail' never prints.
        $this->expectOutputString('== header ==' . PHP_EOL . 'summary' . PHP_EOL);

        $logger->setPendingPreamble(['== header ==']);
        $logger->debug('detail');    // durable channels consume the sink copy
        $logger->info('summary');    // console consumes its own still-pending copy

        $this->assertSame(['== header ==', 'detail', 'summary'], $file->messages());
    }

    /** A debug line released into the files leaves the capture copy for the next info line. */
    public function testCaptureReleasesItsOwnPreambleCopyAfterADebugLine(): void
    {
        $console = new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false);
        $file = new CollectingLogSink();
        $capture = new CollectingLogSink();
        $logger = $this->makeChannelLogger(LogThreshold::Info, LogThreshold::Debug, $console, [$file], $capture);

        $logger->setPendingPreamble(['File (1/2): a.mkv']);
        $logger->debug('probing', 'MediaInfoService');
        $logger->info('Removed 1 audio track', 'RemoveNonEnglishAudio');

        self::assertSame(['File (1/2): a.mkv', 'probing', 'Removed 1 audio track'], $file->messages());
        self::assertSame(['File (1/2): a.mkv', 'Removed 1 audio track'], $capture->messages());
        self::assertNull($file->records[0]->category, 'the header is not tagged with the line that released it');
        self::assertSame(LogLevel::Info, $capture->records[0]->level);
    }

    /** A file that logs only below the capture threshold leaves no header in the task history. */
    public function testAFileWithOnlyDebugLinesLeavesNoHeaderInTheCapture(): void
    {
        $console = new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false);
        $capture = new CollectingLogSink();
        $logger = $this->makeChannelLogger(LogThreshold::Info, LogThreshold::Debug, $console, [new CollectingLogSink()], $capture);

        $logger->setPendingPreamble(['File (1/2): a.mkv']);
        $logger->debug('nothing to change');
        $logger->setPendingPreamble(['File (2/2): b.mkv']);
        $logger->info('Removed 1 audio track');

        self::assertSame(['File (2/2): b.mkv', 'Removed 1 audio track'], $capture->messages());
    }

    /** Released by both channels at once, the header is one record each sink shares. */
    public function testAHeaderReleasedByBothChannelsSharesItsRecord(): void
    {
        $console = new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false);
        $file = new CollectingLogSink();
        $capture = new CollectingLogSink();
        $events = new CollectingLogSink();
        $logger = $this->makeChannelLogger(LogThreshold::Info, LogThreshold::Info, $console, [$file], $capture, LogThreshold::Info, $events);

        $logger->setPendingPreamble(['File (1/1): a.mkv']);
        $logger->warning('Could not read the file');

        self::assertSame($file->records, $capture->records);
        self::assertSame(['Could not read the file'], $events->messages(), 'the events channel never receives a header');
    }

    /**
     * A runtime setPersistedThresholdByName('debug') lowers the files immediately.
     * but neither the Info console nor the now-independent capture channel. Kills: a
     * persisted setter that still drags the capture gate along, and a stale fast gate
     * (worker mode keeps the Logger alive).
     */
    public function testRuntimePersistedThresholdChangeReachesFilesButNotConsoleOrCapture(): void
    {
        $console = new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), true);
        $file = new CollectingLogSink();
        $capture = new TaskLogCapture();
        $logger = $this->makeChannelLogger(LogThreshold::Info, LogThreshold::Info, $console, [$file], $capture);

        // The Info console never emits the debug line.
        $this->expectOutputString('');

        $this->assertTrue($logger->setPersistedThresholdByName('debug'));
        $logger->debug('late debug');

        $this->assertSame(['late debug'], $file->messages());
        $this->assertNull($capture->flushJobLogBuffer(), 'capture stays at info — persisted change must not move it');
        $this->assertSame(LogThreshold::Debug, $logger->getPersistedThreshold());
        $this->assertSame(LogThreshold::Info, $logger->getCaptureThreshold());
        $this->assertSame(LogThreshold::Info, $logger->getConsoleThreshold());
    }

    /**
     * A runtime setCaptureThresholdByName('debug') lowers only the capture channel:
     * a subsequent debug record reaches the task capture while the Info files and
     * console stay clean. Kills: a fast-gate recompute that forgets the capture
     * threshold change. Min(Info console, Info persisted) alone would pre-drop the
     * debug line before the capture gate ever ran.
     */
    public function testRuntimeCaptureThresholdChangeReachesCaptureButNotFilesOrConsole(): void
    {
        $console = new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), true);
        $file = new CollectingLogSink();
        $capture = new TaskLogCapture();
        $logger = $this->makeChannelLogger(LogThreshold::Info, LogThreshold::Info, $console, [$file], $capture);

        $this->expectOutputString('');

        $this->assertTrue($logger->setCaptureThresholdByName('debug'));
        $logger->debug('late capture debug');

        $this->assertSame([], $file->messages(), 'files stay at info');
        $this->assertStringContainsString('late capture debug', (string) $capture->flushJobLogBuffer());
        $this->assertSame(LogThreshold::Debug, $logger->getCaptureThreshold());
        $this->assertSame(LogThreshold::Info, $logger->getPersistedThreshold());
    }

    /** An unknown name leaves the capture threshold unchanged and reports false. */
    public function testSetCaptureThresholdByNameRejectsUnknownNames(): void
    {
        $capture = new TaskLogCapture();
        $logger = $this->makeChannelLogger(
            LogThreshold::Info,
            LogThreshold::Info,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [],
            $capture,
        );

        $this->assertFalse($logger->setCaptureThresholdByName('chatty'));
        $this->assertSame(LogThreshold::Info, $logger->getCaptureThreshold());
    }

    /**
     * console=Warning, persisted=Silent, capture wired at its independent Info: an
     * info record must still reach the capture. Kills: a fast-gate recompute that
     * forgets the capture channel. Min(Warning, Silent) alone would pre-drop the line
     * before the per-channel gates ever ran.
     */
    public function testCaptureFloorHoldsWhenConsoleAndFilesAreBothQuiet(): void
    {
        $file = new CollectingLogSink();
        $capture = new TaskLogCapture();
        $logger = $this->makeChannelLogger(
            LogThreshold::Warning,
            LogThreshold::Silent,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [$file],
            $capture,
        );

        $logger->info('floored past quiet channels');

        $this->assertSame([], $file->messages());
        $this->assertStringContainsString('floored past quiet channels', (string) $capture->flushJobLogBuffer());
    }

    /**
     * The events channel floors at warning, unconditionally. Kills: the log stream
     * feeding the events page again. An info line is not an event.
     */
    public function testOnlyWarningsAndErrorsReachTheEventSink(): void
    {
        $events = new CollectingLogSink();
        $logger = $this->makeChannelLogger(
            LogThreshold::Info,
            LogThreshold::Info,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [],
            new TaskLogCapture(),
            LogThreshold::Info,
            $events,
        );

        $logger->info('routine');
        $logger->notice('also routine');
        $logger->warning('something is wrong');
        $logger->error('something broke');

        $this->assertSame(['something is wrong', 'something broke'], $events->messages());
    }

    /**
     * A warning or an error tells the events channel once the call's lines are buffered, so
     * the fault listener can land them. An info line and a multi-line warning's other lines
     * call it no extra time.
     */
    public function testAWarningTellsTheEventsChannelOnceItsLinesAreBuffered(): void
    {
        $buffer = new EventBuffer();
        $seen = [];
        $buffer->onFault(static function () use ($buffer, &$seen): void {
            $seen[] = array_map(static fn($entry): string => $entry->message, $buffer->drain());
        });
        $logger = $this->makeChannelLogger(
            LogThreshold::Silent,
            LogThreshold::Info,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [],
            new TaskLogCapture(),
            LogThreshold::Info,
            $buffer,
        );

        $logger->info('routine');
        $logger->warning('first line' . "\n" . 'second line');
        $logger->error('something broke');

        $this->assertSame([['first line.' . "\n" . 'second line.'], ['something broke']], $seen);
    }

    /**
     * The files, the capture and the events all receive the redacted line, and so does a
     * batch header naming a file in a home folder. Kills: redacting one channel only.
     */
    public function testEveryChannelReceivesTheRedactedLine(): void
    {
        $file = new CollectingLogSink();
        $capture = new CollectingLogSink();
        $events = new CollectingLogSink();
        $logger = $this->makeChannelLogger(
            LogThreshold::Silent,
            LogThreshold::Info,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [$file],
            $capture,
            LogThreshold::Info,
            $events,
        );

        $logger->setPendingPreamble(['File: /home/owner/Videos/a.mkv']);
        $logger->warning('GET http://media.owner-family.net:8989/api failed for 203.0.113.9');

        $expected = 'GET http://[host]:8989/api failed for 203.*.*.9';
        $this->assertSame(['File: /home/[user]/Videos/a.mkv', $expected], $file->messages());
        $this->assertSame(['File: /home/[user]/Videos/a.mkv', $expected], $capture->messages());
        $this->assertSame([$expected], $events->messages());
    }

    /**
     * A message holding a newline, such as a path whose file name has one, is one Events row
     * with the whole message, while the files keep a line per line and mark every line after
     * the first as a continuation.
     */
    public function testAMultiLineWarningIsOneEventRowAndALinePerLineInTheFiles(): void
    {
        $file = new CollectingLogSink();
        $events = new CollectingLogSink();
        $logger = $this->makeChannelLogger(
            LogThreshold::Info,
            LogThreshold::Info,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [$file],
            new TaskLogCapture(),
            LogThreshold::Info,
            $events,
        );

        $logger->warning("Cannot read /media/Line\nBreak.mkv", 'LibraryScanner');
        $logger->warning(['first of two', 'second of two']);
        $logger->info("an info line\nwith two lines");

        $this->assertSame(["Cannot read /media/Line\nBreak.mkv", "first of two\nsecond of two"], $events->messages());
        $this->assertSame(
            ['Cannot read /media/Line', '| Break.mkv', 'first of two', 'second of two', 'an info line', '| with two lines'],
            $file->messages(),
        );
    }

    /**
     * `minimum_log_level = debug` must fill the files without filling runtime.events.
     * Kills: coupling the events gate to the persisted threshold.
     */
    public function testDebugStaysOutOfEventsWhenOnlyPersistedIsDebug(): void
    {
        $file = new CollectingLogSink();
        $events = new CollectingLogSink();
        $logger = $this->makeChannelLogger(
            LogThreshold::Info,
            LogThreshold::Debug,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [$file],
            new TaskLogCapture(),
            LogThreshold::Info,
            $events,
        );

        $logger->debug('debug detail');

        $this->assertSame(['debug detail'], $file->messages(), 'files at debug keep the record');
        $this->assertSame([], $events->messages(), 'events floor at warning, so debug never lands');
    }

    /**
     * console=Error, persisted=Silent: a warning must still reach the events sink.
     * Kills: a fast-gate recompute that forgets events. Min(Error, Silent) alone
     * would pre-drop the line.
     */
    public function testEventFloorHoldsWhenConsoleAndFilesAreBothQuiet(): void
    {
        $file = new CollectingLogSink();
        $events = new CollectingLogSink();
        $logger = $this->makeChannelLogger(
            LogThreshold::Error,
            LogThreshold::Silent,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [$file],
            new TaskLogCapture(),
            LogThreshold::Info,
            $events,
        );

        $logger->warning('floored past quiet channels');

        $this->assertSame([], $file->messages());
        $this->assertSame(['floored past quiet channels'], $events->messages());
    }

    /** echo() under a Silent console still prints and is never captured (locked decision 5). */
    public function testEchoUnderSilentConsoleStillPrintsAndIsNeverCaptured(): void
    {
        $capture = new TaskLogCapture();
        $logger = $this->makeChannelLogger(
            LogThreshold::Silent,
            LogThreshold::Silent,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), true),
            [],
            $capture,
        );

        $this->expectOutputString('command output' . PHP_EOL);

        $logger->echo('command output');

        $this->assertNull($capture->flushJobLogBuffer());
    }

    //  the live channel

    /** Without a viewer asking, the live file holds what the capture holds and nothing below it. */
    public function testTheLiveChannelFollowsTheCaptureThreshold(): void
    {
        [$logger, $live, $file, $capture] = $this->makeLiveLogger();

        $logger->debug('below the capture');
        $logger->info('kept');

        self::assertSame(['kept'], self::liveMessages($live));
        self::assertSame(['below the capture', 'kept'], $file->messages());
        self::assertSame(['kept'], $capture->messages());
    }

    /** Detail lowers the live gate alone: the debug files and the info capture are as they were. */
    public function testDetailAddsDebugToTheLiveFileOnly(): void
    {
        [$logger, $live, $file, $capture] = $this->makeLiveLogger(LogThreshold::Info);
        $live->watch(5);

        $logger->setPendingPreamble(['File (1/2): a.mkv']);
        $logger->debug('probing');
        $logger->info('Removed 1 subtitle track');
        $logger->detail('ffmpeg: time=00:01:00');

        self::assertSame(['File (1/2): a.mkv', 'probing', 'Removed 1 subtitle track', 'ffmpeg: time=00:01:00'], self::liveMessages($live));
        self::assertSame(['File (1/2): a.mkv', 'Removed 1 subtitle track'], $file->messages());
        self::assertSame(['File (1/2): a.mkv', 'Removed 1 subtitle track'], $capture->messages());
    }

    /** A header the live file and the capture release together is one record with one identity. */
    public function testALiveHeaderSharesItsRecordWithTheCapture(): void
    {
        [$logger, $live, , $capture] = $this->makeLiveLogger(LogThreshold::Info);

        $logger->setPendingPreamble(['File (1/1): a.mkv']);
        $logger->info('Removed 1 subtitle track');

        self::assertSame(
            array_map(static fn($record): string => $record->toLine(), $capture->records),
            self::liveLines($live),
        );
    }

    /**
     * A header a debug line released into the live file alone is the record the capture
     * sends when an info line releases it there, so the viewer can match the two by identity.
     */
    public function testAHeaderReleasedLateByTheCaptureKeepsTheLiveRecord(): void
    {
        [$logger, $live, $file, $capture] = $this->makeLiveLogger(LogThreshold::Info);
        $live->watch(5);

        $logger->setPendingPreamble(['File (1/1): a.mkv']);
        $logger->debug('probing');
        $logger->info('Removed 1 subtitle track');

        self::assertSame($capture->records[0]->toLine(), self::liveLines($live)[0]);
        self::assertSame($capture->records[0], $file->records[0]);
    }

    /** A later preamble is built afresh rather than reusing the records of the one before. */
    public function testANewPreambleBuildsNewRecords(): void
    {
        [$logger, , , $capture] = $this->makeLiveLogger();

        $logger->setPendingPreamble(['File (1/2): a.mkv']);
        $logger->info('first');
        $logger->setPendingPreamble(['File (2/2): b.mkv']);
        $logger->info('second');

        self::assertSame(['File (1/2): a.mkv', 'first', 'File (2/2): b.mkv', 'second'], $capture->messages());
        self::assertNotSame($capture->records[0]->sequence, $capture->records[2]->sequence);
    }

    /**
     * A debug line no channel writes still marks that its run works, because on the live server
     * on 2026-11-28 a run that logged only such lines read as hung on its card.
     */
    public function testALineNoChannelWritesStillMarksTheRunActive(): void
    {
        [$logger, $live, $file, $capture] = $this->makeLiveLogger(LogThreshold::Info);

        $logger->debug('Jellyfin answered page 7 of 70.');

        self::assertFileExists($live->activeFile(5));
        self::assertFileDoesNotExist($live->logFile(5));
        self::assertSame([], $file->messages());
        self::assertSame([], $capture->messages());
    }

    public function testADetailLineWithNoViewerGoesNowhere(): void
    {
        [$logger, $live, $file, $capture] = $this->makeLiveLogger();

        $logger->detail('ffmpeg: time=00:01:00');

        self::assertFileDoesNotExist($live->logFile(5));
        self::assertSame([], $file->messages());
        self::assertSame([], $capture->messages());
    }

    /**
     * @return array{Logger, LiveLogSink, CollectingLogSink, CollectingLogSink}
     */
    private function makeLiveLogger(LogThreshold $persisted = LogThreshold::Debug): array
    {
        $directory = $this->createTemporaryDirectory('logger-live');
        $live = new LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), $directory, currentJobId: static fn(): int => 5);
        $file = new CollectingLogSink();
        $capture = new CollectingLogSink();
        $logger = new Logger(
            LogThreshold::Silent,
            $persisted,
            new LogClock($this->makeConfig()),
            'worker',
            42,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [$file],
            $capture,
            LogThreshold::Info,
            jobIdProvider: static fn(): int => 5,
            liveSink: $live,
        );

        return [$logger, $live, $file, $capture];
    }

    /** @return list<string> */
    private static function liveLines(LiveLogSink $live): array
    {
        $text = is_file($live->logFile(5)) ? (string) file_get_contents($live->logFile(5)) : '';

        return array_values(array_filter(preg_split('/\r?\n/', $text) ?: [], static fn(string $line): bool => $line !== ''));
    }

    /** @return list<string> */
    private static function liveMessages(LiveLogSink $live): array
    {
        return array_map(
            static fn(string $line): string => (string) preg_replace('/^\[[A-Z]+\] [^:]+:\d\d:\d\d\.\d{3} [+-]\d\d:\d\d: \[job=\d+ pid=\d+ seq=\d+\] /', '', $line),
            self::liveLines($live),
        );
    }

    /** @param list<LogSink> $fileSinks */
    private function makeChannelLogger(
        LogThreshold $console,
        LogThreshold $persisted,
        ConsoleSink $consoleSink,
        array $fileSinks = [],
        ?LogSink $capture = null,
        LogThreshold $captureThreshold = LogThreshold::Info,
        ?LogSink $eventSink = null,
    ): Logger {
        return new Logger(
            $console,
            $persisted,
            new LogClock($this->makeConfig()),
            'test',
            0,
            $consoleSink,
            $fileSinks,
            $capture,
            $captureThreshold,
            $eventSink,
        );
    }

    private function makeLogger(LogThreshold $threshold, CollectingLogSink ...$sinks): Logger
    {
        return new Logger(
            $threshold,
            $threshold,
            new LogClock($this->makeConfig()),
            'test',
            0,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            array_values($sinks),
            new TaskLogCapture(),
        );
    }

    private function makeConfig(): Config
    {
        $config = self::createStub(Config::class);
        $config->method('getStringSetting')->willReturnArgument(1);
        return $config;
    }
}

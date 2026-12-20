<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use App\Config\Config;
use App\Core\Logging\LogClock;
use App\Core\Logging\LogRecord;
use App\Core\Logging\TaskLogCapture;
use App\Core\Models\LogLevel;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\NameMark;
use PHPUnit\Framework\TestCase;

final class TaskLogCaptureTest extends TestCase
{
    public function testAppendJobLogLineLandsInJobBufferEvenInsideFileScope(): void
    {
        $capture = new TaskLogCapture();

        // Open a file scope: normal info records route to the file buffer, but an
        // appended job line must still land in the job buffer.
        $scope = $capture->beginFileScope();
        $capture->appendJobLogLine('@@FILE_LOG_REF:42@@');
        $capture->write($this->record(LogLevel::Info, 'per-file line'));

        $jobLog = $capture->flushJobLogBuffer();
        $this->assertSame('@@FILE_LOG_REF:42@@', $jobLog);
        $this->assertStringNotContainsString('[INFO]', (string) $jobLog);

        $fileLog = $scope->close();
        $this->assertNotNull($fileLog);
        $this->assertStringContainsString('per-file line', $fileLog);
        $this->assertStringNotContainsString('@@FILE_LOG_REF', $fileLog);
    }

    public function testAppendJobLogLinePreservesOrderWithJobScopeLines(): void
    {
        $capture = new TaskLogCapture();

        $capture->write($this->record(LogLevel::Info, 'header'));
        $capture->appendJobLogLine('@@FILE_LOG_REF:1@@');
        $capture->write($this->record(LogLevel::Info, 'footer'));

        $jobLog = $capture->flushJobLogBuffer();
        $this->assertNotNull($jobLog);
        $lines = explode("\n", $jobLog);
        $this->assertCount(3, $lines);
        $this->assertStringContainsString('header', $lines[0]);
        $this->assertSame('@@FILE_LOG_REF:1@@', $lines[1]);
        $this->assertStringContainsString('footer', $lines[2]);
    }

    public function testAppendJobLogLineIgnoresEmptyString(): void
    {
        $capture = new TaskLogCapture();
        $capture->appendJobLogLine('');
        $this->assertNull($capture->flushJobLogBuffer());
    }

    /**
     * TaskLogCapture applies NO level gate of its own. The Logger owns the capture
     * gate (single authority). This sink records whatever record it is handed, so
     * debug/verbose flow through when the Logger's capture gate has admitted them.
     * Kills: reintroducing a hardcoded Info floor here, an old bug.
     */
    public function testCaptureAppliesNoLevelGateOfItsOwn(): void
    {
        $capture = new TaskLogCapture();

        $capture->write($this->record(LogLevel::Debug, 'chatty'));
        $capture->write($this->record(LogLevel::Verbose, 'noisy'));
        $capture->write($this->record(LogLevel::Notice, 'kept'));

        $jobLog = (string) $capture->flushJobLogBuffer();
        $this->assertStringContainsString('chatty', $jobLog);
        $this->assertStringContainsString('noisy', $jobLog);
        $this->assertStringContainsString('kept', $jobLog);
    }

    public function testScopeCloseIsIdempotent(): void
    {
        $capture = new TaskLogCapture();
        $scope = $capture->beginFileScope();
        $capture->write($this->record(LogLevel::Info, 'once'));

        $first = $scope->close();
        $this->assertNotNull($first);
        $this->assertStringContainsString('once', $first);
        // Second close is a no-op. The scope is already detached.
        $this->assertNull($scope->close());
    }

    public function testEmptyScopeClosesToNull(): void
    {
        $capture = new TaskLogCapture();
        $scope = $capture->beginFileScope();
        $this->assertNull($scope->close());
    }

    public function testReenteringScopeForceClosesTheOldOneLoudly(): void
    {
        $capture = new TaskLogCapture();

        $stale = $capture->beginFileScope();
        $capture->write($this->record(LogLevel::Info, 'orphaned line'));

        // Re-entering without closing the previous scope force-closes it and drops a
        // warning into the JOB buffer (never a silent misroute).
        $capture->beginFileScope();
        $this->assertNull($stale->close()); // stale token no longer active

        $jobLog = (string) $capture->flushJobLogBuffer();
        $this->assertStringContainsString('force-closed', $jobLog);
    }


    /**
     *  A stale scope token cannot collect the CURRENT scope's output.
     *
     * The sibling case above closes a stale token while the new scope's buffer happens
     * to be empty, so "returns null" is true there whatever the guard does. Here the new
     * scope has real content when the stale token is closed, which is the shape that
     * matters: these buffers become the per-file log attached to a task's history, and a
     * stale close that returned the live buffer would file one file's output under
     * another's. And empty the live scope on the way out, so the file it belonged to
     * gets nothing at all.
     */
    public function testAStaleTokenDoesNotCollectTheCurrentScopesOutput(): void
    {
        $capture = new TaskLogCapture();

        $stale = $capture->beginFileScope();
        $capture->write($this->record(LogLevel::Info, 'first file'));

        $current = $capture->beginFileScope();
        $capture->write($this->record(LogLevel::Info, 'second file'));

        self::assertNull($stale->close(), 'the stale token collected the live scope');
        self::assertStringContainsString('second file', (string) $current->close());
    }

    /**
     * Once a scope is closed, capture goes back to the JOB buffer.
     *
     * The open flag is what routes a line, and a close that left it set would keep
     * sending per-file lines into a file buffer nobody is holding. They surface at the
     * next file's close, attributed to it.
     */
    public function testCaptureAfterAScopeClosesLandsInTheJobBuffer(): void
    {
        $capture = new TaskLogCapture();

        $scope = $capture->beginFileScope();
        $capture->write($this->record(LogLevel::Info, 'inside the scope'));
        $scope->close();

        $capture->write($this->record(LogLevel::Info, 'after the scope'));

        $jobLog = (string) $capture->flushJobLogBuffer();
        self::assertStringContainsString('after the scope', $jobLog);
        self::assertStringNotContainsString('inside the scope', $jobLog);
    }

    /**
     * Flushing the job buffer empties it, so the same lines are never filed twice.
     *
     * The worker drains jobs for hours in one process; a flush that only read would make
     * every job's history carry every earlier job's log, growing without bound in a
     * process that never restarts.
     */
    public function testFlushingTheJobBufferEmptiesIt(): void
    {
        $capture = new TaskLogCapture();
        $capture->write($this->record(LogLevel::Info, 'only once'));

        self::assertStringContainsString('only once', (string) $capture->flushJobLogBuffer());
        self::assertNull($capture->flushJobLogBuffer());
    }

    public function testFileBufferIsLineCapped(): void
    {
        $capture = new TaskLogCapture();
        $scope = $capture->beginFileScope();

        for ($i = 0; $i < 5100; $i++) {
            $capture->write($this->record(LogLevel::Info, 'line ' . $i));
        }

        $fileLog = (string) $scope->close();
        $this->assertStringContainsString('[capture truncated at 5000 lines]', $fileLog);
        // 5000 captured lines + the single truncation marker.
        $this->assertCount(5001, explode("\n", $fileLog));
    }

    /**
     * A first scan writes a line per new file before its warnings and closing lines, which
     * the run's closing message points to. Those survive however many new files come first.
     */
    public function testNewFileLinesDoNotCrowdOutTheWarningsAndClosingLines(): void
    {
        $capture = new TaskLogCapture();
        for ($i = 0; $i < 30000; $i++) {
            if ($i === 12000) {
                $capture->write($this->scanRecord(LogLevel::Warning, 'Cannot read file stats, skipping: /media/Patlabor.mkv'));
            }
            $capture->write($this->scanRecord(LogLevel::Info, 'New file added: /media/Music/Album ' . $i . '/01.flac'));
        }
        $capture->write($this->scanRecord(LogLevel::Warning, 'MediaInfo could not read /media/Test 100%.mkv'));
        $capture->write($this->scanRecord(LogLevel::Info, 'TheTVDB: 10862 title(s), 10862 fetched'));
        $capture->write($this->scanRecord(LogLevel::Info, 'Completed, but 1 file was found but could not be read.'));

        $lines = explode("\n", (string) $capture->flushJobLogBuffer());

        // 5,000 head lines and 15,000 tail lines, two warnings, and the note.
        self::assertCount(20003, $lines);
        self::assertStringContainsString('Album 0/01.flac', $lines[0]);
        self::assertStringContainsString('Album 4999/01.flac', $lines[4999]);
        self::assertStringContainsString('Cannot read file stats, skipping: /media/Patlabor.mkv', $lines[5000]);
        self::assertSame(
            '[10,002 lines are left out of this saved log before this line, and every warning and error is kept:'
            . NameMark::fromStars(' 10,002 "INFO [LibraryScanner] New file added". The task\'s log file has every line, unless *Write to Log File* was off for the run.]'),
            $lines[5001],
        );
        self::assertStringContainsString('Album 15002/01.flac', $lines[5002]);
        self::assertStringContainsString('Album 29999/01.flac', $lines[19999]);
        self::assertStringContainsString('MediaInfo could not read /media/Test 100%.mkv', $lines[20000]);
        self::assertStringContainsString('TheTVDB: 10862 title(s)', $lines[20001]);
        self::assertStringContainsString('Completed, but 1 file was found but could not be read.', $lines[20002]);
        self::assertNull($capture->flushJobLogBuffer());
    }

    /**
     * A warning repeated for every file keeps its first 1,000 lines, so the warnings after it
     * that the closing message points to are still kept.
     */
    public function testARepeatedWarningCannotCrowdOutTheOthers(): void
    {
        $capture = new TaskLogCapture();
        for ($i = 0; $i < 5000; $i++) {
            $capture->write($this->scanRecord(LogLevel::Info, 'New file added: /media/' . $i . '.wav'));
        }
        for ($i = 0; $i < 3000; $i++) {
            $capture->write(new LogRecord(LogLevel::Warning, 'Skipping publish: no JWT or publisher key (topic=/media/rows)', 't', 'task-worker', 1, 'MercureDiag', null, null, 1, $i));
        }
        $capture->write($this->scanRecord(LogLevel::Warning, 'MediaInfo could not read /media/Broken Album/Empty.wav: MediaInfo described no content'));
        $capture->write($this->scanRecord(LogLevel::Warning, 'MediaInfo could not read /media/Broken Album/Garbage.wav: MediaInfo described no content'));
        $capture->write($this->scanRecord(LogLevel::Info, 'Scan finished.'));

        $log = (string) $capture->flushJobLogBuffer();

        self::assertSame(1000, substr_count($log, 'Skipping publish: no JWT'));
        self::assertStringContainsString('could not read /media/Broken Album/Empty.wav', $log);
        self::assertStringContainsString('could not read /media/Broken Album/Garbage.wav', $log);
        self::assertStringContainsString(
            '[2,000 lines are left out of this saved log, and warnings and errors are kept up to 1,000 of a kind and 10,000 in all:'
            . NameMark::fromStars(' 2,000 "WARNING [MercureDiag] Skipping publish". The task\'s log file has every line, unless *Write to Log File* was off for the run.]'),
            $log,
        );
        self::assertStringEndsWith('Scan finished.', $log);
    }

    /**
     * The note stands where the tail starts, though a warning past its cap is left out after
     * it. A note at the end would leave the kept lines unexplained.
     */
    public function testTheNoteStaysWhereTheTailStartsWhileWarningsKeepOverflowing(): void
    {
        $capture = new TaskLogCapture();
        for ($i = 0; $i < 5000; $i++) {
            $capture->write($this->scanRecord(LogLevel::Info, 'New file added: /media/a' . $i . '.wav'));
        }
        for ($i = 0; $i < 20000; $i++) {
            $capture->write($this->scanRecord(LogLevel::Info, 'New file added: /media/b' . $i . '.wav'));
            $capture->write(new LogRecord(LogLevel::Warning, 'Skipping publish: no JWT (topic=/media/rows)', 't', 'task-worker', 1, 'MercureDiag', null, null, 1, $i));
        }
        $capture->write($this->scanRecord(LogLevel::Info, 'Scan finished.'));

        $log = (string) $capture->flushJobLogBuffer();

        $note = (int) strpos($log, '[24,001 lines are left out of this saved log, and warnings');
        self::assertGreaterThan(0, $note);
        self::assertLessThan((int) strpos($log, 'New file added: /media/b5001.wav'), $note);
        // The closing line pushes b5000 out of the tail, so the tail starts at b5001.
        self::assertStringNotContainsString('New file added: /media/b5000.wav', $log);
        self::assertStringEndsWith('Scan finished.', $log);
    }

    /** Warnings past the cap on all kinds together are counted like any other left-out line. */
    public function testWarningsPastTheirOwnCapAreCountedAsLeftOut(): void
    {
        $capture = new TaskLogCapture();
        for ($i = 0; $i < 5000; $i++) {
            $capture->write($this->scanRecord(LogLevel::Info, 'New file added: /media/' . $i . '.mkv'));
        }
        for ($i = 0; $i < 10003; $i++) {
            $capture->write($this->scanRecord(LogLevel::Warning, 'Cannot read ' . self::letters($i) . ': it may have been removed mid-scan'));
        }
        $capture->write($this->scanRecord(LogLevel::Info, 'Scan finished.'));

        $log = (string) $capture->flushJobLogBuffer();

        self::assertStringContainsString('Cannot read ' . self::letters(9999) . ':', $log);
        self::assertStringNotContainsString('Cannot read ' . self::letters(10000) . ':', $log);
        self::assertStringContainsString('[3 lines are left out of this saved log, and warnings and errors are kept up to 1,000 of a kind and 10,000 in all:', $log);
        self::assertStringEndsWith('Scan finished.', $log);
    }

    /** A name made of letters, so each warning is a kind of its own. */
    private static function letters(int $number): string
    {
        $name = '';
        do {
            $name = chr(97 + $number % 26) . $name;
            $number = intdiv($number, 26);
        } while ($number > 0);

        return 'file-' . $name;
    }

    /** A pre-formatted line past the head is counted by what it says, not by its timestamp. */
    public function testALeftOutEventLineIsCountedByItsMessage(): void
    {
        $capture = new TaskLogCapture();
        $capture->useClock($this->utcClock());
        for ($i = 0; $i < 20001; $i++) {
            $capture->appendJobLogEvent(LogLevel::Info, 'Lane wrote batch ' . $i . ': ok');
        }

        $log = (string) $capture->flushJobLogBuffer();

        self::assertStringContainsString('1 line is left out of this saved log before this line', $log);
        self::assertStringContainsString(': 1 "Lane wrote batch #". The task', $log);
    }

    public function testStripsAnsiColorFromBothBuffers(): void
    {
        $display = new DisplayUtils();
        $message = 'File: ' . $display->color('dark gray') . '/media/Show S01E01.mkv' . $display->colorReset();

        $capture = new TaskLogCapture();

        $capture->write($this->record(LogLevel::Info, $message));   // job buffer
        $scope = $capture->beginFileScope();
        $capture->write($this->record(LogLevel::Info, $message));   // file buffer
        $fileLog = (string) $scope->close();
        $jobLog = (string) $capture->flushJobLogBuffer();

        foreach (['job' => $jobLog, 'file' => $fileLog] as $which => $text) {
            $this->assertStringNotContainsString("\e", $text, $which . ' buffer kept an escape byte');
            $this->assertStringContainsString('File: /media/Show S01E01.mkv', $text);
        }
    }

    //  The levelled sibling

    /**
     *  The task-log modal renders these lines verbatim, one after another. A sentence
     * with no level and no timestamp among lines that have both does not read as "a
     * different kind of record". It reads as a bug, which is how it was reported. The
     * scan's once-per-run enrichment verdict was the line in question.
     */
    public function testAppendJobLogEventFormatsLikeEveryOtherLineInTheLog(): void
    {
        $capture = new TaskLogCapture();
        $capture->useClock($this->utcClock());

        $capture->write($this->record(LogLevel::Info, 'header'));
        $capture->appendJobLogEvent(LogLevel::Info, '[Enrichment] Enrichment ran sequentially.');

        $lines = explode("
", (string) $capture->flushJobLogBuffer());
        // The timestamp is `now` (LogClock is final and reads the wall clock), so the
        // assertion is on the SHAPE, which is the whole complaint this fixes.
        self::assertMatchesRegularExpression(
            '/^\[INFO\] \d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{3} [+-]\d{2}:\d{2}: \[Enrichment\] Enrichment ran sequentially\.$/',
            $lines[1],
        );
        self::assertMatchesRegularExpression('/^\[INFO\] .+: header$/', $lines[0], 'same shape as its neighbor');
    }

    /**
     * It is still the bypass: like {@see TaskLogCapture::appendJobLogLine()} it goes
     * straight into the buffer, so a record that must be in the job log however the user
     * has their levels set still is. The Logger's capture gate is not consulted because
     * the Logger is not involved.
     */
    public function testAppendJobLogEventGoesInWhateverTheOwnersLevelsAre(): void
    {
        $capture = new TaskLogCapture();
        $capture->useClock($this->utcClock());

        $capture->appendJobLogEvent(LogLevel::Debug, 'a debug-level decision');

        self::assertStringContainsString('[DEBUG]', (string) $capture->flushJobLogBuffer());
    }

    /** A job line always lands in the job buffer, file scope or not. */
    public function testAppendJobLogEventLandsInTheJobBufferInsideAFileScope(): void
    {
        $capture = new TaskLogCapture();
        $capture->useClock($this->utcClock());

        $scope = $capture->beginFileScope();
        $capture->appendJobLogEvent(LogLevel::Info, 'a job-level decision');
        $fileLog = $scope->close();

        self::assertNull($fileLog);
        self::assertStringContainsString('a job-level decision', (string) $capture->flushJobLogBuffer());
    }

    /**
     * No clock wired means no timestamp to write, and a level with no timestamp would be
     * a THIRD line shape in the same file. The bare message is what these calls produced
     * before there was a levelled option at all. A floor, not a formatting choice.
     */
    public function testWithoutAClockTheEventDegradesToTheBareMessage(): void
    {
        $capture = new TaskLogCapture();

        $capture->appendJobLogEvent(LogLevel::Info, 'unstamped');

        self::assertSame('unstamped', $capture->flushJobLogBuffer());
    }

    public function testAppendJobLogEventIgnoresEmptyString(): void
    {
        $capture = new TaskLogCapture();
        $capture->useClock($this->utcClock());

        $capture->appendJobLogEvent(LogLevel::Info, '');

        self::assertNull($capture->flushJobLogBuffer());
    }

    /** A real clock pinned to UTC. {@see LogClock} is final, so it cannot be doubled. */
    private function utcClock(): LogClock
    {
        $config = self::createStub(Config::class);
        $config->method('getStringSetting')->willReturn('UTC');

        return new LogClock($config);
    }

    private function record(LogLevel $level, string $message): LogRecord
    {
        return new LogRecord($level, $message, '2026-07-11 14:32:05.123 +00:00', 'test', 0);
    }

    /** A line as a scan's task worker writes it, with its job identity and category. */
    private function scanRecord(LogLevel $level, string $message): LogRecord
    {
        return new LogRecord($level, $message, '2026-11-16 17:10:42.499 -08:00', 'task-worker', 789155, 'LibraryScanner', null, null, 1, 7);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use App\Config\Cli\RunOptions;
use App\Core\Logging\ConsoleOutput;
use App\Core\Logging\ConsoleSink;
use App\Core\Logging\LogRecord;
use App\Core\Models\LogLevel;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\NameMark;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;

final class ConsoleSinkTest extends TestCase
{
    public function testFormattedLinePadsToLongestLevelName(): void
    {
        $sink = new ConsoleSink($this->makeRunOptions(true), true);

        ob_start();
        $sink->write($this->record(LogLevel::Info, 'hello'));
        $output = (string) ob_get_clean();

        // Longest level name is 7 chars (WARNING/VERBOSE); INFO is padded by 3 spaces.
        $this->assertSame('   [INFO] hello' . PHP_EOL, $output);
    }

    /**
     * A terminal shows no mark, so a name a message marks is written as its words alone, on a
     * leveled line, which a task run prints for each of its files, and on a raw line.
     */
    public function testAMarkedNameIsWrittenAsItsWordsAlone(): void
    {
        $sink = new ConsoleSink($this->makeRunOptions(true), true);

        ob_start();
        $sink->write($this->record(LogLevel::Error, NameMark::fromStars('Set its location under *Settings → Media Tools*.')));
        $sink->writeRaw(NameMark::fromStars('Run *Optimize Databases* first.'));
        $output = (string) ob_get_clean();

        $this->assertSame('  [ERROR] Set its location under Settings → Media Tools.' . PHP_EOL . 'Run Optimize Databases first.' . PHP_EOL, $output);
    }

    /**
     * The longest level name is padded by NOTHING. The pad is what brings shorter names
     * up to it, and the whole point is that every `[LEVEL]` tag starts in the same
     * column. A floor of one space shifts the widest lines out of that column and only
     * the widest, which reads as a rendering glitch rather than as an off-by-one.
     */
    public function testTheLongestLevelNameIsNotPaddedAtAll(): void
    {
        $sink = new ConsoleSink($this->makeRunOptions(true), true);

        ob_start();
        $sink->write($this->record(LogLevel::Warning, 'widest'));
        $output = (string) ob_get_clean();

        $this->assertSame('[WARNING] widest' . PHP_EOL, $output);
    }

    /**
     * A disabled sink stays silent on the blank-line channel too, formatting off or on.
     *
     * Both conditions have to hold for anything to be emitted, and the "off" combination
     * is the one nothing asserted: a separator printed by a silenced sink lands in a
     * detached worker's redirect log, which is the file the console suppression exists to
     * keep clean.
     */
    public function testADisabledSinkEmitsNoBlankLineWhicheverWayFormattingIsSet(): void
    {
        ob_start();
        (new ConsoleSink($this->makeRunOptions(false), false))->blankLine();
        (new ConsoleSink($this->makeRunOptions(true), false))->blankLine();
        $output = (string) ob_get_clean();

        $this->assertSame('', $output);
    }

    /** And an enabled sink emits one only while formatting is on. */
    public function testAnEnabledSinkEmitsABlankLineOnlyWhileFormatting(): void
    {
        ob_start();
        (new ConsoleSink($this->makeRunOptions(true), true))->blankLine();
        $formatted = (string) ob_get_clean();

        ob_start();
        (new ConsoleSink($this->makeRunOptions(false), true))->blankLine();
        $unformatted = (string) ob_get_clean();

        $this->assertSame("\n", $formatted);
        $this->assertSame('', $unformatted);
    }

    public function testUnformattedLineOmitsLevelTag(): void
    {
        $sink = new ConsoleSink($this->makeRunOptions(false), true);

        ob_start();
        $sink->write($this->record(LogLevel::Error, 'plain'));
        $output = (string) ob_get_clean();

        $this->assertSame('plain' . PHP_EOL, $output);
    }

    public function testDisabledSinkEmitsNothing(): void
    {
        $sink = new ConsoleSink($this->makeRunOptions(true), false);

        ob_start();
        $sink->write($this->record(LogLevel::Info, 'nothing'));
        $sink->writeRaw('also nothing');
        $output = (string) ob_get_clean();

        $this->assertSame('', $output);
    }

    public function testWriteRawEmitsMessageVerbatim(): void
    {
        $sink = new ConsoleSink($this->makeRunOptions(true), true);

        ob_start();
        $sink->writeRaw('command output');
        $output = (string) ob_get_clean();

        $this->assertSame('command output' . PHP_EOL, $output);
    }

    public function testAnyWriteClearsAnOpenProgressCounterFirst(): void
    {
        $sink = new ConsoleSink($this->makeRunOptions(false), true);

        ob_start();
        $sink->progress('File 1/2');
        $sink->write($this->record(LogLevel::Info, 'done'));
        $output = (string) ob_get_clean();
        ob_start();
        $sink->clearProgress();
        self::assertSame('', ob_get_clean());
        // The counter (8 chars) is cleared with a CR + 8 spaces + CR before the line.
        $this->assertStringContainsString("\r" . str_repeat(' ', 8) . "\r", $output);
        $this->assertStringContainsString('done', $output);
    }

    public function testKeepsAnsiColorOnStdout(): void
    {
        // The control for the strips in FileLogSink/TaskLogCapture. Without it, a
        // change that stopped emitting color altogether. Or one that stripped it in
        // the shared LogRecord. Would look identical to the intended behavior.
        $display = new DisplayUtils();
        $message = 'File: ' . $display->color('dark gray') . '/media/Show S01E01.mkv' . $display->colorReset();

        $sink = new ConsoleSink($this->makeRunOptions(true), true);

        ob_start();
        $sink->write($this->record(LogLevel::Info, $message));
        $output = (string) ob_get_clean();

        $this->assertStringContainsString("\e[1;30m", $output);
        $this->assertStringContainsString("\e[0m", $output);
        $this->assertStringContainsString('/media/Show S01E01.mkv', $output);
    }

    /**
     * The default (no explicit $enabled) is what every real caller uses. LoggerFactory
     * passes only the RunOptions. A detached child must land on "silent" through that path,
     * not merely be silenceable through the constructor argument no production code sets.
     */
    public function testTheDefaultHonorsTheSilencedEnvironment(): void
    {
        putenv(ConsoleOutput::ENV_VAR . '=1');
        ConsoleOutput::resetForTests();

        try {
            $sink = new ConsoleSink($this->makeRunOptions(true));
            self::assertFalse($sink->isEnabled());
        } finally {
            putenv(ConsoleOutput::ENV_VAR);
            ConsoleOutput::resetForTests();
        }
    }

    /** The control: without the variable, a CLI process still talks. */
    public function testTheDefaultStaysAudibleWithoutTheVariable(): void
    {
        putenv(ConsoleOutput::ENV_VAR);
        ConsoleOutput::resetForTests();

        $sink = new ConsoleSink($this->makeRunOptions(true));

        self::assertSame(PHP_SAPI === 'cli', $sink->isEnabled());
    }

    /**
     * EVERY channel, not just the leveled one.
     *
     * The 321 MB of worker-bootstrap.log was overwhelmingly Echo records (task banners,
     * "Results: (0 Total Files)") and progress counters. Both of which bypass the level
     * threshold by design. A silencing that only covered write() would have looked
     * correct in a test and changed almost nothing on disk.
     */
    public function testSilencingCoversEveryChannelIncludingEchoAndProgress(): void
    {
        $sink = new ConsoleSink($this->makeRunOptions(true), false);

        ob_start();
        $sink->write($this->record(LogLevel::Info, 'leveled'));
        $sink->write($this->record(LogLevel::Echo, 'echoed'));
        $sink->writeRaw('raw');
        $sink->progress('File 1/2');
        $sink->blankLine();
        $sink->clearProgress(true);
        $output = (string) ob_get_clean();

        self::assertSame('', $output);
    }

    private function record(LogLevel $level, string $message): LogRecord
    {
        return new LogRecord($level, $message, '2026-07-11 14:32:05.123 +00:00', 'test', 0);
    }

    private function makeRunOptions(bool $formatting): RunOptions
    {
        return RunOptionsFactory::with(['formatting' => $formatting]);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Logging\FileLogSink;
use App\Core\Logging\JobChildLog;
use App\Core\Logging\LiveLogSink;
use App\Core\Logging\LogFileAppend;
use App\Core\Logging\LogRecord;
use App\Core\Models\LogLevel;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\ShortWriteStream;

/**
 * A write that fills the disk keeps part of its line, and every log sink cuts that part off
 * again, so the line written after the disk is freed starts on a line of its own.
 */
final class LogFileAppendTest extends TestCase
{
    private const string DIRECTORY = ShortWriteStream::SCHEME . '://live';

    /** Read by {@see stamp()}. */
    private static ?string $stamp = null;

    public function testAShortWriteIsCutBackToTheLastWholeLine(): void
    {
        ShortWriteStream::during(static function (): void {
            $path = self::DIRECTORY . '/a.log';
            $handle = fopen($path, 'ab');
            self::assertIsResource($handle);
            fwrite($handle, "whole\n");
            ShortWriteStream::$room = 3;
            $written = fwrite($handle, "cut short\n");
            self::assertSame(3, $written);

            LogFileAppend::cutShortWrite($handle, (int) $written);
            fclose($handle);

            self::assertSame("whole\n", ShortWriteStream::$files[$path]);
            self::assertSame(3, ShortWriteStream::$room, 'the cut bytes are given back');
        });
    }

    public function testNothingWrittenIsNothingToCut(): void
    {
        ShortWriteStream::during(static function (): void {
            $path = self::DIRECTORY . '/a.log';
            $handle = fopen($path, 'ab');
            self::assertIsResource($handle);
            fwrite($handle, "whole\n");

            LogFileAppend::cutShortWrite($handle, 0);
            fclose($handle);

            self::assertSame("whole\n", ShortWriteStream::$files[$path]);
        });
    }

    public function testTheFileSinkStartsTheNextLineOnALineOfItsOwn(): void
    {
        ShortWriteStream::during(function (): void {
            $path = self::DIRECTORY . '/app.log';
            $config = self::createStub(Config::class);
            $config->method('settingInt')->willReturn(0);
            $runOptions = self::createStub(RunOptions::class);
            $runOptions->method('isWriteLogFile')->willReturn(true);
            $sink = new FileLogSink(new SystemMonotonicClock(), $config, $runOptions, $path, false, 0, static function (string $text): void {});

            $sink->write(self::record('before the disk filled'));
            ShortWriteStream::$room = 10;
            $sink->write(self::record('on the full disk'));
            ShortWriteStream::$room = null;
            $sink->write(self::record('after the disk was freed'));

            $lines = self::lines(ShortWriteStream::$files[$path]);
            self::assertCount(2, $lines);
            self::assertStringEndsWith('before the disk filled', $lines[0]);
            self::assertStringEndsWith('after the disk was freed', $lines[1]);
            self::assertStringStartsWith('[INFO] ' . self::stamp() . ': ', $lines[1], 'no part of the lost line is left before it');
        });
    }

    public function testTheLiveLogStartsTheNextLineOnALineOfItsOwn(): void
    {
        ShortWriteStream::during(function (): void {
            $sink = new LiveLogSink(new SystemMonotonicClock(), self::DIRECTORY);

            $sink->write(self::record('before the disk filled', 7));
            ShortWriteStream::$room = 10;
            $sink->write(self::record('on the full disk', 7));
            ShortWriteStream::$room = null;
            $sink->write(self::record('after the disk was freed', 7));

            $lines = self::lines(ShortWriteStream::$files[$sink->logFile(7)]);
            self::assertCount(2, $lines);
            self::assertStringEndsWith('after the disk was freed', $lines[1]);
            self::assertStringStartsWith('[INFO] ' . self::stamp() . ': ', $lines[1], 'no part of the lost line is left before it');
        });
    }

    public function testTheChildLogKeepsTheEntryAfterAFullDiskReadable(): void
    {
        ShortWriteStream::during(static function (): void {
            $log = new JobChildLog(self::DIRECTORY);

            $log->append(7, 1.0, 'before the disk filled');
            ShortWriteStream::$room = 10;
            $log->append(7, 2.0, 'on the full disk');
            ShortWriteStream::$room = null;
            $log->append(7, 3.0, 'after the disk was freed');

            self::assertSame([[1.0, 'before the disk filled'], [3.0, 'after the disk was freed']], $log->take(7));
        });
    }

    /** @return list<string> The file's lines, ended by either line break. */
    private static function lines(string $content): array
    {
        return preg_split('/\r?\n/', rtrim($content)) ?: [];
    }

    private static function record(string $message, int $jobId = 0): LogRecord
    {
        return new LogRecord(LogLevel::Info, $message, self::stamp(), jobId: $jobId);
    }

    /**
     * The start of the run's first UTC day, read once so every record and assertion agrees.
     * The file sink rotates a log whose first line is {@see SettingsRegistry::LOG_ROTATION_AGE_DAYS}
     * old, so a fixed date rotates the log under the test once that many days have passed.
     */
    private static function stamp(): string
    {
        return self::$stamp ??= gmdate('Y-m-d') . ' 00:00:00.000 +00:00';
    }
}

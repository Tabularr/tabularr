<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Models\LogLevel;
use App\Core\Process\CommandLine;
use App\Core\Process\ToolProgressDetail;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/** A running ffmpeg or mkvmerge, reported to a viewer asking for detail. */
final class ToolProgressDetailTest extends TestCase
{
    public function testOnlyFfmpegAndMkvmergeInAJobAreReported(): void
    {
        $logger = new SpyLogger();

        self::assertNotNull(ToolProgressDetail::forCommand(CommandLine::create('ffmpeg'), $logger, jobId: 5));
        self::assertNotNull(ToolProgressDetail::forCommand(CommandLine::create('/usr/bin/mkvmerge'), $logger, jobId: 5));
        self::assertNull(ToolProgressDetail::forCommand(CommandLine::create('mediainfo'), $logger, jobId: 5));
        self::assertNull(ToolProgressDetail::forCommand(CommandLine::create('ffmpeg'), $logger, jobId: 0));
    }

    public function testTheLatestProgressLineIsReportedEveryTenSeconds(): void
    {
        $now = 100.0;
        $logger = new SpyLogger();
        $detail = ToolProgressDetail::forCommand(CommandLine::create('ffmpeg'), $logger, static function () use (&$now): float {
            return $now;
        }, 5);
        self::assertNotNull($detail);

        $detail('', "Input #0\rframe=  100 fps= 50 time=00:00:04.00 speed=2x\r");
        $now = 109.0;
        $detail('', "frame=  200 fps= 50 time=00:00:08.00 speed=2x\r");
        self::assertSame([], $logger->messagesAt(LogLevel::Debug));

        $now = 112.5;
        $detail('', "frame=  300 fps= 50 time=00:00:12.00 speed=2x\r");
        $now = 115.0;
        $detail('', "frame=  350 fps= 50 time=00:00:14.00 speed=2x\r");

        self::assertSame(['ffmpeg has run for 12 s: frame= 300 fps= 50 time=00:00:12.00 speed=2x'], $logger->messagesAt(LogLevel::Debug));
    }

    public function testATimeWithNoProgressLineSaysHowLongTheToolHasRun(): void
    {
        $now = 0.0;
        $logger = new SpyLogger();
        $detail = ToolProgressDetail::forCommand(CommandLine::create('mkvmerge'), $logger, static function () use (&$now): float {
            return $now;
        }, 5);
        self::assertNotNull($detail);

        $now = 30.0;
        $detail("mkvmerge v90.0 ('Hanging On') 64-bit\n", '');

        self::assertSame(['mkvmerge has run for 30 s.'], $logger->messagesAt(LogLevel::Debug));
    }

    public function testMkvmergeProgressIsRead(): void
    {
        self::assertSame('Progress: 45%', ToolProgressDetail::progressLine("Progress: 12%\rProgress: 45%\r"));
        self::assertSame('', ToolProgressDetail::progressLine("The file is being analyzed.\n"));
    }
}

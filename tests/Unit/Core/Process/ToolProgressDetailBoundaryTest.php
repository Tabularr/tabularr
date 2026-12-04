<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Models\LogLevel;
use App\Core\Process\CommandLine;
use App\Core\Process\ToolProgressDetail;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

final class ToolProgressDetailBoundaryTest extends TestCase
{
    public function testTheIntervalIncludesItsBoundaryAndRestartsAfterEachReport(): void
    {
        $now = 100.0;
        $logger = new SpyLogger();
        $detail = ToolProgressDetail::forCommand(CommandLine::create('mkvmerge'), $logger, static function () use (&$now): float {
            return $now;
        }, 5);
        self::assertNotNull($detail);

        $detail('Progr', '');
        $now = 109.999;
        $detail('ess: ', '25%');
        self::assertSame([], $logger->messagesAt(LogLevel::Debug));
        $now = 110.0;
        $detail('', '');
        self::assertSame(['mkvmerge has run for 10 s: Progress: 25%'], $logger->messagesAt(LogLevel::Debug));
        $now = 119.999;
        $detail("\rProgress: 50%", '');
        self::assertCount(1, $logger->messagesAt(LogLevel::Debug));
        $now = 120.0;
        $detail('', '');
        self::assertSame([
            'mkvmerge has run for 10 s: Progress: 25%',
            'mkvmerge has run for 20 s: Progress: 50%',
        ], $logger->messagesAt(LogLevel::Debug));
    }

    public function testOldProgressLeavesTheTailAfter4096Bytes(): void
    {
        $now = 0.0;
        $logger = new SpyLogger();
        $detail = ToolProgressDetail::forCommand(CommandLine::create('ffmpeg'), $logger, static function () use (&$now): float {
            return $now;
        }, 5);
        self::assertNotNull($detail);

        $detail('frame= 1' . str_repeat('x', 4088), '');
        $now = 10.0;
        $detail('', '');
        self::assertSame(['ffmpeg has run for 10 s: ' . 'frame= 1' . str_repeat('x', 192)], $logger->messagesAt(LogLevel::Debug));
        $now = 20.0;
        $detail('x', '');
        self::assertSame([
            'ffmpeg has run for 10 s: ' . 'frame= 1' . str_repeat('x', 192),
            'ffmpeg has run for 20 s.',
        ], $logger->messagesAt(LogLevel::Debug));
    }

    public function testProgressNormalizationKeepsTheLatestLineAndLimitsCharacters(): void
    {
        self::assertSame('time=00:01 speed=2x', ToolProgressDetail::progressLine("frame=1\r\n \ttime=00:01  \t speed=2x \r\nordinary output\n"));
        self::assertSame('frame= ' . str_repeat('界', 193), ToolProgressDetail::progressLine('frame= ' . str_repeat('界', 194)));
        self::assertSame('', ToolProgressDetail::progressLine(''));
        self::assertNull(ToolProgressDetail::forCommand(CommandLine::create('mkvmerge'), new SpyLogger(), jobId: -1));
    }
}

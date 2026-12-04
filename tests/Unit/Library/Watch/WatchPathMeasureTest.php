<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Watch;

use App\Library\Watch\WatchPathMeasure;
use App\Library\Watch\WatchPathState;
use PHPUnit\Framework\TestCase;

/** A count that stopped early reads as a lower bound. */
final class WatchPathMeasureTest extends TestCase
{
    public function testACompleteCountReadsAsItIs(): void
    {
        self::assertSame('12,345', self::measure(12_345, true)->directoriesLabel());
    }

    public function testAStoppedCountReadsAsALowerBound(): void
    {
        self::assertSame('at least 8,193', self::measure(8_193, false)->directoriesLabel());
    }

    private static function measure(int $directories, bool $complete): WatchPathMeasure
    {
        return new WatchPathMeasure('/media/films', WatchPathState::Watched, $directories, $complete, 8192, '2026-11-13 12:00:00');
    }
}

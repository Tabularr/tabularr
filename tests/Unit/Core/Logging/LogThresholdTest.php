<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use App\Core\Logging\LogThreshold;
use App\Core\Models\LogLevel;
use PHPUnit\Framework\TestCase;

final class LogThresholdTest extends TestCase
{
    public function testInfoThresholdAllowsInfoAndAbove(): void
    {
        $t = LogThreshold::Info;

        $this->assertFalse($t->allows(LogLevel::Debug));
        $this->assertFalse($t->allows(LogLevel::Verbose));
        $this->assertTrue($t->allows(LogLevel::Info));
        $this->assertTrue($t->allows(LogLevel::Notice));
        $this->assertTrue($t->allows(LogLevel::Warning));
        $this->assertTrue($t->allows(LogLevel::Error));
    }

    public function testDebugThresholdAllowsEveryMessageLevel(): void
    {
        $t = LogThreshold::Debug;

        foreach ([LogLevel::Debug, LogLevel::Verbose, LogLevel::Info, LogLevel::Notice, LogLevel::Warning, LogLevel::Error] as $level) {
            $this->assertTrue($t->allows($level), $level->value . ' should be allowed at debug threshold');
        }
    }

    public function testNoticeThresholdSitsBetweenInfoAndWarning(): void
    {
        $t = LogThreshold::Notice;

        $this->assertFalse($t->allows(LogLevel::Info));
        $this->assertTrue($t->allows(LogLevel::Notice));
        $this->assertTrue($t->allows(LogLevel::Warning));
    }

    public function testSilentThresholdAllowsNothing(): void
    {
        $t = LogThreshold::Silent;

        foreach (LogLevel::cases() as $level) {
            $this->assertFalse($t->allows($level), $level->value . ' must be silenced');
        }
    }

    public function testEchoNeverClearsAnyThreshold(): void
    {
        // Echo is the raw CLI channel. It bypasses the threshold in Logger and is
        // never consulted here, so allows(Echo) is false for every threshold.
        foreach (LogThreshold::cases() as $t) {
            $this->assertFalse($t->allows(LogLevel::Echo));
        }
    }

    public function testTryFromNameIsCaseAndWhitespaceInsensitive(): void
    {
        $this->assertSame(LogThreshold::Warning, LogThreshold::tryFromName('  WARNING '));
        $this->assertSame(LogThreshold::Silent, LogThreshold::tryFromName('silent'));
        $this->assertSame(LogThreshold::Notice, LogThreshold::tryFromName('Notice'));
    }

    public function testTryFromNameReturnsNullForUnknownName(): void
    {
        $this->assertNull(LogThreshold::tryFromName('echo'));  // echo is a level, not a threshold
        $this->assertNull(LogThreshold::tryFromName('nope'));
        $this->assertNull(LogThreshold::tryFromName(''));
    }
}

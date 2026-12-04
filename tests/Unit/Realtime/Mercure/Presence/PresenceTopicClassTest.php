<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\Mercure\Presence;

use App\Realtime\Mercure\Presence\PresenceTopicClass;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see PresenceTopicClass::ttlSeconds}. The presence-cache freshness window per
 * topic class. Job-monitor topics get the tighter window (a monitor opened mid-run must see
 * live outcomes quickly); browser/dashboard topics tolerate the longer one.
 */
final class PresenceTopicClassTest extends TestCase
{
    public function testJobMonitorHasTheTighterWindow(): void
    {
        self::assertSame(0.5, PresenceTopicClass::JobMonitor->ttlSeconds());
    }

    public function testBrowserHasTheLongerWindow(): void
    {
        self::assertSame(1.0, PresenceTopicClass::Browser->ttlSeconds());
    }

    public function testJobMonitorIsStrictlyTighterThanBrowser(): void
    {
        // The whole point of the two classes: the monitor window must be the shorter one.
        self::assertLessThan(
            PresenceTopicClass::Browser->ttlSeconds(),
            PresenceTopicClass::JobMonitor->ttlSeconds(),
        );
    }
}

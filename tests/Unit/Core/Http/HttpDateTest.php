<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Http;

use App\Core\Http\HttpDate;
use PHPUnit\Framework\TestCase;

final class HttpDateTest extends TestCase
{
    public function testADateHeaderIsReadAsUtcAndAnythingElseIsNone(): void
    {
        self::assertSame(1_795_526_520, HttpDate::toUnixTime('Tue, 24 Nov 2026 13:22:00 GMT'));
        self::assertNull(HttpDate::toUnixTime(null));
        self::assertNull(HttpDate::toUnixTime(' '));
        self::assertNull(HttpDate::toUnixTime('not a date'));
    }
}

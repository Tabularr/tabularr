<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use App\Core\Logging\SystemTimezone;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

final class SystemTimezoneTest extends TestCase
{
    private string|false $originalTz;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalTz = getenv('TZ');
    }

    protected function tearDown(): void
    {
        if ($this->originalTz === false) {
            putenv('TZ');
        } else {
            putenv('TZ=' . $this->originalTz);
        }
        parent::tearDown();
    }

    public function testTzEnvVarWinsWhenValid(): void
    {
        putenv('TZ=America/New_York');

        self::assertSame('America/New_York', SystemTimezone::detect());
    }

    public function testGarbageTzFallsBackToAValidIdentifier(): void
    {
        putenv('TZ=Not/A_Real_Zone');

        $detected = SystemTimezone::detect();

        self::assertContains(
            $detected,
            DateTimeZone::listIdentifiers(),
            'detect() must never return an identifier PHP would reject',
        );
        self::assertNotSame('Not/A_Real_Zone', $detected);
    }

    public function testAlwaysReturnsAConstructibleZone(): void
    {
        putenv('TZ');

        // The whole point: the result can be fed straight into DateTimeZone
        // without a try/catch at the call site.
        $detected = SystemTimezone::detect();
        $zone = new DateTimeZone($detected);

        self::assertSame($detected, $zone->getName());
    }
}

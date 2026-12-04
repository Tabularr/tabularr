<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Recipe\V2;

use App\Tasks\TrackEdit\Recipe\V2\CustomRuleTiming;
use PHPUnit\Framework\TestCase;

final class CustomRuleTimingTest extends TestCase
{
    public function testAnAfterRuleLeavesTheFlagsDefaultTrackDecidesFrom(): void
    {
        self::assertSame(['before', 'after'], array_map(static fn(CustomRuleTiming $timing): string => $timing->value, CustomRuleTiming::cases()));
        self::assertSame(['default', 'forced'], CustomRuleTiming::FLAGS_AFTER_LEAVES);
    }
}

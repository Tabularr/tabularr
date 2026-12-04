<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit;

use App\Tasks\TrackEdit\TrackFlagState;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see TrackFlagState}. A source flag value with an explicit unknown state. The
 * logic is the value() tri-state projection and the fromNullable() nested ternary that maps
 * null/true/false back onto the three cases.
 */
final class TrackFlagStateTest extends TestCase
{
    public function testValueProjectsEachCaseToItsTriState(): void
    {
        self::assertTrue(TrackFlagState::KnownTrue->value());
        self::assertFalse(TrackFlagState::KnownFalse->value());
        self::assertNull(TrackFlagState::Unknown->value());
    }

    public function testFromNullableNullBecomesUnknown(): void
    {
        self::assertSame(TrackFlagState::Unknown, TrackFlagState::fromNullable(null));
    }

    public function testFromNullableTrueBecomesKnownTrue(): void
    {
        self::assertSame(TrackFlagState::KnownTrue, TrackFlagState::fromNullable(true));
    }

    public function testFromNullableFalseBecomesKnownFalse(): void
    {
        self::assertSame(TrackFlagState::KnownFalse, TrackFlagState::fromNullable(false));
    }

    public function testFromNullableAndValueRoundTrip(): void
    {
        // The two methods are inverses across all three inputs.
        foreach ([null, true, false] as $input) {
            self::assertSame($input, TrackFlagState::fromNullable($input)->value());
        }
    }
}

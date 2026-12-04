<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit;

use App\Tasks\TrackEdit\TrackFlagEdit;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see TrackFlagEdit}. An explicit flag operation in a compiled plan. The logic is
 * fromLegacy() mapping the nullable-bool legacy shape onto leave/on/off and value() projecting
 * back; the two are inverses.
 */
final class TrackFlagEditTest extends TestCase
{
    public function testFromLegacyMapsNullableBoolOntoTheThreeCases(): void
    {
        self::assertSame(TrackFlagEdit::Leave, TrackFlagEdit::fromLegacy(null));
        self::assertSame(TrackFlagEdit::On, TrackFlagEdit::fromLegacy(true));
        self::assertSame(TrackFlagEdit::Off, TrackFlagEdit::fromLegacy(false));
    }

    public function testValueProjectsEachCaseBackToNullableBool(): void
    {
        self::assertNull(TrackFlagEdit::Leave->value());
        self::assertTrue(TrackFlagEdit::On->value());
        self::assertFalse(TrackFlagEdit::Off->value());
    }

    public function testFromLegacyAndValueRoundTrip(): void
    {
        foreach ([null, true, false] as $input) {
            self::assertSame($input, TrackFlagEdit::fromLegacy($input)->value());
        }
    }
}

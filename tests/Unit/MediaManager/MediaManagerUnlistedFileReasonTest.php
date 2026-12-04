<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager;

use App\MediaManager\MediaManagerUnlistedFileReason;
use PHPUnit\Framework\TestCase;

/** Each reason reads as a count phrase whose verb agrees with the count. */
final class MediaManagerUnlistedFileReasonTest extends TestCase
{
    public function testTheVerbAgreesWithTheCount(): void
    {
        self::assertSame('1 file matches no track or episode it lists', MediaManagerUnlistedFileReason::NoEntry->countPhrase(1));
        self::assertSame('2 files match no track or episode it lists', MediaManagerUnlistedFileReason::NoEntry->countPhrase(2));
        self::assertSame('1 file repeats a track, episode, or movie another listed file holds', MediaManagerUnlistedFileReason::SlotHeld->countPhrase(1));
        self::assertSame('1 file sits at no track or episode', MediaManagerUnlistedFileReason::Unplaced->countPhrase(1));
        self::assertSame('2 files sit at no track or episode', MediaManagerUnlistedFileReason::Unplaced->countPhrase(2));
        self::assertSame('1,200 files repeat a track it lists in another folder of this album', MediaManagerUnlistedFileReason::HeldHere->countPhrase(1200));
    }

    public function testCountsJoinWithAnd(): void
    {
        self::assertSame(
            '3 files match no track or episode it lists and 1 file repeats a track, episode, or movie another listed file holds',
            MediaManagerUnlistedFileReason::countsPhrase(['no_entry' => 3, 'slot_held' => 1]),
        );
        self::assertSame('', MediaManagerUnlistedFileReason::countsPhrase([]));
    }

    /** Every code the SQL can return is bound, so a case never reads back as an unknown value. */
    public function testTheSqlBindsEveryReasonCode(): void
    {
        $values = array_map(static fn(array $binding): mixed => $binding[0], MediaManagerUnlistedFileReason::sql()->bindings);
        foreach (MediaManagerUnlistedFileReason::cases() as $case) {
            self::assertContains($case->value, $values);
        }
    }
}

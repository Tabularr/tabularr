<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit;

use App\Tasks\TrackEdit\TrackEditDisposition;
use PHPUnit\Framework\TestCase;

final class TrackEditDispositionTest extends TestCase
{
    public function testHasExactlyThreeCases(): void
    {
        $names = array_map(
            static fn(TrackEditDisposition $case): string => $case->name,
            TrackEditDisposition::cases(),
        );

        self::assertSame(['Changed', 'Completed', 'Skipped'], $names);
    }

    public function testIsPureEnumWithoutBackingValues(): void
    {
        // A pure enum's cases are singletons and carry no ->value.
        self::assertSame(TrackEditDisposition::Changed, TrackEditDisposition::Changed);
        self::assertNotSame(TrackEditDisposition::Changed, TrackEditDisposition::Completed);
        self::assertFalse(property_exists(TrackEditDisposition::Changed, 'value'));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Recipe\V2;

use App\Tasks\TrackEdit\Recipe\V2\KeepMode;
use App\Tasks\TrackEdit\StreamKind;
use PHPUnit\Framework\TestCase;

final class KeepModeTest extends TestCase
{
    public function testOnlySubtitlesOfferNoneAndVideoOffersNothing(): void
    {
        self::assertSame([], KeepMode::offeredFor(StreamKind::Video));
        self::assertSame([KeepMode::Leave, KeepMode::Only, KeepMode::Except], KeepMode::offeredFor(StreamKind::Audio));
        self::assertSame([KeepMode::Leave, KeepMode::Only, KeepMode::Except, KeepMode::None], KeepMode::offeredFor(StreamKind::Text));
    }

    public function testStoredValues(): void
    {
        self::assertSame(['leave', 'only', 'except', 'none'], array_map(static fn(KeepMode $mode): string => $mode->value, KeepMode::cases()));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Recipe\V2;

use App\Tasks\TrackEdit\Recipe\V2\DefaultMode;
use App\Tasks\TrackEdit\StreamKind;
use PHPUnit\Framework\TestCase;

final class DefaultModeTest extends TestCase
{
    public function testEachTypeOffersTheModesOfTheMockup(): void
    {
        self::assertSame([DefaultMode::Leave, DefaultMode::Position], DefaultMode::offeredFor(StreamKind::Video));
        self::assertSame(
            [DefaultMode::Leave, DefaultMode::Position, DefaultMode::OriginalLanguage, DefaultMode::Language, DefaultMode::None],
            DefaultMode::offeredFor(StreamKind::Audio),
        );
        self::assertSame(
            [DefaultMode::Leave, DefaultMode::Position, DefaultMode::Language, DefaultMode::None],
            DefaultMode::offeredFor(StreamKind::Text),
        );
    }
}

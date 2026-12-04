<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Recipe\V2;

use App\Tasks\TrackEdit\Recipe\V2\FlagMode;
use App\Tasks\TrackEdit\StreamKind;
use PHPUnit\Framework\TestCase;

final class FlagModeTest extends TestCase
{
    public function testOnlySubtitlesHaveTheFlagSettings(): void
    {
        self::assertSame([], FlagMode::offeredFor(StreamKind::Video));
        self::assertSame([], FlagMode::offeredFor(StreamKind::Audio));
        self::assertSame([FlagMode::Leave, FlagMode::FromTitle, FlagMode::Clear], FlagMode::offeredFor(StreamKind::Text));
    }
}

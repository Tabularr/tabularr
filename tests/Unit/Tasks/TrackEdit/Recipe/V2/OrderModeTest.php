<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Recipe\V2;

use App\Tasks\TrackEdit\Recipe\V2\OrderMode;
use App\Tasks\TrackEdit\StreamKind;
use PHPUnit\Framework\TestCase;

final class OrderModeTest extends TestCase
{
    public function testVideoHasNoOrder(): void
    {
        self::assertSame([], OrderMode::offeredFor(StreamKind::Video));
        self::assertSame([OrderMode::Leave, OrderMode::Sort], OrderMode::offeredFor(StreamKind::Audio));
        self::assertSame([OrderMode::Leave, OrderMode::Sort], OrderMode::offeredFor(StreamKind::Text));
    }
}

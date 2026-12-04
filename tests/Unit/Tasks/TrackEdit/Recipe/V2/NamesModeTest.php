<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Recipe\V2;

use App\Tasks\TrackEdit\Recipe\V2\NamesMode;
use App\Tasks\TrackEdit\StreamKind;
use PHPUnit\Framework\TestCase;

final class NamesModeTest extends TestCase
{
    public function testVideoHasNoLanguageName(): void
    {
        self::assertSame([NamesMode::Leave, NamesMode::Template, NamesMode::Clear], NamesMode::offeredFor(StreamKind::Video));
        $all = [NamesMode::Leave, NamesMode::LanguageName, NamesMode::Template, NamesMode::Clear];
        self::assertSame($all, NamesMode::offeredFor(StreamKind::Audio));
        self::assertSame($all, NamesMode::offeredFor(StreamKind::Text));
    }
}

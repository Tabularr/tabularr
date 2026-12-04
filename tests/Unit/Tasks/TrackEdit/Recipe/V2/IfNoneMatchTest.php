<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Recipe\V2;

use App\Tasks\TrackEdit\Recipe\V2\IfNoneMatch;
use App\Tasks\TrackEdit\StreamKind;
use PHPUnit\Framework\TestCase;

final class IfNoneMatchTest extends TestCase
{
    public function testOnlySubtitlesMayRemoveEveryTrack(): void
    {
        self::assertSame([], IfNoneMatch::offeredFor(StreamKind::Video));
        self::assertSame([IfNoneMatch::KeepAll, IfNoneMatch::SkipFile], IfNoneMatch::offeredFor(StreamKind::Audio));
        self::assertSame([IfNoneMatch::KeepAll, IfNoneMatch::SkipFile, IfNoneMatch::Remove], IfNoneMatch::offeredFor(StreamKind::Text));
    }

    public function testStoredValues(): void
    {
        self::assertSame(['keep_all', 'skip_file', 'remove'], array_map(static fn(IfNoneMatch $choice): string => $choice->value, IfNoneMatch::cases()));
    }
}

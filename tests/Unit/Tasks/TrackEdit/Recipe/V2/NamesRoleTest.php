<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Recipe\V2;

use App\Tasks\TrackEdit\Recipe\V2\NamesRole;
use App\Tasks\TrackEdit\StreamKind;
use PHPUnit\Framework\TestCase;

final class NamesRoleTest extends TestCase
{
    public function testAudioAndSubtitlesOfferEveryRoleAndVideoNone(): void
    {
        $all = [NamesRole::Forced, NamesRole::Sdh, NamesRole::AudioDescription, NamesRole::Commentary, NamesRole::Original];

        self::assertSame($all, NamesRole::offeredFor(StreamKind::Audio));
        self::assertSame($all, NamesRole::offeredFor(StreamKind::Text));
        self::assertSame([], NamesRole::offeredFor(StreamKind::Video));
    }

    /** The value names the track flag the role reads. */
    public function testTheValueIsTheFlagName(): void
    {
        self::assertSame(
            ['forced', 'hearing_impaired', 'visual_impaired', 'commentary', 'original'],
            array_map(static fn(NamesRole $role): string => $role->value, NamesRole::cases()),
        );
    }
}

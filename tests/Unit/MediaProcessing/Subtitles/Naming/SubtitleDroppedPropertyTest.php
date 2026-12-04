<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Naming;

use App\MediaProcessing\Subtitles\Naming\SubtitleDroppedProperty;
use PHPUnit\Framework\TestCase;

final class SubtitleDroppedPropertyTest extends TestCase
{
    public function testEachPropertyHasTheNameAWarningUses(): void
    {
        self::assertSame(
            ['commentary' => 'commentary', 'ad' => 'AD', 'original' => 'original', 'title' => 'a title'],
            array_combine(
                array_map(static fn(SubtitleDroppedProperty $property): string => $property->value, SubtitleDroppedProperty::cases()),
                array_map(static fn(SubtitleDroppedProperty $property): string => $property->label(), SubtitleDroppedProperty::cases()),
            ),
        );
    }
}

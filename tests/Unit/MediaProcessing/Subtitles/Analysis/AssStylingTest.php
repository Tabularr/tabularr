<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Analysis;

use App\MediaProcessing\Subtitles\Analysis\AssStyling;
use PHPUnit\Framework\TestCase;

final class AssStylingTest extends TestCase
{
    /** A script with no dialogue is not styled, since it has nothing to convert. */
    public function testOnlyPlainAndNoEventsAreNotStyledAndEveryCaseSaysWhatItFound(): void
    {
        foreach (AssStyling::cases() as $styling) {
            self::assertSame(!in_array($styling, [AssStyling::Plain, AssStyling::NoEvents], true), $styling->isStyled(), $styling->value);
            self::assertStringStartsWith('The track ', $styling->description());
            self::assertStringEndsWith('.', $styling->description());
        }
    }
}

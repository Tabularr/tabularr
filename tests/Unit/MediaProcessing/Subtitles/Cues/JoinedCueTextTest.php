<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Cues;

use App\MediaProcessing\Subtitles\Cues\JoinedCueText;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(JoinedCueText::class)]
final class JoinedCueTextTest extends TestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function pairs(): iterable
    {
        yield 'two at the bottom keep their order' => ['One', 'Two', "One\nTwo"];
        yield 'the one at the top comes first' => ['Below', '{\an8}Above', "Above\nBelow"];
        yield 'the first at the top stays first' => ['{\an8}Above', 'Below', "Above\nBelow"];
        yield 'two at the top stay there' => ['{\an8}One', '{\an8}Two', "{\\an8}One\nTwo"];
    }

    #[DataProvider('pairs')]
    public function testTheTextsOfTwoCuesBecomeOne(string $first, string $second, string $joined): void
    {
        self::assertSame($joined, JoinedCueText::of($first, $second));
    }
}

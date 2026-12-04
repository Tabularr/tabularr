<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Analysis\Language;

use App\MediaProcessing\Subtitles\Analysis\Language\SubtitleTextStripper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SubtitleTextStripperTest extends TestCase
{
    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function textProvider(): array
    {
        return [
            'ASS override blocks' => ['{\\an8}{\\i1}Where are you going?{\\i0}', ['Where are you going?']],
            'ASS line breaks and hard spaces' => ['First line\\NSecond\\hline', ['First line', 'Second line']],
            'ASS drawing to the end of the cue' => ['{\\p1}m 0 0 l 100 0 100 100 0 100{\\p0}Hello', ['Hello']],
            'HTML tags' => ['<i>I told you</i> <font color="#ff0">twice</font>', ['I told you twice']],
            'sound descriptions' => ["[DOOR SLAMS]\n(sighs) Fine.", ['Fine.']],
            'full-width brackets' => ['（笑）好的。【音乐】', ['好的。']],
            'lyric lines' => ["♪ Oh, baby, baby ♪\n# on the road again\nStop the car.", ['Stop the car.']],
            'upper-case speaker label' => ['- JOHN: Get in the car.', ['Get in the car.']],
            'capitalized speaker label' => ['Mary Jane: Not now.', ['Not now.']],
            'a colon inside a sentence stays' => ['I need three things: time, money and luck.', ['I need three things: time, money and luck.']],
            'empty lines drop' => ["\n\n  \nYes.\n", ['Yes.']],
        ];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('textProvider')]
    public function testStripsToTheSpokenDialogue(string $text, array $expected): void
    {
        self::assertSame($expected, (new SubtitleTextStripper())->strip($text));
    }
}

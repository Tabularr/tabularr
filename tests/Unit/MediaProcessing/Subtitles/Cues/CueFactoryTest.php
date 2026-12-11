<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Cues;

use App\MediaProcessing\Subtitles\Cues\CueFactory;
use App\MediaProcessing\Subtitles\Fixing\CueAnalyzer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CueFactoryTest extends TestCase
{
    private CueFactory $factory;

    protected function setUp(): void
    {
        $this->factory = new CueFactory(new CueAnalyzer());
    }

    public function testKeepsTimingIndexAndMarkup(): void
    {
        $cue = $this->factory->create(7, 1000, 2500, "<i>Hello</i>\nthere");

        self::assertSame(7, $cue->index);
        self::assertSame(1000, $cue->startMs);
        self::assertSame(2500, $cue->endMs);
        self::assertSame("<i>Hello</i>\nthere", $cue->markup);
        self::assertSame("Hello\nthere", $cue->text);
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function italicCases(): iterable
    {
        yield 'srt whole cue' => ["<i>We have until six.</i>", 'We have until six.', true];
        yield 'srt two lines both italic' => ["<i>One</i>\n<i>Two</i>", "One\nTwo", true];
        yield 'srt part italic' => ["<i>One</i>\nTwo", "One\nTwo", false];
        yield 'srt upper case tag' => ['<I>Loud</I>', 'Loud', true];
        yield 'plain' => ['Plain words', 'Plain words', false];
        yield 'ass override' => ['{\i1}Whisper{\i0}', 'Whisper', true];
        yield 'ass italic to the end' => ['{\an8\i1}Top line', 'Top line', true];
        yield 'ass italic switched off midway' => ['{\i1}On{\i0} off', 'On off', false];
        yield 'ass reset without a digit' => ['{\i1}{\i}Plain', 'Plain', false];
        yield 'ass clip is not italic' => ['{\iclip(0,0,10,10)}Clipped', 'Clipped', false];
        yield 'ass line break and hard space' => ['One\NTwo\hThree', "One\nTwo Three", false];
        yield 'ass lower case break' => ['One\nTwo', "One\nTwo", false];
        yield 'font tag stripped' => ['<font color="#ffff00">Yellow</font>', 'Yellow', false];
        yield 'position tag in srt' => ['{\an8}Up here', 'Up here', false];
        yield 'blank rows trimmed' => ["\n  Middle  \n", 'Middle', false];
        yield 'tags only' => ['<i></i>', '', false];
        yield 'bold underline and strike tags stripped' => ['<b>Bold</b> <u>under</u> <s>struck</s>', 'Bold under struck', false];
        yield 'webvtt class and voice tags stripped' => ['<v Bob><c.yellow>Hi</c></v>', 'Hi', false];
        yield 'less than and greater than kept' => ['Is 5 < 6 and 7 > 3 true?', 'Is 5 < 6 and 7 > 3 true?', false];
        yield 'angle-bracket text a player shows kept' => ['<Applause>', '<Applause>', false];
        yield 'italic beside kept angle-bracket text' => ['<i>Look</i> <here>', 'Look <here>', false];
    }

    #[DataProvider('italicCases')]
    public function testReadsTextAndItalic(string $markup, string $text, bool $italic): void
    {
        $cue = $this->factory->create(1, 0, 1000, $markup);

        self::assertSame($text, $cue->text);
        self::assertSame($italic, $cue->italic);
    }

    /** @return iterable<string, array{string, bool, bool}> */
    public static function flagCases(): iterable
    {
        yield 'bracketed sound' => ['[door creaks]', true, false];
        yield 'parenthesized sound' => ['<i>(distant bell ringing)</i>', true, false];
        yield 'speech with a sound inside' => ['Wait [gasps] what?', false, false];
        yield 'lyrics' => ['♪ Row, row, row your boat ♪', false, true];
        yield 'one note is not lyrics' => ['♪ humming', false, false];
        yield 'speech' => ['MARGARET: Someone rang the fog bell.', false, false];
        yield 'empty' => ['', false, false];
    }

    #[DataProvider('flagCases')]
    public function testFlagsSoundDescriptionAndLyrics(string $markup, bool $sound, bool $lyrics): void
    {
        $cue = $this->factory->create(1, 0, 1000, $markup);

        self::assertSame($sound, $cue->soundDescription);
        self::assertSame($lyrics, $cue->lyrics);
    }

    public function testNormalizesWindowsLineEndings(): void
    {
        self::assertSame("One\nTwo", $this->factory->create(1, 0, 1, "One\r\nTwo")->text);
    }
}

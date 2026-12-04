<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Cover;

use App\MediaProcessing\Subtitles\Cover\CoverAssWriter;
use App\MediaProcessing\Subtitles\Cover\CoverBoxStyle;
use App\MediaProcessing\Subtitles\Cover\CoverEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

final class CoverAssWriterTest extends TestCase
{
    use AssertsResults;

    /** The style line of the user's E03 sample ASS, which the defaults reproduce. */
    private const string SAMPLE_STYLE = 'Style: Default,Arial,20.0,&H00FFFFFF,&H0000FFFF,&H00000000,&H00000000,-1,0,0,0,100,100,0,0,3,3.0,0.0,2,10,10,26,1';

    public function testTheDefaultsReproduceTheSampleStyleLine(): void
    {
        self::assertSame(self::SAMPLE_STYLE, (new CoverAssWriter())->styleLine(new CoverBoxStyle()));
    }

    public function testTheScriptSetsNoPlayResAndStopsAutomaticWrapping(): void
    {
        $ass = $this->written([new CoverEvent(18_500, 20_980, 'Text')]);

        self::assertStringNotContainsString('PlayRes', $ass);
        self::assertStringContainsString("\nWrapStyle: 2\n", $ass);
        self::assertSame(1, substr_count($ass, "\nStyle: "));
        self::assertStringContainsString("\n" . self::SAMPLE_STYLE . "\n", $ass);
        self::assertStringNotContainsString("\r", $ass);
    }

    public function testEachEventIsADialogueLineInTheDefaultStyle(): void
    {
        $ass = $this->written([
            new CoverEvent(18_500, 20_980, "\u{00A0}Take a guess\u{00A0}"),
            new CoverEvent(3_723_450, 3_725_000, '{\an8}SIGN'),
        ]);

        self::assertStringEndsWith(
            "Dialogue: 0,0:00:18.50,0:00:20.98,Default,,0,0,0,,\u{00A0}Take a guess\u{00A0}\n"
            . "Dialogue: 0,1:02:03.45,1:02:05.00,Default,,0,0,0,,{\\an8}SIGN\n",
            $ass,
        );
    }

    /** @return iterable<string, array{int, string}> */
    public static function centiseconds(): iterable
    {
        yield 'a whole centisecond' => [12_340, '0:00:12.34'];
        yield 'under half rounds down' => [12_344, '0:00:12.34'];
        yield 'half rounds up' => [12_345, '0:00:12.35'];
        yield 'over half rounds up into the next second' => [12_996, '0:00:13.00'];
    }

    #[DataProvider('centiseconds')]
    public function testTimesRoundToTheNearestCentisecond(int $ms, string $expected): void
    {
        self::assertStringContainsString("Dialogue: 0,{$expected},", $this->written([new CoverEvent($ms, $ms + 1_000, 'x')]));
    }

    public function testTheBoxOptionsReachTheStyleLine(): void
    {
        $style = new CoverBoxStyle('Noto Sans', 22.5, false, 4.25, '#102030', 50, '#ffeedd', 40);

        self::assertSame(
            'Style: Default,Noto Sans,22.5,&H00DDEEFF,&H0000FFFF,&H80302010,&H80302010,0,0,0,0,100,100,0,0,3,4.25,0.0,2,10,10,40,1',
            (new CoverAssWriter())->styleLine($style),
        );
    }

    /** @return iterable<string, array{string, bool}> */
    public static function scripts(): iterable
    {
        $styles = "[V4+ Styles]\r\nFormat: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding\r\n";
        $events = "\r\n[Events]\r\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\r\n";

        yield 'a hand-made cover with CRLF endings' => [$styles . self::SAMPLE_STYLE . $events, true];
        yield 'a styled subtitle' => [$styles . "Style: Default,Arial,20,&H00FFFFFF,&H000000FF,&H00000000,&H00000000,0,0,0,0,100,100,0,0,1,2,2,2,10,10,10,1\r\n" . $events, false];
        yield 'a cover style beside an outlined one' => [$styles . self::SAMPLE_STYLE . "\r\nStyle: Sign,Arial,20,&H00FFFFFF,&H000000FF,&H00000000,&H00000000,0,0,0,0,100,100,0,0,1,2,2,8,10,10,10,1\r\n" . $events, false];
        yield 'no style' => [$events, false];
        yield 'not a script' => ['earlier', false];
    }

    #[DataProvider('scripts')]
    public function testACoverIsAScriptWhoseEveryStyleDrawsABox(string $script, bool $cover): void
    {
        self::assertSame($cover, CoverAssWriter::isCover($script));
    }

    public function testAWrittenScriptIsACover(): void
    {
        self::assertTrue(CoverAssWriter::isCover($this->written([new CoverEvent(0, 1_000, 'x')])));
    }

    public function testATransparentBoxHasFullAlpha(): void
    {
        self::assertStringContainsString(',&HFF000000,&HFF000000,', (new CoverAssWriter())->styleLine(new CoverBoxStyle(boxOpacity: 0)));
    }

    public function testNoEventsIsAFailure(): void
    {
        $result = (new CoverAssWriter())->write([], new CoverBoxStyle());

        self::assertTrue($result->isFailure());
    }

    /** @return iterable<string, array{CoverBoxStyle}> */
    public static function invalidStyles(): iterable
    {
        yield 'a comma in the font' => [new CoverBoxStyle(font: 'Arial,Bold')];
        yield 'a zero font size' => [new CoverBoxStyle(fontSize: 0)];
        yield 'a negative box padding' => [new CoverBoxStyle(boxPadding: -1)];
        yield 'a named box color' => [new CoverBoxStyle(boxColor: 'black')];
        yield 'an opacity over 100' => [new CoverBoxStyle(boxOpacity: 101)];
        yield 'a short text color' => [new CoverBoxStyle(textColor: '#FFF')];
        yield 'a margin past the script height' => [new CoverBoxStyle(bottomMargin: 289)];
    }

    #[DataProvider('invalidStyles')]
    public function testAnInvalidStyleIsAFailure(CoverBoxStyle $style): void
    {
        $result = (new CoverAssWriter())->write([new CoverEvent(0, 1_000, 'x')], $style);

        self::assertTrue($result->isFailure());
    }

    /** @param list<CoverEvent> $events */
    private function written(array $events): string
    {
        return self::assertSucceeded((new CoverAssWriter())->write($events, new CoverBoxStyle()));
    }
}

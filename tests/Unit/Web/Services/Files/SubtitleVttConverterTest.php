<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\Files;

use App\Web\Services\Files\SubtitleVttConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SubtitleVttConverterTest extends TestCase
{
    private SubtitleVttConverter $converter;

    protected function setUp(): void
    {
        $this->converter = new SubtitleVttConverter();
    }

    public function testAssTrimsTimestampsAndWhitespaceExposedByRemovingTags(): void
    {
        $ass = 'Dialogue: 0, 1:02:03.45 , 1:02:04.67 ,Default,,0,0,0,,{\\i1}  Hello {\\i0}';

        self::assertSame("WEBVTT\n\n1\n01:02:03.450 --> 01:02:04.670\nHello", $this->converter->assToVtt($ass));
    }

    // srtToVtt()

    public function testSrtToVttPrependsWebvttHeader(): void
    {
        $srt = "1\n00:00:01,000 --> 00:00:02,000\nHello world\n";
        $vtt = $this->converter->srtToVtt($srt);

        self::assertStringStartsWith("WEBVTT\n\n", $vtt);
    }

    public function testSrtToVttReplacesCommaWithDotInTimecodes(): void
    {
        $srt = "1\n00:01:23,456 --> 00:01:25,789\nLine 1\n";
        $vtt = $this->converter->srtToVtt($srt);

        self::assertStringContainsString('00:01:23.456', $vtt);
        self::assertStringContainsString('00:01:25.789', $vtt);
        self::assertStringNotContainsString('00:01:23,456', $vtt);
    }

    public function testSrtToVttHandlesMultipleCues(): void
    {
        $srt = "1\n00:00:01,000 --> 00:00:02,000\nFirst\n\n2\n00:00:03,000 --> 00:00:04,000\nSecond\n";
        $vtt = $this->converter->srtToVtt($srt);

        self::assertStringContainsString('First', $vtt);
        self::assertStringContainsString('Second', $vtt);
    }

    public function testSrtToVttHandlesEmptyInput(): void
    {
        $vtt = $this->converter->srtToVtt('');
        self::assertStringStartsWith("WEBVTT\n\n", $vtt);
    }

    // assToVtt()

    public function testAssToVttPrependsWebvttHeader(): void
    {
        $ass = "[Script Info]\nTitle: Test\n\n[Events]\nDialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Hello\n";
        $vtt = $this->converter->assToVtt($ass);

        self::assertStringStartsWith("WEBVTT\n\n", $vtt);
    }

    public function testAssToVttConvertsSingleDialogueLine(): void
    {
        $ass = "Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Hello world\n";
        $vtt = $this->converter->assToVtt($ass);

        self::assertStringContainsString('Hello world', $vtt);
        self::assertStringContainsString(' --> ', $vtt);
    }

    public function testAssToVttSkipsNonDialogueLines(): void
    {
        $ass = "[Script Info]\nTitle: My Script\n\n[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\nDialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Just this\n";
        $vtt = $this->converter->assToVtt($ass);

        self::assertStringContainsString('Just this', $vtt);
        self::assertStringNotContainsString('Script Info', $vtt);
    }

    public function testAssToVttStripsOverrideTags(): void
    {
        $ass = "Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,{\\an8}Hello{\\i1} world\n";
        $vtt = $this->converter->assToVtt($ass);

        self::assertStringContainsString('Hello world', $vtt);
        self::assertStringNotContainsString('{\\an8}', $vtt);
        self::assertStringNotContainsString('{\\i1}', $vtt);
    }

    public function testAssToVttConvertsSoftLinebreaks(): void
    {
        $ass = "Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Line one\\NLine two\n";
        $vtt = $this->converter->assToVtt($ass);

        self::assertStringContainsString("Line one\nLine two", $vtt);
    }

    public function testAssToVttNumbersCuesSequentially(): void
    {
        $ass = "Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,First\nDialogue: 0,0:00:03.00,0:00:04.00,Default,,0,0,0,,Second\nDialogue: 0,0:00:05.00,0:00:06.00,Default,,0,0,0,,Third\n";
        $vtt = $this->converter->assToVtt($ass);

        self::assertStringContainsString('1' . "\n", $vtt);
        self::assertStringContainsString('2' . "\n", $vtt);
        self::assertStringContainsString('3' . "\n", $vtt);
    }

    public function testAssToVttReturnsHeaderOnlyForNoDialogues(): void
    {
        $ass = "[Script Info]\nTitle: Test\n\n[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n";
        $vtt = $this->converter->assToVtt($ass);

        self::assertSame("WEBVTT\n\n", $vtt);
    }

    // assTimeToVtt (via assToVtt)

    public function testAssToVttConvertsCentisecondsToMilliseconds(): void
    {
        // ASS: 0:00:01.50 = 1 second 50 centiseconds = 1500ms
        $ass = "Dialogue: 0,0:00:01.50,0:00:02.75,Default,,0,0,0,,Time test\n";
        $vtt = $this->converter->assToVtt($ass);

        self::assertStringContainsString('00:00:01.500', $vtt);
        self::assertStringContainsString('00:00:02.750', $vtt);
    }
    // The ASS field grammar and the time conversion

    /**
     * A Dialogue line has ten comma-separated fields and the last one is the text,
     * which routinely contains commas of its own. The `10` limit on `explode` is what
     * keeps them there. Raise it and every comma in a line of dialogue starts a new
     * field, so `$parts[9]` is only the first clause and the rest of the sentence is
     * dropped from the subtitle.
     */
    public function testTheDialogueTextKeepsItsOwnCommas(): void
    {
        $ass = "Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Well, yes, but actually, no";

        self::assertSame(
            "WEBVTT\n\n1\n00:00:01.000 --> 00:00:02.000\nWell, yes, but actually, no",
            $this->converter->assToVtt($ass),
        );
    }

    /**
     * Start and end are read from fields 1 and 2. They are adjacent, same shape, and
     * swapping them produces a cue whose window runs backwards, which a player renders
     * as nothing at all rather than as an error.
     */
    public function testTheStartAndEndComeFromTheirOwnFieldsInThatOrder(): void
    {
        $ass = "Dialogue: 0,0:00:05.25,0:00:09.75,Default,,0,0,0,,Line";

        self::assertStringContainsString('00:00:05.250 --> 00:00:09.750', $this->converter->assToVtt($ass));
    }

    /**
     * A line with fewer than ten fields has no text field to read, so it is passed over
     * rather than producing a cue whose body is a style name. Skipping must not stop the
     * lines behind it. A malformed line early in a file would otherwise cost the rest.
     */
    public function testAShortDialogueLineIsSkippedWithoutStoppingTheOnesBehindIt(): void
    {
        $ass = implode("\n", [
            'Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0',
            'Dialogue: 0,0:00:03.00,0:00:04.00,Default,,0,0,0,,Second',
        ]);

        self::assertSame(
            "WEBVTT\n\n1\n00:00:03.000 --> 00:00:04.000\nSecond",
            $this->converter->assToVtt($ass),
            'the malformed line contributes nothing and does not consume the cue number',
        );
    }

    /**
     * A cue whose text is empty after tag-stripping produces no cue at all. An empty cue
     * is a blank subtitle box on screen, and it does not consume a cue number either.
     */
    public function testACueThatStripsToNothingIsDroppedAndDoesNotConsumeANumber(): void
    {
        $ass = implode("\n", [
            'Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,{\\an8}',
            'Dialogue: 0,0:00:03.00,0:00:04.00,Default,,0,0,0,,   ',
            'Dialogue: 0,0:00:05.00,0:00:06.00,Default,,0,0,0,,Real text',
        ]);

        self::assertSame(
            "WEBVTT\n\n1\n00:00:05.000 --> 00:00:06.000\nReal text",
            $this->converter->assToVtt($ass),
        );
    }

    /**
     * All three ASS whitespace escapes are translated, and each to its own character:
     * `\N` and `\n` are line breaks, `\h` is a hard space. Dropping one from the map
     * leaves the literal two-character escape on screen.
     */
    #[DataProvider('assWhitespaceEscapes')]
    public function testEachAssWhitespaceEscapeBecomesItsOwnCharacter(string $text, string $expected): void
    {
        $ass = 'Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,' . $text;

        self::assertSame(
            "WEBVTT\n\n1\n00:00:01.000 --> 00:00:02.000\n" . $expected,
            $this->converter->assToVtt($ass),
        );
    }

    /** @return array<string, array{string, string}> */
    public static function assWhitespaceEscapes(): array
    {
        return [
            'a soft line break' => ['first\\Nsecond', "first\nsecond"],
            'a hard line break' => ['first\\nsecond', "first\nsecond"],
            'a hard space'      => ['first\\hsecond', 'first second'],
            'all three at once' => ['a\\Nb\\nc\\hd', "a\nb\nc d"],
        ];
    }

    /**
     * ASS counts hundredths, WebVTT counts thousandths. The x10 is the whole conversion,
     * and getting it wrong is not visible as an error. Every cue simply drifts, by up to
     * nine tenths of a second on the last digit, which reads as a badly-timed subtitle file.
     *
     * The hour field is also widened to two digits. `0:00:01.00` is legal ASS and
     * `0:00:01.000` is not legal WebVTT.
     */
    #[DataProvider('assTimestamps')]
    public function testAnAssTimestampIsWidenedAndItsCentisecondsBecomeMilliseconds(string $ass, string $vtt): void
    {
        $line = 'Dialogue: 0,' . $ass . ',' . $ass . ',Default,,0,0,0,,Line';

        self::assertStringContainsString($vtt . ' --> ' . $vtt, $this->converter->assToVtt($line));
    }

    /** @return array<string, array{string, string}> */
    public static function assTimestamps(): array
    {
        return [
            'a one-digit hour widens'   => ['0:00:01.00', '00:00:01.000'],
            'centiseconds become milliseconds' => ['0:00:01.25', '00:00:01.250'],
            'a single trailing hundredth' => ['0:00:01.05', '00:00:01.050'],
            'the highest hundredth'     => ['0:00:01.99', '00:00:01.990'],
            'a two-digit hour'          => ['12:34:56.78', '12:34:56.780'],
            'a three-digit hour'        => ['123:00:00.00', '123:00:00.000'],
        ];
    }

    /**
     * A timestamp that is not in the ASS shape is passed through verbatim rather than
     * being coerced into something a player would accept as a different time. The regex is
     * anchored at both ends, which is what stops a longer string matching in its middle.
     */
    #[DataProvider('timestampsThatAreNotAss')]
    public function testATimestampOutsideTheAssShapeIsPassedThroughUntouched(string $given): void
    {
        $line = 'Dialogue: 0,' . $given . ',' . $given . ',Default,,0,0,0,,Line';

        self::assertStringContainsString($given . ' --> ' . $given, $this->converter->assToVtt($line));
    }

    /** @return array<string, array{string}> */
    public static function timestampsThatAreNotAss(): array
    {
        return [
            'already milliseconds'   => ['00:00:01.000'],
            'trailing text'          => ['0:00:01.00x'],
            'leading text'           => ['x0:00:01.00'],
            'no fractional part'     => ['0:00:01'],
            'a single-digit minute'  => ['0:0:01.00'],
        ];
    }

    /**
     * A Dialogue line is recognized after trimming, so a file indented or written with
     * CRLF endings still converts. A line that merely mentions "Dialogue:" later on is
     * not one.
     */
    #[DataProvider('linesAndWhetherTheyAreDialogue')]
    public function testALineIsDialogueOnlyWhenItStartsWithTheKeywordAfterTrimming(string $line, bool $isCue): void
    {
        $vtt = $this->converter->assToVtt($line);

        self::assertSame($isCue, str_contains($vtt, '-->'), $line);
    }

    /** @return array<string, array{string, bool}> */
    public static function linesAndWhetherTheyAreDialogue(): array
    {
        $body = '0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Line';

        return [
            'a plain dialogue line'   => ['Dialogue: ' . $body, true],
            'indented'                => ['    Dialogue: ' . $body, true],
            'a CRLF line ending'      => ["Dialogue: " . $body . "\r", true],
            'a comment mentioning it' => ['; see Dialogue: ' . $body, false],
            'a format line'           => ['Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text', false],
            'a section header'        => ['[Events]', false],
        ];
    }

    /**
     * The SRT converter's comma-to-dot rewrite is anchored on the timecode shape, so a
     * comma inside a line of dialogue is left where it is. Replacing every comma would
     * turn "Well, yes" into "Well. yes".
     */
    public function testTheSrtRewriteLeavesCommasInTheDialogueAlone(): void
    {
        $srt = "1\n00:00:01,000 --> 00:00:02,000\nWell, yes, but actually, no\n";

        self::assertSame(
            "WEBVTT\n\n1\n00:00:01.000 --> 00:00:02.000\nWell, yes, but actually, no\n",
            $this->converter->srtToVtt($srt),
        );
    }

    /**
     * The leading blank lines an SRT file often opens with are trimmed off its front only.
     * WebVTT requires the header to be followed by one blank line, and a second one ends
     * the cue block before it starts. Trailing content is untouched.
     */
    public function testTheSrtBodyIsLeftTrimmedSoTheHeaderIsFollowedByOneBlankLine(): void
    {
        $srt = "\n\n\n1\n00:00:01,000 --> 00:00:02,000\nHello\n\n";

        self::assertSame(
            // Front trimmed, the trailing blank line kept, and the timecode's comma rewritten.
            "WEBVTT\n\n1\n00:00:01.000 --> 00:00:02.000\nHello\n\n",
            $this->converter->srtToVtt($srt),
        );
    }
}

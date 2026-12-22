<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Formatting;

use App\Core\Utils\StringUtils;
use App\MediaProcessing\Subtitles\Formatting\AssFormattingPolicy;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleCleanerLineData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleLine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

final class AssFormattingPolicyTest extends TestCase
{
    use AssertsResults;

    private AssFormattingPolicy $policy;

    protected function setUp(): void
    {
        $stringUtils = self::createStub(StringUtils::class);
        $stringUtils->method('trimEachLine')->willReturnArgument(0);

        $this->policy = new AssFormattingPolicy($stringUtils);
    }

    private function makeFile(string $path = '/tmp/sub.ass'): SubtitleFile
    {
        return new SubtitleFile($path, new SubtitleCleanerFileData());
    }

    private function makeLine(string $text, float $start = 0.0, float $end = 1.0): SubtitleLine
    {
        $line = new SubtitleLine(new SubtitleCleanerLineData());
        $line->setText($text);
        $line->setStartTime($start);
        $line->setEndTime($end);
        return $line;
    }

    // -------------------------------------------------------------------------
    // Empty lines
    // -------------------------------------------------------------------------

    public function testEmptyLinesReturnsParsingFailure(): void
    {
        $result = $this->policy->formatToTarget($this->makeFile());
        $this->assertTrue($result->isParsingFailure());
    }

    // -------------------------------------------------------------------------
    // No-header path: generates default ASS headers
    // -------------------------------------------------------------------------

    public function testNoHeaderGeneratesDefaultAssScriptInfo(): void
    {
        $file = $this->makeFile();
        $file->setLines([$this->makeLine('Hello', 1.0, 2.0)]);

        $result = $this->policy->formatToTarget($file);

        $this->assertTrue($result->isSuccess());
        $contents = $file->getContents();
        $this->assertStringContainsString('[Script Info]', $contents);
        $this->assertStringContainsString('[V4+ Styles]', $contents);
        $this->assertStringContainsString('[Events]', $contents);
    }

    public function testNoHeaderOutputContainsDialogueLine(): void
    {
        $file = $this->makeFile();
        $file->setLines([$this->makeLine('Hello world', 1.0, 2.5)]);

        self::assertSucceeded($this->policy->formatToTarget($file));
        $contents = $file->getContents();

        $this->assertStringContainsString('Dialogue:', $contents);
        $this->assertStringContainsString('Hello world', $contents);
    }

    // -------------------------------------------------------------------------
    // normalizeTime. ASS format h:mm:ss.cs (centiseconds)
    // -------------------------------------------------------------------------

    public function testNormalizeTimeZeroSeconds(): void
    {
        $file = $this->makeFile();
        $file->setLines([$this->makeLine('A', 0.0, 0.0)]);
        self::assertSucceeded($this->policy->formatToTarget($file));
        $this->assertStringContainsString('0:00:00.00', $file->getContents());
    }

    public function testNormalizeTimeWithCentiseconds(): void
    {
        $file = $this->makeFile();
        $file->setLines([$this->makeLine('A', 1.5, 3.25)]);
        self::assertSucceeded($this->policy->formatToTarget($file));
        // 1.5s = 0:00:01.50, 3.25s = 0:00:03.25
        $this->assertStringContainsString('0:00:01.50', $file->getContents());
        $this->assertStringContainsString('0:00:03.25', $file->getContents());
    }

    /** A time whose hundredths round up carries into the second, and a time before zero is zero. */
    public function testATimeIsRoundedAsAWhole(): void
    {
        $file = $this->makeFile();
        $file->setLines([$this->makeLine('A', -0.5, 1.996), $this->makeLine('B', 59.9996, 3599.999)]);
        self::assertSucceeded($this->policy->formatToTarget($file));
        $this->assertStringContainsString('0:00:00.00,0:00:02.00,', $file->getContents());
        $this->assertStringContainsString('0:01:00.00,1:00:00.00,', $file->getContents());
    }

    public function testNormalizeTimeWithHours(): void
    {
        $file = $this->makeFile();
        $file->setLines([$this->makeLine('A', 3661.0, 3662.0)]);
        self::assertSucceeded($this->policy->formatToTarget($file));
        // 3661s = 1:01:01.00
        $this->assertStringContainsString('1:01:01.00', $file->getContents());
    }

    // -------------------------------------------------------------------------
    // getOutputFileName. Replaces .srt with .ass
    // -------------------------------------------------------------------------

    public function testGetOutputFileNameReplacesSrtExtension(): void
    {
        $result = $this->policy->getOutputFileName('/tmp/sub.srt');
        $this->assertTrue($result->isSuccess());
        $this->assertSame('/tmp/sub.ass', $result->getValue());
    }

    /** A file that waits for its place is converted into one that waits, under its new format's name. */
    public function testGetOutputFileNameKeepsTheWaitingEnding(): void
    {
        $result = $this->policy->getOutputFileName('/media/.tmp/.received-1.srt.tabularr-part');
        $this->assertTrue($result->isSuccess());
        $this->assertSame('/media/.tmp/.received-1.ass.tabularr-part', $result->getValue());
    }

    public function testGetOutputFileNameLeavesAssUnchanged(): void
    {
        $result = $this->policy->getOutputFileName('/tmp/sub.ass');
        $this->assertTrue($result->isSuccess());
        $this->assertSame('/tmp/sub.ass', $result->getValue());
    }

    /**
     * Case-insensitive on the source extension, for the reason spelled out on
     * {@see \Tests\Unit\MediaProcessing\Subtitles\Formatting\SrtFormattingPolicyTest::testGetOutputFileNameIsCaseInsensitive()}.
     */
    public function testGetOutputFileNameReplacesAnUpperCaseSrtExtension(): void
    {
        $upper = $this->policy->getOutputFileName('/tmp/Movie.SRT');
        $this->assertTrue($upper->isSuccess());
        $this->assertSame('/tmp/Movie.ass', $upper->getValue());

        $mixed = $this->policy->getOutputFileName('/tmp/Movie.SrT');
        $this->assertTrue($mixed->isSuccess());
        $this->assertSame('/tmp/Movie.ass', $mixed->getValue());

        // Only a trailing extension, and only that one.
        $embedded = $this->policy->getOutputFileName('/tmp/Movie.srt.mkv');
        $this->assertTrue($embedded->isSuccess());
        $this->assertSame('/tmp/Movie.srt.mkv', $embedded->getValue());
    }

    // -------------------------------------------------------------------------
    // With-header path: uses existing header structure
    // -------------------------------------------------------------------------

    public function testWithHeaderPathUsesProvidedHeader(): void
    {
        $file = $this->makeFile();
        $file->setHeader("[Script Info]\nTitle: Test");
        $file->setEventHeader('Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text');
        $line = $this->makeLine('Hello', 1.0, 2.0);
        $line->setFullLine('Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Hello');
        $file->setLines([$line]);

        $result = $this->policy->formatToTarget($file);

        $this->assertTrue($result->isSuccess());
        $contents = $file->getContents();
        $this->assertStringContainsString('[Script Info]', $contents);
        $this->assertStringContainsString('[Events]', $contents);
    }

    // -------------------------------------------------------------------------
    // The serialized file, whole
    // -------------------------------------------------------------------------

    /**
     * The generated-header branch, asserted as the whole document rather than by probing
     * for substrings.
     *
     * Every `Concat`/`ConcatOperandRemoval` mutant of the `Dialogue:` line escaped a
     * `assertStringContainsString('0:00:01.50')` check, because a shuffled line still
     * contains its timestamps. An ASS file is read back by a parser that splits on commas
     * in fixed positions, so field order IS the format.
     */
    public function testTheGeneratedAssDocumentInFull(): void
    {
        $file = $this->makeFile();
        $file->setLines([
            $this->makeLine('First line', 1.0, 2.5),
            $this->makeLine("Two\nlines", 3661.0, 3662.25),
        ]);

        $this->assertTrue($this->policy->formatToTarget($file)->isSuccess());

        $this->assertSame(implode("\n", [
            '[Script Info]',
            'Title: Converted from SRT',
            'ScriptType: v4.00+',
            'Collisions: Normal',
            'PlayDepth: 0',
            'ScaledBorderAndShadow: Yes',
            '',
            '[V4+ Styles]',
            'Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, '
            . 'BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, '
            . 'BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding',
            'Style: Default,Arial,20,&H00FFFFFF,&H000000FF,&H00000000,&H00000000,0,0,0,0,100,100,0,0,1,1,1,2,10,10,10,1',
            '',
            '[Events]',
            'Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text',
            'Dialogue: 0,0:00:01.00,0:00:02.50,Default,,0,0,0,,First line',
            'Dialogue: 0,1:01:01.00,1:01:02.25,Default,,0,0,0,,Two\\Nlines',
        ]), $file->getContents());
    }

    /**
     * The existing-header branch, whole: the header is trimmed and reprinted, `[Events]`
     * and the file's own `Format:` line follow, each dialogue is rebuilt from that format's
     * field order with its times refreshed, and the footer closes it.
     */
    public function testTheRewrittenAssDocumentInFull(): void
    {
        $file = $this->makeFile();
        $file->setHeader("[Script Info]\nTitle: Test\n\n");
        $file->setEventHeader('Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text');
        $file->setFooter("[Fonts]\n");

        $line = $this->makeLine('Hello, world', 1.0, 2.0);
        $line->setFullLine('Dialogue: 3,0:09:09.09,0:09:09.99,Signs,Bob,10,20,30,fx,Hello, world');
        $file->setLines([$line]);

        $this->assertTrue($this->policy->formatToTarget($file)->isSuccess());

        $this->assertSame(implode("\n", [
            '[Script Info]',
            'Title: Test',
            '',
            '[Events]',
            'Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text',
            // Layer/Style/Name/margins/effect are the line's own; only Start and End move.
            'Dialogue: 3,0:00:01.00,0:00:02.00,Signs,Bob,10,20,30,fx,Hello, world',
            '',
            "[Fonts]\n",
        ]), $file->getContents());
    }

    /**
     * A line the `Dialogue:`-shaped regex does not match is copied through untouched, with
     * the trailing newline that separates it from the next entry.
     */
    public function testAnUnrecognizedEventLineIsCopiedThrough(): void
    {
        $file = $this->makeFile();
        $file->setHeader('[Script Info]');
        $file->setEventHeader('Format: Layer, Start, End, Text');

        $line = $this->makeLine('junk', 1.0, 2.0);
        $line->setFullLine('this line has no key');
        $file->setLines([$line]);

        $this->assertTrue($this->policy->formatToTarget($file)->isSuccess());

        $this->assertStringContainsString("this line has no key\n", $file->getContents());
    }

    /**
     * A `Format:` line with no `Text` field, and an event line with fewer fields than the
     * format promises, are both copied through rather than rebuilt from an index that is
     * not there.
     */
    public function testAFormatWithoutTextAndAShortEventLineAreCopiedThrough(): void
    {
        $noText = $this->makeFile();
        $noText->setHeader('[Script Info]');
        $noText->setEventHeader('Format: Layer, Start, End');
        $a = $this->makeLine('x', 1.0, 2.0);
        $a->setFullLine('Dialogue: 0,0:00:01.00,0:00:02.00');
        $noText->setLines([$a]);

        $this->assertTrue($this->policy->formatToTarget($noText)->isSuccess());
        $this->assertStringContainsString("Dialogue: 0,0:00:01.00,0:00:02.00\n", $noText->getContents());

        $short = $this->makeFile();
        $short->setHeader('[Script Info]');
        $short->setEventHeader('Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text');
        $b = $this->makeLine('x', 1.0, 2.0);
        $b->setFullLine('Dialogue: 0,0:00:01.00');
        $short->setLines([$b]);

        $this->assertTrue($this->policy->formatToTarget($short)->isSuccess());
        $this->assertStringContainsString("Dialogue: 0,0:00:01.00\n", $short->getContents());
    }

    /**
     * With an EMPTY `Format:` line the field names are unknown, so each event line is
     * copied through. `empty($formatLine)` inverted would rebuild them off an empty map.
     */
    public function testAnEmptyFormatLineCopiesEveryEventThrough(): void
    {
        $file = $this->makeFile();
        $file->setHeader('[Script Info]');
        $file->setEventHeader('');

        $line = $this->makeLine('x', 1.0, 2.0);
        $line->setFullLine('Dialogue: 0,0:09:09.09,0:09:09.99,Default,,0,0,0,,x');
        $file->setLines([$line]);

        $this->assertTrue($this->policy->formatToTarget($file)->isSuccess());
        $this->assertStringContainsString(
            "Dialogue: 0,0:09:09.09,0:09:09.99,Default,,0,0,0,,x\n",
            $file->getContents(),
        );
    }

    /**
     * `processText()`: newlines become the ASS hard break `\N` and `<i>…</i>` becomes the
     * italic override pair. Both survive the round trip that a bare `assertStringContains`
     * on the timestamps could not see.
     */
    public function testProcessTextConvertsNewlinesAndItalics(): void
    {
        $file = $this->makeFile();
        $file->setLines([$this->makeLine("plain\n<i>italic</i> tail", 0.0, 1.0)]);

        $this->assertTrue($this->policy->formatToTarget($file)->isSuccess());

        $this->assertStringContainsString(
            'Dialogue: 0,0:00:00.00,0:00:01.00,Default,,0,0,0,,plain\\N{\\i1}italic{\\i0} tail',
            $file->getContents(),
        );
    }

    // -------------------------------------------------------------------------
    // normalizeTime, at every unit
    // -------------------------------------------------------------------------

    /**
     * Hours, minutes, seconds and centiseconds all at once, and each at a value where
     * being off by one unit, or rounding the wrong way, shows.
     *
     * @param float $seconds
     */
    #[DataProvider('assTimeProvider')]
    public function testNormalizeTimeAcrossEveryUnit(float $seconds, string $expected): void
    {
        $file = $this->makeFile();
        $file->setLines([$this->makeLine('A', $seconds, $seconds)]);

        $this->assertTrue($this->policy->formatToTarget($file)->isSuccess());
        $this->assertStringContainsString(',' . $expected . ',' . $expected . ',', $file->getContents());
    }

    /** @return array<string, array{0: float,1: string}> */
    public static function assTimeProvider(): array
    {
        return [
            'zero'                 => [0.0, '0:00:00.00'],
            'one centisecond'      => [0.01, '0:00:00.01'],
            'just under a second'  => [0.99, '0:00:00.99'],
            'exactly one minute'   => [60.0, '0:01:00.00'],
            'just under a minute'  => [59.99, '0:00:59.99'],
            'exactly one hour'     => [3600.0, '1:00:00.00'],
            'just under an hour'   => [3599.99, '0:59:59.99'],
            'two digit hours'      => [36000.0, '10:00:00.00'],
            'the lot'              => [45296.78, '12:34:56.78'],
        ];
    }
}

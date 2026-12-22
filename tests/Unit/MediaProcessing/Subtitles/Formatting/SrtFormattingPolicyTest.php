<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Formatting;

use App\Core\Logging\LoggerInterface;
use App\Core\Utils\StringUtils;
use App\MediaProcessing\Subtitles\Formatting\SrtFormattingPolicy;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleCleanerLineData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleLine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

final class SrtFormattingPolicyTest extends TestCase
{
    use AssertsResults;

    private SrtFormattingPolicy $policy;

    protected function setUp(): void
    {
        $stringUtils = self::createStub(StringUtils::class);
        // trimEachLine passes text through unchanged for test simplicity
        $stringUtils->method('trimEachLine')->willReturnArgument(0);

        $this->policy = new SrtFormattingPolicy(
            self::createStub(LoggerInterface::class),
            $stringUtils,
        );
    }

    /** A time whose milliseconds round up carries into the second, and a time before zero is zero. */
    public function testATimeIsRoundedAsAWhole(): void
    {
        $file = $this->makeFile();
        $file->setLines([$this->makeLine('A', -0.5, 1.9996), $this->makeLine('B', 59.9996, 3599.9999)]);
        self::assertSucceeded($this->policy->formatToTarget($file));
        $this->assertStringContainsString("00:00:00,000 --> 00:00:02,000\n", $file->getContents());
        $this->assertStringContainsString("00:01:00,000 --> 01:00:00,000\n", $file->getContents());
    }

    /** A cue's SubRip coordinates stay on its timing line, and a WebVTT cue setting does not reach the SRT. */
    public function testSubRipCoordinatesSurviveARewrite(): void
    {
        $boxed = $this->makeLine('Boxed', 1.0, 2.0);
        $boxed->setStyle('X1:100 X2:500 Y1:10 Y2:40');
        $vtt = $this->makeLine('Placed', 3.0, 4.0);
        $vtt->setStyle('align:start position:10%');
        $file = $this->makeFile();
        $file->setLines([$boxed, $vtt]);

        self::assertSucceeded($this->policy->formatToTarget($file));

        $this->assertStringContainsString("1\n00:00:01,000 --> 00:00:02,000 X1:100 X2:500 Y1:10 Y2:40\nBoxed\n", $file->getContents());
        $this->assertStringContainsString("2\n00:00:03,000 --> 00:00:04,000\nPlaced\n", $file->getContents());
    }

    private function makeFile(string $path = '/tmp/sub.srt'): SubtitleFile
    {
        return new SubtitleFile($path, new SubtitleCleanerFileData());
    }

    private function makeLine(string $text, float $start, float $end): SubtitleLine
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
    // Output format: block number, timestamp, text, blank line
    // -------------------------------------------------------------------------

    public function testFormatsLineIntoSrtBlocks(): void
    {
        $file = $this->makeFile();
        $file->setLines([$this->makeLine('Hello', 1.0, 2.5)]);

        $result = $this->policy->formatToTarget($file);

        $this->assertTrue($result->isSuccess());
        $contents = $file->getContents();
        $this->assertStringContainsString('1', $contents);
        $this->assertStringContainsString('00:00:01,000 --> 00:00:02,500', $contents);
        $this->assertStringContainsString('Hello', $contents);
    }

    public function testMultipleBlocksAreNumberedSequentially(): void
    {
        $file = $this->makeFile();
        $file->setLines([
            $this->makeLine('First', 0.0, 1.0),
            $this->makeLine('Second', 2.0, 3.0),
            $this->makeLine('Third', 4.0, 5.0),
        ]);

        self::assertSucceeded($this->policy->formatToTarget($file));
        $contents = $file->getContents();

        // Sequence numbers 1, 2, 3 appear in the output
        $this->assertStringContainsString("\n1\n", "\n" . $contents);
        $this->assertStringContainsString('First', $contents);
        $this->assertStringContainsString('Second', $contents);
        $this->assertStringContainsString('Third', $contents);
    }

    // -------------------------------------------------------------------------
    // normalizeTime. SRT format hh:mm:ss,mmm
    // -------------------------------------------------------------------------

    public function testNormalizeTimeZeroSeconds(): void
    {
        $file = $this->makeFile();
        $file->setLines([$this->makeLine('A', 0.0, 0.0)]);
        self::assertSucceeded($this->policy->formatToTarget($file));
        $this->assertStringContainsString('00:00:00,000', $file->getContents());
    }

    public function testNormalizeTimeWithMilliseconds(): void
    {
        $file = $this->makeFile();
        $file->setLines([$this->makeLine('A', 0.5, 1.25)]);
        self::assertSucceeded($this->policy->formatToTarget($file));
        $this->assertStringContainsString('00:00:00,500', $file->getContents());
        $this->assertStringContainsString('00:00:01,250', $file->getContents());
    }

    public function testNormalizeTimeWithHours(): void
    {
        $file = $this->makeFile();
        $file->setLines([$this->makeLine('A', 3661.0, 3662.0)]);
        self::assertSucceeded($this->policy->formatToTarget($file));
        // 3661s = 1h 1m 1s
        $this->assertStringContainsString('01:01:01,000', $file->getContents());
    }

    // -------------------------------------------------------------------------
    // Lines sorted by start time, modified flag set if reordered
    // -------------------------------------------------------------------------

    public function testOutOfOrderLinesAreSortedAndModifiedFlagSet(): void
    {
        $file = $this->makeFile();
        $file->setLines([
            $this->makeLine('Second', 2.0, 3.0),
            $this->makeLine('First', 0.0, 1.0),
        ]);

        self::assertSucceeded($this->policy->formatToTarget($file));

        $contents = $file->getContents();
        $firstPos = strpos($contents, 'First');
        $secondPos = strpos($contents, 'Second');
        $this->assertLessThan($secondPos, $firstPos);
        $this->assertTrue($file->isModified());
    }

    /**
     * Cues out of order are noted at the debug level with the name of the class, and the line
     * does not call itself a warning, because the change reason already tells a run about it and
     * a page that reads a subtitle's facts sorts its cues too.
     */
    public function testOutOfOrderCuesAreNotedAtTheDebugLevelWithTheClassName(): void
    {
        $logger = new \Tests\Support\Logging\SpyLogger();
        $stringUtils = self::createStub(StringUtils::class);
        $stringUtils->method('trimEachLine')->willReturnArgument(0);
        $file = $this->makeFile();
        $file->setLines([
            $this->makeLine('Second', 2.0, 3.0),
            $this->makeLine('First', 0.0, 1.0),
        ]);

        self::assertSucceeded((new SrtFormattingPolicy($logger, $stringUtils))->formatToTarget($file));

        $noted = array_values(array_filter($logger->entries, static fn(array $entry): bool => is_string($entry['message']) && str_contains($entry['message'], 'start time')));
        self::assertCount(1, $noted);
        self::assertSame(\App\Core\Models\LogLevel::Debug, $noted[0]['level']);
        self::assertSame(\App\Core\Logging\LogCategory::forClass(SrtFormattingPolicy::class), $noted[0]['category']);
        self::assertStringNotContainsStringIgnoringCase('warning', (string) $noted[0]['message']);
    }

    public function testAlreadySortedLinesDoNotSetModifiedFlag(): void
    {
        $file = $this->makeFile();
        $file->setLines([
            $this->makeLine('First', 0.0, 1.0),
            $this->makeLine('Second', 2.0, 3.0),
        ]);

        self::assertSucceeded($this->policy->formatToTarget($file));

        $this->assertFalse($file->isModified());
    }

    // -------------------------------------------------------------------------
    // getOutputFileName. Replaces ass/vtt/webvtt extension with srt
    // -------------------------------------------------------------------------

    public function testGetOutputFileNameReplaceAssExtension(): void
    {
        $result = $this->policy->getOutputFileName('/tmp/sub.ass');
        $this->assertTrue($result->isSuccess());
        $this->assertSame('/tmp/sub.srt', $result->getValue());
    }

    /** A file that waits for its place is converted into one that waits, under its new format's name. */
    public function testGetOutputFileNameKeepsTheWaitingEnding(): void
    {
        $result = $this->policy->getOutputFileName('/media/.tmp/.received-1.VTT.tabularr-part');
        $this->assertTrue($result->isSuccess());
        $this->assertSame('/media/.tmp/.received-1.srt.tabularr-part', $result->getValue());
    }

    public function testGetOutputFileNameReplaceVttExtension(): void
    {
        $result = $this->policy->getOutputFileName('/tmp/sub.vtt');
        $this->assertTrue($result->isSuccess());
        $this->assertSame('/tmp/sub.srt', $result->getValue());
    }

    public function testGetOutputFileNameLeaveSrtUnchanged(): void
    {
        $result = $this->policy->getOutputFileName('/tmp/sub.srt');
        $this->assertTrue($result->isSuccess());
        $this->assertSame('/tmp/sub.srt', $result->getValue());
    }

    // -------------------------------------------------------------------------
    // The serialized file, whole
    // -------------------------------------------------------------------------

    /**
     * An SRT document is four lines per cue, index, timing, text, blank, and this asserts
     * all of it rather than probing for a timestamp.
     *
     * The numbering starts at 1 (`$index` is incremented BEFORE it is emitted), the arrow
     * is ` --> ` with its spaces, and the file ends with the blank line after the last cue,
     * which is what tells a parser the cue is over.
     */
    public function testTheSerializedSrtDocumentInFull(): void
    {
        $file = $this->makeFile();
        $file->setLines([
            $this->makeLine('First', 1.0, 2.5),
            $this->makeLine("Two\nlines", 3.0, 4.0),
        ]);

        $this->assertTrue($this->policy->formatToTarget($file)->isSuccess());

        $this->assertSame(implode("\n", [
            '1',
            '00:00:01,000 --> 00:00:02,500',
            'First',
            '',
            '2',
            '00:00:03,000 --> 00:00:04,000',
            "Two\nlines",
            '',
        ]), $file->getContents());
    }

    /** Re-sorted cues are renumbered in their new order, not the delivered one. */
    public function testOutOfOrderCuesAreRenumberedInTimeOrder(): void
    {
        $file = $this->makeFile();
        $file->setLines([
            $this->makeLine('Later', 9.0, 10.0),
            $this->makeLine('Earlier', 1.0, 2.0),
        ]);

        $this->assertTrue($this->policy->formatToTarget($file)->isSuccess());

        $this->assertSame(implode("\n", [
            '1',
            '00:00:01,000 --> 00:00:02,000',
            'Earlier',
            '',
            '2',
            '00:00:09,000 --> 00:00:10,000',
            'Later',
            '',
        ]), $file->getContents());
        $this->assertTrue($file->isModified());
    }

    // -------------------------------------------------------------------------
    // normalizeTime, at every unit
    // -------------------------------------------------------------------------

    /**
     * Every unit of `HH:MM:SS,mmm`, each at a value where being one off, or rounding the
     * wrong way. Changes the answer. The existing cases all sat inside the first minute,
     * so the hour and minute weights were pinned by nothing.
     */
    #[DataProvider('srtTimeProvider')]
    public function testNormalizeTimeAcrossEveryUnit(float $seconds, string $expected): void
    {
        $file = $this->makeFile();
        $file->setLines([$this->makeLine('A', $seconds, $seconds)]);

        $this->assertTrue($this->policy->formatToTarget($file)->isSuccess());
        $this->assertStringContainsString($expected . ' --> ' . $expected, $file->getContents());
    }

    /** @return array<string, array{0: float,1: string}> */
    public static function srtTimeProvider(): array
    {
        return [
            'zero'                => [0.0, '00:00:00,000'],
            'one millisecond'     => [0.001, '00:00:00,001'],
            'just under a second' => [0.999, '00:00:00,999'],
            'exactly one minute'  => [60.0, '00:01:00,000'],
            'just under a minute' => [59.999, '00:00:59,999'],
            'exactly one hour'    => [3600.0, '01:00:00,000'],
            'just under an hour'  => [3599.999, '00:59:59,999'],
            'two digit hours'     => [36000.0, '10:00:00,000'],
            'the lot'             => [45296.789, '12:34:56,789'],
        ];
    }

    // -------------------------------------------------------------------------
    // getOutputFileName. Case, and the extensions it does not touch
    // -------------------------------------------------------------------------

    /**
     * The rename is case-insensitive on the source extension and lower-cases the target.
     *
     * Everything else in this subsystem decides on a lowered extension.
     * `SubtitleFile::getExtension()` lowers, `SubtitleTrimmer` and `SubtitleFormatter`
     * dispatch on that, `SidecarSubtitleScanner` matches sidecars case-insensitively, and
     * this did not, so a `.ASS` input came back unchanged and
     * `SubtitleConversionPipeline` wrote the converted SRT over the ASS file: the original
     * destroyed, no `.srt` produced.
     *
     * @param non-empty-string $input
     */
    #[DataProvider('srtOutputNameProvider')]
    public function testGetOutputFileNameIsCaseInsensitive(string $input, string $expected): void
    {
        $result = $this->policy->getOutputFileName($input);

        $this->assertTrue($result->isSuccess());
        $this->assertSame($expected, $result->getValue());
    }

    /** @return array<string, array{0: string,1: string}> */
    public static function srtOutputNameProvider(): array
    {
        return [
            'ass'                  => ['/tmp/Movie.ass', '/tmp/Movie.srt'],
            'ASS'                  => ['/tmp/Movie.ASS', '/tmp/Movie.srt'],
            'AsS'                  => ['/tmp/Movie.AsS', '/tmp/Movie.srt'],
            'vtt'                  => ['/tmp/Movie.vtt', '/tmp/Movie.srt'],
            'VTT'                  => ['/tmp/Movie.VTT', '/tmp/Movie.srt'],
            'webvtt'               => ['/tmp/Movie.webvtt', '/tmp/Movie.srt'],
            'WEBVTT'               => ['/tmp/Movie.WEBVTT', '/tmp/Movie.srt'],
            'srt is left alone'    => ['/tmp/Movie.srt', '/tmp/Movie.srt'],
            'SRT is left alone'    => ['/tmp/Movie.SRT', '/tmp/Movie.SRT'],
            'sup is left alone'    => ['/tmp/Movie.sup', '/tmp/Movie.sup'],
            'only the last one'    => ['/tmp/Movie.ass.mkv', '/tmp/Movie.ass.mkv'],
            'a dotted stem stays'  => ['/tmp/Movie.en.forced.ass', '/tmp/Movie.en.forced.srt'],
        ];
    }
}

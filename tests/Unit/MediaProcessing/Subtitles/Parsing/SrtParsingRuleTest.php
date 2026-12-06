<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Parsing;

use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\StringUtils;
use App\MediaProcessing\Subtitles\Parsing\SrtParsingRule;
use App\MediaProcessing\Subtitles\Parsing\SubtitleLineFactory;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleLine;
use App\MediaProcessing\Subtitles\SubtitleTextNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Subtitles\SrtReaderEdgeCases;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class SrtParsingRuleTest extends TestCase
{
    use AssertsResults;

    use CreatesTemporaryDirectories;

    /** @var LoggerInterface&Stub */
    private LoggerInterface $logger;

    private StringUtils $stringUtils;
    private SubtitleLineFactory $lineFactory;
    private SrtParsingRule $rule;

    protected function setUp(): void
    {
        $this->logger = self::createStub(LoggerInterface::class);

        // Use real StringUtils. Its convertSubtitleTimeToSeconds and trimEachLine have
        // working implementations for valid SRT data.
        $this->stringUtils = new StringUtils($this->logger);
        $this->lineFactory = new SubtitleLineFactory();
        $this->rule = new SrtParsingRule($this->logger, $this->lineFactory, $this->stringUtils);
    }

    public function testALongRunOfDigitsIsScannedOnce(): void
    {
        $started = hrtime(true);
        $result = $this->rule->parseFile($this->createFile(str_repeat('1', 2_000_000)));

        $this->assertTrue($result->isSuccess());
        $this->assertLessThan(20.0, (hrtime(true) - $started) / 1e9);
    }

    /** @return iterable<string, array{string}> */
    public static function textsThatOnceTookTheSquareOfTheirLength(): iterable
    {
        $time = '00:00:01,000';
        yield 'a line of arrows that never ends' => [str_repeat($time . '-->', 70_000)];
        yield 'a line of arrows apart that never ends' => [str_repeat($time . ' -->' . str_repeat(' ', 500), 4_000)];
        yield 'cues with a long run of spaces each' => [str_repeat($time . '-->' . $time . "\nHi" . str_repeat(' ', 250) . "x\n\n", 60_000)];
        yield 'a line of tildes that never ends' => [str_repeat($time . '~', 70_000)];
        yield 'a line of tildes apart that never ends' => [str_repeat($time . ' ~' . str_repeat(' ', 500), 4_000)];
        yield 'tilde cues with a long run of spaces each' => [str_repeat($time . '~' . $time . "\nHi" . str_repeat(' ', 250) . "x\n\n", 60_000)];
    }

    #[DataProvider('textsThatOnceTookTheSquareOfTheirLength')]
    public function testATextTakesTimeInProportionToItsLength(string $text): void
    {
        $started = hrtime(true);
        $result = $this->rule->parseFile($this->createFile($text));

        $this->assertTrue($result->isSuccess());
        $this->assertLessThan(5.0, (hrtime(true) - $started) / 1e9);
    }

    public function testTheWhitespaceAroundACueIsReadAsItWasBefore(): void
    {
        $file = $this->createFile("00:00:01,000 --> 00:00:02,000\n\n\n  2 \n\n00:00:03,000-->00:00:04,000 X1:5\n \n Two\n\nmore  \n3\n00:00:05.5 --> 00:00:06.5\n\n\n");

        $this->assertTrue($this->rule->parseFile($file)->isSuccess());
        $this->assertSame(['', "Two\nmore", ''], array_map(static fn($line): string => trim($line->getText()), $file->getLines()));
        $this->assertSame(['', 'X1:5', ''], array_map(static fn($line): string => $line->getStyle(), $file->getLines()));
    }

    public function testADigitRunBeforeATimeIsStillItsIndex(): void
    {
        $file = $this->createFile("00012\n00:00:01,000 --> 00:00:02,000\nOne\n\n13\n00:00:03,000 --> 00:00:04,000\nTwo\n");

        $this->assertTrue($this->rule->parseFile($file)->isSuccess());
        $this->assertSame([12, 13], array_map(static fn($line): int => $line->getIndex(), $file->getLines()));
    }

    public function testMoreCuesThanAnySubtitleHoldsIsAParseFailure(): void
    {
        $result = $this->rule->parseFile($this->createFile(str_repeat('-->', SettingsRegistry::SUBTITLE_MAX_CUES + 1)));

        $this->assertTrue($result->isParsingFailure());
        $this->assertStringContainsString('Too many cues', $result->getMessage());
    }

    public function testTimingLinesJoinedByATildeCountTowardTheMostCues(): void
    {
        $result = $this->rule->parseFile($this->createFile(str_repeat("1:0.0~1:0.0\n", SettingsRegistry::SUBTITLE_MAX_CUES + 1)));

        $this->assertTrue($result->isParsingFailure());
        $this->assertStringContainsString('Too many cues', $result->getMessage());
    }

    // Basic parsing

    public function testParseFileParsesSingleSrtBlock(): void
    {
        $srt = "1\n00:00:01,000 --> 00:00:02,500\nHello world\n";
        $file = $this->createFile($srt);

        $result = $this->rule->parseFile($file);

        $this->assertTrue($result->isSuccess());
        $this->assertCount(1, $file->getLines());
        $line = $file->getLines()[0];
        $this->assertSame('Hello world', $line->getText());
        $this->assertSame(1.0, $line->getStartTime());
        $this->assertSame(2.5, $line->getEndTime());
        $this->assertSame(1, $line->getIndex());
    }

    public function testParseFileParsesMultipleSrtBlocks(): void
    {
        $srt = "1\n00:00:01,000 --> 00:00:02,000\nFirst\n\n"
            . "2\n00:00:03,000 --> 00:00:04,000\nSecond\n";
        $file = $this->createFile($srt);

        $result = $this->rule->parseFile($file);

        $this->assertTrue($result->isSuccess());
        $lines = $file->getLines();
        $this->assertCount(2, $lines);
        $this->assertSame('First', $lines[0]->getText());
        $this->assertSame('Second', $lines[1]->getText());
    }

    /**
     * The cleaner reads the same cues SubFixer reads from each reader edge case.
     *
     * @param list<array{int, int, string}> $expected
     */
    #[DataProvider('readerEdgeCases')]
    public function testReaderEdgeCaseKeepsEveryCue(string $source, array $expected): void
    {
        $normalized = (new SubtitleTextNormalizer($this->logger))->normalize($source);
        $file = $this->createFile($normalized);

        self::assertTrue($this->rule->parseFile($file)->isSuccess());
        self::assertCount(count($expected), $file->getLines());

        foreach ($expected as $position => [$startMs, $endMs, $text]) {
            $line = $file->getLines()[$position];
            self::assertSame($startMs, (int) round(($line->getStartTime() ?? -1) * 1000));
            self::assertSame($endMs, (int) round(($line->getEndTime() ?? -1) * 1000));
            self::assertSame($text, $line->getText());
        }
    }

    /** @return array<string, array{string, list<array{int, int, string}>}> */
    public static function readerEdgeCases(): array
    {
        return SrtReaderEdgeCases::cases();
    }

    public function testParseFileUsesExplicitIndexNumber(): void
    {
        $srt = "42\n00:00:01,000 --> 00:00:02,000\nLine forty-two\n";
        $file = $this->createFile($srt);

        $result = $this->rule->parseFile($file);

        $this->assertTrue($result->isSuccess());
        $line = $file->getLines()[0];
        $this->assertSame(42, $line->getIndex());
    }

    public function testParseFileSetsOriginalLinesAsClones(): void
    {
        $srt = "1\n00:00:01,000 --> 00:00:02,000\nOriginal\n";
        $file = $this->createFile($srt);

        self::assertSucceeded($this->rule->parseFile($file));

        $originalLines = $file->getOriginalLines();
        $this->assertCount(1, $originalLines);
        $this->assertSame('Original', $originalLines[0]->getText());
        $this->assertNotSame($file->getLines()[0], $originalLines[0]);
    }

    // Time validation

    // Original times preserved

    public function testParseFilePreservesOriginalTimes(): void
    {
        $srt = "1\n00:00:01,500 --> 00:00:02,750\nTimed text\n";
        $file = $this->createFile($srt);

        $result = $this->rule->parseFile($file);

        $this->assertTrue($result->isSuccess());
        $line = $file->getLines()[0];
        $this->assertSame('00:00:01,500', $line->getOriginalStartTime());
        $this->assertSame('00:00:02,750', $line->getOriginalEndTime());
    }

    // Header extraction

    public function testParseFileExtractsHeader(): void
    {
        $srt = "WEBVTT\n\n1\n00:00:01,000 --> 00:00:02,000\nHello\n";
        $file = $this->createFile($srt);

        $result = $this->rule->parseFile($file);

        $this->assertTrue($result->isSuccess());
        $this->assertStringContainsString('WEBVTT', $file->getHeader());
    }

    /** @return iterable<string, array{int}> */
    public static function headerSizes(): iterable
    {
        yield '1 MB' => [1];
        yield '4 MB' => [4];
        yield '16 MB' => [16];
    }

    /** The text before the first cue is kept whole at any size, and the cues after it are read as before. */
    #[DataProvider('headerSizes')]
    public function testTheTextBeforeTheFirstCueIsKeptAtAnySize(int $megabytes): void
    {
        $line = "Synced and corrected by a fan for episode 7, part 2 of 3.\r\n";
        $header = str_repeat($line, intdiv($megabytes * 1024 * 1024, strlen($line)) + 1);
        $file = $this->createFile($header . "12\n00:00:01,000 --> 00:00:02,000\nHello\n\n13\n00:00:03,000 --> 00:00:04,000\nAgain\n");

        $result = $this->rule->parseFile($file);

        $this->assertTrue($result->isSuccess());
        // By length and hash, because a failure's diff of two strings of megabytes takes minutes.
        $this->assertSame([strlen($header), md5($header)], [strlen($file->getHeader()), md5($file->getHeader())]);
        $this->assertSame([12, 13], array_map(static fn(SubtitleLine $cue): int => $cue->getIndex(), $file->getLines()));
        $this->assertSame(['Hello', 'Again'], array_map(static fn(SubtitleLine $cue): string => $cue->getText(), $file->getLines()));
    }

    /** A file that opens with its first cue has no header, so the cue's own number is not taken for one. */
    public function testAFileThatOpensWithItsFirstCueHasNoHeader(): void
    {
        $file = $this->createFile("12\n00:00:01,000 --> 00:00:02,000\nHello\n");

        $this->assertTrue($this->rule->parseFile($file)->isSuccess());
        $this->assertSame('', $file->getHeader());
    }

    /** A timing line that is no cue, because it has no end time, stays in the text before the first cue. */
    public function testATimingLineThatIsNoCueStaysInTheHeader(): void
    {
        $file = $this->createFile("Note\n00:00:00,500 --> soon\n\n1\n00:00:01,000 --> 00:00:02,000\nHello\n");

        $this->assertTrue($this->rule->parseFile($file)->isSuccess());
        $this->assertSame("Note\n00:00:00,500 --> soon\n\n", $file->getHeader());
    }

    // Time with dot separator

    public function testParseFileHandlesTimeWithDotSeparator(): void
    {
        $srt = "1\n00:00:01.500 --> 00:00:02.750\nDot time\n";
        $file = $this->createFile($srt);

        $result = $this->rule->parseFile($file);

        $this->assertTrue($result->isSuccess());
        $line = $file->getLines()[0];
        $this->assertSame(1.5, $line->getStartTime());
        $this->assertSame(2.75, $line->getEndTime());
    }

    // Style extraction

    public function testParseFileExtractsStyleFromTimestampLine(): void
    {
        $srt = "1\n00:00:01,000 --> 00:00:02,000 X1:100 Y1:50\nStyled text\n";
        $file = $this->createFile($srt);

        $result = $this->rule->parseFile($file);

        $this->assertTrue($result->isSuccess());
        $line = $file->getLines()[0];
        $this->assertStringContainsString('X1:100', $line->getStyle());
    }

    // The file's own text

    /**
     * The parser reads the text as the file holds it. The repairs it once made are cleaning
     * options now, in `CueTextCorrector`, so the cue table and every Before list show what
     * the file says.
     */
    #[DataProvider('ownTextProvider')]
    public function testParseFileKeepsTheFilesOwnText(string $text): void
    {
        $file = $this->createFile("10\n00:00:01,000 --> 00:00:02,000\n" . $text . "\n");

        $this->assertTrue($this->rule->parseFile($file)->isSuccess());
        $this->assertSame($text, $file->getLines()[0]->getText());
        $this->assertFalse($file->isModified());
    }

    /** @return array<string, array{string}> */
    public static function ownTextProvider(): array
    {
        return [
            'music note mojibake' => ['Hello â™ª world'],
            'pilcrow' => ['¶ Sing ¶'],
            'a cue wrapped in hashes' => ['#La la la#'],
            'apostrophe mojibake' => ['It â€™s'],
            'e acute mojibake' => ['CafΓ©'],
            'hard space' => ['a\\hb'],
            'escaped quote' => ['say \\"hi\\"'],
            'a trailing number near the cue number' => ["Hello\n11"],
        ];
    }

    // Contents cleared after parsing

    public function testParseFileClearsContents(): void
    {
        $srt = "1\n00:00:01,000 --> 00:00:02,000\nHello\n";
        $file = $this->createFile($srt);

        self::assertSucceeded($this->rule->parseFile($file));

        $this->assertEmpty($file->getContents());
    }

    // Empty content

    public function testParseFileHandlesEmptyContent(): void
    {
        $file = $this->createFile('');

        $result = $this->rule->parseFile($file);

        $this->assertTrue($result->isSuccess());
        $this->assertCount(0, $file->getLines());
    }

    // Multi-line text

    public function testParseFileHandlesMultiLineText(): void
    {
        $srt = "1\n00:00:01,000 --> 00:00:03,000\nLine one\nLine two\n";
        $file = $this->createFile($srt);

        $result = $this->rule->parseFile($file);

        $this->assertTrue($result->isSuccess());
        $line = $file->getLines()[0];
        $this->assertStringContainsString('Line one', $line->getText());
        $this->assertStringContainsString('Line two', $line->getText());
    }

    // Helpers

    private function createFile(string $contents): SubtitleFile
    {
        $path = $this->createTemporaryFile('srt', 'srt.tmp');
        $path .= '.srt';
        $file = new SubtitleFile($path, new SubtitleCleanerFileData());
        $file->setContents($contents);
        return $file;
    }

    // The cue's own index

    /**
     * A zero-padded cue number is still that cue's number: the digit-count bound is applied
     * to the SIGNIFICANT digits, because `(int)` saturating at `PHP_INT_MAX` is what the
     * bound exists to stop and leading zeros carry no magnitude.
     *
     * Dropping the `ltrim()` measures the padding instead, and a file numbered
     * `0000000000001`, thirteen characters, one digit, silently loses its own numbering
     * and falls back to this parser's running count.
     */
    public function testAHeavilyZeroPaddedIndexIsHonored(): void
    {
        $file = $this->createFile("0000000000007\n00:00:01,000 --> 00:00:02,000\nHello\n");

        self::assertTrue($this->rule->parseFile($file)->isSuccess());
        self::assertSame(7, $file->getLines()[0]->getIndex());
    }

    /** A run of significant digits past the bound is not an ordinal; the count is used. */
    public function testAnImplausiblyLongIndexFallsBackToTheRunningCount(): void
    {
        $file = $this->createFile("1234567890123\n00:00:01,000 --> 00:00:02,000\nHello\n");

        self::assertTrue($this->rule->parseFile($file)->isSuccess());
        self::assertSame(1, $file->getLines()[0]->getIndex());
    }

    /** A declared zero is not an ordinal either. */
    public function testAZeroIndexFallsBackToTheRunningCount(): void
    {
        $file = $this->createFile(
            "0\n00:00:01,000 --> 00:00:02,000\nFirst\n\n"
            . "0\n00:00:03,000 --> 00:00:04,000\nSecond\n",
        );

        self::assertTrue($this->rule->parseFile($file)->isSuccess());
        self::assertSame([1, 2], array_map(static fn(SubtitleLine $l): int => $l->getIndex(), $file->getLines()));
    }

    /** `originalIndex` mirrors the index the parser settled on, not the running count. */
    public function testTheOriginalIndexMirrorsTheResolvedIndex(): void
    {
        $file = $this->createFile(
            "7\n00:00:01,000 --> 00:00:02,000\nFirst\n\n"
            . "9\n00:00:03,000 --> 00:00:04,000\nSecond\n",
        );

        self::assertTrue($this->rule->parseFile($file)->isSuccess());
        self::assertSame([7, 9], array_map(static fn(SubtitleLine $l): int => $l->getOriginalIndex(), $file->getLines()));
    }

    // What is stored verbatim, and what is trimmed

    /**
     * The original timestamps and the style are stored TRIMMED. They are written back into
     * an SRT block, where a stray space around a timestamp makes the cue unreadable and a
     * style fragment with leading whitespace shifts the line.
     */
    public function testTheStoredTimesAndStyleAreTrimmed(): void
    {
        $file = $this->createFile("1\n00:00:01,000 --> 00:00:02,000  X1:1 X2:2 \nHello\n");

        self::assertTrue($this->rule->parseFile($file)->isSuccess());

        $line = $file->getLines()[0];
        self::assertSame('00:00:01,000', $line->getOriginalStartTime());
        self::assertSame('00:00:02,000', $line->getOriginalEndTime());
        self::assertSame('X1:1 X2:2', $line->getStyle());
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\Fixing\SubFixerOptions;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTextTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SubFixerTextToolsTest extends TestCase
{
    private SubFixerTextTools $utils;

    protected function setUp(): void
    {
        // SubFixerOptions' readonly STRIP_* constants are always hardcoded (1, 2, 3).
        $this->utils = new SubFixerTextTools(new SubFixerOptions());
    }

    // getLongestLineCharCount

    public function testGetLongestLineCharCountSingleLine(): void
    {
        $result = $this->utils->getLongestLineCharCount("hello");
        $this->assertSame(5, $result);
    }

    public function testGetLongestLineCharCountMultiLine(): void
    {
        $result = $this->utils->getLongestLineCharCount("a\nbb\nccc");
        $this->assertSame(3, $result);
    }

    /** A row's trailing spaces and tabs draw nothing, so neither measure counts them. */
    public function testTheRowMeasuresLeaveOutTrailingSpaces(): void
    {
        $this->assertSame(5, $this->utils->getLongestLineCharCount("hello  
hi	"));
        $this->assertSame(2, $this->utils->getShortestLineCharCount("hello  
hi 	"));
        $this->assertSame(4, $this->utils->getLongestLineCharCount("  ab"));
    }

    public function testGetLongestLineCharCountEmptyLineIncluded(): void
    {
        $result = $this->utils->getLongestLineCharCount("word\n\nlonger\nhi");
        $this->assertSame(6, $result);
    }

    public function testGetLongestLineCharCountEmptyString(): void
    {
        $result = $this->utils->getLongestLineCharCount("");
        $this->assertSame(0, $result);
    }

    // getShortestLineCharCount

    public function testGetShortestLineCharCountSingleLine(): void
    {
        $result = $this->utils->getShortestLineCharCount("hello world");
        $this->assertSame(11, $result);
    }

    public function testGetShortestLineCharCountMultiLine(): void
    {
        $result = $this->utils->getShortestLineCharCount("aaa\nbb\nc");
        $this->assertSame(1, $result);
    }

    public function testGetShortestLineCharCountEmptyString(): void
    {
        $result = $this->utils->getShortestLineCharCount("");
        $this->assertSame(0, $result);
    }

    // isOdd

    public function testIsOddPositiveOdd(): void
    {
        $this->assertTrue($this->utils->isOdd(1));
        $this->assertTrue($this->utils->isOdd(7));
        $this->assertTrue($this->utils->isOdd(99));
    }

    public function testIsOddPositiveEven(): void
    {
        $this->assertFalse($this->utils->isOdd(2));
        $this->assertFalse($this->utils->isOdd(10));
        $this->assertFalse($this->utils->isOdd(100));
    }

    public function testIsOddZero(): void
    {
        $this->assertFalse($this->utils->isOdd(0));
    }

    public function testIsOddNegativeOdd(): void
    {
        $this->assertTrue($this->utils->isOdd(-3));
    }

    public function testIsOddNegativeEven(): void
    {
        $this->assertFalse($this->utils->isOdd(-4));
    }

    // cleanLine
    // Type 0 = default: strips ASS tags, HTML tags, musical notes, brackets, etc.
    // Type 1 = STRIP_KEEP_NOTES: strips everything except musical notes
    // Type 2 = STRIP_KEEP_SYMBOLS: strips tags and notes but keeps brackets/parens
    // Type 3 = STRIP_TAGS: strips only ASS/HTML tags

    public function testCleanLineDefaultStripsNotesAndSymbols(): void
    {
        // Musical note patterns also strip surrounding whitespace, so "Hello ♪ world". "Helloworld"
        $result = $this->utils->cleanLine('Hello ♪ world [SDH] (paren) <i>italic</i>', 0);
        $this->assertSame('Helloworld SDH paren italic', $result);
    }

    public function testCleanLineKeepNotesPreservesMusicalNotes(): void
    {
        $result = $this->utils->cleanLine('Hello ♪ world [SDH]', 1);
        $this->assertStringContainsString('♪', $result);
        $this->assertStringNotContainsString('[', $result);
    }

    public function testCleanLineKeepSymbolsPreservesBrackets(): void
    {
        $result = $this->utils->cleanLine('Hello [SDH] (paren)', 2);
        $this->assertStringContainsString('[SDH]', $result);
        $this->assertStringContainsString('(paren)', $result);
        // Musical notes should be stripped
        $this->assertStringNotContainsString('♪', $result);
    }

    public function testCleanLineStripTagsOnly(): void
    {
        $result = $this->utils->cleanLine('Hello <i>italic</i> world {\\an8}text', 3);
        $this->assertSame('Hello italic world text', $result);
    }

    public function testCleanLineDefaultWithAssTags(): void
    {
        $result = $this->utils->cleanLine('{\\an8}Top text', 0);
        $this->assertSame('Top text', $result);
    }

    /**
     * A cue PCRE refuses must come back unchanged, never empty.
     *
     * Half of cleanLine()'s patterns carry `/u` and half do not. PCRE rejects a `/u`
     * pattern outright on a subject that is not valid UTF-8. `preg_replace()` answers
     * null, and the cast that used to sit there turned that into `''`. Callers read
     * `=== ''` as "this line is empty and can go", so a CP1252 cue *cleaned away to
     * nothing* while the one non-`/u` type cleaned the identical cue perfectly.
     *
     * @return iterable<string, array{int}>
     */
    public static function stripTypes(): iterable
    {
        yield 'default' => [0];
        yield 'keep notes' => [1];
        yield 'keep symbols' => [2];
        yield 'strip tags' => [3];
    }

    #[DataProvider('stripTypes')]
    public function testACueThatIsNotValidUtf8IsKeptRatherThanCleanedAwayToNothing(int $type): void
    {
        // 0xE9 is `é` in CP1252 and not a valid UTF-8 sequence on its own.
        $cp1252 = "Caf\xE9 ouvert";
        self::assertFalse(mb_check_encoding($cp1252, 'UTF-8'));

        $result = $this->utils->cleanLine($cp1252, $type);

        $this->assertNotSame('', $result, 'a line that cannot be cleaned must not be deleted');
        $this->assertStringContainsString('ouvert', $result);
    }

    #[DataProvider('stripTypes')]
    public function testEveryStripTypeAgreesThatAnEmptyCueIsEmpty(int $type): void
    {
        // …and the `=== ''` the callers rely on still means what they think it means.
        $this->assertSame('', $this->utils->cleanLine('   ', $type));
    }

    // removeEmptyBreaks

    public function testRemoveEmptyBreaksFiltersEmptyStrings(): void
    {
        $result = $this->utils->removeEmptyBreaks(['a', '', 'b', '', 'c']);
        $this->assertSame(['a', 'b', 'c'], $result);
    }

    public function testRemoveEmptyBreaksAllNonEmpty(): void
    {
        $result = $this->utils->removeEmptyBreaks(['x', 'y']);
        $this->assertSame(['x', 'y'], $result);
    }

    public function testRemoveEmptyBreaksAllEmpty(): void
    {
        $result = $this->utils->removeEmptyBreaks(['', '']);
        $this->assertSame([], $result);
    }

    // convertToMs

    public function testConvertToMsZeroTime(): void
    {
        $result = $this->utils->convertToMs('00:00:00,000');
        $this->assertSame(0, $result);
    }

    public function testConvertToMsOneSecond(): void
    {
        $result = $this->utils->convertToMs('00:00:01,000');
        $this->assertSame(1000, $result);
    }

    public function testConvertToMsOneMinute(): void
    {
        $result = $this->utils->convertToMs('00:01:00,000');
        $this->assertSame(60000, $result);
    }

    public function testConvertToMsOneHour(): void
    {
        $result = $this->utils->convertToMs('01:00:00,000');
        $this->assertSame(3600000, $result);
    }

    public function testConvertToMsWithDotSeparator(): void
    {
        $result = $this->utils->convertToMs('00:00:01.500');
        $this->assertSame(1500, $result);
    }

    public function testConvertToMsComplexTime(): void
    {
        // 1h 23m 45s 678ms
        $result = $this->utils->convertToMs('01:23:45,678');
        $expected = (1 * 3600000) + (23 * 60000) + (45 * 1000) + 678;
        $this->assertSame($expected, $result);
    }

    public function testConvertToMsInvalidFormatReturnsZero(): void
    {
        $result = $this->utils->convertToMs('not-a-time');
        $this->assertSame(0, $result);
    }

    public function testConvertToMsReadsATimeWithNoHours(): void
    {
        $this->assertSame(63_250, $this->utils->convertToMs('01:03,250'));
    }

    public function testConvertToMsReadsAOneDigitHour(): void
    {
        $this->assertSame(3_603_000, $this->utils->convertToMs('1:00:03,000'));
    }

    public function testConvertToMsReadsATwoDigitFractionAsHundredths(): void
    {
        $this->assertSame(3_500, $this->utils->convertToMs('00:00:03,50'));
    }

    // convertToSeconds

    public function testConvertToSecondsZero(): void
    {
        $result = $this->utils->convertToSeconds(0);
        $this->assertSame('00:00:00,000', $result);
    }

    public function testConvertToSecondsOneSecond(): void
    {
        $result = $this->utils->convertToSeconds(1000);
        $this->assertSame('00:00:01,000', $result);
    }

    public function testConvertToSecondsOneMinute(): void
    {
        $result = $this->utils->convertToSeconds(60000);
        $this->assertSame('00:01:00,000', $result);
    }

    public function testConvertToSecondsOneHour(): void
    {
        $result = $this->utils->convertToSeconds(3600000);
        $this->assertSame('01:00:00,000', $result);
    }

    public function testConvertToSecondsWithMilliseconds(): void
    {
        $result = $this->utils->convertToSeconds(1500);
        $this->assertSame('00:00:01,500', $result);
    }

    public function testConvertToSecondsComplexTime(): void
    {
        // 1h 23m 45s 678ms
        $ms = (1 * 3600000) + (23 * 60000) + (45 * 1000) + 678;
        $result = $this->utils->convertToSeconds($ms);
        $this->assertSame('01:23:45,678', $result);
    }

    public function testConvertToMsRoundTrip(): void
    {
        $original = '02:15:30,250';
        $ms = $this->utils->convertToMs($original);
        $back = $this->utils->convertToSeconds($ms);
        $this->assertSame($original, $back);
    }

    // getSentenceSplittingRegex

    public function testGetSentenceSplittingRegexSplitType(): void
    {
        $result = $this->utils->getSentenceSplittingRegex('split');
        /** @phpstan-ignore method.alreadyNarrowedType */
        $this->assertIsArray($result);
        $this->assertArrayHasKey('split', $result);
        // split type should not contain forced_split, break, forced_break
        $this->assertArrayNotHasKey('forced_split', $result);
        $this->assertArrayNotHasKey('break', $result);
        $this->assertArrayNotHasKey('forced_break', $result);
    }

    public function testGetSentenceSplittingRegexForcedSplitType(): void
    {
        $result = $this->utils->getSentenceSplittingRegex('forced_split');
        $this->assertArrayHasKey('split', $result);
        $this->assertArrayHasKey('forced_split', $result);
        $this->assertArrayNotHasKey('break', $result);
    }

    public function testGetSentenceSplittingRegexBreakType(): void
    {
        $result = $this->utils->getSentenceSplittingRegex('break');
        $this->assertArrayHasKey('split', $result);
        $this->assertArrayHasKey('forced_split', $result);
        $this->assertArrayHasKey('break', $result);
        $this->assertArrayNotHasKey('forced_break', $result);
    }

    public function testGetSentenceSplittingRegexForcedBreakType(): void
    {
        $result = $this->utils->getSentenceSplittingRegex('forced_break');
        $this->assertArrayHasKey('split', $result);
        $this->assertArrayHasKey('forced_split', $result);
        $this->assertArrayHasKey('break', $result);
        $this->assertArrayHasKey('forced_break', $result);
    }

    public function testGetSentenceSplittingRegexUnknownType(): void
    {
        // unknown type maps to code=0; the split regex is always populated regardless
        $result = $this->utils->getSentenceSplittingRegex('unknown');
        /** @phpstan-ignore method.alreadyNarrowedType */
        $this->assertIsArray($result);
        $this->assertArrayHasKey('split', $result);
        $this->assertArrayNotHasKey('forced_split', $result);
        $this->assertArrayNotHasKey('break', $result);
        $this->assertArrayNotHasKey('forced_break', $result);
    }
}

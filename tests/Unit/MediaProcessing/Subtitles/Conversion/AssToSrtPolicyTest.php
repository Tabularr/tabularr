<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Conversion;

use App\MediaProcessing\Subtitles\Conversion\AssToSrtPolicy;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleCleanerLineData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleLine;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

final class AssToSrtPolicyTest extends TestCase
{
    use AssertsResults;

    private AssToSrtPolicy $policy;

    protected function setUp(): void
    {
        $this->policy = new AssToSrtPolicy();
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function makeFile(): SubtitleFile
    {
        return new SubtitleFile('/tmp/sub.ass', new SubtitleCleanerFileData());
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
    // Empty lines. ParsingFailure
    // -------------------------------------------------------------------------

    public function testEmptyLinesReturnsParsingFailure(): void
    {
        $result = $this->policy->convertTextLines($this->makeFile());
        $this->assertTrue($result->isParsingFailure());
    }

    // -------------------------------------------------------------------------
    // Successful conversion returns success
    // -------------------------------------------------------------------------

    public function testSuccessWithNonEmptyLines(): void
    {
        $file = $this->makeFile();
        $file->setLines([$this->makeLine('Hello')]);

        $result = $this->policy->convertTextLines($file);

        $this->assertTrue($result->isSuccess());
    }

    // -------------------------------------------------------------------------
    // Text processing. \N becomes real newline
    // -------------------------------------------------------------------------

    public function testBackslashNBecomesNewline(): void
    {
        $file = $this->makeFile();
        $file->setLines([$this->makeLine('Line one\NLine two')]);

        self::assertSucceeded($this->policy->convertTextLines($file));

        $this->assertStringContainsString("\n", $file->getLines()[0]->getText());
    }

    /** A player prints an SRT `\h` as text, and the SRT parser would drop it on a re-read. */
    public function testARunOfHardSpacesBecomesOneSpace(): void
    {
        $file = $this->makeFile();
        $file->setLines([$this->makeLine('a single\h\h\h\hcard, and\hmore')]);

        self::assertSucceeded($this->policy->convertTextLines($file));

        $this->assertSame('a single card, and more', $file->getLines()[0]->getText());
    }

    // -------------------------------------------------------------------------
    // Text processing. Double apostrophe collapsed
    // -------------------------------------------------------------------------

    public function testDoubleApostropheIsCollapsed(): void
    {
        $file = $this->makeFile();
        $file->setLines([$this->makeLine("It''s fine")]);

        self::assertSucceeded($this->policy->convertTextLines($file));

        $this->assertSame("It's fine", $file->getLines()[0]->getText());
    }

    // -------------------------------------------------------------------------
    // ASS tags stripped
    // -------------------------------------------------------------------------

    public function testTopAlignmentSurvivesWhenOtherAssTagsAreStripped(): void
    {
        $file = $this->makeFile();
        $file->setLines([$this->makeLine('{\\an8\\pos(100,200)}Hello')]);

        self::assertSucceeded($this->policy->convertTextLines($file));

        $this->assertSame('{\an8}Hello', $file->getLines()[0]->getText());
    }

    public function testItalicAssTagsConvertedToHtmlItalics(): void
    {
        $file = $this->makeFile();
        $file->setLines([$this->makeLine('{\\i1}Italic text{\\i0}')]);

        self::assertSucceeded($this->policy->convertTextLines($file));

        $this->assertSame('<i>Italic text</i>', $file->getLines()[0]->getText());
    }

    // -------------------------------------------------------------------------
    // Font tags stripped
    // -------------------------------------------------------------------------

    public function testFontTagsAreStripped(): void
    {
        $file = $this->makeFile();
        $file->setLines([$this->makeLine('<font color="red">Hello</font>')]);

        self::assertSucceeded($this->policy->convertTextLines($file));

        $this->assertSame('Hello', $file->getLines()[0]->getText());
    }

    // -------------------------------------------------------------------------
    // Bold tags stripped
    // -------------------------------------------------------------------------

    public function testBoldTagsAreKept(): void
    {
        $file = $this->makeFile();
        $file->setLines([$this->makeLine('<b>Bold</b>')]);

        self::assertSucceeded($this->policy->convertTextLines($file));

        $this->assertSame('<b>Bold</b>', $file->getLines()[0]->getText());
    }

    // -------------------------------------------------------------------------
    // Modified flag set only when text changes
    // -------------------------------------------------------------------------

    public function testModifiedFlagNotSetWhenTextUnchanged(): void
    {
        $file = $this->makeFile();
        $file->setLines([$this->makeLine('Plain text')]);

        self::assertSucceeded($this->policy->convertTextLines($file));

        $this->assertFalse($file->isModified());
    }

    public function testModifiedFlagSetWhenTextChanges(): void
    {
        $file = $this->makeFile();
        $file->setLines([$this->makeLine('{\\fnGeorgia}Changed text')]);

        self::assertSucceeded($this->policy->convertTextLines($file));

        $this->assertTrue($file->isModified());
    }

    // -------------------------------------------------------------------------
    // Duplicate time merging
    // -------------------------------------------------------------------------

    public function testDuplicateLinesWithAdjacentTimesAreMerged(): void
    {
        $file = $this->makeFile();
        // Same text (after stripping tags), end of first == start of second
        $a = $this->makeLine('Hello', 0.0, 2.0);
        $b = $this->makeLine('Hello', 2.0, 4.0); // adjacent
        $file->setLines([$a, $b]);

        self::assertSucceeded($this->policy->convertTextLines($file));

        $this->assertCount(1, $file->getLines());
        $this->assertEqualsWithDelta(4.0, $file->getLines()[0]->getEndTime(), 0.001);
        $this->assertTrue($file->isModified());
    }

    public function testNonAdjacentDuplicatesAreNotMerged(): void
    {
        $file = $this->makeFile();
        $a = $this->makeLine('Hello', 0.0, 2.0);
        $b = $this->makeLine('Hello', 3.0, 5.0); // gap between end of a and start of b
        $file->setLines([$a, $b]);

        self::assertSucceeded($this->policy->convertTextLines($file));

        $this->assertCount(2, $file->getLines());
    }

    public function testDifferentTextLinesAreNotMerged(): void
    {
        $file = $this->makeFile();
        $a = $this->makeLine('Hello', 0.0, 2.0);
        $b = $this->makeLine('World', 2.0, 4.0);
        $file->setLines([$a, $b]);

        self::assertSucceeded($this->policy->convertTextLines($file));

        $this->assertCount(2, $file->getLines());
    }

    // -------------------------------------------------------------------------
    // The italics state machine
    // -------------------------------------------------------------------------

    /**
     * `{\i1}` opens italics and `{\i0}` closes them, and the state carries ACROSS the
     * text runs between tags, that is the whole point of tracking it rather than wrapping
     * each tag's own payload.
     */
    public function testItalicsSpanEveryRunUntilTheyAreClosed(): void
    {
        $file = $this->makeFile();
        $file->setLines([$this->makeLine('plain{\\i1}one{\\b1}two{\\i0}three')]);

        $this->assertTrue($this->policy->convertTextLines($file)->isSuccess());

        $this->assertSame('plain<i>one</i><i><b>two</b></i><b>three</b>', $file->getLines()[0]->getText());
    }

    /**
     * `{\i0}` genuinely closes: text after it is not italic. `$inItalics = true` in that
     * arm italicizes the rest of the cue, and negating the `elseif` never closes at all.
     */
    public function testTheClosingTagEndsItalics(): void
    {
        $file = $this->makeFile();
        $file->setLines([$this->makeLine('{\\i1}on{\\i0}off')]);

        $this->assertTrue($this->policy->convertTextLines($file)->isSuccess());

        $this->assertSame('<i>on</i>off', $file->getLines()[0]->getText());
    }

    /** A tag that mentions neither leaves the state where it was. */
    public function testAnUnrelatedTagDoesNotChangeTheItalicState(): void
    {
        $file = $this->makeFile();
        $file->setLines([$this->makeLine('{\\i1}a{\\an8}b')]);

        $this->assertTrue($this->policy->convertTextLines($file)->isSuccess());

        $this->assertSame('{\\an8}<i>a</i><i>b</i>', $file->getLines()[0]->getText());
    }

    /**
     * Each run is wrapped and APPENDED. `$result = …` rather than `$result .= …` keeps
     * only the last one, which silently drops everything before the final tag.
     */
    public function testEveryRunReachesTheOutput(): void
    {
        $file = $this->makeFile();
        $file->setLines([$this->makeLine('first{\\an8}second{\\an2}third')]);

        $this->assertTrue($this->policy->convertTextLines($file)->isSuccess());

        $this->assertSame('{\\an8}firstsecondthird', $file->getLines()[0]->getText());
    }

    /**
     * A tag is only a tag when the braces bound the whole run. `preg_split()` hands the
     * captured delimiters over whole, so an unterminated `{` arrives as ordinary text and
     * must be treated as such rather than swallowed by a dollar-less match.
     */
    public function testAnUnterminatedBraceIsText(): void
    {
        $file = $this->makeFile();
        $file->setLines([$this->makeLine('a {not a tag b')]);

        $this->assertTrue($this->policy->convertTextLines($file)->isSuccess());

        $this->assertSame('a {not a tag b', $file->getLines()[0]->getText());
    }

    // -------------------------------------------------------------------------
    // processText, whole
    // -------------------------------------------------------------------------

    /**
     * Every step of `processText()` on one cue: the ASS hard break becomes a newline, the
     * doubled apostrophe collapses, italics become HTML, leftover tags are stripped, runs
     * of newlines collapse to one, and the result is trimmed.
     */
    public function testProcessTextAppliesEveryStep(): void
    {
        $file = $this->makeFile();
        $file->setLines([
            $this->makeLine("  {\\an8}It''s{\\i1} here\\Nand\\N\\Nthere{\\i0}  "),
        ]);

        $this->assertTrue($this->policy->convertTextLines($file)->isSuccess());

        $this->assertSame("{\\an8}It's<i> here\nand\nthere</i>", $file->getLines()[0]->getText());
    }

    /** `\r\n` written literally in an ASS cue becomes a real newline. */
    public function testLiteralCarriageReturnTagsBecomeNewlines(): void
    {
        $file = $this->makeFile();
        $file->setLines([$this->makeLine('one\\r\\ntwo')]);

        $this->assertTrue($this->policy->convertTextLines($file)->isSuccess());

        $this->assertSame("one\ntwo", $file->getLines()[0]->getText());
    }

    // -------------------------------------------------------------------------
    // mergeDuplicateTimes
    // -------------------------------------------------------------------------

    /**
     * The merge compares the cues with their tags stripped, so an animated effect that
     * repeats one line under changing tags collapses into a single cue, and it takes the
     * LAST segment's end time, both parsed and original.
     */
    public function testAnAnimatedRepeatCollapsesToOneCueEndingAtTheLast(): void
    {
        $file = $this->makeFile();
        $first = $this->makeLine('{\\alpha&HFF&}Hello', 1.0, 2.0);
        $first->setOriginalEndTime('0:00:02.00');
        $second = $this->makeLine('{\\alpha&H00&}Hello', 2.0, 3.0);
        $second->setOriginalEndTime('0:00:03.00');
        $third = $this->makeLine('{\\fad(200,0)}Hello', 3.0, 4.5);
        $third->setOriginalEndTime('0:00:04.50');
        $file->setLines([$first, $second, $third]);

        $this->assertTrue($this->policy->convertTextLines($file)->isSuccess());

        $lines = $file->getLines();
        $this->assertCount(1, $lines);
        $this->assertSame(1.0, $lines[0]->getStartTime());
        $this->assertSame(4.5, $lines[0]->getEndTime());
        $this->assertSame('0:00:04.50', $lines[0]->getOriginalEndTime());
        $this->assertTrue($file->isModified());
    }

    /** The last cue is always kept, merged or not. The loop emits it after the walk. */
    public function testTheFinalCueSurvivesTheMerge(): void
    {
        $file = $this->makeFile();
        $file->setLines([
            $this->makeLine('One', 1.0, 2.0),
            $this->makeLine('Two', 2.0, 3.0),
            $this->makeLine('Three', 3.0, 4.0),
        ]);

        $this->assertTrue($this->policy->convertTextLines($file)->isSuccess());

        $this->assertSame(
            ['One', 'Two', 'Three'],
            array_map(static fn($l): string => $l->getText(), $file->getLines()),
        );
    }
}

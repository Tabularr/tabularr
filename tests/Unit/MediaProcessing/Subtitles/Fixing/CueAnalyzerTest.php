<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\Fixing\CueAnalyzer;
use App\MediaProcessing\Subtitles\Fixing\SubFixerOptions;
use PHPUnit\Framework\TestCase;

/**
 * Characterization tests for SubFixer's cue heuristics.
 *
 * These assert CURRENT behavior, including the quirks -- they exist to pin the
 * heuristics down, not to judge them. Until this class was extracted from SrtLine
 * none of this was reachable without running the whole plugin pipeline over a real
 * subtitle file.
 */
final class CueAnalyzerTest extends TestCase
{
    private CueAnalyzer $analyzer;
    private SubFixerOptions $options;

    protected function setUp(): void
    {
        $this->analyzer = new CueAnalyzer();
        $this->options = new SubFixerOptions();
    }

    public function testIsSdhMatchesABracketedCueOnly(): void
    {
        $this->assertTrue($this->analyzer->isSdh('[door creaks]'));
        $this->assertTrue($this->analyzer->isSdh("[door\ncreaks]"));
        $this->assertFalse($this->analyzer->isSdh('Hello there.'));
        $this->assertFalse($this->analyzer->isSdh('He said [loudly] hello'));
    }

    public function testIsParenthesisMatchesAParenthesisedCueOnly(): void
    {
        $this->assertTrue($this->analyzer->isParenthesis('(sighs)'));
        $this->assertFalse($this->analyzer->isParenthesis('Hello there.'));
        $this->assertFalse($this->analyzer->isParenthesis('He (quietly) left'));
    }

    public function testContainsSdhOrParenthesisIgnoresWrappingTags(): void
    {
        $this->assertTrue($this->analyzer->containsSdhOrParenthesis('(sighs)'));
        $this->assertTrue($this->analyzer->containsSdhOrParenthesis('[door creaks]'));
        $this->assertTrue($this->analyzer->containsSdhOrParenthesis('<i>(sighs)</i>'));
        $this->assertTrue($this->analyzer->containsSdhOrParenthesis('{\an8}(sighs)'));
        $this->assertFalse($this->analyzer->containsSdhOrParenthesis('hello (there) friend'));
    }

    /**
     * The lookbehind means a cue ending in an ellipsis is deliberately NOT a
     * sentence end, while a single period is.
     */
    public function testIsSentenceEndTreatsAnEllipsisAsUnfinished(): void
    {
        $this->assertTrue($this->analyzer->isSentenceEnd('Hello.'));
        $this->assertTrue($this->analyzer->isSentenceEnd('Hello?'));
        $this->assertTrue($this->analyzer->isSentenceEnd('Hello!'));
        $this->assertFalse($this->analyzer->isSentenceEnd('Hello...'));
        $this->assertFalse($this->analyzer->isSentenceEnd('Hello'));
    }

    public function testIsAn8OnlyMatchesTheTagAtTheStart(): void
    {
        $this->assertTrue($this->analyzer->isAn8('{\an8}Up here'));
        $this->assertFalse($this->analyzer->isAn8('Up here {\an8}'));
        $this->assertFalse($this->analyzer->isAn8('Up here'));
    }

    public function testIsLyricRequiresNotesOnBothSides(): void
    {
        $this->assertTrue($this->analyzer->isLyric('♪ la la la ♪'));
        $this->assertTrue($this->analyzer->isLyric('♫ la la ♬'));
        $this->assertFalse($this->analyzer->isLyric('♪ la la la'));
        $this->assertFalse($this->analyzer->isLyric('la la la'));
    }

    public function testHasNoteMatchesTranslatorNoteMarkers(): void
    {
        $this->assertTrue($this->analyzer->hasNote('(note: a thing)'));
        $this->assertTrue($this->analyzer->hasNote('[TN: a thing]'));
        $this->assertTrue($this->analyzer->hasNote('(idiom: a thing)'));
        $this->assertFalse($this->analyzer->hasNote('(sighs)'));
        $this->assertFalse($this->analyzer->hasNote('Note this.'));
    }

    /**
     * A dash inside brackets is punctuation, not a dialog marker -- and it wins,
     * disqualifying the whole cue even when a real dialog dash is also present.
     */
    public function testIsDashDialogIsCanceledByADashInsideBrackets(): void
    {
        $this->assertTrue($this->analyzer->isDashDialog("- Hi.\n- Bye.", $this->options));
        $this->assertFalse($this->analyzer->isDashDialog('Hello there.', $this->options));
        $this->assertFalse($this->analyzer->isDashDialog('- Hi [w-what?]', $this->options));
    }

    public function testIsTopHeavyComparesTheSecondRowAgainstTheFirst(): void
    {
        // 10 chars then 4 -> ratio 0.40, under the 0.50 threshold.
        $this->assertTrue($this->analyzer->isTopHeavy(2, "AAAAAAAAAA\nAAAA", $this->options));
        // 10 then 5 -> exactly 0.50, which is NOT under the threshold.
        $this->assertFalse($this->analyzer->isTopHeavy(2, "AAAAAAAAAA\nAAAAA", $this->options));
        // Single-row cues can never be top heavy.
        $this->assertFalse($this->analyzer->isTopHeavy(1, 'AAAAAAAAAA', $this->options));
        // An empty second row is bailed out of, not treated as maximally top heavy.
        $this->assertFalse($this->analyzer->isTopHeavy(2, "AAAAAAAAAA\n", $this->options));
    }

    public function testBreakRatioIsShortestOverLongest(): void
    {
        $this->assertSame(0.5, $this->analyzer->breakRatio(20, 40));
        $this->assertSame(1.0, $this->analyzer->breakRatio(40, 40));
        $this->assertSame(0.33, $this->analyzer->breakRatio(1, 3));
    }

    /**
     * The no-longest-row case cannot divide, so it reports "balanced". SrtLine
     * prints a warning around this; the arithmetic itself stays total.
     */
    public function testBreakRatioFallsBackToBalancedWhenThereIsNoLongestRow(): void
    {
        $this->assertSame(1.0, $this->analyzer->breakRatio(0, 0));
    }

    public function testCharPerSecIsCharactersPerThousandMilliseconds(): void
    {
        $this->assertSame(15.0, $this->analyzer->charPerSec(30, 2000));
        $this->assertSame(30.0, $this->analyzer->charPerSec(45, 1500));
        $this->assertSame(3.33, $this->analyzer->charPerSec(10, 3000));
    }

    public function testIdealDurationScalesWithTheTargetReadingSpeed(): void
    {
        // 150 chars at the default 15 char/sec -> 10s.
        $this->assertSame(10000, $this->analyzer->idealDuration(150, false, $this->options));
    }

    public function testIdealDurationAddsLyricPadding(): void
    {
        $this->assertSame(12000, $this->analyzer->idealDuration(150, true, $this->options));
    }

    public function testIdealDurationIsFlooredAtTheMinimum(): void
    {
        $this->assertSame(1000, $this->analyzer->idealDuration(1, false, $this->options));
        $this->assertSame(1000, $this->analyzer->idealDuration(0, false, $this->options));
    }

    /**
     * The padding is added BEFORE the minimum floor is applied. A 1-char lyric cue
     * is 66ms of reading time: padded to 2066 it clears the 1000 floor on its own,
     * rather than being floored to 1000 and then padded to 3000.
     */
    public function testIdealDurationAppliesLyricPaddingBeforeTheFloor(): void
    {
        $this->assertSame(2066, $this->analyzer->idealDuration(1, true, $this->options));
    }

    /**
     * The analyzer must stay stateless -- it is shared across every line of every
     * file in a run, so a latched property would leak between cues.
     */
    public function testAnalyzerHoldsNoState(): void
    {
        $reflection = new \ReflectionClass(CueAnalyzer::class);

        $this->assertSame([], $reflection->getProperties(), 'CueAnalyzer must not hold any state.');
    }
}

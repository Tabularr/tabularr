<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Cleaning;

use App\Core\Utils\NameMark;
use App\MediaProcessing\Subtitles\Cleaning\ThresholdRemovalWords;
use App\MediaProcessing\Subtitles\SubtitleCleanerLineData;
use App\MediaProcessing\Subtitles\SubtitleLine;
use PHPUnit\Framework\TestCase;

/**
 * The clause Wait When Unsure gives for a cleaned subtitle whose cleaner removed a cue at exactly
 * the Removal Score Threshold, which names the cue by its time and words, so a person finds it.
 */
final class ThresholdRemovalWordsTest extends TestCase
{
    public function testNoCueAtTheThresholdGivesNoClause(): void
    {
        self::assertNull(ThresholdRemovalWords::clause([], 3));
    }

    public function testOneCueIsNamedByItsTimeAndItsWords(): void
    {
        self::assertSame(
            'the cleaner removed the cue at 1:02:03, "Subtitles by someone / Thanks", whose score is exactly the Removal Score Threshold of 3 points',
            ThresholdRemovalWords::clause([ThresholdRemovalWords::entry(self::line("Subtitles by someone\nThanks", 3723.4))], 3),
        );
    }

    public function testACueOfAnEmbeddedTrackNamesTheTrack(): void
    {
        self::assertSame(
            'the cleaner removed the cue at 0:12 of track 3, English, "Visit our site", whose score is exactly the Removal Score Threshold of 4 points',
            ThresholdRemovalWords::clause([ThresholdRemovalWords::entry(self::line('Visit our site', 12.9), 'track 3, English')], 4),
        );
    }

    public function testSeveralCuesAreCountedWithTheirTimes(): void
    {
        self::assertSame(
            NameMark::fromStars('the cleaner removed 2 cues whose scores are exactly the *Removal Score Threshold* of 3 points, at 0:12 and 41:03 of track 2'),
            ThresholdRemovalWords::clause([
                ThresholdRemovalWords::entry(self::line('One', 12.0), 'track 2'),
                ThresholdRemovalWords::entry(self::line('Two', 2463.0), 'track 2'),
            ], 3),
        );
    }

    public function testLongWordsAreShortened(): void
    {
        $clause = ThresholdRemovalWords::clause([ThresholdRemovalWords::entry(self::line(str_repeat('word ', 30), 1.0))], 3);

        self::assertNotNull($clause);
        self::assertStringContainsString('"word word word word word word word word word word…"', $clause);
    }

    private static function line(string $text, float $start): SubtitleLine
    {
        $line = new SubtitleLine(new SubtitleCleanerLineData());
        $line->setText($text);
        $line->setStartTime($start);

        return $line;
    }
}

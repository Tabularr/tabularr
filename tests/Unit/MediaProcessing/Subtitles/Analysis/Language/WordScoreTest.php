<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Analysis\Language;

use App\MediaProcessing\Subtitles\Analysis\Language\WordScore;
use PHPUnit\Framework\TestCase;

final class WordScoreTest extends TestCase
{
    public function testALineGoesToALeaderAheadByTheMargin(): void
    {
        $score = new WordScore();

        $score->addLine(['ES' => 2.5, 'PT' => 1.5], 1.0);
        $score->addLine(['ES' => 2.0, 'PT' => 1.5], 1.0);
        $score->addLine(['PT' => 1.0], 1.0);
        $score->addLine([], 1.0);

        self::assertSame(['ES' => 1, 'PT' => 1], $score->lineWins);
    }

    public function testTheSecondLineShareIsTheStrongestOtherLanguage(): void
    {
        $score = new WordScore();
        $score->lineWins = ['ES' => 6, 'EN' => 3, 'PT' => 1];

        self::assertEqualsWithDelta(0.3, $score->secondLineShare('ES', 10), 0.0001);
        self::assertEqualsWithDelta(0.6, $score->secondLineShare('EN', 10), 0.0001);
    }

    public function testTooFewWonLinesSayNothingAboutAMix(): void
    {
        $score = new WordScore();
        $score->lineWins = ['ES' => 5, 'EN' => 4];

        self::assertSame(0.0, $score->secondLineShare('ES', 10));
    }

    public function testOneLanguageAloneHasNoSecondShare(): void
    {
        $score = new WordScore();
        $score->lineWins = ['ES' => 12];

        self::assertSame(0.0, $score->secondLineShare('ES', 10));
    }
}

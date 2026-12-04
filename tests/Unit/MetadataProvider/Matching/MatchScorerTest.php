<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\Matching;

use App\Config\SettingsRegistry;
use App\MetadataProvider\Matching\MatchScorer;
use App\MetadataProvider\Matching\MatchSignal;
use App\MetadataProvider\Matching\TitleSimilarity;
use PHPUnit\Framework\TestCase;

/** The matcher's signals one at a time, and how they fold into a score. */
final class MatchScorerTest extends TestCase
{
    public function testTitlesFoldToOneKeyBeforeTheyAreCompared(): void
    {
        self::assertSame(1.0, TitleSimilarity::similarity('Amélie', 'Amelie'));
        self::assertSame(1.0, TitleSimilarity::similarity('Office (US), The', 'The Office (US)'), 'A trailing article moves back to the front.');
        self::assertSame(1.0, TitleSimilarity::similarity('Law & Order', 'Law and Order'));
        self::assertSame(1.0, TitleSimilarity::similarity("Schindler's List", 'Schindlers List'));
        self::assertSame(TitleSimilarity::SAME_WITHOUT_ARTICLE, TitleSimilarity::similarity('The Matrix', 'Matrix'));
        self::assertSame(TitleSimilarity::SAME_WITHOUT_SPACES, TitleSimilarity::similarity('Sembreak', 'Sem Break'));
        self::assertSame(TitleSimilarity::SAME_WITHOUT_SPACES, TitleSimilarity::similarity('Jang Bori is Here!', 'Jang Bo-Ri Is Here'));
        self::assertSame(TitleSimilarity::SAME_PARTS_SWAPPED, TitleSimilarity::similarity('Blue Red', 'Red Blue'), 'Two words swapped are two parts swapped.');
        self::assertSame(TitleSimilarity::SAME_PARTS_SWAPPED, TitleSimilarity::similarity('Jason Lives Friday the 13th Part VI', 'Friday the 13th Part VI: Jason Lives'));
        self::assertSame(TitleSimilarity::SAME_PARTS_SWAPPED, TitleSimilarity::similarity('Muslim Magnum .357', 'Magnum Muslim .357'), 'Two neighboring words swapped.');
        self::assertSame(TitleSimilarity::SAME_WORDS, TitleSimilarity::similarity('Dog Bites Man', 'Man Bites Dog'), 'The first and last words swapped are neither two parts nor two neighbors.');
        self::assertSame(TitleSimilarity::SAME_WORDS, TitleSimilarity::similarity('Patlabor 2 The Movie', 'Patlabor: The Movie 2'));
        self::assertLessThan(SettingsRegistry::METADATA_PROVIDER_MATCH_TITLE_FLOOR, TitleSimilarity::SAME_WORDS);
        self::assertLessThan(TitleSimilarity::FUZZY_CEILING, TitleSimilarity::similarity('The Ofice', 'The Office'));
        self::assertGreaterThan(0.7, TitleSimilarity::similarity('The Ofice', 'The Office'), 'A typo stays close.');
        self::assertLessThan(0.3, TitleSimilarity::similarity('Breaking Bad', 'The Crown'));
        self::assertSame(0.0, TitleSimilarity::similarity('', 'The Crown'));
    }

    public function testTheBestNameOfACandidateScoresItsTitle(): void
    {
        self::assertSame(1.0, TitleSimilarity::best('Lihim sa Prague', 'A Secret in Prague', 'Lihim sa Prague'));
        self::assertSame(0.0, TitleSimilarity::best('Anything', '', ''));
    }

    public function testACutNameIsComparedWithAsMuchOfTheTitleAsItKeeps(): void
    {
        self::assertSame(1.0, TitleSimilarity::prefix('A Journey Through Another World - Raising Kids W', 'A Journey Through Another World: Raising Kids While Adventuring'));
        self::assertSame(1.0, TitleSimilarity::prefix('Campfire Cooking in Another World with My Absur', 'Campfire Cooking in Another World with My Absurd Skill'));
        self::assertSame(1.0, TitleSimilarity::prefix('Bofuri - I Don\'t Want to Get Hurt', 'The BOFURI: I Don\'t Want to Get Hurt, so I\'ll Max Out My Defense.'), 'A leading article the name lacks is dropped.');
        self::assertSame(TitleSimilarity::similarity('Heat Wave', 'Heat'), TitleSimilarity::prefix('Heat Wave', 'Heat'), 'A title shorter than the name is compared whole.');
        self::assertLessThan(0.5, TitleSimilarity::prefix('Campfire Cooking in Another World', 'Cautious Hero: The Hero Is Overpowered'));
        self::assertLessThan(
            TitleSimilarity::prefix('Campfire Cooking in Another World with My Absur', 'Campfire Cooking in Another World with My Absurd Skill'),
            TitleSimilarity::similarity('Campfire Cooking in Another World with My Absur', 'Campfire Cooking in Another World with My Absurd Skill'),
            'The whole title scores the cut name lower than its prefix does.',
        );
        self::assertSame(1.0, TitleSimilarity::bestPrefix('Chillin\' in Another World With Level 2 Super Ch', '', 'Chillin\' in Another World with Level 2 Super Cheat Powers'));
    }

    public function testTheYearScoresExactOneOffOrNothing(): void
    {
        self::assertSame(1.0, MatchScorer::year(2005, 2005));
        self::assertSame(SettingsRegistry::METADATA_PROVIDER_MATCH_YEAR_NEAR_SCORE, MatchScorer::year(2005, 2006));
        self::assertSame(0.0, MatchScorer::year(2005, 2007));
        self::assertNull(MatchScorer::year(null, 2005));
        self::assertNull(MatchScorer::year(2005, null));
    }

    public function testSeasonsScoreHowWellTheProviderHoldsTheEpisodesOnDisk(): void
    {
        self::assertSame(1.0, MatchScorer::seasons([1 => 10, 2 => 8], [0 => 3, 1 => 10, 2 => 10, 3 => 10]), 'More episodes listed than on disk is a full score.');
        self::assertSame(0.75, MatchScorer::seasons([1 => 10, 2 => 10], [1 => 10, 2 => 5]));
        self::assertSame(0.5, MatchScorer::seasons([1 => 10, 2 => 10], [1 => 12]), 'A season the provider lacks scores 0.');
        self::assertNull(MatchScorer::seasons([], [1 => 10]));
        self::assertNull(MatchScorer::seasons([1 => 10], [0 => 5]), 'Specials alone say nothing.');
    }

    public function testRuntimeScoresInFullCloseByAndFallsToNothing(): void
    {
        self::assertSame(1.0, MatchScorer::runtime(6000.0, 6120.0));
        self::assertSame(0.0, MatchScorer::runtime(3000.0, 6000.0));
        $between = MatchScorer::runtime(6000.0 * 1.15, 6000.0);
        self::assertNotNull($between);
        self::assertEqualsWithDelta(0.5, $between, 0.0001);
        self::assertNull(MatchScorer::runtime(null, 6000.0));
        self::assertNull(MatchScorer::runtime(6000.0, 0.0));
    }

    public function testLanguageScoresWhenATrackSpeaksTheOriginalLanguage(): void
    {
        self::assertSame(1.0, MatchScorer::language(['en', 'ja'], 'ja'));
        self::assertSame(0.0, MatchScorer::language(['en'], 'ko'));
        self::assertSame(1.0, MatchScorer::language(['zh'], 'cn'), 'TMDB\'s Cantonese is a Chinese track.');
        self::assertSame(1.0, MatchScorer::language(['en', 'ja'], 'jpn'), 'TheTVDB answers three letters.');
        self::assertSame(1.0, MatchScorer::language(['zh'], 'yue'), 'TheTVDB\'s Cantonese is a Chinese track.');
        self::assertSame(0.0, MatchScorer::language(['en'], 'kor'));
        self::assertNull(MatchScorer::language(['und'], 'en'));
        self::assertNull(MatchScorer::language(['en'], 'xx'));
        self::assertNull(MatchScorer::language([], 'en'));
    }

    public function testRankFallsWithThePlaceInTheProvidersAnswer(): void
    {
        self::assertSame(1.0, MatchScorer::rank(0));
        self::assertSame(0.5, MatchScorer::rank(1));
    }

    public function testTheScoreIsTheWeightedMeanOfTheSignalsThatHaveAValue(): void
    {
        $signals = [
            MatchSignal::Title->value    => 1.0,
            MatchSignal::Year->value     => 0.0,
            MatchSignal::Seasons->value  => null,
            MatchSignal::Runtime->value  => null,
            MatchSignal::Language->value => null,
            MatchSignal::Rank->value     => null,
        ];
        $title = MatchSignal::Title->weight();
        $year = MatchSignal::Year->weight();

        self::assertEqualsWithDelta($title / ($title + $year), MatchScorer::score($signals), 0.0001);
        self::assertSame(0.0, MatchScorer::score([]));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\CompareFigures;
use App\Web\Presenters\CompareSide;
use App\Web\Presenters\ReviewMatchesQuery;
use PHPUnit\Framework\TestCase;

/** The Suggested box of Compare Providers names the first of its views that lists something, for the side on screen. */
final class CompareFiguresTest extends TestCase
{
    public function testTheSuggestionNamesTheFirstViewThatListsSomething(): void
    {
        $figures = new CompareFigures([
            'tvdb' => [ReviewMatchesQuery::COMPARE_TITLES => 15, ReviewMatchesQuery::COMPARE_RECORDS => 240, ReviewMatchesQuery::COMPARE_SEASONS => 911],
            'tmdb' => [ReviewMatchesQuery::COMPARE_TITLES => 0, ReviewMatchesQuery::COMPARE_RECORDS => 1, ReviewMatchesQuery::COMPARE_SEASONS => 1034],
        ]);

        self::assertSame('Start with the 15 titles that TVDB has and TMDB lacks.', $figures->suggestion(CompareSide::Tvdb));
        self::assertSame('Start with the TVDB record that does not name the right TMDB record.', $figures->suggestion(CompareSide::Tmdb));
        self::assertSame([ReviewMatchesQuery::COMPARE_RECORDS, ''], $figures->opens(CompareSide::Tmdb));
    }

    public function testSeasonsAreSuggestedLastAndNothingWhenEveryViewIsEmpty(): void
    {
        $figures = new CompareFigures(['tmdb' => [ReviewMatchesQuery::COMPARE_SEASONS => 1034]]);

        self::assertSame('Start with the 1,034 series whose seasons TVDB splits differently.', $figures->suggestion(CompareSide::Tmdb));
        self::assertSame('', $figures->suggestion(CompareSide::Tvdb));
        self::assertSame([ReviewMatchesQuery::COMPARE_TITLES, ''], $figures->opens(CompareSide::Tvdb), 'With nothing listed, the area opens its first view.');
    }
}

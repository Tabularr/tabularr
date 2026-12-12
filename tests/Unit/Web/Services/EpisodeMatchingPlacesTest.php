<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Models\Result;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderGroupSnapshot;
use App\Web\Presenters\EpisodeMatchingPlace;
use App\Web\Repositories\EpisodeOrderReviewRepository;
use App\Web\Services\EpisodeMatchingPlaces;
use PHPUnit\Framework\TestCase;

/** The place of each series' card on Episode Matching, from the group the views read and the series' IDs. */
final class EpisodeMatchingPlacesTest extends TestCase
{
    public function testEachSeriesGetsThePlaceOfItsGroupAndOneInNoGroupTheSentence(): void
    {
        $snapshot = new EpisodeOrderGroupSnapshot();
        $review = $this->createMock(EpisodeOrderReviewRepository::class);
        $review->expects(self::once())->method('snapshot')->willReturn(Result::successWithObject($snapshot));
        $review->expects(self::once())->method('groupsOf')->with($snapshot, [5, 6, 7])->willReturn(Result::successWithArray([5 => 'needs', 6 => 'uncounted']));
        $review->expects(self::once())->method('searchIds')->with([5, 6, 7])->willReturn(Result::successWithArray([
            5 => ['title' => 'Severance', 'year' => 2022, 'tmdb' => '95396', 'tvdb' => ''],
            6 => ['title' => 'Pluribus', 'year' => 2025, 'tmdb' => '1', 'tvdb' => ''],
            7 => ['title' => 'Andor', 'year' => 2022, 'tmdb' => '83867', 'tvdb' => ''],
        ]));

        $places = (new EpisodeMatchingPlaces($review))->of([5, 6, 7])->getValue();

        self::assertStringContainsString('group=needs&q=tmdb-95396', $places[5]->url);
        self::assertSame([EpisodeMatchingPlace::NOT_LISTED, EpisodeMatchingPlace::NOT_LISTED], [$places[6]->why, $places[7]->why]);
    }

    public function testAFailedReadIsTheFailureAndNoSeriesAsksNothing(): void
    {
        $review = self::createStub(EpisodeOrderReviewRepository::class);
        $review->method('snapshot')->willReturn(Result::databaseFailure('locked'));
        self::assertTrue((new EpisodeMatchingPlaces($review))->of([5])->isFailure());

        $none = $this->createMock(EpisodeOrderReviewRepository::class);
        $none->expects(self::never())->method('snapshot');
        self::assertSame([], (new EpisodeMatchingPlaces($none))->of([])->getValue());
    }
}

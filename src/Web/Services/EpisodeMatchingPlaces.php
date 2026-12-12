<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Web\Presenters\EpisodeMatchingPlace;
use App\Web\Repositories\EpisodeOrderReviewRepository;

/**
 * Where the card of each of these series stands on Episode Matching, from the group each is in
 * now, which the title panel's menu, the row menu of the Media table, Compare Providers, and
 * Metadata Choices open in place of a button that changed one series' order outside its card.
 * The groups come from the stored grouping with what a read adds to it, as the views read them,
 * so the button opens the view that lists the series.
 */
readonly class EpisodeMatchingPlaces
{
    public function __construct(private EpisodeOrderReviewRepository $review) {}

    /**
     * @param list<int> $titleIds
     * @return Result<array<int, EpisodeMatchingPlace>> By the series' ID, each series the library holds.
     */
    public function of(array $titleIds): Result
    {
        if ($titleIds === []) {
            return Result::successWithArray([], 'No series.', LogLevel::Debug);
        }
        $snapshot = $this->review->snapshot();
        if ($snapshot->isFailure()) {
            return $snapshot;
        }
        $groups = $this->review->groupsOf($snapshot->getValue(), $titleIds);
        if ($groups->isFailure()) {
            return $groups;
        }
        $ids = $this->review->searchIds($titleIds);
        if ($ids->isFailure()) {
            return $ids;
        }
        $places = [];
        foreach ($ids->getValue() as $titleId => $series) {
            $places[$titleId] = EpisodeMatchingPlace::of($groups->getValue()[$titleId] ?? '', $series['title'], $series['year'], $series['tmdb'], $series['tvdb']);
        }

        return Result::successWithArray($places, 'Episode Matching places read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}

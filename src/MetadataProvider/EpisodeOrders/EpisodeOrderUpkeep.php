<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeOrders;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use App\MetadataProvider\EpisodeMap\EpisodeMapTitle;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Repositories\MetadataProviderOwedFetchRepository;

/**
 * Keeps the scores of a series' orders in step with its episode map, and owes each provider whose
 * orders {@see EpisodeOrderLists} fetches a fetch of a series whose files do not fit that
 * provider's Aired order and whose other orders were never asked for. The provider's next pass that
 * covers the series answers the debt.
 */
class EpisodeOrderUpkeep
{
    public function __construct(
        private readonly EpisodeOrderRepository $orders,
        private readonly EpisodeMapRepository $map,
        private readonly MetadataProviderOwedFetchRepository $owed,
        private readonly MetadataProviderTitlesRegistry $titles,
    ) {}

    /**
     * After the map of these series is written.
     *
     * @param list<EpisodeMapTitle> $titles
     * @return Result<null>
     */
    public function afterRebuild(array $titles): Result
    {
        $byConnection = [];
        $titleIds = [];
        foreach ($titles as $title) {
            $titleIds[$title->mediaTitleId] = $title->mediaTitleId;
            if (EpisodeOrderLists::servesScheme($this->titles->forType($title->service)?->idScheme())) {
                $byConnection[$title->connectionId][] = $title->mediaTitleId;
            }
        }
        foreach ($byConnection as $connectionId => $ids) {
            $never = $this->orders->neverFetched($ids, $connectionId);
            $owed = $never->isFailure() ? $never : $this->owed->owe([$connectionId], $never->getValue());
            if ($owed->isFailure()) {
                return Result::databaseFailure($owed->getMessage())->withCategory(LogCategory::forClass(self::class));
            }
        }
        if ($titleIds === []) {
            return Result::success('No series to score.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $scored = $this->score(array_values($titleIds));

        return $scored->isFailure()
            ? Result::databaseFailure($scored->getMessage())->withCategory(LogCategory::forClass(self::class))
            : Result::success('Episode orders kept.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Counts the files of these series again in each order whose counts are of another map.
     *
     * @param non-empty-list<int> $titleIds
     * @return Result<int> The orders counted.
     */
    public function score(array $titleIds): Result
    {
        $orders = $this->orders->unscored($titleIds);
        if ($orders->isFailure()) {
            return $orders;
        }
        $scores = [];
        $files = null;
        $matches = null;
        $of = [0, ''];
        foreach ($orders->getValue() as $order) {
            if ($files === null || $matches === null || $of !== [$order->mediaTitleId, $order->service]) {
                $files = $this->map->files($order->mediaTitleId);
                $matches = $this->map->matches($order->mediaTitleId, $order->service);
                $of = [$order->mediaTitleId, $order->service];
            }
            if ($files->isFailure() || $matches->isFailure()) {
                return Result::databaseFailure('The files of a series could not be read to score its orders.')->withCategory(LogCategory::forClass(self::class));
            }
            $scores[] = ['order' => $order, 'score' => EpisodeOrderScore::of($files->getValue(), $matches->getValue(), $order->members())];
        }

        return $this->orders->saveScores($scores);
    }
}

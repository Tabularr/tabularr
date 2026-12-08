<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DateFormatterFactory;
use App\MediaServer\EpisodeOrders\ShowOrder;
use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use App\MetadataProvider\EpisodeMap\EpisodeMatch;
use App\MetadataProvider\EpisodeMap\EpisodeMatchState;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderRepository;
use App\MetadataProvider\EpisodeOrders\StoredEpisodeOrder;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\ExternalIdScheme;

/**
 * Decides whether a series gets a `.plexmatch` and plans its lines.
 *
 * It gets one where no order Plex lists fits its files, because an order writes nothing beside the
 * media. TheTVDB's order counts only for a series that ended, since Plex gets no more of
 * TheTVDB's episodes and a new one would not fit. Another order of TheTVDB that Plex lists counts
 * only before {@see ShowOrder::PLEX_TVDB_OFFERED_UNTIL_DAY}, because from that day on Tabularr sets
 * none of them in Plex, as an Episode Matching card says. The lines hold the numbers of the TMDB order
 * Plex shows the series in now.
 *
 * It also gets one where the order Plex shows it in has every file at its own number and Plex
 * still shows files of it as the wrong episode, because Plex lists those episodes at other numbers
 * than the provider does. Then the lines are exactly those files', at the numbers Plex's own listing
 * has their episodes at, which {@see PlexmatchShownWrong} reads from Plex.
 */
class PlexmatchDecider
{
    /** The ids Plex gives TheTVDB's Aired order, the second on a series it has not refreshed. */
    private const array TVDB_AIRED = ['tvdbAiring', 'aired'];

    public function __construct(
        private readonly PlexmatchSeriesRepository $series,
        private readonly EpisodeOrderRepository $orders,
        private readonly EpisodeMapRepository $map,
        private readonly MetadataProviderTitlesRegistry $titles,
        private readonly PlexmatchShownWrong $shownWrong,
        private readonly DateFormatterFactory $dates,
    ) {}

    /** @return Result<PlexmatchSeries|null> */
    public function seriesAt(string $titlePath): Result
    {
        return $this->series->atPath($titlePath, $this->service(ExternalIdScheme::Tmdb), $this->service(ExternalIdScheme::Tvdb));
    }

    /** @return Result<PlexmatchSeries|null> */
    public function series(int $titleId): Result
    {
        return $this->series->find($titleId, $this->service(ExternalIdScheme::Tmdb), $this->service(ExternalIdScheme::Tvdb));
    }

    /**
     * @param list<PlexmatchPlace> $places
     * @param string|null $today The day the decision is for, as `YYYY-MM-DD`, today in the configured zone unless given.
     * @return Result<PlexmatchDecision>
     */
    public function decide(PlexmatchSeries $series, array $places, ?string $today = null): Result
    {
        $current = $places[0] ?? null;
        $readsNfo = array_any($places, static fn(PlexmatchPlace $place): bool => $place->library->readsNfo);
        $differ = $current !== null && array_any($places, static fn(PlexmatchPlace $place): bool => $place->order !== $current->order);
        if ($current === null || $readsNfo || $differ) {
            return self::decided(new PlexmatchFacts(count($places), $readsNfo, $differ, null, '', '', true, false));
        }
        $stored = $this->orders->ordersOf([$series->id], $this->service(ExternalIdScheme::Tmdb), members: true);
        if ($stored->isFailure()) {
            return $stored;
        }
        $currentFits = self::fits($series, $current->order, $current->tmdb, $stored->getValue());
        $unread = $currentFits === null;
        $fittingListed = '';
        $tvdbOffered = ($today ?? $this->dates->create()->today()) < ShowOrder::PLEX_TVDB_OFFERED_UNTIL_DAY;
        foreach ($places as $place) {
            foreach ($place->show->orders as $one) {
                $fits = $one['tmdb'] === '' && !$tvdbOffered ? false : self::fits($series, $one['id'], $one['tmdb'], $stored->getValue());
                if ($fits === true && $fittingListed === '') {
                    $fittingListed = $one['name'];
                }
                $unread = $unread || $fits === null;
            }
        }
        $order = $current->tmdb === '' ? null : self::storedAs($current->tmdb, $stored->getValue());
        $shownWrong = array_sum(array_map(static fn(string $connection): int => $series->shownWrong[$connection] ?? 0, array_unique(array_map(static fn(PlexmatchPlace $place): string => $place->connection->id, $places))));
        $facts = new PlexmatchFacts(count($places), false, false, $currentFits, $current->orderName, $fittingListed, $current->tmdb !== '', $unread || $order === null, $shownWrong);
        if ($currentFits === true && $shownWrong > 0) {
            return $this->planShownWrong($series, $places, $current);
        }
        if ($order === null || PlexmatchRule::refusal($facts) !== null) {
            return self::decided($facts);
        }

        return $this->plan($series, $order, $current->order, $current->orderName);
    }

    /**
     * Whether the episode map found an episode for every file that holds one. It has not for a file
     * that arrived since the series was merged last, such as one a media manager just imported.
     *
     * @return Result<bool>
     */
    public function judged(PlexmatchSeries $series): Result
    {
        $files = $this->series->files($series);
        $matches = $files->isFailure() ? $files : $this->map->matches($series->id, $this->service(ExternalIdScheme::Tmdb));
        if ($matches->isFailure()) {
            return Result::databaseFailure($matches->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        $found = array_filter($matches->getValue(), static fn(EpisodeMatch $match): bool => $match->state !== EpisodeMatchState::None);

        return Result::successWithBool(array_all(
            $files->getValue(),
            static fn(PlexmatchSourceFile $file): bool => !$file->holdsOneEpisode() || isset($found[$file->entryIds[0]]),
        ), '', LogLevel::Debug);
    }

    /**
     * The lines the series' files get in an order Plex showed it in before, asking no server.
     *
     * @return Result<PlexmatchDecision>
     */
    public function planFor(PlexmatchSeries $series, string $plexOrder, string $tmdb): Result
    {
        $stored = $this->orders->ordersOf([$series->id], $this->service(ExternalIdScheme::Tmdb), members: true);
        if ($stored->isFailure()) {
            return $stored;
        }
        $order = self::storedAs($tmdb, $stored->getValue());

        return $order === null ? self::refused(PlexmatchRefusal::OrdersUnread) : $this->plan($series, $order, $plexOrder, $order->label());
    }

    /**
     * The lines of the files Plex shows as the wrong episode in an order that has every file at its
     * own number, at the numbers Plex's own listing has their episodes at.
     *
     * @param list<PlexmatchPlace> $places
     * @return Result<PlexmatchDecision>
     */
    private function planShownWrong(PlexmatchSeries $series, array $places, PlexmatchPlace $current): Result
    {
        $files = $this->series->files($series);
        $wrong = $files->isFailure() ? $files : $this->shownWrong->places($series, $places);
        if ($wrong->isFailure()) {
            return $wrong;
        }

        return Result::successWithObject(PlexmatchDecision::planned(
            PlexmatchPlanner::shownWrong($files->getValue(), $wrong->getValue()),
            $current->order,
            $current->orderName,
        ), '', LogLevel::Debug);
    }

    /** @return Result<PlexmatchDecision> */
    private function plan(PlexmatchSeries $series, StoredEpisodeOrder $order, string $plexOrder, string $orderName): Result
    {
        $files = $this->series->files($series);
        $matches = $files->isFailure() ? $files : $this->map->matches($series->id, $this->service(ExternalIdScheme::Tmdb));
        if ($matches->isFailure()) {
            return $matches;
        }

        return Result::successWithObject(PlexmatchDecision::planned(
            PlexmatchPlanner::plan($files->getValue(), $matches->getValue(), $order->members()),
            $plexOrder,
            $orderName,
        ), '', LogLevel::Debug);
    }

    /**
     * Whether every file stands at its own number in an order, or null when the app has not counted.
     *
     * @param list<StoredEpisodeOrder> $stored
     */
    private static function fits(PlexmatchSeries $series, string $id, string $tmdb, array $stored): ?bool
    {
        if ($tmdb === '') {
            return $series->ended && $series->tvdbAiredFits && in_array($id, self::TVDB_AIRED, true);
        }
        $order = self::storedAs($tmdb, $stored);
        if ($order?->score !== null) {
            return $order->score->fits();
        }

        return $tmdb === EpisodeOrder::Aired->value && $series->tmdbAired && $series->tmdbFits === true ? true : null;
    }

    /** @param list<StoredEpisodeOrder> $stored */
    private static function storedAs(string $tmdb, array $stored): ?StoredEpisodeOrder
    {
        return array_find($stored, static fn(StoredEpisodeOrder $order): bool => $tmdb === EpisodeOrder::Aired->value
            ? $order->order === EpisodeOrder::Aired && $order->orderId === ''
            : $order->orderId === $tmdb);
    }

    private function service(ExternalIdScheme $scheme): string
    {
        return array_find($this->titles->types(), fn(string $type): bool => $this->titles->forType($type)?->idScheme() === $scheme) ?? '';
    }

    /**
     * The refusal {@see PlexmatchRule} gives the facts. Facts it plans a file for never reach this,
     * because the decider plans that file itself.
     *
     * @return Result<PlexmatchDecision>
     */
    private static function decided(PlexmatchFacts $facts): Result
    {
        return Result::successWithObject(PlexmatchRule::refusal($facts) ?? PlexmatchDecision::refused(PlexmatchRefusal::OrdersUnread), '', LogLevel::Debug);
    }

    /** @return Result<PlexmatchDecision> */
    private static function refused(PlexmatchRefusal $refusal, string $orderName = ''): Result
    {
        return Result::successWithObject(PlexmatchDecision::refused($refusal, $orderName), '', LogLevel::Debug);
    }
}

<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

/** What a change of a series' order does on a media server, in every library that holds it. */
final readonly class EpisodeOrderPlan
{
    /**
     * @param non-empty-list<ServerShow> $shows The series in each library, the first one asked about.
     * @param string $orderId The order to set, '' for the library's.
     * @param array<array-key, list<PlannedEpisode>> $episodes By the server's id of the show.
     */
    public function __construct(
        public int $titleId,
        public array $shows,
        public string $orderId,
        public array $episodes,
    ) {}

    public function show(): ServerShow
    {
        return $this->shows[0];
    }

    /** Whether the series follows the order already. */
    public function isSame(): bool
    {
        return $this->orderId === $this->show()->orderId;
    }

    /**
     * The episodes of one library, the first one by default.
     *
     * @return list<PlannedEpisode>
     */
    public function of(?ServerShow $show = null): array
    {
        return $this->episodes[($show ?? $this->show())->remoteId] ?? [];
    }

    /** @return list<PlannedEpisode> every library's */
    public function all(): array
    {
        return array_merge(...array_values($this->episodes));
    }

    /**
     * How many episodes of every library have each result, by the result's value.
     *
     * @return array<string, int>
     */
    public function counts(): array
    {
        return array_count_values(array_map(static fn(PlannedEpisode $episode): string => $episode->result->value, $this->all()));
    }

    /**
     * Whether an episode that a file shows now is shown afterward by a file of another season, in
     * any library. Plex changes a show season by season, so only such a change can put one file's
     * watch marks on another, and an order that keeps every episode in its season leaves them alone.
     */
    public function movesSeason(): bool
    {
        foreach ($this->episodes as $episodes) {
            $seasonOf = [];
            foreach ($episodes as $episode) {
                if ($episode->now->matched()) {
                    $seasonOf[$episode->now->guid] = $episode->now->season;
                }
            }
            foreach ($episodes as $episode) {
                $season = $episode->then !== null && $episode->then->matched() ? $seasonOf[$episode->then->guid] ?? null : null;
                if ($season !== null && $season !== $episode->now->season) {
                    return true;
                }
            }
        }

        return false;
    }

    /** How many files are shown wrong, or as no episode, afterward. */
    public function notRight(): int
    {
        return count(array_filter($this->all(), static fn(PlannedEpisode $episode): bool => $episode->result->notRight()));
    }
}

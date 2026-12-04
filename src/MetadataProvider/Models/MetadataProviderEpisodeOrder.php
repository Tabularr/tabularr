<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

/**
 * One episode order a metadata provider offers for a series.
 *
 * An empty id is the provider's own numbering of that order, such as TMDB's seasons for Aired.
 * Any other id names one of the provider's arrangements, such as a TMDB episode group.
 *
 * `$seasonPosterPaths` holds the season posters a provider answers with the title rather than
 * with the episodes, as TheTVDB does, keyed by season number. `$seasonPlots` holds the id each season's
 * plot is read by and the languages it has one in. Neither is stored with the order.
 */
final readonly class MetadataProviderEpisodeOrder
{
    /**
     * @param array<int, string> $seasonPosterPaths
     * @param array<int, array{id: string, languages: list<string>}> $seasonPlots
     */
    public function __construct(
        public EpisodeOrder $order,
        public string $name,
        public string $id = '',
        public ?int $episodeCount = null,
        public array $seasonPosterPaths = [],
        public array $seasonPlots = [],
    ) {}

    /** @return array{order: string, name: string, id: string, episodes: int|null} */
    public function toArray(): array
    {
        return ['order' => $this->order->value, 'name' => $this->name, 'id' => $this->id, 'episodes' => $this->episodeCount];
    }

    /** @param array<array-key, mixed> $row */
    public static function fromArray(array $row): ?self
    {
        $order = EpisodeOrder::tryFrom(is_string($row['order'] ?? null) ? $row['order'] : '');
        if ($order === null) {
            return null;
        }
        $episodes = $row['episodes'] ?? null;

        return new self(
            $order,
            is_string($row['name'] ?? null) ? $row['name'] : '',
            is_string($row['id'] ?? null) ? $row['id'] : '',
            is_int($episodes) ? $episodes : null,
        );
    }

    /**
     * The offered order a resolution asks for, or null when the provider offers none of it.
     *
     * A choice names an order by id. One a media server made is numbered by season, as the server
     * numbers it, so an absolute group is an alternate there. An alternate is matched by name. Any
     * other order takes the provider's own numbering of it, else the first arrangement of that order offered.
     *
     * @param list<self> $offered
     */
    public static function select(array $offered, ResolvedEpisodeOrder $resolved): ?self
    {
        if ($resolved->providerOrderId !== '') {
            foreach ($offered as $candidate) {
                if ($candidate->id === $resolved->providerOrderId) {
                    return $resolved->source === EpisodeOrderSource::MediaServer
                        ? new self($resolved->order, $candidate->name, $candidate->id, $candidate->episodeCount, $candidate->seasonPosterPaths, $candidate->seasonPlots)
                        : $candidate;
                }
            }

            return null;
        }
        $first = null;
        foreach ($offered as $candidate) {
            if ($candidate->order !== $resolved->order) {
                continue;
            }
            if ($resolved->order === EpisodeOrder::Alternate) {
                if (strcasecmp(trim($candidate->name), trim($resolved->name)) === 0) {
                    return $candidate;
                }
                continue;
            }
            if ($candidate->id === '') {
                return $candidate;
            }
            $first ??= $candidate;
        }

        return $first;
    }
}

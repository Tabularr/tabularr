<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeMap;

use App\Core\Utils\RowCast;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\ExternalIdScheme;

/**
 * One provider's winning row of a series that holds episodes, and what its map was last built from.
 * The scheme is that of the row's own id, which the media servers' episode ids are read in.
 */
final readonly class EpisodeMapTitle
{
    /**
     * @param list<string> $names The series' name on the file side, on its manager, and on the provider.
     * @param bool $orderDoubted Whether the provider says it does not trust the aired order these
     *   episodes were fetched in, which TheTVDB says of a series a streaming service shows in another
     *   order to each viewer, so no match on it is sure.
     * @param bool $sonarrOrder Whether these are TheTVDB's episodes in its aired order, the one order
     *   Sonarr numbers by, so a file Sonarr manages is the episode of its number on it.
     */
    public function __construct(
        public int $rowId,
        public int $mediaTitleId,
        public int $connectionId,
        public string $service,
        public array $names,
        public bool $absolute,
        public string $mapKey,
        public bool $counted,
        public ?ExternalIdScheme $scheme = null,
        public bool $orderDoubted = false,
        public bool $sonarrOrder = false,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            RowCast::int($row['id'] ?? null),
            RowCast::int($row['media_title_id'] ?? null),
            RowCast::int($row['connection_id'] ?? null),
            RowCast::string($row['service'] ?? null),
            array_values(array_unique(array_filter([
                RowCast::string($row['title'] ?? null),
                RowCast::string($row['manager_title'] ?? null),
                RowCast::string($row['provider_title'] ?? null),
            ]))),
            RowCast::string($row['episode_order'] ?? null) === 'absolute',
            RowCast::string($row['episode_map_key'] ?? null),
            RowCast::nullableInt($row['episodes_fit'] ?? null) !== null && RowCast::nullableInt($row['episodes_to_review'] ?? null) !== null,
            match ([RowCast::int($row['is_tmdb'] ?? null), RowCast::int($row['is_tvdb'] ?? null)]) {
                [1, 0] => ExternalIdScheme::Tmdb,
                [0, 1] => ExternalIdScheme::Tvdb,
                default => null,
            },
            RowCast::int($row['order_randomized'] ?? null) === 1 && in_array(RowCast::string($row['episode_order'] ?? null), ['', EpisodeOrder::Aired->value], true),
            RowCast::int($row['is_tvdb'] ?? null) === 1 && RowCast::int($row['is_tmdb'] ?? null) === 0 && in_array(RowCast::string($row['episode_order'] ?? null), ['', EpisodeOrder::Aired->value], true),
        );
    }
}

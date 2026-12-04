<?php

declare(strict_types=1);

namespace App\Library\Artwork;

use App\Connections\Registry\ConnectionRegistry;

/**
 * The metadata providers that hold a title's, a season's or an episode's image, in the order
 * `metadata.source_precedence` ranks their types, and only those whose connection is usable.
 * See docs/METADATA_PROVIDERS.md "Provider artwork and credits".
 *
 * The image proxy and the pages that choose its URLs both read this order, so the provider a
 * page credits is the one whose image the proxy serves. It is the merge's order for the title, with
 * the first source a person chose for it, so a title's name and its poster come from the same
 * provider where both answer.
 */
class ProviderArtworkSources
{
    public function __construct(
        private readonly ArtworkSourceRepository $repository,
        private readonly ConnectionRegistry $connections,
        private readonly TitleSourceOrder $titleOrder,
    ) {}

    /** @return list<array{connection_id: int, config_key: string, type: string, poster_path: string, backdrop_path: string, banner_path: string}> */
    public function title(int $mediaTitleId): array
    {
        return $this->ordered($mediaTitleId, $this->repository->resolveProviderSources($mediaTitleId));
    }

    /** @return list<array{connection_id: int, config_key: string, type: string, path: string}> */
    public function season(int $mediaTitleId, int $seasonNumber): array
    {
        return $this->ordered($mediaTitleId, $this->repository->resolveProviderSeasonSources($mediaTitleId, $seasonNumber));
    }

    /** @return list<array{connection_id: int, config_key: string, type: string, path: string}> */
    public function episode(int $mediaTitleId, int $seasonNumber, int $episodeNumber): array
    {
        return $this->ordered($mediaTitleId, $this->repository->resolveProviderEpisodeSources($mediaTitleId, $seasonNumber, $episodeNumber));
    }

    /**
     * The rows of usable connections, by the rank of their type and then by connection.
     *
     * @template T of array{connection_id: int, config_key: string, type: string}
     * @param list<T> $rows
     * @return list<T>
     */
    private function ordered(int $mediaTitleId, array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $rank = array_flip($this->titleOrder->of($mediaTitleId));
        $usable = array_values(array_filter(
            $rows,
            fn(array $row): bool => $this->connections->getConnection($row['config_key'])?->isUsable() === true,
        ));
        usort($usable, static fn(array $a, array $b): int => [$rank[$a['type']] ?? PHP_INT_MAX, $a['connection_id']] <=> [$rank[$b['type']] ?? PHP_INT_MAX, $b['connection_id']]);

        return $usable;
    }
}

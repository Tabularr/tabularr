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
        return $this->titles([$mediaTitleId])[$mediaTitleId] ?? [];
    }

    /**
     * {@see title()} of each title, in one read of the provider rows. A caller that has the titles'
     * orders passes them, so they are not read again.
     *
     * @param list<int> $mediaTitleIds
     * @param array<int, list<string>>|null $orders Each title's order, as {@see TitleSourceOrder::ofTitles()} gives it.
     * @return array<int, list<array{connection_id: int, config_key: string, type: string, poster_path: string, backdrop_path: string, banner_path: string}>>
     */
    public function titles(array $mediaTitleIds, ?array $orders = null): array
    {
        $rows = $this->repository->providerSourcesOf($mediaTitleIds);
        if ($rows === []) {
            return [];
        }
        $orders ??= $this->titleOrder->ofTitles(array_keys($rows));
        $ordered = [];
        foreach ($rows as $id => $titleRows) {
            $ordered[$id] = $this->inOrder($orders[$id] ?? [], $titleRows);
        }

        return $ordered;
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
        return $rows === [] ? [] : $this->inOrder($this->titleOrder->of($mediaTitleId), $rows);
    }

    /**
     * The rows of usable connections, by the rank of their type in the order and then by connection.
     *
     * @template T of array{connection_id: int, config_key: string, type: string}
     * @param list<string> $order
     * @param list<T> $rows
     * @return list<T>
     */
    private function inOrder(array $order, array $rows): array
    {
        $rank = array_flip($order);
        $usable = array_values(array_filter(
            $rows,
            fn(array $row): bool => $this->connections->getConnection($row['config_key'])?->isUsable() === true,
        ));
        usort($usable, static fn(array $a, array $b): int => [$rank[$a['type']] ?? PHP_INT_MAX, $a['connection_id']] <=> [$rank[$b['type']] ?? PHP_INT_MAX, $b['connection_id']]);

        return $usable;
    }
}

<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;
use App\MetadataProvider\Models\MetadataProviderEpisodeList;
use App\MetadataProvider\Models\MetadataProviderEpisodeOrder;
use App\MetadataProvider\Models\MetadataProviderLocale;

/**
 * Reads a series' seasons and episodes in one of the episode orders the provider offers. A
 * metadata provider type that serves episodes implements it. The orders a series offers arrive
 * with its title, as {@see Models\MetadataProviderTitle::$episodeOrders}.
 *
 * Each call takes the caller's {@see MetadataProviderPass}, which a refused key or a run of
 * network failures ends.
 */
interface MetadataProviderEpisodes extends ConnectionPort
{
    /**
     * Each requested series' seasons and episodes, keyed as the requests are. A failure whose
     * reason is {@see MetadataProviderFailure::NotFound} means the provider no longer holds the
     * order. A request whose `placesOnly` is true wants where each episode stands and no more, so it
     * sends nothing for the plots and the crew a provider keeps elsewhere.
     *
     * @param array<int, array{id: string, order: MetadataProviderEpisodeOrder, seasons: list<int>, locale: MetadataProviderLocale, placesOnly?: bool}> $requests
     *        The series' provider id, the order, the season numbers the title answer listed, and the locale the list is asked in.
     * @return array<int, Result<MetadataProviderEpisodeList>>
     */
    public function episodes(Connection $connection, array $requests, MetadataProviderPass $pass): array;
}

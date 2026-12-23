<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Clients;

use App\Config\SettingsRegistry;
use App\Connections\Servarr\Models\ServarrContext;
use App\Core\Cache\LruMemoryCache;
use App\Core\Http\HttpClient;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;

/**
 * Fetches episode records from Sonarr for a given series id.
 *
 * Each episode record contains the Sonarr episode id, season number, episode number, title
 * and runtime, all of which populate media_entries.
 *
 * Results are held in a bounded {@see LruMemoryCache}. The sync walk reads each series
 * once, so an unbounded memo here is the whole episode catalog, 1.1 GB on a large library,
 * accumulating for the length of the run.
 *
 * Endpoint: GET /episode?seriesId={id}
 */
class SonarrEpisodeClient extends AbstractServarrClient
{
    /** @var LruMemoryCache<array<int, array<string, mixed>>> key = baseUrl_seriesId */
    private readonly LruMemoryCache $cache;

    public function __construct(
        LoggerInterface            $logger,
        HttpClient                 $httpClient,
        ServarrFetchFailureTracker $fetchFailures,
    ) {
        parent::__construct($logger, $httpClient, $fetchFailures);
        $this->cache = new LruMemoryCache(SettingsRegistry::SERVARR_ITEM_RESPONSE_CACHE_ENTRIES);
    }

    /**
     * Returns all episodes for the given Sonarr series id, keyed by episode id. Returns an
     * empty array on error or when no episodes are found.
     *
     * @return array<int, array<string, mixed>>
     * @phpstan-impure
     */
    public function getEpisodes(ServarrContext $context, int $seriesId): array
    {
        $cacheKey = $context->getBaseUrl() . '_' . $seriesId;

        $cached = $this->cache->get($cacheKey);
        if ($cached !== null) {
            $this->logger->debug('getEpisodes: cache hit seriesId=' . $seriesId, LogCategory::forClass(self::class));
            return $cached;
        }

        $this->logger->debug('getEpisodes: fetching seriesId=' . $seriesId, LogCategory::forClass(self::class));

        $url = $context->getApiPrefix() . '/episode?seriesId=' . $seriesId;
        $episodes = $this->getJsonList($context, $url, 'Error fetching episodes for series ID ' . $seriesId);
        if ($episodes === null) {
            return [];
        }

        $result = [];
        foreach ($episodes as $ep) {
            if (!is_array($ep) || !isset($ep['id'])) {
                continue;
            }
            /** @var array{id: int} $ep */
            $result[(int) $ep['id']] = $ep;
        }

        unset($episodes);

        $this->cache->put($cacheKey, $result);
        return $result;
    }

    public function invalidate(ServarrContext $context, int $seriesId): void
    {
        $this->cache->forget($context->getBaseUrl() . '_' . $seriesId);
    }
}

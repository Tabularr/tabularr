<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionRole;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\ImageCache\ArtworkCacheStore;
use App\MediaManager\MediaManagerArtworkSources;
use App\MediaManager\MediaManagerTitleKinds;
use App\Web\Http\ArtworkBrowserCache;
use App\Web\Http\Request;
use App\Web\Http\Response;

/**
 * Proxies cover files from the configured media managers, so the browser fetches posters,
 * banners and fanart same-origin without exposing upstream URLs or API keys.
 *
 * Connection resolution goes through {@see ConnectionRegistry} and {@see ConnectionRepository},
 * the one source of truth, and the upstream work through each type's
 * {@see \App\MediaManager\MediaManagerArtworkSource}, which the artwork proxy shares.
 */
final class MediaCoverController
{
    public function __construct(
        private readonly LoggerInterface       $logger,
        private readonly ConnectionRegistry   $connectionRegistry,
        private readonly ConnectionRepository $connectionRepository,
        private readonly MediaManagerArtworkSources $artworkSources,
        private readonly ArtworkCacheStore    $artworkCacheStore,
    ) {}

    public function proxy(Request $request): Response
    {
        $coverId = trim($request->getStringRoute('id', ''));
        $filename = trim($request->getStringRoute('file', ''));
        if ($coverId === '' || $filename === '' || !preg_match('/^[a-zA-Z0-9_.-]+$/', $filename)) {
            $this->logger->notice('Invalid cover request id=' . $coverId . ' file=' . $filename, LogCategory::forClass(self::class));
            return new Response('Invalid cover request.', 400, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        $query = $request->getQueryParams();
        $source = strtolower(trim(Cast::toString($query['source'] ?? '')));
        unset($query['source']);

        // If connection_id is present, resolve the type from the DB and use it to
        // determine service order + which specific connection to prefer.
        $connectionDbId = isset($query['connection_id']) ? Cast::toInt($query['connection_id']) : null;
        unset($query['connection_id']);
        $resolvedConnection = $connectionDbId !== null ? $this->resolveConnection($connectionDbId) : null;
        if ($resolvedConnection !== null) {
            $source = $resolvedConnection['type'];
        }

        // Only the miss is cached here, not the hit: a hit already leaves through one
        // successful request with its own browser Cache-Control, while a miss walks every
        // service and every connection, across ServarrCoverClient's 12-path fan-out,
        // before answering 404, and does it again on the next render.
        $cacheKey = $this->missCacheKey($source, $coverId, $filename, $query);
        if ($this->artworkCacheStore->read($cacheKey)?->isMiss() === true) {
            return $this->notFoundResponse();
        }

        foreach ($this->buildServiceOrder($source) as $service) {
            $artwork = $this->artworkSources->forType($service);
            if ($artwork === null) {
                continue;
            }
            foreach ($this->resolveServiceCandidates($service, $resolvedConnection) as $connection) {
                $cover = $artwork->fetchCoverFile(
                    $service,
                    $connection['base_url'],
                    $connection['api_key'],
                    $coverId,
                    $filename,
                    $query,
                );
                if ($cover === null) {
                    continue;
                }

                // The address names no version, because Tabularr keeps no time of the media
                // manager's cover file, so the browser asks at every look and gets a 304 while
                // its copy is the cover.
                return ArtworkBrowserCache::response($cover, $request);
            }
        }

        $this->artworkCacheStore->storeMiss($cacheKey);
        $this->logger->debug('Cover not found id=' . $coverId . ' file=' . $filename, LogCategory::forClass(self::class));

        return $this->notFoundResponse();
    }

    /**
     * The 404 carries a Cache-Control so the browser stops re-requesting a cover it
     * has already been told does not exist. It is the short lifetime, because a cover's address
     * stays the same when the cover arrives.
     */
    private function notFoundResponse(): Response
    {
        return new Response('Cover image not found.', 404, [
            'Content-Type'  => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'public, max-age=' . SettingsRegistry::MEDIA_ARTWORK_MISS_BROWSER_SECONDS,
        ]);
    }

    /**
     * Identity of a cover lookup: everything that changes which upstreams are asked
     * and for what. The query is included because it is forwarded upstream verbatim,
     * so two requests differing only there are different lookups.
     *
     * @param array<string, mixed> $query
     */
    private function missCacheKey(string $source, string $coverId, string $filename, array $query): string
    {
        ksort($query);

        return 'cover_' . $source . '_' . $coverId . '_' . $filename
            . ($query === [] ? '' : '_' . substr(sha1(http_build_query($query)), 0, 16));
    }

    /**
     * The connection types to try, in preference order, for a given source hint.
     *
     * A media manager type is tried alone. A kind of media, such as `movie`, `episode` or
     * `track`, tries the media managers whose library holds that kind of title, in catalog
     * order. Any other hint tries every media manager.
     *
     * @return list<string>
     */
    private function buildServiceOrder(string $source): array
    {
        if (ConnectionRole::forType($source) === ConnectionRole::MediaManager) {
            return [$source];
        }

        // A hint is a library media type, a title kind or an entry's search type, and an
        // episode belongs to a series and a track to an album.
        $kind = MediaKind::fromPathType($source)
            ?? MediaKind::fromTitleKind($source)
            ?? MediaKind::fromEntrySearchType($source);

        return $kind !== null
            ? MediaManagerTitleKinds::typesFor($kind)
            : ConnectionRole::MediaManager->types();
    }

    /**
     * Resolves a numeric connection id into its config_key + type, mirroring the
     * repository's success-carrying-null contract into a plain nullable array.
     *
     * @return array{config_key: string, type: string}|null
     */
    private function resolveConnection(int $id): ?array
    {
        $result = $this->connectionRepository->resolveById($id);
        if ($result->isFailure()) {
            return null;
        }

        return $result->getValue();
    }

    /**
     * The upstream base URLs + API keys to try for a service, sourced entirely
     * from configured connections. When a specific connection was requested,
     * only that connection is tried and it never falls through to others, which would
     * serve the wrong image for the same numeric id.
     *
     * @param array{config_key: string, type: string}|null $resolvedConnection
     * @return list<array{base_url: string, api_key: string}>
     */
    private function resolveServiceCandidates(string $service, ?array $resolvedConnection): array
    {
        if ($resolvedConnection !== null) {
            return $this->resolveSpecificConnection($service, $resolvedConnection);
        }

        $resolved = [];
        foreach ($this->connectionRegistry->getEnabledConnections($service) as $connection) {
            $base = $this->normalizeBaseUrl($this->connectionRegistry->buildConnectionBaseUrl($connection));
            if ($base === '') {
                continue;
            }

            $resolved[] = [
                'base_url' => $base,
                'api_key'  => $connection->apiKey,
            ];
        }

        return $this->deduplicateConnectionCandidates($resolved);
    }

    /**
     * @param array{config_key: string, type: string} $resolvedConnection
     * @return list<array{base_url: string, api_key: string}>
     */
    private function resolveSpecificConnection(string $service, array $resolvedConnection): array
    {
        if ($resolvedConnection['type'] !== $service) {
            return [];
        }

        $configKey = $resolvedConnection['config_key'];
        if ($configKey === '') {
            return [];
        }

        $connection = $this->connectionRegistry->getConnection($configKey);
        if ($connection === null || !$connection->enabled) {
            return [];
        }

        $base = $this->normalizeBaseUrl($this->connectionRegistry->buildConnectionBaseUrl($connection));
        if ($base === '') {
            return [];
        }

        return [[
            'base_url' => $base,
            'api_key'  => $connection->apiKey,
        ]];
    }

    /**
     * @param list<array{base_url: string, api_key: string}> $candidates
     * @return list<array{base_url: string, api_key: string}>
     */
    private function deduplicateConnectionCandidates(array $candidates): array
    {
        $deduped = [];
        foreach ($candidates as $candidate) {
            $key = strtolower($candidate['base_url']) . '|' . $candidate['api_key'];
            if ($key === '|' || isset($deduped[$key])) {
                continue;
            }

            $deduped[$key] = $candidate;
        }

        return array_values($deduped);
    }

    private function normalizeBaseUrl(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        if (!preg_match('#^https?://#i', $value)) {
            return '';
        }

        return rtrim($value, '/');
    }
}

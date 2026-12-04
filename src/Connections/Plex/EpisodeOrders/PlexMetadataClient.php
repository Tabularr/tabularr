<?php

declare(strict_types=1);

namespace App\Connections\Plex\EpisodeOrders;

use App\Config\SettingsRegistry;
use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Registry\ConnectionHttp;
use App\Core\AppVersion;
use App\Core\Http\HttpClient;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Net\UrlRedactor;
use App\Core\Utils\Cast;
use Throwable;

/**
 * Asks Plex's metadata service which episodes a show has in an order. A Plex server ignores the
 * order on its own routes, so only the service answers one the show does not follow.
 *
 * A request carries the connection's token, the server's id, and the ids of the show and its
 * seasons. It names no file. A failure names the address and the status alone.
 */
class PlexMetadataClient
{
    private const string HOST = 'https://metadata.provider.plex.tv';

    public function __construct(private readonly HttpClient $httpClient) {}

    /**
     * The children of a show or a season in an order, every page of them. An order the service
     * does not know has none.
     *
     * @return Result<list<array<array-key, mixed>>>
     */
    public function children(#[\SensitiveParameter] string $token, string $clientId, string $metadataId, string $orderId): Result
    {
        $children = [];
        do {
            $page = $this->page($token, $clientId, $metadataId, $orderId, count($children));
            if ($page->isFailure()) {
                return $page;
            }
            [$rows, $total] = $page->getValue();
            $children = [...$children, ...$rows];
            if ($rows === [] && $total !== null && count($children) < $total) {
                return self::failure('Plex\'s metadata service stopped in the middle of a list.');
            }
        } while (PlexApiClient::hasMore($total, count($children), count($rows), SettingsRegistry::PLEX_METADATA_SERVICE_PAGE_SIZE));

        return Result::successWithArray($children, '', LogLevel::Debug);
    }

    /** @return Result<array{list<array<array-key, mixed>>, int|null}> the rows and how many there are in all, null when the service sent no count */
    private function page(#[\SensitiveParameter] string $token, string $clientId, string $metadataId, string $orderId, int $start): Result
    {
        $url = self::HOST . '/library/metadata/' . rawurlencode($metadataId) . '/children?' . http_build_query([
            'episodeOrder'           => $orderId,
            'includeGuids'           => 1,
            'X-Plex-Container-Start' => $start,
            'X-Plex-Container-Size'  => SettingsRegistry::PLEX_METADATA_SERVICE_PAGE_SIZE,
        ]);
        try {
            $response = $this->httpClient->get($url, [
                'Accept: application/json',
                'X-Plex-Token: ' . $token,
                'X-Plex-Product: ' . AppVersion::NAME,
                'X-Plex-Version: ' . AppVersion::VERSION,
                'X-Plex-Client-Identifier: ' . $clientId,
            ], [
                'connect_timeout' => SettingsRegistry::PLEX_API_CONNECT_TIMEOUT_SECONDS,
                'timeout'         => SettingsRegistry::PLEX_API_FETCH_TIMEOUT_SECONDS,
            ]);
        } catch (Throwable $e) {
            return Result::dependencyFailure(
                'Plex\'s metadata service could not be asked: ' . UrlRedactor::redactHttpMessage($e->getMessage(), $url, ['X-Plex-Token: ' . $token]),
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }
        if ($response['status'] === 0) {
            return self::failure('Plex\'s metadata service could not be reached.');
        }
        if ($response['status'] < 200 || $response['status'] >= 300) {
            return self::failure(sprintf('Plex\'s metadata service answered HTTP %d.', $response['status']));
        }
        $container = Cast::toStringKeyedArray(ConnectionHttp::decode($response['body'])['MediaContainer'] ?? null);
        if ($container === []) {
            return self::failure('Plex\'s metadata service answered something that does not read.');
        }
        $rows = array_values(array_filter(Cast::toList($container['Metadata'] ?? null), is_array(...)));

        return Result::successWithArray([$rows, isset($container['totalSize']) && is_numeric($container['totalSize']) ? Cast::toInt($container['totalSize']) : null], '', LogLevel::Debug);
    }

    /** @return Result<never> */
    private static function failure(string $message): Result
    {
        return Result::dependencyFailure($message, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }
}

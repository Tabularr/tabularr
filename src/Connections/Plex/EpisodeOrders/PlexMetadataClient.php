<?php

declare(strict_types=1);

namespace App\Connections\Plex\EpisodeOrders;

use App\Config\SettingsRegistry;
use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Registry\ConnectionFailure;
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
        return $this->rest($token, $clientId, $metadataId, $orderId, $this->page($token, $clientId, $metadataId, $orderId, 0));
    }

    /**
     * The children of several shows or seasons in one order, by the caller's keys. The first page
     * of each is asked {@see SettingsRegistry::PLEX_METADATA_SERVICE_AT_ONCE} at a time, because a
     * series with forty seasons asked one season after another waits for forty round trips to
     * plex.tv, and a list longer than a page reads its other pages after. One that fails is a
     * failure of its own, and the others are read all the same.
     *
     * @param array<int, string> $metadataIds
     * @return array<int, Result<list<array<array-key, mixed>>>> Same keys as `$metadataIds`.
     */
    public function childrenOfEach(#[\SensitiveParameter] string $token, string $clientId, array $metadataIds, string $orderId): array
    {
        $requests = array_map(static fn(string $metadataId): array => ['url' => self::url($metadataId, $orderId, 0), 'headers' => self::headers($token, $clientId)], $metadataIds);
        $answers = $requests === [] ? [] : $this->httpClient->getEach($requests, self::options(), SettingsRegistry::PLEX_METADATA_SERVICE_AT_ONCE);
        $children = [];
        foreach ($metadataIds as $key => $metadataId) {
            $answer = $answers[$key] ?? null;
            $first = $answer === null ? self::failure('Plex\'s metadata service could not be reached.') : self::pageOf($answer, $requests[$key]['url'], $token);
            $children[$key] = $this->rest($token, $clientId, $metadataId, $orderId, $first);
        }

        return $children;
    }

    /**
     * Every page of a list from its first page, which was asked already.
     *
     * @param Result<array{list<array<array-key, mixed>>, int|null}> $first
     * @return Result<list<array<array-key, mixed>>>
     */
    private function rest(#[\SensitiveParameter] string $token, string $clientId, string $metadataId, string $orderId, Result $first): Result
    {
        $children = [];
        $page = $first;
        while (true) {
            if ($page->isFailure()) {
                return $page;
            }
            [$rows, $total] = $page->getValue();
            $children = [...$children, ...$rows];
            if ($rows === [] && $total !== null && count($children) < $total) {
                return self::failure('Plex\'s metadata service stopped in the middle of a list.');
            }
            if (!PlexApiClient::hasMore($total, count($children), count($rows), SettingsRegistry::PLEX_METADATA_SERVICE_PAGE_SIZE)) {
                return Result::successWithArray($children, '', LogLevel::Debug);
            }
            $page = $this->page($token, $clientId, $metadataId, $orderId, count($children));
        }
    }

    /** @return Result<array{list<array<array-key, mixed>>, int|null}> the rows and how many there are in all, null when the service sent no count */
    private function page(#[\SensitiveParameter] string $token, string $clientId, string $metadataId, string $orderId, int $start): Result
    {
        $url = self::url($metadataId, $orderId, $start);
        try {
            $response = $this->httpClient->get($url, self::headers($token, $clientId), self::options());
        } catch (Throwable $e) {
            return Result::dependencyFailure(
                'Plex\'s metadata service could not be asked: ' . UrlRedactor::redactHttpMessage($e->getMessage(), $url, ['X-Plex-Token: ' . $token]),
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        return self::pageOf($response, $url, $token);
    }

    private static function url(string $metadataId, string $orderId, int $start): string
    {
        return self::HOST . '/library/metadata/' . rawurlencode($metadataId) . '/children?' . http_build_query([
            'episodeOrder'           => $orderId,
            'includeGuids'           => 1,
            'X-Plex-Container-Start' => $start,
            'X-Plex-Container-Size'  => SettingsRegistry::PLEX_METADATA_SERVICE_PAGE_SIZE,
        ]);
    }

    /** @return list<string> */
    private static function headers(#[\SensitiveParameter] string $token, string $clientId): array
    {
        return [
            'Accept: application/json',
            'X-Plex-Token: ' . $token,
            'X-Plex-Product: ' . AppVersion::NAME,
            'X-Plex-Version: ' . AppVersion::VERSION,
            'X-Plex-Client-Identifier: ' . $clientId,
        ];
    }

    /**
     * The request's limits. A failed answer's Result is its one line, so the HTTP client writes none.
     *
     * @return array{connect_timeout: int, timeout: int, log_failure: false}
     */
    private static function options(): array
    {
        return [
            'connect_timeout' => SettingsRegistry::PLEX_API_CONNECT_TIMEOUT_SECONDS,
            'timeout'         => SettingsRegistry::PLEX_API_FETCH_TIMEOUT_SECONDS,
            'log_failure'     => false,
        ];
    }

    /**
     * One page from its answer. A failed answer is the one line {@see ConnectionFailure} words,
     * which names the service, its address, and why, for its caller to log.
     *
     * @param array{status: int, ok?: bool, body: string, error?: string|null, errno?: int, connected?: bool} $response
     * @return Result<array{list<array<array-key, mixed>>, int|null}>
     */
    private static function pageOf(array $response, string $url, #[\SensitiveParameter] string $token): Result
    {
        if ($response['status'] < 200 || $response['status'] >= 300) {
            return ConnectionFailure::resultFor($response, 'Plex\'s metadata service', 'GET', $url, ['X-Plex-Token: ' . $token], LogCategory::forClass(self::class), 'token')
                ?? self::failure(sprintf('Plex\'s metadata service answered HTTP %d.', $response['status']));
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

<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Probes;

use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionTester;
use App\Connections\Registry\ConnectionTestPass;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Http\HttpClient;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * Tests a Sonarr, Radarr or Lidarr connection through GET /api/{v}/system/status.
 *
 * The API version segment differs by type, with Sonarr and Radarr on v3 and Lidarr on v1, so
 * it is read from {@see ServarrTypeMeta} rather than hard-coded. When the status route fails
 * with an HTTP error other than a refused key, GET /api says whether the service still serves
 * that version.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 */
final readonly class ServarrConnectionTester implements ConnectionTester
{
    public function __construct(private ConnectionHttp $http) {}

    public function types(): array
    {
        return ['radarr', 'sonarr', 'lidarr'];
    }

    public function test(string $type, array $connection, array $httpOptions): Result
    {
        $meta = ServarrTypeMeta::forType($type);
        if ($meta === null) {
            return Result::invalidArgumentFailure(
                sprintf('Unsupported connection type "%s".', $type),
                LogLevel::Warning,
            )->withCategory(LogChannel::CONNECTION_TESTER);
        }

        $label = ConnectionTypeCatalog::label($type);
        $baseUrl = ConnectionHttp::baseUrl($connection);
        if ($baseUrl === '') {
            return ConnectionHttp::invalidUrl($label);
        }

        $apiKey = trim(Cast::toString($connection['api_key'] ?? ''));
        $headers = $apiKey !== '' ? ['X-Api-Key: ' . $apiKey] : [];

        $response = $this->http->testGet($baseUrl . '/api/' . $meta->apiVersion . '/system/status', $headers, $httpOptions);
        if ($response->isFailure()) {
            return $response;
        }

        $failure = ConnectionHttp::testFailure(
            $response->getValue(),
            ConnectionHttp::nameOf($connection, $type),
            $baseUrl,
            $apiKey !== '',
            '%s requires authentication but no API key was provided (HTTP %d).',
        );
        if ($failure !== null) {
            return $this->retiredApiVersion($response->getValue(), $baseUrl, $headers, $httpOptions, $meta->apiVersion, $label)
                ?? $failure;
        }

        $body = Json::decodeValue($response->getValue()['body'], $jsonError);
        $version = is_array($body) ? ConnectionHttp::reportedVersion($body['version'] ?? '') : '';
        $message = $version !== ''
            ? sprintf('Connected to %s %s.', $label, $version)
            : sprintf('Connected to %s.', $label);

        return Result::successWithObject(new ConnectionTestPass($message, $version !== '' ? $version : null), '');
    }

    /**
     * The failure for a service whose GET /api no longer names `$apiVersion`, or null.
     *
     * Servarr names the version it serves as `current` and the older ones it still serves under
     * `deprecated`. A status answer with no HTTP error or a refused key, or an /api body without
     * both, gives no verdict, so the status failure stands. A refused key fails every route.
     *
     * @param HttpResponse $status the failed status route's answer
     * @param list<string> $headers
     * @param array{connect_timeout?: int, timeout?: int, log_failure?: bool} $httpOptions
     * @return Result<never>|null
     */
    private function retiredApiVersion(
        array $status,
        string $baseUrl,
        #[\SensitiveParameter]
        array $headers,
        array $httpOptions,
        string $apiVersion,
        string $label,
    ): ?Result {
        if ($status['status'] < 400 || ConnectionHttp::isAuthRefusal($status['status'])) {
            return null;
        }

        $response = $this->http->testGet($baseUrl . '/api', $headers, $httpOptions);
        if ($response->isFailure() || !$response->getValue()['ok']) {
            return null;
        }

        $body = Json::decodeValue($response->getValue()['body'], $jsonError);
        if (!is_array($body) || !is_string($body['current'] ?? null) || !is_array($body['deprecated'] ?? null)) {
            return null;
        }
        $current = $body['current'];
        $served = [$current, ...array_map(Cast::toString(...), $body['deprecated'])];
        if (in_array($apiVersion, $served, true)) {
            return null;
        }

        return Result::invalidArgumentFailure(
            sprintf(
                '%1$s no longer serves API %2$s, the version Tabularr uses. It serves %3$s, so keep %1$s on a release that still serves %2$s until Tabularr supports %3$s.',
                LogText::name($label),
                $apiVersion,
                $current,
            ),
            LogLevel::Warning,
        )->withCategory(LogChannel::CONNECTION_TESTER);
    }
}

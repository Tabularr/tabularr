<?php

declare(strict_types=1);

namespace App\Connections\Plex\Probes;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\Detection\ConnectionDetector;
use App\Connections\Registry\Detection\DetectedService;
use App\Connections\Registry\Detection\DetectionProbe;
use App\Core\Utils\Cast;

/**
 * Finds Plex Media Server on a host through `/identity`, which answers without a token.
 *
 * The answer is a `MediaContainer` that carries the server's `machineIdentifier` and its
 * version, as XML by default and as JSON when asked. The identifier is the server's id on
 * plex.tv, so a sign-in can pick this server among the account's.
 */
final readonly class PlexDetector implements ConnectionDetector
{
    public function types(): array
    {
        return ['plex'];
    }

    public function probes(string $host): array
    {
        $port = ConnectionTypeCatalog::defaultPort('plex') ?? 0;

        return [new DetectionProbe('http://' . $host . ':' . $port . '/identity', $host, $port, false, ['plex'])];
    }

    public function idProbe(Connection $connection): DetectionProbe
    {
        return new DetectionProbe(ConnectionHttp::baseUrl($connection->toArray()) . '/identity', $connection->address, $connection->port, $connection->ssl, ['plex']);
    }

    public function identify(DetectionProbe $probe, array $response): ?DetectedService
    {
        if (!$response['ok']) {
            return null;
        }

        [$machineId, $version] = self::identity($response['body']);
        if (preg_match('/\A[A-Za-z0-9-]{8,64}\z/', $machineId) !== 1) {
            return null;
        }

        return new DetectedService('plex', $probe->host, $probe->port, $probe->ssl, '', ConnectionHttp::reportedVersion($version), $machineId);
    }

    /**
     * The machine identifier and the version `/identity` reports, each '' when absent.
     *
     * @return array{string, string}
     */
    private static function identity(string $body): array
    {
        $json = ConnectionHttp::decode($body);
        $container = is_array($json['MediaContainer'] ?? null) ? $json['MediaContainer'] : null;
        if ($container !== null) {
            return [Cast::toString($container['machineIdentifier'] ?? ''), Cast::toString($container['version'] ?? '')];
        }
        if (preg_match('/<MediaContainer\b([^>]{0,2000})>/', $body, $match) !== 1) {
            return ['', ''];
        }

        return [self::attribute($match[1], 'machineIdentifier'), self::attribute($match[1], 'version')];
    }

    private static function attribute(string $attributes, string $name): string
    {
        return preg_match('/\b' . $name . '="([^"]{0,200})"/', $attributes, $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES | ENT_XML1) : '';
    }
}

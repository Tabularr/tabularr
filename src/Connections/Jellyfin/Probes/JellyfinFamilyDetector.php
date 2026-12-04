<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\Probes;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\Detection\ConnectionFollowUpDetector;
use App\Connections\Registry\Detection\DetectedService;
use App\Connections\Registry\Detection\DetectionProbe;
use App\Core\Utils\Cast;

/**
 * Finds Jellyfin and Emby on a host through `/System/Info/Public`, which answers without a key.
 *
 * Both default to one port, so one probe asks it, and one asks the https port both use. A
 * server found on the default port leads to the port beside it, where the other one runs when
 * a host runs both. Jellyfin names itself in `ProductName`, and Emby leaves the field out or
 * names itself there, so an answer with a server `Id` and no Jellyfin product is Emby.
 */
final readonly class JellyfinFamilyDetector implements ConnectionFollowUpDetector
{
    /** The port both serve https on out of the box. */
    public const int HTTPS_PORT = 8920;

    /** The port the second of the two takes when a host runs both. */
    public const int SECOND_PORT = 8097;

    public function types(): array
    {
        return ['jellyfin', 'emby'];
    }

    public function probes(string $host): array
    {
        $ports = [];
        foreach ($this->types() as $type) {
            $port = ConnectionTypeCatalog::defaultPort($type) ?? 0;
            $ports[$port][] = $type;
        }

        $probes = [];
        foreach ($ports as $port => $types) {
            $probes[] = new DetectionProbe('http://' . $host . ':' . $port . '/System/Info/Public', $host, $port, false, $types);
        }
        $probes[] = new DetectionProbe('https://' . $host . ':' . self::HTTPS_PORT . '/System/Info/Public', $host, self::HTTPS_PORT, true, $this->types());

        return $probes;
    }

    /** The port beside the default one, for the other of the two, once one answered there. */
    public function followUps(DetectedService $found): array
    {
        if ($found->ssl || $found->port !== ConnectionTypeCatalog::defaultPort($found->type)) {
            return [];
        }
        $other = array_values(array_diff($this->types(), [$found->type]));

        return [new DetectionProbe('http://' . $found->address . ':' . self::SECOND_PORT . '/System/Info/Public', $found->address, self::SECOND_PORT, false, $other)];
    }

    public function idProbe(Connection $connection): DetectionProbe
    {
        return new DetectionProbe(ConnectionHttp::baseUrl($connection->toArray()) . '/System/Info/Public', $connection->address, $connection->port, $connection->ssl, [strtolower($connection->type)]);
    }

    public function identify(DetectionProbe $probe, array $response): ?DetectedService
    {
        if (!$response['ok']) {
            return null;
        }

        $body = ConnectionHttp::decode($response['body']);
        $product = strtolower(Cast::toString($body['ProductName'] ?? ''));
        $type = match (true) {
            str_contains($product, 'jellyfin') => 'jellyfin',
            str_contains($product, 'emby'), $product === '' && Cast::toString($body['Id'] ?? '') !== '' => 'emby',
            default => null,
        };
        if ($type === null || !in_array($type, $probe->types, true)) {
            return null;
        }

        return new DetectedService(
            $type,
            $probe->host,
            $probe->port,
            $probe->ssl,
            ConnectionHttp::reportedName($body['ServerName'] ?? ''),
            ConnectionHttp::reportedVersion($body['Version'] ?? ''),
            self::serverId($body['Id'] ?? ''),
        );
    }

    /** The server's own id, or '' for anything but the plain token both products report. */
    private static function serverId(mixed $id): string
    {
        $id = Cast::toString($id);

        return preg_match('/\A[A-Za-z0-9-]{8,64}\z/', $id) === 1 ? $id : '';
    }
}

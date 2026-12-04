<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Probes;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\Detection\ConnectionDetector;
use App\Connections\Registry\Detection\DetectedService;
use App\Connections\Registry\Detection\DetectionProbe;
use App\Core\Utils\Cast;

/**
 * Finds Sonarr, Radarr and Lidarr on a host by asking each default port for its sign-in page.
 *
 * Every API route asks for the key, and the sign-in page does not. Its title names the app, as
 * in `Login - Sonarr`, and so does the realm of a server set up for basic authentication.
 */
final readonly class ServarrDetector implements ConnectionDetector
{
    public function types(): array
    {
        return ['radarr', 'sonarr', 'lidarr'];
    }

    public function probes(string $host): array
    {
        $probes = [];
        foreach ($this->types() as $type) {
            $port = ConnectionTypeCatalog::defaultPort($type) ?? 0;
            $probes[] = new DetectionProbe('http://' . $host . ':' . $port . '/login', $host, $port, false, [$type]);
        }

        return $probes;
    }

    /** The sign-in page names the app and not the server. */
    public function idProbe(Connection $connection): ?DetectionProbe
    {
        return null;
    }

    public function identify(DetectionProbe $probe, array $response): ?DetectedService
    {
        $type = $this->namedType($response);

        return $type === null ? null : new DetectedService($type, $probe->host, $probe->port, $probe->ssl);
    }

    /**
     * The type the page title or the basic authentication realm names, or null.
     *
     * @param array{body: string, headers?: array<string, string>} $response
     */
    private function namedType(array $response): ?string
    {
        $named = '';
        if (preg_match('#<title>([^<]{1,200})</title>#i', $response['body'], $match) === 1) {
            $named = $match[1];
        }
        $realm = Cast::toString($response['headers']['www-authenticate'] ?? '');
        if ($named === '' && preg_match('/realm="([^"]{1,200})"/i', $realm, $match) === 1) {
            $named = $match[1];
        }

        if (preg_match('/\b(' . implode('|', $this->types()) . ')\b/i', $named, $match) !== 1) {
            return null;
        }

        return strtolower($match[1]);
    }
}

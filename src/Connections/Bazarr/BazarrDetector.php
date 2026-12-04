<?php

declare(strict_types=1);

namespace App\Connections\Bazarr;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\Detection\ConnectionDetector;
use App\Connections\Registry\Detection\DetectedService;
use App\Connections\Registry\Detection\DetectionProbe;

/**
 * Finds Bazarr on a host by asking its default port for its page.
 *
 * Every API route asks for the key, and the page does not. Its title is `Bazarr` on 1.5.4 to
 * 1.6, whether or not Bazarr asks a person to sign in (`frontend/index.html`).
 */
final readonly class BazarrDetector implements ConnectionDetector
{
    public function types(): array
    {
        return ['bazarr'];
    }

    public function probes(string $host): array
    {
        $port = ConnectionTypeCatalog::defaultPort('bazarr') ?? 0;

        return [new DetectionProbe('http://' . $host . ':' . $port . '/', $host, $port, false, ['bazarr'])];
    }

    /** The page names the app and not the server. */
    public function idProbe(Connection $connection): ?DetectionProbe
    {
        return null;
    }

    public function identify(DetectionProbe $probe, array $response): ?DetectedService
    {
        if (preg_match('#<title>\s*Bazarr\s*</title>#i', $response['body']) !== 1) {
            return null;
        }

        return new DetectedService('bazarr', $probe->host, $probe->port, $probe->ssl);
    }
}

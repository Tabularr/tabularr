<?php

declare(strict_types=1);

namespace App\Connections\Plex\Probes;

use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionWebIdentity;
use App\Core\Logging\LogChannel;
use App\Core\Utils\Cast;

/** Checks that a Web URL answers as Plex, which names its server in `/identity`'s `machineIdentifier`. */
final readonly class PlexWebIdentity implements ConnectionWebIdentity
{
    public function __construct(private ConnectionHttp $http) {}

    public function types(): array
    {
        return ['plex'];
    }

    public function check(string $type, string $url, #[\SensitiveParameter] string $apiKey): array
    {
        $headers = ['Accept: application/json'];
        if ($apiKey !== '') {
            $headers[] = 'X-Plex-Token: ' . $apiKey;
        }

        $response = $this->http->interactiveGet($url . '/identity', $headers, LogChannel::WEB_URL_IDENTITY_PROBE);
        if ($response === null) {
            return ConnectionHttp::unreachableWebUrl();
        }
        if (ConnectionHttp::isAuthRefusal($response['status'])) {
            return ConnectionHttp::authRefusedWebUrl();
        }

        $body = ConnectionHttp::decode($response['body']);
        $container = is_array($body['MediaContainer'] ?? null) ? $body['MediaContainer'] : [];
        if (Cast::toString($container['machineIdentifier'] ?? '') !== '') {
            return ConnectionHttp::confirmed('Answers as Plex.');
        }

        return ConnectionHttp::unknown('Reached this URL, but it did not identify itself as Plex.');
    }
}

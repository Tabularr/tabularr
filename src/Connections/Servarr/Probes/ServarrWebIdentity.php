<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Probes;

use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\ConnectionWebIdentity;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Logging\LogChannel;
use App\Core\Utils\Cast;

/**
 * Checks that a Web URL answers as the Servarr type the connection names.
 *
 * Servarr names itself in `appName` on `/api/{v}/system/status`, the one field that tells a
 * Sonarr from a Radarr. The two usually sit on one host a port apart, which makes the
 * confusion worth catching.
 */
final readonly class ServarrWebIdentity implements ConnectionWebIdentity
{
    public function __construct(private ConnectionHttp $http) {}

    public function types(): array
    {
        return ['radarr', 'sonarr', 'lidarr'];
    }

    public function check(string $type, string $url, #[\SensitiveParameter] string $apiKey): array
    {
        $meta = ServarrTypeMeta::forType($type);
        if ($meta === null) {
            return ConnectionHttp::unknown('');
        }

        $response = $this->http->interactiveGet(
            $url . '/api/' . $meta->apiVersion . '/system/status',
            $apiKey !== '' ? ['Accept: application/json', 'X-Api-Key: ' . $apiKey] : ['Accept: application/json'],
            LogChannel::WEB_URL_IDENTITY_PROBE,
        );
        if ($response === null) {
            return ConnectionHttp::unreachableWebUrl();
        }
        if (ConnectionHttp::isAuthRefusal($response['status'])) {
            return ConnectionHttp::authRefusedWebUrl();
        }

        $appName = strtolower(Cast::toString(ConnectionHttp::decode($response['body'])['appName'] ?? ''));
        $label = ConnectionTypeCatalog::label($type);
        if ($appName === '') {
            return ConnectionHttp::unknown('Reached this URL, but it did not identify itself as ' . $label . '.');
        }
        if ($appName !== $type) {
            return ConnectionHttp::mismatch(ConnectionTypeCatalog::declaredLabel($appName) ?? 'another service', $label);
        }

        return ConnectionHttp::confirmed('Answers as ' . $label . '.');
    }
}

<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\Probes;

use App\Connections\Jellyfin\Support\JellyfinFamilyAuth;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\ConnectionWebIdentity;
use App\Core\Logging\LogChannel;
use App\Core\Utils\Cast;

/**
 * Checks that a Web URL answers as a Jellyfin family server, and not as the other member.
 *
 * Only `ProductName` separates the two, and only Jellyfin fills it reliably. A blank one
 * therefore confirms the family rather than reporting a mismatch, because accusing a working
 * Emby of being the wrong server for an omitted field is worse than saying nothing.
 */
final readonly class JellyfinFamilyWebIdentity implements ConnectionWebIdentity
{
    public function __construct(private ConnectionHttp $http) {}

    public function types(): array
    {
        return ['jellyfin', 'emby'];
    }

    public function check(string $type, string $url, #[\SensitiveParameter] string $apiKey): array
    {
        $response = $this->http->interactiveGet(
            $url . '/System/Info/Public',
            ['Accept: application/json', ...JellyfinFamilyAuth::headers($apiKey)],
            LogChannel::WEB_URL_IDENTITY_PROBE,
        );
        if ($response === null) {
            return ConnectionHttp::unreachableWebUrl();
        }
        if (ConnectionHttp::isAuthRefusal($response['status'])) {
            return ConnectionHttp::authRefusedWebUrl();
        }

        $body = ConnectionHttp::decode($response['body']);
        $product = strtolower(Cast::toString($body['ProductName'] ?? ''));
        $other = $type === 'jellyfin' ? 'emby' : 'jellyfin';
        $label = ConnectionTypeCatalog::label($type);

        if ($product !== '' && str_contains($product, $other)) {
            return ConnectionHttp::mismatch(ConnectionTypeCatalog::label($other), $label);
        }
        if (Cast::toString($body['Id'] ?? '') !== '' || $product !== '') {
            return ConnectionHttp::confirmed('Answers as a ' . $label . '-compatible server.');
        }

        return ConnectionHttp::unknown('Reached this URL, but it did not identify itself as ' . $label . '.');
    }
}

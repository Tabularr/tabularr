<?php

declare(strict_types=1);

// The test builds the rule over the real connection modules, with this folder as the root.

namespace App\Domain;

use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\MediaServer\MediaServerService;

final class Dispatcher
{
    // Flagged: each operand of a comparison.
    public function compare(string $type): bool
    {
        return $type === 'plex' || 'emby' !== $type || $type == 'jellyfin';
    }

    // Flagged: a match arm and a case.
    public function arms(string $type): int
    {
        switch ($type) {
            case 'sonarr':
                return 1;
        }

        return match ($type) {
            'radarr' => 2,
            default => 0,
        };
    }

    // Flagged: an in_array() haystack item, an array key and a list item.
    /** @return array<string, mixed> */
    public function arrays(string $type): array
    {
        return [
            'managed' => in_array($type, ['lidarr'], true),
            'tdarr' => 'Tdarr',
            'list' => ['plex'],
        ];
    }

    // Flagged: the type a media server service is built from, and the forType() call.
    public function vocabulary(string $type): bool
    {
        return MediaServerService::from('emby')->value === $type && ServarrTypeMeta::forType($type) !== null;
    }

    // Not flagged: role-level sources, labels, a type inside a longer string, the service's
    // own methods and its class name, and another ServarrTypeMeta method.
    /** @return list<mixed> */
    public function notTypes(): array
    {
        return [
            'servarr',
            'mediainfo',
            'Plex',
            'plex://movie/abc',
            "WHERE service = 'plex'",
            MediaServerService::cases(),
            MediaServerService::tryFrom('x'),
            MediaServerService::class,
            ServarrTypeMeta::supportedTypes(),
        ];
    }
}

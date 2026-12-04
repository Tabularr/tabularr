<?php

declare(strict_types=1);

namespace App\Connections\Servarr;

use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\MediaManager\MediaManagerDeepLink;

/**
 * Sonarr and Radarr titles use slugs. Lidarr albums use their MusicBrainz release group id.
 * A Lidarr album's slug is routinely null, and the artist route opens the wrong surface.
 * The album's musicbrainz_release_group_id supplies the stable foreignAlbumId for /album/<id>.
 */
final class ServarrDeepLink implements MediaManagerDeepLink
{
    public function types(): array
    {
        return array_map(
            static fn(ConnectionTypeDescriptor $descriptor): string => $descriptor->type,
            ServarrModule::descriptors(),
        );
    }

    public function tagSettingsPath(): string
    {
        return '/settings/tags';
    }

    public function titlePath(string $type, string $titleSlug, ?string $foreignAlbumId): string
    {
        $meta = ServarrTypeMeta::forType($type);
        if ($meta === null) {
            return '';
        }

        $titleId = $type === 'lidarr' ? trim($foreignAlbumId ?? '') : $titleSlug;
        if ($titleId === '') {
            return '';
        }

        return '/' . $meta->titleRoute . '/' . rawurlencode($titleId);
    }
}

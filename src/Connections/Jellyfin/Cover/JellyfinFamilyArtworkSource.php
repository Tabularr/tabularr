<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\Cover;

use App\Config\SettingsRegistry;
use App\Connections\Jellyfin\Services\JellyfinFamilySyncService;
use App\ImageCache\ArtworkFetchDiagnostics;
use App\ImageCache\CoverImage;
use App\ImageCache\ImageValidator;
use App\Library\Models\ArtworkKind;
use App\MediaServer\MediaServerArtworkSource;

/**
 * Serves Jellyfin and Emby art through {@see JellyfinFamilyArtworkClient}: `Primary` for the
 * poster, `Backdrop` for the fanart and `Banner` for the banner.
 *
 * Both servers name their image types the same way, so one map serves both, and an image
 * type added for one cannot be missed for the other.
 */
final readonly class JellyfinFamilyArtworkSource implements MediaServerArtworkSource
{
    public function __construct(private JellyfinFamilyArtworkClient $client) {}

    public function types(): array
    {
        return JellyfinFamilySyncService::familyTypes();
    }

    public function fetchArt(string $baseUrl, #[\SensitiveParameter] string $token, string $remoteId, ArtworkKind $kind, ?ArtworkFetchDiagnostics $diagnostics = null, bool $original = false, ?ImageValidator $held = null): ?CoverImage
    {
        if ($kind === ArtworkKind::SquareArt) {
            return null;
        }
        return $this->client->fetchArt($baseUrl, $token, $remoteId, match ($kind) {
            ArtworkKind::Poster => 'Primary',
            ArtworkKind::Fanart => 'Backdrop',
            ArtworkKind::Banner => 'Banner',
            ArtworkKind::ClearLogo => 'Logo',
        }, $diagnostics, $original ? null : match ($kind) {
            ArtworkKind::Poster => SettingsRegistry::ARTWORK_POSTER_WIDTH_PX,
            ArtworkKind::Fanart => SettingsRegistry::ARTWORK_FANART_WIDTH_PX,
            default => null,
        }, $held);
    }
}

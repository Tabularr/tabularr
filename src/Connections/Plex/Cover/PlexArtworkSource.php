<?php

declare(strict_types=1);

namespace App\Connections\Plex\Cover;

use App\ImageCache\ArtworkFetchDiagnostics;
use App\ImageCache\CoverImage;
use App\ImageCache\ImageValidator;
use App\Library\Models\ArtworkKind;
use App\MediaServer\MediaServerArtworkSource;

/**
 * Serves Plex art through {@see PlexArtworkClient}: `thumb` for the poster, `art` for the
 * fanart and `banner` for the banner.
 *
 * A Plex `remote_id` is the item's integer rating key, so an id that is not one serves nothing.
 */
final readonly class PlexArtworkSource implements MediaServerArtworkSource
{
    public function __construct(private PlexArtworkClient $client) {}

    public function types(): array
    {
        return ['plex'];
    }

    public function fetchArt(string $baseUrl, #[\SensitiveParameter] string $token, string $remoteId, ArtworkKind $kind, ?ArtworkFetchDiagnostics $diagnostics = null, bool $original = false, ?ImageValidator $held = null): ?CoverImage
    {
        $remoteId = trim($remoteId);
        if (!ctype_digit($remoteId)) {
            return null;
        }

        return $this->client->fetchArt($baseUrl, $token, (int) $remoteId, match ($kind) {
            ArtworkKind::Poster => 'thumb',
            ArtworkKind::Fanart => 'art',
            ArtworkKind::Banner => 'banner',
            ArtworkKind::ClearLogo => 'clearLogo',
            ArtworkKind::SquareArt => 'squareArt',
        }, $diagnostics, $original, $held);
    }
}

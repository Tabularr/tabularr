<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Cover;

use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Servarr\ServarrModule;
use App\ImageCache\ArtworkFetchDiagnostics;
use App\ImageCache\CoverImage;
use App\ImageCache\ImageValidator;
use App\Library\Models\ArtworkKind;
use App\MediaManager\MediaManagerArtworkSource;

/**
 * Serves Sonarr, Radarr and Lidarr art through {@see ServarrCoverClient}.
 *
 * Each kind is the MediaCover file of the same name, such as `poster.jpg`. Lidarr keeps wide
 * fanart on the artist rather than the album, so fanart for a title with an artist is read
 * from the artist's MediaCover space.
 */
final readonly class ServarrArtworkSource implements MediaManagerArtworkSource
{
    public function __construct(private ServarrCoverClient $coverClient) {}

    public function types(): array
    {
        return array_map(static fn(ConnectionTypeDescriptor $descriptor): string => $descriptor->type, ServarrModule::descriptors());
    }

    public function fetchArt(
        string $type,
        string $baseUrl,
        #[\SensitiveParameter]
        string $apiKey,
        int $titleRemoteId,
        ?int $artistRemoteId,
        ArtworkKind $kind,
        bool $original = false,
        ?ArtworkFetchDiagnostics $diagnostics = null,
        ?\Closure $outOfTime = null,
        ?ImageValidator $held = null,
    ): ?CoverImage {
        if ($kind === ArtworkKind::SquareArt) {
            return null;
        }
        // The scope travels with the id, because the two live in different MediaCover spaces.
        [$coverId, $scope] = $kind === ArtworkKind::Fanart && $artistRemoteId !== null && $artistRemoteId > 0
            ? [$artistRemoteId, ServarrCoverScope::Artist]
            : [$titleRemoteId, ServarrCoverScope::Title];

        return $this->coverClient->fetchCover($baseUrl, $type, (string) $coverId, ($kind === ArtworkKind::ClearLogo ? 'clearlogo.png' : $kind->value . '.jpg'), $apiKey, [], $scope, $original, $diagnostics, $outOfTime, $held);
    }

    public function fetchCoverFile(
        string $type,
        string $baseUrl,
        #[\SensitiveParameter]
        string $apiKey,
        string $coverId,
        string $fileName,
        array $query,
    ): ?CoverImage {
        return $this->coverClient->fetchCover($baseUrl, $type, $coverId, $fileName, $apiKey, $query);
    }
}

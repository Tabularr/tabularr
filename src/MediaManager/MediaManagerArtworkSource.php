<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPort;
use App\ImageCache\ArtworkFetchDiagnostics;
use App\ImageCache\CoverImage;
use App\ImageCache\ImageValidator;
use App\Library\Models\ArtworkKind;

/**
 * Fetches a title's art from a media manager, for the artwork proxy and the cover route.
 *
 * {@see MediaManagerArtworkSources} maps each type in {@see types()} to its implementation.
 * One implementation may serve several types, so each call names the connection's type.
 */
interface MediaManagerArtworkSource extends ConnectionPort
{
    /**
     * One kind of art for a title, or null when the media manager serves none.
     *
     * The implementation maps the kind to its own image name, and decides whether the art
     * lives on the title or on its artist.
     *
     * @param string $type A type of {@see types()}, the connection's.
     * @param int|null $artistRemoteId The title's artist on the media manager, or null for a title without one.
     * @param (\Closure(): bool)|null $outOfTime Whether the caller's time is spent, after which no further request is made.
     * @param ImageValidator|null $held What the caller holds. A media manager that says it is still
     *                                  the image answers {@see CoverImage::unchanged()} and sends no bytes.
     */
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
    ): ?CoverImage;

    /**
     * A cover file of a title by the name the cover route took, or null when none resolves.
     *
     * The app's own links name `{kind}.jpg`, such as `poster.jpg`, and a hand-written link
     * may name any file the media manager stores.
     *
     * @param string $type See {@see fetchArt()}.
     * @param array<string, mixed> $query The route's remaining query, forwarded upstream.
     */
    public function fetchCoverFile(
        string $type,
        string $baseUrl,
        #[\SensitiveParameter]
        string $apiKey,
        string $coverId,
        string $fileName,
        array $query,
    ): ?CoverImage;
}

<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\ImageCache\ArtworkAsk;
use App\ImageCache\ArtworkCacheStore;
use App\ImageCache\ArtworkFetchDiagnostics;
use App\ImageCache\CoverImage;
use App\ImageCache\ImageValidator;
use App\ImageCache\PosterFetchLane;
use App\MediaServer\MediaServerCastPhotoSources;
use App\MetadataProvider\MetadataProviderArtworkRegistry;
use App\MetadataProvider\MetadataProviderImageKeys;
use App\Web\Http\ArtworkBrowserCache;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Repositories\PersonPhotoRepository;

/**
 * Serves cached person photos from this origin without exposing upstream URLs or tokens.
 *
 * Each media server type with a cast photo source is asked in catalog order, with its
 * usable connections that hold a title the person is credited on. `source=provider` asks the
 * metadata providers instead, which a page does only for a person no other source has a photo
 * of, so it can credit the provider beside the photo. That photo is cached under a key of its own,
 * which the provider image expiry finds. A photo is fetched only through a connection in use, so a
 * type none of whose connections is in use is not asked, even for a photo on a public address, and
 * a person whose only source is off shows the photo Tabularr already holds, or none. A photo a
 * source has to be asked for waits for {@see PosterFetchLane}, and is answered 503 while another
 * picture is fetched.
 */
final readonly class PersonPhotoController
{
    public function __construct(
        private PersonPhotoRepository $photos,
        private ConnectionRegistry $connections,
        private MediaServerCastPhotoSources $sources,
        private MetadataProviderArtworkRegistry $providerArtwork,
        private ArtworkCacheStore $artworkCacheStore,
        private PosterFetchLane $lane,
        private LoggerInterface $logger,
    ) {}

    /** Serves a photo, or remembers for a while that the person has none. */
    public function proxy(Request $request): Response
    {
        $personId = $request->getRouteId();
        if ($personId === null) {
            return $this->notFoundResponse();
        }

        $fromProvider = strtolower(trim($request->getStringQuery('source', ''))) === 'provider';
        $cacheKey = ($fromProvider ? MetadataProviderImageKeys::PERSON_PREFIX : 'person:') . $personId;
        $photo = $fromProvider ? $this->photos->fetchProviderPhoto($personId) : null;
        $url = $fromProvider ? null : $this->photos->fetchPhotoUrl($personId);
        // The photo's address is its origin, so a credit with another photo shows at once.
        $origin = PersonPhotoRepository::photoVersion($photo === null ? (string) $url : $photo['config_key'] . ' ' . $photo['photo_path']);
        $cached = $this->artworkCacheStore->read($cacheKey, static fn(): string => $origin);
        if ($cached !== null) {
            return $cached->isMiss() ? $this->notFoundResponse() : $this->imageResponse($cached->image, $request);
        }

        $held = $this->artworkCacheStore->heldEntry($cacheKey);
        if ($held !== null && $held['origin'] === $origin) {
            // The held photo is shown, and its source is asked once the page has it.
            $ask = new ArtworkAsk($this->lane, true);
            $ask->askLater(function () use ($cacheKey, $origin, $personId, $url, $held): void {
                // A source that gives none may be off, so the held photo is asked about again in an hour.
                if ($url !== null && ($image = $this->fetchPhoto($personId, $url, $held['image']->validator)) !== null) {
                    $this->artworkCacheStore->storeImage($cacheKey, $image->unchanged ? $held['image'] : $image, $origin);

                    return;
                }
                $this->artworkCacheStore->storeImage($cacheKey, $held['image'], $origin, SettingsRegistry::MEDIA_ARTWORK_UNANSWERED_RETRY_SECONDS);
            });
            $later = $ask->later();
            $response = $this->imageResponse($held['image'], $request);

            return $later === null ? $response : $response->afterSend($later);
        }

        // A photo a source has to be asked for is fetched by one request at a time, as a card's
        // poster is, so a slow source never holds both workers.
        $ask = new ArtworkAsk($this->lane, false);
        if (!$ask->enter()) {
            return new Response('Another picture is being fetched.', 503, [
                'Content-Type'  => 'text/plain; charset=UTF-8',
                'Retry-After'   => '1',
                'Cache-Control' => 'no-store',
            ]);
        }
        try {
            return $this->imageResponse($this->resolveAndStore($cacheKey, $origin, $personId, $photo, $url), $request);
        } finally {
            $ask->leave();
        }
    }

    /**
     * Asks the photo's source and stores the answer, a photo or a miss. A source that did not answer
     * may hold the photo, so the miss then ends after an hour, as it does for a title's poster. When
     * every source answered that it has none, the miss is kept for its whole lifetime.
     *
     * @param array{config_key: string, photo_path: string}|null $photo
     */
    private function resolveAndStore(string $cacheKey, string $origin, int $personId, ?array $photo, ?string $url): ?CoverImage
    {
        $diagnostics = new ArtworkFetchDiagnostics(quiet: true);
        $image = match (true) {
            $photo !== null => $this->fetchProviderPhoto($photo, $diagnostics),
            $url !== null   => $this->fetchPhoto($personId, $url, null, $diagnostics),
            default         => null,
        };
        if ($image === null) {
            $this->artworkCacheStore->storeMiss($cacheKey, $origin, $diagnostics->errors === [] ? null : SettingsRegistry::MEDIA_ARTWORK_UNANSWERED_RETRY_SECONDS);
            $this->logger->debug('No photo for person_id=' . $personId, LogCategory::forClass(self::class));

            return null;
        }
        $this->artworkCacheStore->storeImage($cacheKey, $image, $origin);

        return $image;
    }

    /**
     * The newest photo a metadata provider credits the person with, from an enabled connection.
     *
     * @param array{config_key: string, photo_path: string} $photo
     */
    private function fetchProviderPhoto(array $photo, ArtworkFetchDiagnostics $diagnostics): ?CoverImage
    {
        $connection = $this->connections->getConnection($photo['config_key']);
        $artwork = $connection === null ? null : $this->providerArtwork->forType($connection->type);
        if ($connection === null || $artwork === null || !$connection->isUsable()) {
            return null;
        }

        return $artwork->fetchPersonPhoto($connection, $photo['photo_path'], $diagnostics);
    }

    /** The first photo a source serves, asking each type in catalog order that has a connection in use. */
    private function fetchPhoto(int $personId, string $url, ?ImageValidator $held, ?ArtworkFetchDiagnostics $diagnostics = null): ?CoverImage
    {
        $types = $this->sources->types();
        if ($types === []) {
            return null;
        }
        $keysByType = $this->photos->fetchLinkedConnectionKeys($personId, $types);
        foreach ($types as $type) {
            $source = $this->sources->forType($type);
            if ($source === null) {
                continue;
            }
            $connections = [];
            foreach ($keysByType[$type] ?? [] as $key) {
                $connection = $this->connections->getConnection($key);
                if ($connection !== null && $connection->type === $type && $connection->isUsable()) {
                    $connections[] = $connection;
                }
            }
            if ($connections === []) {
                continue;
            }
            $image = $source->fetchPhoto($url, $connections, $held, $diagnostics);
            if ($image !== null) {
                return $image;
            }
        }
        return null;
    }

    /**
     * An address with a version, which the cast panel gives from the photo's own address, names
     * one photo, so the browser keeps it for a day. Any other is asked for at every look, and
     * answered 304 while the browser's copy is the photo, so a photo that changed shows at once.
     */
    private function imageResponse(?CoverImage $image, Request $request): Response
    {
        if ($image === null) {
            return $this->notFoundResponse();
        }

        return ArtworkBrowserCache::response($image, $request);
    }

    private function notFoundResponse(): Response
    {
        return new Response('Photo not found.', 404, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'public, max-age=' . SettingsRegistry::MEDIA_ARTWORK_MISS_BROWSER_SECONDS,
        ]);
    }
}

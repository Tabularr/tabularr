<?php

declare(strict_types=1);

namespace App\Library\Artwork;

use App\Config\Model\MetadataSource;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Utils\ResultHandler;
use App\ImageCache\ArtworkFetchDiagnostics;
use App\ImageCache\CoverImage;
use App\ImageCache\ImageValidator;
use App\Library\Models\ArtworkFlags;
use App\Library\Models\ArtworkKind;
use App\MediaManager\MediaManagerArtworkSources;
use App\MediaServer\MediaServerArtworkSources;
use App\MediaServer\MediaServerService;
use App\MetadataProvider\MetadataProviderArtwork;
use App\MetadataProvider\MetadataProviderArtworkRegistry;

/**
 * Resolves title, season and episode artwork through the configured source precedence and
 * connection ports.
 *
 * The metadata providers come after every media manager and media server, whatever the
 * precedence says, and only the `*FromProviders()` methods ask them, in the order
 * {@see ProviderArtworkSources} gives. See docs/METADATA_PROVIDERS.md "Provider artwork and
 * credits".
 */
final class TitleArtworkResolver
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ConnectionRegistry $connectionRegistry,
        private readonly ConnectionRepository $connectionRepository,
        private readonly MediaManagerArtworkSources $mediaManagerArtwork,
        private readonly MediaServerArtworkSources $mediaServerArtwork,
        private readonly MetadataProviderArtworkRegistry $providerArtwork,
        private readonly ArtworkSourceRepository $artworkSourceRepository,
        private readonly ProviderArtworkSources $providerSources,
        private readonly TitleSourceOrder $titleOrder,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * The first available image in the configured source order. A walk given `$outOfTime`
     * asks no further source once it answers true.
     *
     * @param (\Closure(): bool)|null $outOfTime
     * @param ImageValidator|null $held What the caller holds, which the source it came from may
     *                                  confirm instead of sending it again.
     */
    public function resolve(int $mediaTitleId, ArtworkKind $kind, bool $original = false, ?string $onlySource = null, ?ArtworkFetchDiagnostics $diagnostics = null, ?\Closure $outOfTime = null, ?ImageValidator $held = null): ?ResolvedArtwork
    {
        foreach (($onlySource === null ? $this->sourceOrder($mediaTitleId) : [$onlySource]) as $source) {
            if ($outOfTime !== null && $outOfTime()) {
                return null;
            }
            $image = $source === MetadataSource::SERVARR
                ? $this->fetchFromMediaManager($mediaTitleId, $kind, $original, $diagnostics, $outOfTime, $held)
                : $this->fetchFromMediaServer($mediaTitleId, $kind, $source, $diagnostics, $original, $held);
            if ($image !== null) {
                return $image;
            }
        }
        return null;
    }

    /**
     * What a title's image would come from now: its sources in the walk's order, each named by its
     * connection and its remote id, with the date a media server last changed the item where it
     * gives one. A cached image of another origin is asked about again, so a new match, another
     * source order, or a poster changed in Plex or Emby shows at once.
     */
    public function origin(int $mediaTitleId): string
    {
        $parts = [];
        $dates = [];
        foreach ($this->sourceOrder($mediaTitleId) as $source) {
            if ($source === MetadataSource::SERVARR) {
                $row = $this->artworkSourceRepository->resolveServarrSource($mediaTitleId);
                $parts[] = $row === null ? '' : $row['connection_id'] . ':' . $row['servarr_title_id'] . ':' . $row['servarr_artist_id'];
                continue;
            }
            $service = MediaServerService::tryFrom($source);
            $row = $service === null ? null : $this->artworkSourceRepository->resolveMediaServerSource($mediaTitleId, $service);
            $parts[] = $row === null ? '' : $row['connection_id'] . ':' . $row['remote_id'] . ':' . $row['artist_remote_id'];
            $dates[] = $row === null ? '' : (string) $row['remote_updated_at'];
        }
        $identity = self::digest($parts);

        return $identity === '' ? '' : $identity . '.' . self::digest($dates);
    }

    /** What a title's image of one kind from its metadata providers would come from now. */
    public function providerOrigin(int $mediaTitleId, ArtworkKind $kind): string
    {
        return self::rowsDigest($this->providerRows($mediaTitleId, $kind));
    }

    /** What a season's poster from the title's metadata providers would come from now. */
    public function providerSeasonOrigin(int $mediaTitleId, int $seasonNumber): string
    {
        return self::rowsDigest($this->providerSources->season($mediaTitleId, $seasonNumber));
    }

    /** What an episode's still from the title's metadata providers would come from now. */
    public function providerEpisodeOrigin(int $mediaTitleId, int $seasonNumber, int $episodeNumber): string
    {
        return self::rowsDigest($this->providerSources->episode($mediaTitleId, $seasonNumber, $episodeNumber));
    }

    /** @param list<array{connection_id: int, path: string}> $rows */
    private static function rowsDigest(array $rows): string
    {
        return self::digest(array_map(static fn(array $row): string => $row['connection_id'] . ':' . $row['path'], $rows));
    }

    /**
     * One short name for the parts, '' when every part is empty, as for a title no source holds.
     *
     * @param list<string> $parts
     */
    private static function digest(array $parts): string
    {
        return implode('', $parts) === '' ? '' : substr(sha1(implode("\n", $parts)), 0, 16);
    }

    /** @return list<array{connection_id: int, path: string}> */
    private function providerRows(int $mediaTitleId, ArtworkKind $kind): array
    {
        $rows = [];
        foreach ($this->providerSources->title($mediaTitleId) as $row) {
            $path = match ($kind) {
                ArtworkKind::Poster => $row['poster_path'],
                ArtworkKind::Fanart => $row['backdrop_path'],
                ArtworkKind::Banner => $row['banner_path'],
                default             => '',
            };
            $rows[] = ['connection_id' => $row['connection_id'], 'path' => $path];
        }

        return $rows;
    }

    /**
     * The first image of one kind the title's metadata providers hold. The artwork proxy asks
     * for it only where every other source proves it holds none.
     */
    public function resolveFromProviders(int $mediaTitleId, ArtworkKind $kind): ?ResolvedArtwork
    {
        $rows = $this->providerRows($mediaTitleId, $kind);

        return $this->fetchFromProviders($rows, static fn(MetadataProviderArtwork $artwork, Connection $connection, string $path) => $artwork->fetchTitleArt($connection, $path, $kind));
    }

    /** The first poster of a title's season its metadata providers hold. */
    public function resolveSeasonFromProviders(int $mediaTitleId, int $seasonNumber): ?ResolvedArtwork
    {
        return $this->fetchFromProviders(
            $this->providerSources->season($mediaTitleId, $seasonNumber),
            static fn(MetadataProviderArtwork $artwork, Connection $connection, string $path) => $artwork->fetchTitleArt($connection, $path, ArtworkKind::Poster),
        );
    }

    /** The first still of a title's episode its metadata providers hold. */
    public function resolveEpisodeFromProviders(int $mediaTitleId, int $seasonNumber, int $episodeNumber): ?ResolvedArtwork
    {
        return $this->fetchFromProviders(
            $this->providerSources->episode($mediaTitleId, $seasonNumber, $episodeNumber),
            static fn(MetadataProviderArtwork $artwork, Connection $connection, string $path) => $artwork->fetchEpisodeStill($connection, $path),
        );
    }

    /**
     * The first image a provider row's path fetches, in the rows' order.
     *
     * @param list<array{connection_id: int, path: string}> $rows
     * @param \Closure(MetadataProviderArtwork, Connection, string): ?CoverImage $fetch
     */
    private function fetchFromProviders(array $rows, \Closure $fetch): ?ResolvedArtwork
    {
        foreach ($rows as $row) {
            $connection = $row['path'] === '' ? null : $this->resolveConnection($row['connection_id']);
            $artwork = $connection === null ? null : $this->providerArtwork->forType($connection->type);
            if ($connection === null || $artwork === null) {
                continue;
            }
            $image = $fetch($artwork, $connection, $row['path']);
            if ($image !== null) {
                return new ResolvedArtwork($image, $this->sourceName($connection));
            }
        }

        return null;
    }

    // Source fetchers

    /**
     * The winning media manager row's art, through its connection type's artwork port.
     *
     * The availability check is advisory here. A media manager's image list cannot prove a
     * poster absent, which {@see ArtworkFlags::servarrHas()} accounts for. Fanart for a title
     * with an artist is the artist's, so it reads the artist's bit.
     *
     * @param (\Closure(): bool)|null $outOfTime
     */
    private function fetchFromMediaManager(int $mediaTitleId, ArtworkKind $kind, bool $original, ?ArtworkFetchDiagnostics $diagnostics, ?\Closure $outOfTime, ?ImageValidator $held): ?ResolvedArtwork
    {
        $source = $this->artworkSourceRepository->resolveServarrSource($mediaTitleId);
        if ($source === null) {
            return null;
        }
        $requiredBit = $kind === ArtworkKind::Fanart && $source['servarr_artist_id'] !== null
            ? ArtworkFlags::ARTIST_FANART
            : $kind->bit();
        if ($requiredBit !== null && ArtworkFlags::servarrHas($source['artwork_flags'], $requiredBit) === false) {
            return null;
        }
        $connection = $this->resolveConnection($source['connection_id']);
        if ($connection === null) {
            return null;
        }
        $type = strtolower($connection->type);
        $artwork = $this->mediaManagerArtwork->forType($type);
        if ($artwork === null) {
            return null;
        }
        $baseUrl = rtrim($this->connectionRegistry->buildConnectionBaseUrl($connection), '/');
        if ($baseUrl === '') {
            return null;
        }

        $attempt = $diagnostics === null ? null : new ArtworkFetchDiagnostics();
        $image = $artwork->fetchArt(
            $type,
            $baseUrl,
            $connection->apiKey,
            $source['servarr_title_id'],
            $source['servarr_artist_id'],
            $kind,
            $original,
            $attempt,
            $outOfTime,
            $held,
        );
        if ($image === null) {
            $this->collectErrors($connection, $attempt, $diagnostics);
            return null;
        }
        return new ResolvedArtwork($image, $this->sourceName($connection));
    }

    /**
     * The winning satellite row's art from one media server, through its type's artwork port.
     *
     * The availability check is a real gate here, unlike for a media manager. A media
     * server's flags are its own image inventory, so a `false` from {@see ArtworkFlags::has()}
     * means the request would certainly miss. A precedence value that is no media server, or
     * a server whose module lists no artwork source, serves nothing. An album's fanart is its
     * artist's, as for a media manager, because Plex answers 404 for an album's own art.
     */
    private function fetchFromMediaServer(int $mediaTitleId, ArtworkKind $kind, string $source, ?ArtworkFetchDiagnostics $diagnostics, bool $original, ?ImageValidator $held): ?ResolvedArtwork
    {
        $service = MediaServerService::tryFrom($source);
        $artwork = $service !== null ? $this->mediaServerArtwork->forType($service->value) : null;
        if ($service === null || $artwork === null) {
            return null;
        }
        $row = $this->artworkSourceRepository->resolveMediaServerSource($mediaTitleId, $service);
        if ($row === null) {
            return null;
        }
        if ($kind->bit() !== null && ArtworkFlags::has($row['artwork_flags'], $kind->bit()) === false) {
            return null;
        }
        $connection = $this->resolveConnection($row['connection_id']);
        if ($connection === null) {
            return null;
        }
        $baseUrl = rtrim($this->connectionRegistry->buildConnectionBaseUrl($connection), '/');
        if ($baseUrl === '') {
            return null;
        }

        $remoteId = $kind === ArtworkKind::Fanart && $row['artist_remote_id'] !== null ? $row['artist_remote_id'] : $row['remote_id'];

        return $this->fetchServerImage($connection, $baseUrl, $remoteId, $kind, $diagnostics, $original, $held);
    }

    /** Fetches a title or season image and labels any reported source errors. */
    private function fetchServerImage(Connection $connection, string $baseUrl, string $remoteId, ArtworkKind $kind, ?ArtworkFetchDiagnostics $diagnostics, bool $original, ?ImageValidator $held): ?ResolvedArtwork
    {
        $artwork = $this->mediaServerArtwork->forType($connection->type);
        if ($artwork === null) {
            return null;
        }
        $attempt = $diagnostics === null ? null : new ArtworkFetchDiagnostics();
        $image = $artwork->fetchArt($baseUrl, $connection->apiKey, $remoteId, $kind, $attempt, $original, $held);
        if ($image === null) {
            $this->collectErrors($connection, $attempt, $diagnostics);
            return null;
        }
        return new ResolvedArtwork($image, $this->sourceName($connection));
    }

    /**
     * Resolves a connections-table id into the live config {@see Connection}.
     */
    private function resolveConnection(int $connectionDbId): ?Connection
    {
        $result = $this->connectionRepository->resolveById($connectionDbId)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure() || $result->getValue() === null) {
            return null;
        }
        $configKey = $result->getValue()['config_key'] ?? '';
        if ($configKey === '') {
            return null;
        }
        $connection = $this->connectionRegistry->getConnection($configKey);
        if ($connection === null || !$connection->enabled) {
            return null;
        }
        return $connection;
    }

    /**
     * The ordered source list, delegated to the one authority for it, with the first source a person
     * chose for the title.
     *
     * A copy of the merge service's resolve rule drifts. The proxy and the merge walk the
     * same order, or a title's canonical title comes from one server while its poster comes
     * from another. A media server the setting does not rank is appended in catalog order,
     * as {@see MediaServerService::orderFromPrecedence()} does for the merge's winning row.
     *
     * @return list<string>
     */
    private function sourceOrder(int $mediaTitleId): array
    {
        $sources = $this->titleOrder->of($mediaTitleId);
        foreach (MediaServerService::cases() as $service) {
            if (!in_array($service->value, $sources, true)) {
                $sources[] = $service->value;
            }
        }

        return $sources;
    }

    /**
     * The season poster from the first media server holding this volume, in its title's order.
     * An export, which takes every poster whole, asks for the `$original`.
     */
    public function resolveSeason(int $mediaVolumeId, ?string $onlySource = null, ?ArtworkFetchDiagnostics $diagnostics = null, int $mediaTitleId = 0, bool $original = false, ?ImageValidator $held = null): ?ResolvedArtwork
    {
        return $this->resolveFromServers(
            $mediaTitleId,
            $onlySource,
            $diagnostics,
            fn(MediaServerService $service): ?array => $this->artworkSourceRepository->resolveSeasonSource($mediaVolumeId, $service),
            $original,
            $held,
        );
    }

    /** A title's season poster from the media servers, found by the season's number. */
    public function resolveTitleSeason(int $mediaTitleId, int $seasonNumber, ?ArtworkFetchDiagnostics $diagnostics = null, ?ImageValidator $held = null): ?ResolvedArtwork
    {
        $volumeId = $this->artworkSourceRepository->resolveVolumeId($mediaTitleId, $seasonNumber);

        return $volumeId === null ? null : $this->resolveSeason($volumeId, diagnostics: $diagnostics, mediaTitleId: $mediaTitleId, held: $held);
    }

    /** A title's episode image from the media servers, found by its season and episode numbers. */
    public function resolveTitleEpisode(int $mediaTitleId, int $seasonNumber, int $episodeNumber, ?ArtworkFetchDiagnostics $diagnostics = null, ?ImageValidator $held = null): ?ResolvedArtwork
    {
        $entryId = $this->artworkSourceRepository->resolveEntryId($mediaTitleId, $seasonNumber, $episodeNumber);

        return $entryId === null ? null : $this->resolveEpisode($entryId, $mediaTitleId, $diagnostics, $held);
    }

    /**
     * The episode's image from the first media server holding this entry, which Plex calls its
     * thumb and Jellyfin and Emby its primary image.
     */
    public function resolveEpisode(int $mediaEntryId, int $mediaTitleId = 0, ?ArtworkFetchDiagnostics $diagnostics = null, ?ImageValidator $held = null): ?ResolvedArtwork
    {
        return $this->resolveFromServers(
            $mediaTitleId,
            null,
            $diagnostics,
            fn(MediaServerService $service): ?array => $this->artworkSourceRepository->resolveEntrySource($mediaEntryId, $service),
            false,
            $held,
        );
    }

    /**
     * The first image a media server serves for the row each one's lookup names, in the title's
     * order.
     *
     * @param \Closure(MediaServerService): (array{remote_id: string, connection_id: int}|null) $lookup
     */
    private function resolveFromServers(int $mediaTitleId, ?string $onlySource, ?ArtworkFetchDiagnostics $diagnostics, \Closure $lookup, bool $original, ?ImageValidator $held): ?ResolvedArtwork
    {
        $sources = $onlySource === null ? $this->sourceOrder($mediaTitleId) : [$onlySource];
        foreach ($sources as $source) {
            $service = MediaServerService::tryFrom($source);
            if ($service === null) {
                continue;
            }
            $row = $lookup($service);
            $connection = $row === null ? null : $this->resolveConnection($row['connection_id']);
            if ($row === null || $connection === null) {
                continue;
            }
            $baseUrl = rtrim($this->connectionRegistry->buildConnectionBaseUrl($connection), '/');
            if ($baseUrl === '') {
                continue;
            }
            $image = $this->fetchServerImage($connection, $baseUrl, $row['remote_id'], ArtworkKind::Poster, $diagnostics, $original, $held);
            if ($image !== null) {
                return $image;
            }
        }
        return null;
    }

    /**
     * Logs each distinct error and includes the connection name in the export diagnostics.
     *
     * Only a source that served nothing reports. A Servarr fetch that retries after an auth
     * rejection, or falls back past a failing size variant, still delivered the image.
     */
    private function collectErrors(Connection $connection, ?ArtworkFetchDiagnostics $attempt, ?ArtworkFetchDiagnostics $diagnostics): void
    {
        foreach (array_unique($attempt->errors ?? []) as $error) {
            $message = $this->sourceName($connection) . ': ' . $error;
            $this->logger->log($diagnostics?->quiet === true ? LogLevel::Debug : LogLevel::Warning, $message, LogCategory::forClass(self::class));
            if ($diagnostics !== null) {
                $diagnostics->errors[] = $message;
            }
        }
    }

    private function sourceName(Connection $connection): string
    {
        return ConnectionTypeCatalog::displayName($connection->name, $connection->type);
    }
}

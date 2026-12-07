<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Clients;

use App\Connections\Servarr\Models\ServarrContext;

/**
 * Fetches track-file records from Lidarr for a given artist id.
 *
 * Everything here rests on the album to title join. Album folder names drift but file paths
 * do not, so each trackfile's absolute `path` resolves to a media_file and from there to a
 * media_title, then trackfiles group by `albumId` (docs/MEDIA_MANAGERS.md "How a Lidarr album
 * finds its artist").
 *
 * That join is exact string equality on the normalized path, so it is only as good as the
 * vocabulary both sides speak. Lidarr reports paths from its own machine, and this app
 * indexes the paths it can see. Where those differ, over a mapped drive, a share, or a
 * container bind mount, the connection's `path_mappings` rules in config.json translate
 * between them ({@see \App\Config\Model\PathMapper}), and every route they name is
 * tried ({@see \App\MediaManager\Repositories\MediaManagerSatelliteRepository::findTitleIdAmongFilePaths()}).
 * Without that translation a mismatch makes every album fail to match rather than
 * erroring. {@see \App\Connections\Servarr\Services\ServarrSyncService::syncLidarrArtists()} warns when
 * an artist's track files all miss, which is the signal to check the mappings.
 *
 * `GET /trackfile` with no params answers 400, so this is always per-artist. Each file
 * carries `path`, `size`, `dateAdded`, `quality`, `customFormats[]`, `customFormatScore`,
 * `qualityCutoffNotMet`, `albumId`, `artistId` and `id`. There is no relativePath,
 * languages or releaseGroup.
 *
 * Endpoint: GET /trackfile?artistId={id}
 */
class LidarrTrackFileClient extends AbstractServarrClient
{
    /** @var array<string, array<int, array<string, mixed>>> key = baseUrl_artistId */
    private array $cache = [];

    /**
     * Returns all track files for the given Lidarr artist id, keyed by track-file id.
     *
     * @return array<int, array<string, mixed>>
     * @phpstan-impure
     */
    public function getTrackFiles(ServarrContext $context, int $artistId): array
    {
        $cacheKey = $context->getBaseUrl() . '_' . $artistId;
        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }

        $url = $context->getApiPrefix() . '/trackfile?artistId=' . $artistId;
        $files = $this->getJsonList($context, $url, 'Error fetching track files for artist ID ' . $artistId);
        if ($files === null) {
            return [];
        }

        $result = [];
        foreach ($files as $file) {
            if (!is_array($file) || !isset($file['id'])) {
                continue;
            }
            /** @var array{id: int} $file */
            $result[(int) $file['id']] = $file;
        }
        unset($files);

        $this->cache[$cacheKey] = $result;
        return $result;
    }

    public function invalidate(ServarrContext $context, int $artistId): void
    {
        unset($this->cache[$context->getBaseUrl() . '_' . $artistId]);
    }
}

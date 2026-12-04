<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Models;

use App\Core\Utils\Cast;

/**
 * One Sonarr, Radarr or Lidarr file record as that API returns it.
 *
 * It is an API ingest DTO rather than a SQLite row model. It is built only in
 * {@see \App\Connections\Servarr\Clients\ServarrFilesClient::hydrateFile()} from the JSON of
 * `GET /episodefile`, `/moviefile` or `/trackfile`, and its fields are the API's shape,
 * carrying `seasonNumber`, `sceneName`, `indexerFlags` and a nested `quality` array, rather
 * than the columns of a table. {@see \App\MediaManager\Models\MediaManagerFileRecord} is the
 * separate `mediamanager_files` row model, and
 * {@see \App\Connections\Servarr\Services\ServarrSyncService::syncFiles()} derives that row's
 * payload from this DTO.
 *
 * Immutable by construction. Instances are handed out of the client's
 * {@see \App\Core\Cache\LruMemoryCache}, so the same object reaches the sync service, the
 * custom-format processor and the language task, and a setter on any one of them would
 * rewrite what the others read.
 *
 * The parent item identifier is normalized into titleId: Sonarr's seriesId, Radarr's movieId
 * and Lidarr's artistId.
 */
final readonly class ServarrApiFile
{
    public function __construct(
        public int    $titleId,
        public int    $seasonNumber,
        public string $relativePath,
        public string $path,
        public int    $size,
        public string $dateAdded,
        public string $sceneName,
        public string $releaseGroup,
        public string $edition,
        /** @var array<int, array{name: string}> */
        public array  $languages,
        /** @var array<string, mixed> */
        public array  $quality,
        /** @var array<int, array{id: int, name: string}> */
        public array  $customFormats,
        public int    $customFormatScore,
        public int    $indexerFlags,
        public string $releaseType,
        /** @var array<string, mixed> */
        public array  $mediaInfo,
        public string $originalFilePath,
        public bool   $qualityCutoffNotMet,
        public int    $id,
    ) {}

    /**
     * Builds the DTO from one decoded *arr file object.
     *
     * It reads only the keys it knows, so a field an upgrade adds is inert, and the client
     * reports the drift separately and ingests the file anyway.
     *
     * Values arrive as raw JSON, so every scalar goes through {@see Cast} rather than a bare
     * cast; see CODING_STANDARDS, "Casting `mixed` Values". Arrays keep a local guard,
     * because `Cast` has no array helper; see {@see arrayValue()}.
     *
     * @param array<string, mixed> $data         the JSON-decoded file object
     * @param string               $titleIdField the parent id key for this service, being
     *                                           `seriesId`, `movieId` or `artistId`
     */
    public static function fromApiData(array $data, string $titleIdField): self
    {
        /** @var array<int, array{name: string}> $languages */
        $languages = self::arrayValue($data, 'languages');
        /** @var array<string, mixed> $quality */
        $quality = self::arrayValue($data, 'quality');
        /** @var array<int, array{id: int, name: string}> $customFormats */
        $customFormats = self::arrayValue($data, 'customFormats');

        return new self(
            titleId            : Cast::toInt($data[$titleIdField] ?? null),
            seasonNumber       : Cast::toInt($data['seasonNumber'] ?? null),
            relativePath       : Cast::toString($data['relativePath'] ?? null),
            path               : Cast::toString($data['path'] ?? null),
            size               : Cast::toInt($data['size'] ?? null),
            dateAdded          : Cast::toString($data['dateAdded'] ?? null),
            sceneName          : Cast::toString($data['sceneName'] ?? null),
            releaseGroup       : Cast::toString($data['releaseGroup'] ?? null),
            edition            : Cast::toString($data['edition'] ?? null),
            languages          : $languages,
            quality            : $quality,
            customFormats      : $customFormats,
            customFormatScore  : Cast::toInt($data['customFormatScore'] ?? null),
            indexerFlags       : Cast::toInt($data['indexerFlags'] ?? null),
            releaseType        : Cast::toString($data['releaseType'] ?? null),
            mediaInfo          : self::arrayValue($data, 'mediaInfo'),
            originalFilePath   : Cast::toString($data['originalFilePath'] ?? null),
            qualityCutoffNotMet: Cast::toBool($data['qualityCutoffNotMet'] ?? null),
            id                 : Cast::toInt($data['id'] ?? null),
        );
    }

    /**
     * A non-array value yields `[]` rather than the `[$value]` a bare `(array)` cast produces
     * out of a scalar.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function arrayValue(array $data, string $key): array
    {
        $value = $data[$key] ?? [];
        if (is_array($value)) {
            /** @var array<string, mixed> $value */
            return $value;
        }
        return [];
    }
}

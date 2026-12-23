<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\Probes;

use App\Config\Model\MediaKind;
use App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionLibraryFileCounts;
use App\Connections\Registry\LibraryFileCount;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;

/**
 * Counts each Jellyfin or Emby library from `GET /Library/VirtualFolders` and one
 * `TotalRecordCount` read per item type with `Limit=0`, measured on a large library at 0.33 to
 * 0.80 s for a large music library.
 */
final readonly class JellyfinFamilyLibraryFileCounts implements ConnectionLibraryFileCounts
{
    /**
     * Each collection type's kind and the item types of its files and titles.
     *
     * @var array<string, array{MediaKind, string, string}>
     */
    private const array COLLECTION_TYPES = [
        'movies'  => [MediaKind::Movie, 'Movie', 'Movie'],
        'tvshows' => [MediaKind::Series, 'Episode', 'Series'],
        'music'   => [MediaKind::Music, 'Audio', 'MusicAlbum'],
    ];

    public function __construct(
        private JellyfinFamilyApiClient $client,
        private ResultHandler           $resultHandler,
    ) {}

    public function types(): array
    {
        return ['jellyfin', 'emby'];
    }

    public function count(Connection $connection, \Closure $wanted): Result
    {
        $libraries = $this->client->getLibraries(ConnectionHttp::baseUrl($connection->toArray()), $connection->apiKey);
        if ($libraries->isFailure()) {
            return $libraries;
        }

        $counts = [];
        foreach ($libraries->getValue() as $library) {
            $shape = self::COLLECTION_TYPES[strtolower(trim(Cast::toString($library['CollectionType'] ?? '')))] ?? null;
            $id = trim(Cast::toString($library['ItemId'] ?? ''));
            $folders = self::locations($library);
            if ($shape === null || $id === '' || !$wanted($folders)) {
                continue;
            }
            [$kind, $fileType, $titleType] = $shape;
            $files = $this->total($connection, $id, $fileType);
            $titles = $fileType === $titleType ? $files : $this->total($connection, $id, $titleType);
            if ($files === null || $titles === null) {
                continue;
            }
            $counts[] = new LibraryFileCount(Cast::toString($library['Name'] ?? $id), $kind, $folders, $files, $titles);
        }

        return Result::successWithArray($counts, 'Media server libraries counted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** A library's item total of one type, or null when the server did not answer it. */
    private function total(Connection $connection, string $libraryId, string $itemType): ?int
    {
        $result = $this->client->probeLibraryTotal(ConnectionHttp::baseUrl($connection->toArray()), $connection->apiKey, $libraryId, [$itemType])->log($this->resultHandler, __METHOD__);

        return $result->isSuccess() ? $result->getValue()['total'] : null;
    }

    /**
     * @param array<array-key, mixed> $library
     * @return list<string>
     */
    private static function locations(array $library): array
    {
        $folders = [];
        $locations = is_array($library['Locations'] ?? null) ? $library['Locations'] : [];
        foreach ($locations as $location) {
            $path = trim(Cast::toString($location));
            if ($path !== '') {
                $folders[] = $path;
            }
        }

        return $folders;
    }
}

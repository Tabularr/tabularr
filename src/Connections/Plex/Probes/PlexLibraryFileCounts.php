<?php

declare(strict_types=1);

namespace App\Connections\Plex\Probes;

use App\Config\Model\MediaKind;
use App\Connections\Plex\Clients\PlexApiClient;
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
 * Counts each Plex section from `GET /library/sections` and one `totalSize` read per item type,
 * which asks for a single item, so a section of any size costs the same.
 */
final readonly class PlexLibraryFileCounts implements ConnectionLibraryFileCounts
{
    /**
     * Each section type's kind and the Plex item types of its files and titles: a movie is
     * both, an episode belongs to a show, and a track to an album.
     *
     * @var array<string, array{MediaKind, int, int}>
     */
    private const array SECTION_TYPES = [
        'movie'  => [MediaKind::Movie, 1, 1],
        'show'   => [MediaKind::Series, 4, 2],
        'artist' => [MediaKind::Music, 10, 9],
    ];

    public function __construct(
        private PlexApiClient $client,
        private ResultHandler $resultHandler,
    ) {}

    public function types(): array
    {
        return ['plex'];
    }

    public function count(Connection $connection, \Closure $wanted): Result
    {
        $sections = $this->client->getSections(ConnectionHttp::baseUrl($connection->toArray()), $connection->apiKey);
        if ($sections->isFailure()) {
            return $sections;
        }

        $counts = [];
        foreach ($sections->getValue() as $section) {
            $shape = self::SECTION_TYPES[Cast::toString($section['type'] ?? '')] ?? null;
            $key = trim(Cast::toString($section['key'] ?? ''));
            $folders = self::locations($section);
            if ($shape === null || $key === '' || !$wanted($folders)) {
                continue;
            }
            [$kind, $fileType, $titleType] = $shape;
            $files = $this->total($connection, $key, $fileType);
            $titles = $fileType === $titleType ? $files : $this->total($connection, $key, $titleType);
            if ($files === null || $titles === null) {
                continue;
            }
            $counts[] = new LibraryFileCount(Cast::toString($section['title'] ?? $key), $kind, $folders, $files, $titles);
        }

        return Result::successWithArray($counts, 'Plex sections counted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** A section's item total of one type, or null when Plex did not answer it. */
    private function total(Connection $connection, string $key, int $type): ?int
    {
        $result = $this->client->getSectionItems(ConnectionHttp::baseUrl($connection->toArray()), $connection->apiKey, $key, $type, 0, 1)->log($this->resultHandler, __METHOD__);

        return $result->isSuccess() ? $result->getValue()['total'] : null;
    }

    /**
     * @param array<array-key, mixed> $section
     * @return list<string>
     */
    private static function locations(array $section): array
    {
        $folders = [];
        $locations = is_array($section['Location'] ?? null) ? $section['Location'] : [];
        foreach ($locations as $location) {
            $path = is_array($location) ? trim(Cast::toString($location['path'] ?? '')) : '';
            if ($path !== '') {
                $folders[] = $path;
            }
        }

        return $folders;
    }
}

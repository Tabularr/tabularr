<?php

declare(strict_types=1);

namespace App\Connections\Plex\Services;

use App\Config\SettingsRegistry;
use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Registry\Connection;
use App\Core\Utils\Cast;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;

/**
 * Finds the Plex library sections whose folders hold a path, for a path-scoped refresh.
 *
 * Each connection's section list is kept for {@see SettingsRegistry::PLEX_SECTION_LIST_SECONDS}, because the background
 * runner lives for a day and a task for hours, and Plex gains and loses folders meanwhile. A path
 * no section holds has the list read at once, once in that time, so paths Plex holds nowhere cost
 * no read each. A read that fails leaves the list there was, until it is
 * {@see SettingsRegistry::PLEX_SECTION_LIST_KEPT_SECONDS} old.
 */
final class PlexSectionIndex
{
    /** @var array<string, array{signature: string, sections: list<array{key: string, locations: list<string>}>, readAt: float}> by connection */
    private array $sectionsByConnection = [];

    /** @var array<string, float> by connection, when a path no section holds last had the list read */
    private array $missedAt = [];

    /** @var array<string, array{signature: string, at: float}> by connection, when a read last failed, until one answers */
    private array $failed = [];

    public function __construct(
        private readonly PlexApiClient $plexApiClient,
        private readonly ResultHandler $resultHandler,
        private readonly MonotonicClock $clock,
    ) {}

    /**
     * Returns each section's key and folder locations, or null when Plex does not answer and no
     * list is young enough. A connection that is off has none.
     *
     * @param list<string> $paths the paths the list is for
     * @return list<array{key: string, locations: list<string>}>|null
     * @phpstan-impure
     */
    public function sections(Connection $connection, string $baseUrl, array $paths = []): ?array
    {
        if (!$connection->isUsable()) {
            $this->forget($connection->id);

            return [];
        }
        $signature = $baseUrl . "\0" . $connection->apiKey;
        if (($this->sectionsByConnection[$connection->id]['signature'] ?? $signature) !== $signature) {
            $this->forget($connection->id);
        }

        $now = $this->clock->now();
        $known = $this->sectionsByConnection[$connection->id] ?? null;
        if ($known === null || $now - $known['readAt'] >= SettingsRegistry::PLEX_SECTION_LIST_SECONDS) {
            $this->read($connection, $baseUrl, $signature, $now);
        } elseif ($now - ($this->missedAt[$connection->id] ?? -INF) >= SettingsRegistry::PLEX_SECTION_LIST_SECONDS
            && array_any($paths, static fn(string $path): bool => self::matchingSectionKeys($path, $known['sections']) === [])
            && $this->read($connection, $baseUrl, $signature, $now)) {
            $this->missedAt[$connection->id] = $now;
        }

        $known = $this->sectionsByConnection[$connection->id] ?? null;

        return $known !== null && $now - $known['readAt'] < SettingsRegistry::PLEX_SECTION_LIST_KEPT_SECONDS ? $known['sections'] : null;
    }

    /** Whether the section is still in the list, for a request that waited since it was built. */
    public function holds(Connection $connection, string $baseUrl, string $sectionKey): bool
    {
        return in_array($sectionKey, array_column($this->sections($connection, $baseUrl) ?? [], 'key'), true);
    }

    /** Whether the last read of the connection's list was answered. */
    public function wasAnswered(Connection $connection): bool
    {
        return !isset($this->failed[$connection->id]);
    }

    private function forget(string $connectionId): void
    {
        unset($this->sectionsByConnection[$connectionId], $this->missedAt[$connectionId], $this->failed[$connectionId]);
    }

    /** Whether Plex answered. */
    private function read(Connection $connection, string $baseUrl, string $signature, float $now): bool
    {
        $failed = $this->failed[$connection->id] ?? null;
        if ($failed !== null && $failed['signature'] === $signature && $now - $failed['at'] < SettingsRegistry::PLEX_SECTION_LIST_RETRY_SECONDS) {
            return false;
        }
        $result = $this->plexApiClient->getSections($baseUrl, $connection->apiKey)
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->failed[$connection->id] = ['signature' => $signature, 'at' => $now];

            return false;
        }
        unset($this->failed[$connection->id]);

        $sections = [];
        foreach ($result->getValue() as $section) {
            $key = trim(Cast::toString($section['key'] ?? ''));
            $locations = [];
            $rawLocations = $section['Location'] ?? [];
            if (is_array($rawLocations)) {
                foreach ($rawLocations as $location) {
                    $path = is_array($location) ? trim(Cast::toString($location['path'] ?? '')) : '';
                    if ($path !== '') {
                        $locations[] = $path;
                    }
                }
            }
            if ($key !== '' && $locations !== []) {
                $sections[] = ['key' => $key, 'locations' => $locations];
            }
        }
        $this->sectionsByConnection[$connection->id] = ['signature' => $signature, 'sections' => $sections, 'readAt' => $now];

        return true;
    }

    /**
     * Returns every section whose location holds the path, once per section.
     *
     * A location on a Windows Plex compares in any letter case, as Windows does, so a path
     * sent as `d:/tv/Show` reaches the section at `D:\TV`.
     *
     * @param list<array{key: string, locations: list<string>}> $sections
     * @return list<string>
     */
    public static function matchingSectionKeys(string $path, array $sections): array
    {
        $normalizedPath = self::slashes($path);
        $keys = [];
        $seen = [];
        foreach ($sections as $section) {
            foreach ($section['locations'] as $location) {
                if (!PathNormalizer::isUnderRemoteRoot($normalizedPath, self::slashes($location))) {
                    continue;
                }
                if (!isset($seen[$section['key']])) {
                    $keys[] = $section['key'];
                    $seen[$section['key']] = true;
                }
                break;
            }
        }

        return $keys;
    }

    /**
     * The sections that hold the path below one of their folders, and none of whose folders the
     * path is or holds. A forced refresh of a section's folder would refresh the whole section.
     *
     * @param list<array{key: string, locations: list<string>}> $sections
     * @return list<string>
     */
    public static function sectionKeysAbove(string $path, array $sections): array
    {
        $normalizedPath = self::slashes($path);

        return self::matchingSectionKeys($path, array_values(array_filter(
            $sections,
            static fn(array $section): bool => !array_any(
                $section['locations'],
                static fn(string $location): bool => PathNormalizer::isUnderRemoteRoot(self::slashes($location), $normalizedPath),
            ),
        )));
    }

    /**
     * The sections that hold both paths under two of their locations.
     *
     * @param list<array{key: string, locations: list<string>}> $sections
     * @return list<string>
     */
    public static function sectionKeysHoldingApart(string $one, string $other, array $sections): array
    {
        $keys = [];
        foreach ($sections as $section) {
            $first = self::closestLocation($one, $section['locations']);
            $second = self::closestLocation($other, $section['locations']);
            if ($first !== null && $second !== null && $first !== $second) {
                $keys[] = $section['key'];
            }
        }

        return $keys;
    }

    /** @param list<string> $locations */
    private static function closestLocation(string $path, array $locations): ?string
    {
        $closest = null;
        foreach ($locations as $location) {
            $root = self::slashes($location);
            if (PathNormalizer::isUnderRemoteRoot(self::slashes($path), $root) && ($closest === null || strlen($root) > strlen($closest))) {
                $closest = $root;
            }
        }

        return $closest;
    }

    private static function slashes(string $path): string
    {
        return PathNormalizer::toUnix(rtrim($path, '/\\'));
    }
}

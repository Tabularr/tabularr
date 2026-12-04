<?php

declare(strict_types=1);

namespace App\Library\Libraries;

use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;

/**
 * Which libraries a run's scope covers whole, so a forced pass over them can count as a
 * connection's fill of each. A library is covered when every one of its paths lies at or under a
 * scope folder, and a null scope covers every library.
 */
final class LibraryScopeCoverage
{
    /**
     * @param array<int, array<string, mixed>> $librariesWithPaths rows of {@see LibraryRepository::listLibrariesWithPaths()}
     * @param list<string>|null $scope
     * @return array<int, true> the covered library ids
     */
    public static function covered(array $librariesWithPaths, ?array $scope): array
    {
        $folders = $scope === null ? null : array_values(array_filter(array_map(PathNormalizer::normalize(...), $scope), static fn(string $path): bool => $path !== ''));
        $covered = [];
        foreach ($librariesWithPaths as $library) {
            $libraryId = Cast::toInt($library['id'] ?? 0);
            $paths = is_array($library['paths'] ?? null) ? $library['paths'] : [];
            if ($libraryId < 1 || $paths === []) {
                continue;
            }
            if ($folders === null || self::allUnder($paths, $folders)) {
                $covered[$libraryId] = true;
            }
        }

        return $covered;
    }

    /**
     * The libraries with a path that is one of `$folders`, lies inside one, or holds one, such as
     * the libraries a media server's failed read lies in.
     *
     * @param array<int, array<string, mixed>> $librariesWithPaths rows of {@see LibraryRepository::listLibrariesWithPaths()}
     * @param list<string> $folders
     * @return array<int, true> the touched library ids
     */
    public static function touched(array $librariesWithPaths, array $folders): array
    {
        $touched = [];
        if ($folders === []) {
            return $touched;
        }
        foreach ($librariesWithPaths as $library) {
            $libraryId = Cast::toInt($library['id'] ?? 0);
            foreach (is_array($library['paths'] ?? null) ? $library['paths'] : [] as $path) {
                $normalized = PathNormalizer::normalize(Cast::toString(is_array($path) ? ($path['path'] ?? '') : ''));
                if ($normalized !== '' && array_any($folders, static fn(string $folder): bool => PathNormalizer::pathsOverlap($normalized, $folder))) {
                    $touched[$libraryId] = true;
                    break;
                }
            }
        }

        return $touched;
    }

    /**
     * @param array<mixed> $paths
     * @param list<string> $folders
     */
    private static function allUnder(array $paths, array $folders): bool
    {
        foreach ($paths as $path) {
            $normalized = PathNormalizer::normalize(Cast::toString(is_array($path) ? ($path['path'] ?? '') : ''));
            $under = false;
            foreach ($folders as $folder) {
                if ($normalized !== '' && PathNormalizer::isDescendantOrSelf($normalized, $folder)) {
                    $under = true;
                    break;
                }
            }
            if (!$under) {
                return false;
            }
        }

        return true;
    }
}

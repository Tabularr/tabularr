<?php

declare(strict_types=1);

namespace App\MediaServer\Support;

use App\Config\Model\PathMapper;
use App\Core\Utils\PathNormalizer;
use App\MediaServer\Sync\MediaServerLibrary;

/**
 * The artist folders a scoped pass names under one music library, for the passes that read a
 * music library by artist rather than walking it.
 *
 * An artist folder is the first directory level below a library location, which is the
 * layout every server derives its artist items from. A scope path deeper than that, such as a
 * single album folder, resolves to the artist above it, which makes a one-album scan cheap.
 *
 * A scope that names a library root resolves to no artist and comes back empty. Every artist
 * is then in scope, and enumerating the artist grain to discover which ones exist costs more
 * than the walk it is trying to avoid.
 */
final class MediaServerArtistFolders
{
    /**
     * The artist folder names, each folder's local path, and the scope paths that produced
     * them, or three empty lists.
     *
     * The folder names are cast back to string. They are keyed by name to de-duplicate them,
     * and PHP turns an all-digit key into an int on the way in, so an artist folder called
     * "311" would come out of `array_keys()` as int(311) and fail the first string parameter
     * it reaches under strict_types.
     *
     * @param list<string> $scopePaths
     * @return array{folders: list<string>, paths: list<string>, scope: list<string>}
     */
    public static function inScope(MediaServerLibrary $library, PathMapper $pathMapper, array $scopePaths): array
    {
        $empty = ['folders' => [], 'paths' => [], 'scope' => []];

        $locations = [];
        foreach ($library->locations as $location) {
            // Each route to the location is a place a scope path may sit under, so a scan
            // scoped to the drive-letter route still resolves against a library the first
            // rule translates to the UNC one.
            foreach ($pathMapper->toLocalCandidates($location) as $candidate) {
                $local = PathNormalizer::normalize($candidate);
                if ($local !== '') {
                    $locations[] = $local;
                }
            }
        }
        if ($locations === []) {
            return $empty;
        }

        /** @var array<string, string> $folders folder name to its local path */
        $folders = [];
        $scope = [];
        foreach ($scopePaths as $scopePath) {
            $path = PathNormalizer::normalize($scopePath);
            if ($path === '') {
                continue;
            }
            foreach ($locations as $location) {
                if ($path === $location) {
                    return $empty;
                }
                if (!str_starts_with($path, $location . '/')) {
                    continue;
                }
                $segment = explode('/', substr($path, strlen($location) + 1))[0];
                if ($segment !== '') {
                    $folders[$segment] ??= $location . '/' . $segment;
                    $scope[] = $path;
                }
                break;
            }
        }

        if ($scope === []) {
            return $empty;
        }

        return [
            'folders' => array_map(strval(...), array_keys($folders)),
            'paths'   => array_values($folders),
            'scope'   => array_values(array_unique($scope)),
        ];
    }
}

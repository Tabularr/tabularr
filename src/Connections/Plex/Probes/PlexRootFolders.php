<?php

declare(strict_types=1);

namespace App\Connections\Plex\Probes;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionRootFolders;
use App\Connections\Registry\HeldLibrary;
use App\Connections\Registry\RootFolderRequest;
use App\Core\Models\Result;
use App\Core\Utils\Cast;

/**
 * Reads the folders of every Plex section from `GET /library/sections`, as
 * `Directory[].Location[].path`, and each section's `title` and `type` for its library.
 */
final readonly class PlexRootFolders implements ConnectionRootFolders
{
    public function types(): array
    {
        return ['plex'];
    }

    public function request(string $type, string $baseUrl, #[\SensitiveParameter] string $apiKey): RootFolderRequest
    {
        $headers = ['Accept: application/json'];
        if ($apiKey !== '') {
            $headers[] = 'X-Plex-Token: ' . $apiKey;
        }

        return new RootFolderRequest($baseUrl . '/library/sections', $headers, 'Plex');
    }

    public function read(array $decoded): Result
    {
        $container = is_array($decoded['MediaContainer'] ?? null) ? $decoded['MediaContainer'] : [];
        $directories = is_array($container['Directory'] ?? null) ? $container['Directory'] : [];

        $roots = [];
        foreach ($directories as $directory) {
            if (!is_array($directory)) {
                continue;
            }
            $locations = is_array($directory['Location'] ?? null) ? $directory['Location'] : [];
            foreach ($locations as $location) {
                if (is_array($location)) {
                    $roots[] = Cast::toString($location['path'] ?? '');
                }
            }
        }

        return ConnectionHttp::rootFolders($roots, 'Section locations read.');
    }

    public function libraries(array $decoded): Result
    {
        $container = is_array($decoded['MediaContainer'] ?? null) ? $decoded['MediaContainer'] : [];
        $directories = is_array($container['Directory'] ?? null) ? $container['Directory'] : [];

        $libraries = [];
        foreach ($directories as $directory) {
            if (!is_array($directory)) {
                continue;
            }
            // A photo section is the one Plex type that holds no movies, series, or music.
            $kind = match (Cast::toString($directory['type'] ?? '')) {
                'movie'  => MediaKind::Movie,
                'show'   => MediaKind::Series,
                'artist' => MediaKind::Music,
                default  => null,
            };
            if ($kind === null) {
                continue;
            }
            $folders = [];
            $locations = is_array($directory['Location'] ?? null) ? $directory['Location'] : [];
            foreach ($locations as $location) {
                if (is_array($location)) {
                    $folders[] = Cast::toString($location['path'] ?? '');
                }
            }
            $libraries[] = new HeldLibrary(Cast::toString($directory['title'] ?? ''), $kind, $folders);
        }

        return ConnectionHttp::heldLibraries($libraries, 'Sections read.');
    }
}

<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\Probes;

use App\Config\Model\MediaKind;
use App\Connections\Jellyfin\Support\JellyfinFamilyAuth;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionRootFolders;
use App\Connections\Registry\HeldLibrary;
use App\Connections\Registry\RootFolderRequest;
use App\Core\Models\Result;
use App\Core\Utils\Cast;

/**
 * Reads the folders of a Jellyfin or Emby from `GET /Library/VirtualFolders`, whose
 * `Locations[]` holds flat strings rather than objects. See
 * {@see \App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient::getLibraries()}.
 */
final readonly class JellyfinFamilyRootFolders implements ConnectionRootFolders
{
    public function types(): array
    {
        return ['jellyfin', 'emby'];
    }

    public function request(string $type, string $baseUrl, #[\SensitiveParameter] string $apiKey): RootFolderRequest
    {
        return new RootFolderRequest(
            $baseUrl . '/Library/VirtualFolders',
            ['Accept: application/json', ...JellyfinFamilyAuth::headers($apiKey)],
            'The media server',
        );
    }

    public function read(array $decoded): Result
    {
        $roots = [];
        foreach ($decoded as $folder) {
            if (!is_array($folder)) {
                continue;
            }
            $locations = is_array($folder['Locations'] ?? null) ? $folder['Locations'] : [];
            foreach ($locations as $location) {
                $roots[] = Cast::toString($location);
            }
        }

        return ConnectionHttp::rootFolders($roots, 'Virtual folders read.');
    }

    /**
     * Each virtual folder as a library, named by `Name` and of the kind its `CollectionType`
     * names. A folder with no collection type mixes kinds, and the other types, such as
     * photos, books, box sets, and playlists, hold no movies, series, or music.
     */
    public function libraries(array $decoded): Result
    {
        $libraries = [];
        foreach ($decoded as $folder) {
            if (!is_array($folder)) {
                continue;
            }
            $type = strtolower(Cast::toString($folder['CollectionType'] ?? ''));
            $kind = match ($type) {
                'movies'  => MediaKind::Movie,
                'tvshows' => MediaKind::Series,
                'music'   => MediaKind::Music,
                default   => null,
            };
            if ($kind === null && $type !== '' && $type !== 'mixed') {
                continue;
            }
            $folders = [];
            $locations = is_array($folder['Locations'] ?? null) ? $folder['Locations'] : [];
            foreach ($locations as $location) {
                $folders[] = Cast::toString($location);
            }
            $libraries[] = new HeldLibrary(Cast::toString($folder['Name'] ?? ''), $kind, $folders);
        }

        return ConnectionHttp::heldLibraries($libraries, 'Virtual folders read.');
    }
}

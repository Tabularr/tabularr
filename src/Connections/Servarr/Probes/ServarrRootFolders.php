<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Probes;

use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionRootFolders;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\HeldLibrary;
use App\Connections\Registry\RootFolderRequest;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;

/** Reads the root folders of a Sonarr, Radarr or Lidarr from `GET /api/{v}/rootfolder`, one `path` per entry. */
final readonly class ServarrRootFolders implements ConnectionRootFolders
{
    public function types(): array
    {
        return ['radarr', 'sonarr', 'lidarr'];
    }

    public function request(string $type, string $baseUrl, #[\SensitiveParameter] string $apiKey): ?RootFolderRequest
    {
        $meta = ServarrTypeMeta::forType($type);
        if ($meta === null) {
            return null;
        }

        return new RootFolderRequest(
            $baseUrl . '/api/' . $meta->apiVersion . '/rootfolder',
            $apiKey !== '' ? ['Accept: application/json', 'X-Api-Key: ' . $apiKey] : ['Accept: application/json'],
            ConnectionTypeCatalog::label($type),
        );
    }

    public function read(array $decoded): Result
    {
        $roots = [];
        foreach ($decoded as $entry) {
            if (is_array($entry)) {
                $roots[] = Cast::toString($entry['path'] ?? '');
            }
        }

        return ConnectionHttp::rootFolders($roots, 'Root folders read.');
    }

    /**
     * Each root folder as a library of its own, named after the folder. Its kind is null,
     * because the connection's type names it.
     */
    public function libraries(array $decoded): Result
    {
        $roots = $this->read($decoded);
        if ($roots->isFailure()) {
            return $roots;
        }

        $libraries = [];
        foreach ($roots->getValue() as $root) {
            $libraries[] = new HeldLibrary(basename(PathNormalizer::normalize($root)), null, [$root]);
        }

        return ConnectionHttp::heldLibraries($libraries, 'Root folders read.');
    }
}

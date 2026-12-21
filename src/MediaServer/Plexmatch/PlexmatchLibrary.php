<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

use App\Core\Utils\PathNormalizer;

/** One library of series of a Plex server, as far as a `.plexmatch` depends on it. */
final readonly class PlexmatchLibrary
{
    /**
     * @param bool $readsNfo Whether it reads NFO files, which a line turns off for its file.
     * @param string $defaultOrder The id of the order its series follow when they set none, which a series it adds takes.
     * @param list<string> $locations Its own folders, as the server names them.
     */
    public function __construct(public string $key, public string $title, public bool $readsNfo, public string $defaultOrder, public array $locations = []) {}

    /**
     * The first of a series folder's names on the server that lies inside one of this library's own
     * folders, or null where none does. A folder that is one of them is no series folder of it.
     *
     * @param list<string> $serverFolders
     */
    public function holdsFolder(array $serverFolders): ?string
    {
        return array_find($serverFolders, fn(string $folder): bool => array_any($this->locations, static function (string $location) use ($folder): bool {
            $root = PathNormalizer::toUnix(rtrim($location, '/\\'));
            $path = PathNormalizer::toUnix(rtrim($folder, '/\\'));

            return strlen($path) > strlen($root) && PathNormalizer::isUnderRemoteRoot($path, $root);
        }));
    }
}

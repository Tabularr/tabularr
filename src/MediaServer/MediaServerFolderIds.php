<?php

declare(strict_types=1);

namespace App\MediaServer;

use App\Config\Registry\LibraryRegistry;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\ConnectionTypes;
use App\Library\Scanner\FolderIdParser;

/**
 * Which media servers show the library that holds a title folder, and which of them can match
 * the title by an ID tag in the folder's name rather than by its name.
 *
 * A media server finds a show or a movie by the ID a folder's name carries, in the spellings its
 * connection type lists as `folderIdTags`, and by the folder's name when the name carries none it
 * reads. A shorter name, or one without a year, can then match another work, so Shorten the Title
 * Folder cuts only a folder that every media server showing its library can match by ID. The
 * servers are the ones the library path lists, enabled or not, because a server goes on matching
 * folders while its connection is turned off in Tabularr.
 */
final readonly class MediaServerFolderIds
{
    public function __construct(
        private LibraryRegistry $libraries,
        private ConnectionRegistry $connections,
    ) {}

    /**
     * Each media server that shows the library holding `$titlePath` and reads none of the ID tags
     * in the folder's name, by its connection's name, with the tags it would read, in the order
     * the library lists the servers.
     *
     * @return list<array{name: string, tags: list<string>}>
     */
    public function serversWithoutAnId(string $titlePath): array
    {
        $libraryPath = $this->libraries->findLibraryPathForPath($titlePath);
        $shown = $libraryPath === null ? [] : $libraryPath->mediaServers;
        if ($shown === []) {
            return [];
        }
        $held = FolderIdParser::tagPrefixes($titlePath);
        $missing = [];
        foreach ($this->connections->getConnections() as $connection) {
            $descriptor = ConnectionTypes::find($connection->type);
            if ($descriptor?->role !== ConnectionRole::MediaServer || !in_array($connection->id, $shown, true)) {
                continue;
            }
            if (array_intersect($held, $descriptor->folderIdTags) === []) {
                $missing[] = ['name' => ConnectionTypeCatalog::displayName($connection->name, $connection->type), 'tags' => $descriptor->folderIdTags];
            }
        }

        return $missing;
    }
}

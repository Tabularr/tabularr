<?php

declare(strict_types=1);

namespace App\MediaServer;

use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Utils\ResultHandler;
use App\Library\OwedRefreshes\ConnectionVersionRepository;
use App\Library\Scanner\FolderIdParser;

/**
 * Which media servers show the library that holds a title folder, and which of them can match
 * the title by an ID tag in the folder's name rather than by its name.
 *
 * A media server finds a show or a movie by the ID a folder's name carries, in the spellings its
 * connection type lists as `folderIdTags`, and by the folder's name when the name carries none it
 * reads. The spellings can depend on the server's version, so the version its connection was last
 * seen at decides, and a connection no probe has answered for yet counts as the newest. The
 * servers are the ones the library path lists, enabled or not, because a server goes on matching
 * folders while its connection is turned off in Tabularr.
 */
final readonly class MediaServerFolderIds
{
    public function __construct(
        private LibraryRegistry $libraries,
        private ConnectionRegistry $connections,
        private ConnectionVersionRepository $versions,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * Each media server that shows the library holding `$titlePath` and matches a folder of
     * `$kind` by none of the ID tags in the folder's name, by its connection's name, with the
     * tags it would match it by, in the order of the connections.
     *
     * @return list<array{name: string, tags: list<string>}>
     */
    public function serversWithoutAnId(string $titlePath, MediaKind $kind): array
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
            $tags = $descriptor->folderIdTagsFor($kind, $descriptor->earlierFolderIdTags === [] ? '' : $this->versionOf($connection->id));
            if (array_intersect($held, $tags) === []) {
                $missing[] = ['name' => ConnectionTypeCatalog::displayName($connection->name, $connection->type), 'tags' => $tags];
            }
        }

        return $missing;
    }

    /** The version the connection was last seen at, or '' when none is stored or it could not be read. */
    private function versionOf(string $connectionId): string
    {
        $found = $this->versions->find($connectionId)->log($this->resultHandler, __METHOD__);

        return $found->isSuccess() ? ($found->getValue()->version ?? '') : '';
    }
}

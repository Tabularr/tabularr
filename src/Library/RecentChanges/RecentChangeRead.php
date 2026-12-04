<?php

declare(strict_types=1);

namespace App\Library\RecentChanges;

use App\Connections\Registry\Connection;

/** What one connection's read of its changes decided, before anything acts on it. */
final readonly class RecentChangeRead
{
    /**
     * @param ConnectionChangeCursor|null $cursor the cursor to save once the changes are acted on, null to keep the stored one
     * @param list<string> $scanTitles title folders a scan walks
     * @param list<string> $readTitles title folders the library holds and reads again
     * @param bool $complete whether the read holds every change since the cursor, or only a part
     * @param SavedLibraries|null $savedAgain the libraries of a media server that saved most of what it holds again, read once in place of its changes
     * @param list<string> $libraryFolders those libraries' folders as this machine reaches them
     * @param array<string, list<string>> $titleItemIds every id of the server's that the changes gave each title, by title folder, where a change gave one
     * @param bool $asked whether the service was asked for its changes, which a first read and a read of another server are not
     */
    public function __construct(
        public Connection $connection,
        public ?ConnectionChangeCursor $cursor,
        public array $scanTitles = [],
        public array $readTitles = [],
        public int $changes = 0,
        public bool $complete = true,
        public ?SavedLibraries $savedAgain = null,
        public array $libraryFolders = [],
        public array $titleItemIds = [],
        public bool $asked = true,
    ) {}
}

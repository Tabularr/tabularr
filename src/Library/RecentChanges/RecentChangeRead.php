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
     * @param int|null $newestStamp the newest stamp of any change the read has taken so far, in this part or an earlier one, or null when no change gave one
     * @param int $answeredTitles the titles the changes named in a library that an earlier part of the same run walked, which that walk answered
     * @param int $leftTitles the titles the changes named in such a library that it changed again after the walk began, which the next read reads
     * @param list<string> $walkedFoldersNamed the folders of the walked libraries those titles lie in
     * @param array<string, array<string, int|null>> $scanTitleChanges the key and stamp of each change that names a title folder of `$scanTitles`, by title folder, which say whether an earlier read queued the folder already
     * @param list<string> $takenKeys the keys of the changes `$cursor` takes in, which a read that queued their folders recorded and no read needs once the cursor is saved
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
        public ?int $newestStamp = null,
        public int $answeredTitles = 0,
        public int $leftTitles = 0,
        public array $walkedFoldersNamed = [],
        public array $scanTitleChanges = [],
        public array $takenKeys = [],
    ) {}
}

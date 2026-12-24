<?php

declare(strict_types=1);

namespace App\MediaServer\Notify;

use App\Connections\Registry\ConnectionRunWatch;
use App\Connections\Registry\OnlyConnectionOutages;
use App\Core\Process\WindowsLongPath;
use App\MediaManager\MediaManagerChangeSink;
use App\MediaManager\PathChanges;
use App\MediaManager\TitleMoveWatch;
use App\MediaServer\Sync\MediaServerAppChangeReads;
use Closure;

/**
 * Asks the connections that cover what a run changed to rescan it: the media managers through
 * {@see MediaManagerChangeSink} and the media servers through {@see MediaServerNotifier}.
 *
 * The flag is required on every method. A default of true here would be an outbound push the
 * user never chose, arriving from the one place no call site is reading, which
 * docs/CONNECTIONS.md "Scan requests" forbids. A task that tells its media manager itself asks
 * the media servers alone, so the two methods such a task calls take a flag for each.
 */
class LibraryChangeBroadcaster
{
    /** @var (Closure(bool, string): void)|null */
    private ?Closure $updateObserver = null;

    /** @var (Closure(int, string): void)|null */
    private ?Closure $waitObserver = null;

    public function __construct(
        private readonly MediaManagerChangeSink $mediaManagers,
        private readonly MediaServerNotifier $mediaServerNotifier,
        private readonly MediaServerAppChangeReads $appChangeReads,
        /**
         * Keeps the media managers the run could not tell about its changes, which its closing line
         * names. Optional for the tests that build the broadcaster without one, and the container
         * names it.
         */
        private readonly ?ConnectionRunWatch $runWatch = null,
    ) {}

    /**
     * @param (Closure(bool, string): void)|null $observer Told when an update starts and ends, and its path.
     * @param (Closure(int, string): void)|null $waitObserver Told, inside the update at the end of a run,
     *        how many moved titles wait for a server to list them at their new folders before their
     *        metadata refreshes, and the name of the app, such as Plex.
     */
    public function setUpdateObserver(?Closure $observer, ?Closure $waitObserver = null): void
    {
        $this->updateObserver = $observer;
        $this->waitObserver = $waitObserver;
    }

    /** Opens a run, whose end sends what its changes owe a media server or a media manager. */
    public function beginRun(): void
    {
        $this->mediaManagers->beginRun();
        $this->mediaServerNotifier->beginRun();
        $this->runWatch?->begin();
    }

    /**
     * The sentences that lead the open run's closing line for the media managers it could not tell
     * about its changes, as {@see \App\Connections\Registry\ConnectionsNotRead} words them, such
     * as "Lab Sonarr did not answer, so it was not told about the changes." and why, or '' when
     * every one it asked answered. A task that reads the managers rather than changing files says
     * what it did instead, such as "its titles were not read" and "their titles were not read".
     *
     * @param list<string> $named the config keys of the connections the task names itself, which
     *        these sentences and {@see onlyOutages()} then leave out
     */
    public function connectionsNotTold(string $one = '', string $many = '', array $named = []): string
    {
        $this->runWatch?->namedByTheTask($named);

        return $this->runWatch?->sentences($one, $many) ?? '';
    }

    /** The problem {@see connectionsNotTold()} names when it is only connections that gave nothing to read, else null. */
    public function onlyOutages(): ?OnlyConnectionOutages
    {
        return $this->runWatch?->onlyOutages();
    }

    /**
     * Says whether the open run asks connections to rescan, which the engine reads from the run's
     * option or its plan once {@see beginRun()} opened it.
     */
    public function runAsksConnections(bool $asks): void
    {
        $this->mediaServerNotifier->runAsksConnections($asks);
    }

    /** Whether what changes now has the media servers read again: always outside a run, and in one as {@see runAsksConnections()} said. */
    public function asksConnections(): bool
    {
        return $this->mediaServerNotifier->asksConnections();
    }

    /**
     * Writes down that the open run changed a file of the title at `$path` in place, so a run stopped before it
     * asks about the title still has the title asked about, see {@see MediaServerNotifier::changingInPlace()}.
     */
    public function changingInPlace(string $path): void
    {
        $this->mediaServerNotifier->changingInPlace($path);
    }

    /**
     * Keeps a file the run is about to remove, so a run that is stopped still has the media servers
     * told. One that stays is named to {@see filePutBack()}.
     */
    public function removingFile(string $path, bool $askMediaServers): void
    {
        if ($askMediaServers) {
            $this->mediaServerNotifier->removingFile($path);
        }
    }

    /** A file the run was to remove is at its place, because it came back or never went. */
    public function filePutBack(string $path): void
    {
        $this->mediaServerNotifier->filePutBack($path);
    }

    /** Closes the run and sends what it owes. */
    public function endRun(): void
    {
        $path = $this->mediaServerNotifier->pathOwedAtRunEnd();
        try {
            $this->mediaManagers->endRun();
            $waitObserver = $this->waitObserver;
            $this->withUpdate($path ?? '', $path !== null, fn() => $this->mediaServerNotifier->endRun($waitObserver));
        } finally {
            $this->runWatch?->end();
        }
    }

    /**
     * Waits until the media managers can take a move of these title folders, before any
     * byte moves. The watch it returns goes to {@see afterMoveOrRename()}.
     *
     * @param list<string> $titlePaths
     */
    public function beforeTitleFolderMove(array $titlePaths, bool $askConnections): TitleMoveWatch
    {
        $watch = TitleMoveWatch::none();
        $this->withUpdate($titlePaths[0] ?? '', $askConnections && $titlePaths !== [], function () use ($titlePaths, $askConnections, &$watch): void {
            $watch = $this->mediaManagers->beforeTitleFolderMove($titlePaths, $askConnections);
        });

        return $watch;
    }

    /**
     * Tells the media managers, then the media servers. Once the media managers are told, the moves
     * are written down as told to them and `$mediaManagersTold` is called, before the media servers'
     * requests wait for their gap, so a run stopped in that wait asks Sonarr and Radarr nothing again.
     *
     * The changes and the changed files are each a list, or come a page at a time, as a move of
     * 200,000 files gives them so as never to hold them all.
     *
     * @param list<array{kind: string, oldPath: string, newPath: string}>|PathChanges $pathChanges
     * @param list<string>|(Closure(): iterable<list<string>>) $changedFilePaths
     */
    public function afterMoveOrRename(
        array|PathChanges $pathChanges,
        bool $askConnections,
        array|Closure $changedFilePaths,
        ?TitleMoveWatch $watch = null,
        ?Closure $mediaManagersTold = null,
    ): void {
        $changes = $pathChanges instanceof PathChanges ? $pathChanges : PathChanges::of($pathChanges);
        $path = $changes->first()['newPath'] ?? '';
        $this->withUpdate($path, $askConnections, fn() => $this->mediaManagers->afterMoveOrRename($pathChanges, $askConnections, $watch));
        $this->mediaServerNotifier->mediaManagersTold($changes->changedFolders());
        if ($mediaManagersTold !== null) {
            $mediaManagersTold();
        }
        $this->withUpdate($path, $askConnections, fn() => $this->mediaServerNotifier->afterMoveOrRename($pathChanges, $askConnections));
        if ($askConnections) {
            foreach (is_array($changedFilePaths) ? [$changedFilePaths] : $changedFilePaths() as $page) {
                $this->appChangeReads->record($page);
            }
        }
    }

    /** Whether a media server takes this app's changes to the path. */
    public function mediaServerTakesChanges(string $path): bool
    {
        return $this->mediaServerNotifier->takesAppChanges($path);
    }

    /** Tells the media servers alone, because the media manager moved the title folder itself. */
    public function afterMediaManagerMovedFolder(string $oldPath, string $newPath): void
    {
        $changes = [['kind' => 'folder', 'oldPath' => $oldPath, 'newPath' => $newPath]];
        $this->withUpdate($newPath, true, fn() => $this->mediaServerNotifier->afterMoveOrRename($changes, true));
    }

    /**
     * Tells the media servers alone that Tabularr renamed a title folder no media manager holds,
     * so they scan the new folder, and has each file in it read again from them afterwards,
     * because every file of the folder has a new path.
     */
    public function afterTitleFolderRenamed(string $oldPath, string $newPath): void
    {
        $changes = [['kind' => 'folder', 'oldPath' => $oldPath, 'newPath' => $newPath]];
        $this->withUpdate($newPath, true, fn() => $this->mediaServerNotifier->afterMoveOrRename($changes, true));
        $this->appChangeReads->record([$newPath]);
    }

    /**
     * Tells the media managers and the media servers of what Tabularr finished of a run that was
     * stopped in the middle of a rename, as a finished rename tells them, because the stopped run never
     * did. Each is asked for a library scan of the title's folder. A folder here is one beside a video,
     * such as a folder of subtitles, and no title folder, so a media manager hears only of the files.
     *
     * @param list<array{kind: string, oldPath: string, newPath: string}> $pathChanges
     */
    public function afterStoppedMoves(array $pathChanges): void
    {
        if ($pathChanges === []) {
            return;
        }
        $files = array_values(array_filter($pathChanges, static fn(array $change): bool => $change['kind'] === 'file'));
        $path = $pathChanges[0]['newPath'];
        $this->withUpdate($path, $files !== [], fn() => $this->mediaManagers->afterMoveOrRename($files, true, null));
        $this->withUpdate($path, true, fn() => $this->mediaServerNotifier->afterMoveOrRename($pathChanges, true));
        $this->appChangeReads->record(array_column($files, 'newPath'));
    }

    /**
     * Tells the media servers alone of titles whose files took other episode numbers. No media
     * manager holds such a title.
     *
     * @param list<string> $titlePaths
     * @param list<string> $changedFilePaths
     */
    public function afterRenumber(array $titlePaths, bool $askMediaServers, array $changedFilePaths): void
    {
        if (!$askMediaServers || $titlePaths === []) {
            return;
        }
        $this->withUpdate($titlePaths[0], true, fn() => $this->mediaServerNotifier->afterRenumber($titlePaths));
        $this->appChangeReads->record($changedFilePaths);
    }

    /** @param list<string> $destinationPaths */
    public function afterCopy(array $destinationPaths, bool $askConnections): void
    {
        if (!$askConnections) {
            return;
        }
        $path = $destinationPaths[0] ?? '';
        $this->withUpdate($path, true, fn() => $this->mediaManagers->afterCopy($destinationPaths));
        $this->withUpdate($path, true, fn() => $this->mediaServerNotifier->afterCopy($destinationPaths));
        $this->appChangeReads->record($destinationPaths);
    }

    /**
     * @param list<string> $paths
     * @param list<string> $changedFilePaths
     */
    public function afterInPlaceChange(array $paths, bool $askMediaManagers, bool $askMediaServers, array $changedFilePaths): void
    {
        if ($askMediaManagers) {
            $this->withUpdate($paths[0] ?? '', true, fn() => $this->mediaManagers->afterInPlaceChange($paths));
            $this->mediaServerNotifier->mediaManagersTold(array_map(static fn(string $path): string => is_dir(WindowsLongPath::forPhp($path)) ? $path : dirname($path), $paths));
        }
        if ($askMediaServers) {
            $this->withUpdate($paths[0] ?? '', true, fn() => $this->mediaServerNotifier->afterInPlaceChange($paths));
            $this->appChangeReads->record($changedFilePaths);
        }
    }

    /**
     * @param list<string> $paths
     * @param list<string> $removedFiles The files that went, at the paths they had.
     */
    public function afterDelete(array $paths, bool $askMediaManagers, bool $askMediaServers, array $removedFiles): void
    {
        if ($askMediaManagers) {
            $this->withUpdate($paths[0] ?? '', true, fn() => $this->mediaManagers->afterDelete($paths));
        }
        if ($askMediaServers) {
            $this->withUpdate($paths[0] ?? '', true, fn() => $this->mediaServerNotifier->afterDelete($paths, $removedFiles));
        }
    }

    /** @param Closure(): void $operation */
    private function withUpdate(string $path, bool $enabled, Closure $operation): void
    {
        $observer = $this->updateObserver;
        if (!$enabled || $observer === null) {
            $operation();
            return;
        }

        $observer(true, $path);
        try {
            $operation();
        } finally {
            $observer(false, $path);
        }
    }

    /**
     * @param list<string> $changedTitlePaths
     * @param array<string, list<string>> $moveDestinations Title folders files left => the title folders they went to.
     * @param list<string> $sidecarOnlyTitlePaths The changed titles and the folders files left whose every changed or departed file is an NFO file, other text, or an image.
     * @param list<string> $heldDestinations The title folders files went to that held files before the scan.
     * @param list<string> $goneFiles The files the scan found gone and marked missing.
     */
    public function afterScanLedger(array $changedTitlePaths, string $triggerSource, array $moveDestinations = [], array $sidecarOnlyTitlePaths = [], array $heldDestinations = [], array $goneFiles = []): void
    {
        $this->mediaServerNotifier->afterScanLedger($changedTitlePaths, $triggerSource, $moveDestinations, $sidecarOnlyTitlePaths, $heldDestinations, $goneFiles);
    }
}

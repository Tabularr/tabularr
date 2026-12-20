<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Notify;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Every library scan of a folder that Tabularr sends a media server passes the root guard,
 * {@see \App\MediaServer\Notify\LibraryFolderGuard}, because only the class that applies it calls
 * the method that sends it. The one library scan of a whole library a run sends at its end, of a
 * Plex section where no library scan of a folder reaches its changes, and of a Jellyfin or Emby
 * library for every folder the server reaches only through its whole library, is sent by the notify
 * client of that server, which holds it for the end of the run, and by its NFO reader, which holds it
 * for the end of the run of Write NFO Files. Tabularr sends no metadata
 * refresh of a library at all, which `MediaServerRequestMustStayOnOneTitleRule` holds, and no method
 * that could send one exists. The metadata refresh of one item is pinned to its callers too, Set
 * Episode Order, Write NFO Files, Confirm on Metadata Matches, and a title Tabularr moved whose
 * folder kept its modified time, because a new caller in a loop
 * would refresh the metadata of every item it reached.
 */
final class ServerScanRequestsPassTheGuardTest extends TestCase
{
    /** @return iterable<string, array{string, list<string>}> the call and the files allowed to make it */
    public static function calls(): iterable
    {
        yield 'a Plex library scan of a folder' => ['->refreshSectionPath(', ['src/Connections/Plex/Services/PlexFolderRefresh.php']];
        yield 'a Jellyfin or Emby library scan of folders' => ['->notifyLibraryUpdates(', ['src/Connections/Jellyfin/Notify/JellyfinFamilyMediaUpdates.php']];
        yield 'a Plex library scan of a whole section' => ['->refreshSection(', [
            'src/Connections/Plex/Notify/PlexNfoReader.php',
            'src/Connections/Plex/Notify/PlexNotifyClient.php',
        ]];
        yield 'a Jellyfin or Emby library scan of a library\'s own folders' => ['->sendLibraryFolders(', [
            'src/Connections/Jellyfin/Notify/JellyfinFamilyNfoReader.php',
            'src/Connections/Jellyfin/Notify/JellyfinFamilyNotifyClient.php',
        ]];
        yield 'a metadata refresh of one item' => ['->refreshItem(', [
            'src/Connections/Jellyfin/EpisodeOrders/JellyfinFamilyShowOrders.php',
            'src/Connections/Plex/Notify/PlexNfoReader.php',
            'src/Connections/Plex/Notify/PlexTitleRefreshAfterMove.php',
            'src/Connections/Plex/ProviderSetup/PlexProviderSetup.php',
        ]];
        yield 'a Plex metadata refresh of one show' => ['->putRefresh(', ['src/Connections/Plex/EpisodeOrders/PlexShowOrders.php']];
        yield 'a metadata refresh of the items of one confirmed title' => ['->refreshItems(', ['src/MediaServer/ProviderSetup/ProviderTextRefresh.php']];
        yield 'a Plex metadata refresh of a whole library, which no code sends' => ['->refreshAll(', [
            // These refresh Tabularr's own cached identities of the servers, and send no request.
            'src/Library/Services/LibrariesAndConnectionsSave.php',
            'src/MediaServer/MediaServerIdentityRefreshes.php',
        ]];
    }

    /** @param list<string> $allowed */
    #[DataProvider('calls')]
    public function testOnlyTheGuardSendsTheRequest(string $call, array $allowed): void
    {
        $root = dirname(__DIR__, 4);
        $callers = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php' && str_contains((string) file_get_contents($file->getPathname()), $call)) {
                $callers[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            }
        }
        sort($callers);

        self::assertSame($allowed, $callers);
    }
}

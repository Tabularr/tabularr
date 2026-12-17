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
 * the method that sends it. The one library scan of a whole Plex section, which a run sends once at
 * its end where no library scan of a folder reaches its changes, is sent by the Plex notify client
 * alone. Tabularr sends no metadata refresh of a library at all, which
 * `MediaServerRequestMustStayOnOneTitleRule` holds, and no method that could send one exists.
 */
final class ServerScanRequestsPassTheGuardTest extends TestCase
{
    /** @return iterable<string, array{string, list<string>}> the call and the files allowed to make it */
    public static function calls(): iterable
    {
        yield 'a Plex library scan of a folder' => ['->refreshSectionPath(', ['src/Connections/Plex/Services/PlexFolderRefresh.php']];
        yield 'a Jellyfin or Emby library scan of folders' => ['->notifyLibraryUpdates(', ['src/Connections/Jellyfin/Notify/JellyfinFamilyMediaUpdates.php']];
        yield 'a Plex library scan of a whole section' => ['->refreshSection(', ['src/Connections/Plex/Notify/PlexNotifyClient.php']];
        yield 'a Plex metadata refresh of a whole library, which no code sends' => ['->refreshAll(', [
            // These refresh Tabularr's own cached identities of the servers, and send no request.
            'src/Library/Services/LibraryConfigSyncService.php',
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

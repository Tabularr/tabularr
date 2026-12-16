<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Notify;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Every request Tabularr sends a media server to scan or refresh a folder passes the root guard,
 * {@see \App\MediaServer\Notify\LibraryFolderGuard}, because only the class that applies it calls
 * the method that sends it. The Refresh All Metadata that Plex provider setup sends, when a person
 * gives a library an agent, is the one request for a whole library, and only provider setup sends it.
 */
final class ServerScanRequestsPassTheGuardTest extends TestCase
{
    /** @return iterable<string, array{string, list<string>}> the call and the files allowed to make it */
    public static function calls(): iterable
    {
        yield 'a Plex scan of a folder' => ['->refreshSectionPath(', ['src/Connections/Plex/Services/PlexFolderRefresh.php']];
        yield 'a Jellyfin or Emby scan of folders' => ['->notifyLibraryUpdates(', ['src/Connections/Jellyfin/Notify/JellyfinFamilyMediaUpdates.php']];
        yield 'a Plex scan of a whole section' => ['->refreshSection(', ['src/Connections/Plex/Notify/PlexNotifyClient.php']];
        yield 'Refresh All Metadata of a Plex library' => ['->agents->refreshAll(', ['src/Connections/Plex/ProviderSetup/PlexProviderSetup.php']];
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

<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * A request Tabularr sends Sonarr, Radarr, or Lidarr on its own touches only the titles Tabularr
 * changed, once for each title, and a rescan of a whole library goes only where a person asked for
 * it by a name that says so: the Rescan All item of a connection's menu on the Connections page,
 * and a run of Ask Connections to Rescan whose scope a person set to a whole library folder. A command with no title named
 * rescans every title the media manager holds, which on lab guest 1377 on 2026-12-16 was every one
 * of Radarr's 1,048 movies, so a scan that sent it for a few changed files read the whole library.
 * It stands beside {@see \Tests\Unit\MediaServer\Notify\ServerScanRequestsPassTheGuardTest}, which
 * holds the same rule for the media servers.
 */
final class MediaManagerRequestsTouchOnlyChangedTitlesTest extends TestCase
{
    /** @return iterable<string, array{string, list<string>}> the call and the files allowed to make it */
    public static function calls(): iterable
    {
        yield 'a rescan of a whole library' => ['->rescanLibrary(', [
            'src/Tasks/User/Manage/AskConnectionsToRescan.php',
            'src/Web/Controllers/ConnectionsController.php',
        ]];
        yield 'the command with no title named' => ['->rescanEverything(', ['src/Connections/Servarr/Services/ServarrLibraryRescan.php']];
        yield 'a rescan after a change' => ['servarrProcessor->rescan(', ['src/Connections/Servarr/Updates/ServarrSyncCoordinator.php']];
        // Lidarr rescans folders, and a folder of a loose track is its whole root folder.
        yield 'a Lidarr rescan of folders after a change' => ['->sendFolderRescanCommand(', ['src/Connections/Servarr/Updates/LidarrUpdateProcessor.php']];
        // The second waits for the folder of an album whose files Tabularr renamed, before it gives them their records again.
        yield 'a Lidarr rescan of a folder that is waited for' => ['->rescanFoldersAndWait(', [
            'src/Connections/Servarr/Services/LidarrFolderRescan.php',
            'src/Connections/Servarr/Updates/LidarrUpdateProcessor.php',
        ]];
    }

    /** @param list<string> $allowed */
    #[DataProvider('calls')]
    public function testOnlyTheNamedPlacesSendTheRequest(string $call, array $allowed): void
    {
        self::assertSame($allowed, self::callers($call));
    }

    /**
     * The change notice sends each title one rescan, however many of its files or folders changed,
     * because every rescan it asks for goes through the one method that keeps the titles it asked.
     */
    public function testTheChangeNoticeAsksEachTitleThroughOneMethod(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Connections/Servarr/Updates/ServarrSyncCoordinator.php');

        self::assertSame(1, substr_count($source, 'servarrProcessor->rescan('), 'only rescanOnce() sends a rescan');
        self::assertMatchesRegularExpression('/function rescanOnce\(.*?\{.*?isset\(\$asked\[\$key\]\).*?servarrProcessor->rescan\(/s', $source);
    }

    /** @return list<string> */
    private static function callers(string $call): array
    {
        $root = dirname(__DIR__, 3);
        $callers = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php' && str_contains((string) file_get_contents($file->getPathname()), $call)) {
                $callers[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            }
        }
        sort($callers);

        return $callers;
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr;

use PHPUnit\Framework\TestCase;

/**
 * Every class that can send a write to Sonarr or Radarr, with the check that keeps a copy of a
 * title from reaching the series or movie the service holds at another folder.
 *
 * A new class that takes a writer, or a new file that sends a PUT, POST or DELETE itself, fails
 * here until it is read against `ServarrTitleHolder` and listed with its reason.
 */
final class ServarrWriteInventoryTest extends TestCase
{
    /** The clients and processors that send a write to one item or one item's files. */
    private const array WRITERS = [
        'LidarrAlbumClient',
        'ServarrCommandClient',
        'ServarrCommandProcessor',
        'ServarrFileEditorProcessor',
        'ServarrFileRecordClient',
        'ServarrFolderRenameProcessor',
        'ServarrItemClient',
        'ServarrMonitorClient',
        'ServarrOwedPathSender',
        'ServarrReleaseProfileClient',
        'ServarrTagClient',
        'ServarrTagProcessor',
        'ServarrTitleAddClient',
    ];

    /** Each class that takes a writer, and why no write it sends starts from a copy. */
    private const array TAKES_A_WRITER = [
        'Connections/Servarr/Clients/ServarrCommandWaiter.php' => 'Reads command status only.',
        'Connections/Servarr/Clients/ServarrLookupClient.php' => 'Reads only.',
        'Connections/Servarr/FileRecords/ServarrNameReader.php' => 'Reads only.',
        'Connections/Servarr/Resolution/LidarrArtistResolver.php' => 'Reads albums by release group only.',
        'Connections/Servarr/Resolution/ServarrTitleListing.php' => 'Reads the item a title row names, or the track files of an album, to see where the service lists it.',
        'Connections/Servarr/Resolution/ServarrTitleHolder.php' => 'Reads the item it answers for, and sends an owed folder through ServarrOwedPathSender.',
        'Connections/Servarr/Resolution/ServarrTitleResolver.php' => 'Answers an item only where the holder says the service holds it at the title folder.',
        'Connections/Servarr/Services/LidarrFolderRescan.php' => 'Rescans the folder the title path itself names, never a stored id, so there is no copy to act on.',
        'Connections/Servarr/Services/ServarrCustomFormatProcessor.php' => 'Reads only.',
        'Connections/Servarr/Services/ServarrFileRecords.php' => 'Writes for the title the resolver answered, and only for files the service lists or is to list at the paths they were renamed to.',
        'Connections/Servarr/Services/ServarrLibraryRescan.php' => 'Rescans every item of a connection, never one title.',
        'Connections/Servarr/Services/ServarrReleaseProfiles.php' => 'Adds and takes back a release profile of the app, which belongs to no title, and reads the tags only.',
        'Connections/Servarr/Services/ServarrReleaseEditor.php' => 'Edits a file only when the service lists that file at the selected path.',
        'Connections/Servarr/Services/ServarrSyncService.php' => 'Reads, after ServarrOwedPathSender sends the folders the connection owes.',
        'Connections/Servarr/Services/ServarrTitleAdder.php' => 'Adds only when the lookup answers no item the service holds, so nothing it sends reaches a held title.',
        'Connections/Servarr/Services/ServarrTitleCommands.php' => 'Rescans and renames the item the resolver answered.',
        'Connections/Servarr/Services/ServarrTitleEdits.php' => 'The form and the Save ask the holder before any write.',
        'Connections/Servarr/Sync/LidarrSyncAdapter.php' => 'Reads artists, albums, tracks, and track files only.',
        'Connections/Servarr/Sync/RadarrSyncAdapter.php' => 'Reads movies and their files only.',
        'Connections/Servarr/Sync/ServarrSyncWrites.php' => 'Reads the tag list only.',
        'Connections/Servarr/Sync/SonarrSyncAdapter.php' => 'Reads series and their files only.',
        'Connections/Servarr/Tags/ServarrRemoteTagGateway.php' => 'Leaves out every title the holder says the service holds at another folder.',
        'Connections/Servarr/Updates/LidarrUpdateProcessor.php' => 'Lidarr only.',
        'Connections/Servarr/Updates/ServarrProcessor.php' => 'Every write from a title goes through the resolver, and the folder path sync asks the holder.',
        'Connections/Servarr/Updates/ServarrRefreshPassGuard.php' => 'Reads commands, and rescans through ServarrProcessor.',
        'Connections/Servarr/Updates/ServarrTitleRemovalProcessor.php' => 'The plan asks the holder before any removal.',
        'Connections/Servarr/Updates/ServarrTrashUnmonitorProcessor.php' => 'Unmonitors only what the service lists at the trashed file paths.',
    ];

    /** Each Servarr file that sends a PUT, POST or DELETE itself. */
    private const array SENDS_A_WRITE = [
        'Connections/Servarr/Clients/AbstractServarrClient.php' => 'The shared request of the clients below.',
        'Connections/Servarr/ServarrWebhookSetup.php' => 'Tests and writes the Webhook connection Setup adds, which belongs to no title.',
        'Connections/Servarr/Clients/LidarrAlbumClient.php' => 'A writer.',
        'Connections/Servarr/Clients/ServarrCommandClient.php' => 'A writer.',
        'Connections/Servarr/Clients/ServarrCustomFormatClient.php' => 'Writes the version tag custom format, which belongs to no title.',
        'Connections/Servarr/Clients/ServarrFileRecordClient.php' => 'A writer.',
        'Connections/Servarr/Clients/ServarrItemClient.php' => 'A writer.',
        'Connections/Servarr/Clients/ServarrMonitorClient.php' => 'A writer.',
        'Connections/Servarr/Clients/ServarrReleaseProfileClient.php' => 'A writer.',
        'Connections/Servarr/Clients/ServarrTagClient.php' => 'A writer.',
        'Connections/Servarr/Clients/ServarrTitleAddClient.php' => 'A writer.',
        'Connections/Servarr/Updates/ServarrCommandProcessor.php' => 'A writer.',
        'Connections/Servarr/Updates/ServarrFileEditorProcessor.php' => 'A writer.',
        'Connections/Servarr/Updates/ServarrTagProcessor.php' => 'A writer.',
    ];

    public function testEveryClassThatTakesAWriterIsReviewed(): void
    {
        $pattern = '/\b(?:' . implode('|', self::WRITERS) . ')\b/';
        $found = [];
        foreach (self::sources() as $relative => $contents) {
            if (!in_array(basename($relative, '.php'), self::WRITERS, true) && preg_match($pattern, $contents) === 1) {
                $found[] = $relative;
            }
        }

        self::assertGreaterThan(10, count($found), 'The walk found almost nothing, so it proves nothing.');
        self::assertSame(self::sorted(array_keys(self::TAKES_A_WRITER)), self::sorted($found));
    }

    /**
     * Any `HttpClient` call but a read counts, so `postEach()`, `postConcurrent()` and a new
     * method are caught as well as `put()`, `post()` and `request()`.
     */
    public function testOnlyTheReviewedFilesSendAWrite(): void
    {
        $found = [];
        foreach (self::sources() as $relative => $contents) {
            if (str_starts_with($relative, 'Connections/Servarr/')
                && preg_match('/httpClient->(?!get|head)\w+\(|writeJson\(|->write\(\$context, \'(?:POST|PUT|DELETE)/', $contents) === 1) {
                $found[] = $relative;
            }
        }

        self::assertSame(self::sorted(array_keys(self::SENDS_A_WRITE)), self::sorted($found));
    }

    /**
     * Each PHP file under `src/` by its path below it, with its comments left out, so a class
     * that only names a writer in a docblock is not counted as taking one.
     *
     * @return iterable<string, string>
     */
    private static function sources(): iterable
    {
        $root = dirname(__DIR__, 4) . '/src/';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $contents = file_get_contents($file->getPathname());
            if ($contents === false) {
                self::fail('Could not read ' . $file->getPathname());
            }
            $code = '';
            foreach (\PhpToken::tokenize($contents) as $token) {
                $code .= $token->is([T_COMMENT, T_DOC_COMMENT]) ? ' ' : $token->text;
            }
            yield substr(str_replace('\\', '/', $file->getPathname()), strlen($root)) => $code;
        }
    }

    /**
     * @param list<string> $paths
     * @return list<string>
     */
    private static function sorted(array $paths): array
    {
        sort($paths);

        return $paths;
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Sync;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerSyncStats;
use App\MediaServer\Sync\MediaServerOwedReadBatch;
use App\MediaServer\Sync\MediaServerOwedReadRunner;
use App\MediaServer\Sync\MediaServerOwedReads;
use App\MediaServer\Sync\MediaServerSync;
use App\MediaServer\Sync\MediaServerSyncRequest;
use PHPUnit\Framework\TestCase;
use Tests\Support\RecordingWorkProgress;

final class MediaServerOwedReadRunnerTest extends TestCase
{
    /**
     * The read of the titles whose files wait on a server's library scan hands each media server
     * type's read the listener its caller gives for the names of the connections it reads and the
     * number of titles it reads from them, so the task that runs it says what it reads.
     */
    public function testTheReadOfLibraryWaitsHearsTheConnectionsAndTitlesItReads(): void
    {
        $wait = ['connection_id' => 6, 'media_file_id' => 1, 'title_path' => '/media/Series/Show', 'reads' => 0, 'owed_at' => '', 'remote_library_id' => 'lib', 'library_mark' => '', 'scan_mark' => '', 'first_fill' => false, 'file_mtime' => 0, 'library_mark_now' => '', 'scan_mark_now' => ''];
        $owedReads = $this->createMock(MediaServerOwedReads::class);
        $owedReads->expects(self::once())->method('settle');
        $owedReads->method('due')->willReturn(new MediaServerOwedReadBatch([], ['jellyfin' => [
            'jellyfin_main' => ['/media/Series/Show', '/media/Series/Other'],
            'jellyfin_kids' => ['/media/Kids/Show'],
        ]], '', [$wait]));
        $registry = $this->createStub(ConnectionRegistry::class);
        $registry->method('getConnection')->willReturnCallback(static fn(?string $id): Connection => new Connection(
            (string) $id,
            $id === 'jellyfin_main' ? 'Jellyfin' : 'Kids Jellyfin',
            'jellyfin',
            true,
            '127.0.0.1',
            8096,
            false,
            '',
            'k',
            '',
        ));
        $listener = new RecordingWorkProgress();
        $sync = $this->createMock(MediaServerSync::class);
        $sync->expects(self::once())->method('syncScopedForPaths')->willReturnCallback(static function (MediaServerService $service, array $paths, MediaServerSyncRequest $request) use ($listener): array {
            self::assertSame($listener, $request->progress);

            return [];
        });
        $heard = [];

        (new MediaServerOwedReadRunner($owedReads, $sync, $registry))->runLibraryWaits(null, static function (string $servers, int $titles) use (&$heard, $listener): RecordingWorkProgress {
            $heard[] = [$servers, $titles];

            return $listener;
        });

        self::assertSame([['Jellyfin and Kids Jellyfin', 3]], $heard);
    }

    /**
     * A connection that did not answer some of the requests for the titles it read by themselves,
     * such as a 5xx twice, a timeout, or a server that stopped during the reads, is named with the
     * number of those requests, and its titles do not count as read, so the run that read them
     * ends with errors and says the next run reads them again.
     */
    public function testAConnectionThatDidNotAnswerItsTitleReadsIsNamedAndItsTitlesDoNotCount(): void
    {
        $wait = ['connection_id' => 6, 'media_file_id' => 1, 'title_path' => '/media/Series/Show', 'reads' => 0, 'owed_at' => '', 'remote_library_id' => 'lib', 'library_mark' => '', 'scan_mark' => '', 'first_fill' => false, 'file_mtime' => 0, 'library_mark_now' => '', 'scan_mark_now' => ''];
        $owedReads = $this->createStub(MediaServerOwedReads::class);
        $owedReads->method('due')->willReturn(new MediaServerOwedReadBatch([], ['jellyfin' => [
            'jellyfin_main' => ['/media/Series/Show', '/media/Series/Other'],
            'jellyfin_kids' => ['/media/Kids/Show'],
        ]], '', [$wait]));
        $registry = $this->createStub(ConnectionRegistry::class);
        $registry->method('getConnection')->willReturnCallback(static fn(?string $id): Connection => new Connection(
            (string) $id,
            $id === 'jellyfin_main' ? 'Lab Jellyfin' : 'Kids Jellyfin',
            'jellyfin',
            true,
            '127.0.0.1',
            8096,
            false,
            '',
            'k',
            '',
        ));
        $failed = new MediaServerSyncStats();
        for ($i = 0; $i < 10; $i++) {
            $failed->incrementPagesFailed();
        }
        $sync = $this->createStub(MediaServerSync::class);
        $sync->method('syncScopedForPaths')->willReturn(['jellyfin_main' => $failed, 'jellyfin_kids' => new MediaServerSyncStats()]);
        $unanswered = [];

        $read = (new MediaServerOwedReadRunner($owedReads, $sync, $registry))->runLibraryWaits(null, null, static function (string $key, string $connection, int $requests) use (&$unanswered): void {
            $unanswered[] = [$key, $connection, $requests];
        });

        self::assertSame([['jellyfin_main', 'Lab Jellyfin', 10]], $unanswered);
        self::assertSame(1, $read, 'only the connection that answered every request counts its titles');
    }
}

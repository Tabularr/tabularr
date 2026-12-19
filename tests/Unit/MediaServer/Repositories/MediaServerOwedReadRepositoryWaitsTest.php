<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Repositories;

use App\Core\Database\Schema\RuntimeSchema;
use App\MediaServer\Repositories\MediaServerOwedReadRepository;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * The files that wait on a media server's next library scan, which the follow-up runs of Get
 * Recent Changes from Managers and Servers count: by server, and each file once over all of them.
 * A row whose server lists its file now, a row whose file is no longer live, and a row that waits
 * on the clock do not count.
 */
final class MediaServerOwedReadRepositoryWaitsTest extends LibraryMutationDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        (new RuntimeSchema())->ensure($this->db);
        foreach ([1, 2, 3, 4] as $id) {
            $this->seedTrack($id);
        }
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (5, 'jellyfin', 'Jellyfin', 'jellyfin'), (6, 'emby', 'Emby', 'emby')");
        $this->exec("UPDATE media_files SET deleted_at = '2026-11-29 00:00:00' WHERE id = 4");
        // File 1 waits for both servers, file 2 for Emby, which lists it now, file 3 for Jellyfin
        // on the clock, and file 4 is gone.
        $this->exec("INSERT INTO owed_media_server_reads (connection_id, media_file_id, title_path, owed_at, next_read_at, remote_library_id) VALUES
            (5, 1, '/music/Album 1', '2026-11-29 00:00:00', '2026-11-29 00:00:00', 'jf-lib'),
            (6, 1, '/music/Album 1', '2026-11-29 00:00:00', '2026-11-29 00:00:00', '7'),
            (6, 2, '/music/Album 2', '2026-11-29 00:00:00', '2026-11-29 00:00:00', '7'),
            (5, 3, '/music/Album 3', '2026-11-29 00:00:00', '2026-11-29 00:01:00', NULL),
            (5, 4, '/music/Album 4', '2026-11-29 00:00:00', '2026-11-29 00:00:00', 'jf-lib')");
        $this->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at)
            VALUES (2, 6, 'emby', 'e-2', '2026-11-29 00:00:00', '2026-11-29 00:00:00')");
    }

    public function testTheWaitsAreCountedByServerAndEachFileOnce(): void
    {
        $repository = new MediaServerOwedReadRepository($this->main, $this->factory, $this->logger, new \App\Library\Owed\OwedWorkLedger($this->main, $this->logger, $this->factory));

        self::assertSame([5 => 1, 6 => 1], $repository->unansweredLibraryWaits([5, 6])->getValue());
        self::assertSame(1, $repository->unansweredLibraryWaitFiles([5, 6])->getValue(), 'File 1 waits for both servers and is one file.');
        self::assertSame(0, $repository->unansweredLibraryWaitFiles([])->getValue());
        self::assertSame([], $repository->unansweredLibraryWaits([])->getValue());
    }
}

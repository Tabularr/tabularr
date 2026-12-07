<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Repositories;

use App\MediaServer\Repositories\MediaServerOwedReadRepository;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * A media server read owed on the clock is due once its time has passed, or once its time lies
 * farther ahead than the longest wait a read sets, which a clock that ran ahead leaves behind.
 */
final class MediaServerOwedReadRepositoryDueTest extends LibraryMutationDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        $this->exec('CREATE TABLE "runtime"."mediaserver_owed_reads" (
                connection_id INTEGER NOT NULL, media_file_id INTEGER NOT NULL, title_path TEXT NOT NULL, owed_at TEXT NOT NULL,
                reads INTEGER NOT NULL DEFAULT 0, next_read_at TEXT NOT NULL, rescan_asked_at TEXT, app_change INTEGER NOT NULL DEFAULT 0,
                remote_library_id TEXT, library_mark TEXT, scan_mark TEXT, first_fill INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (connection_id, media_file_id)) WITHOUT ROWID');
        $this->exec("INSERT INTO runtime.mediaserver_owed_reads (connection_id, media_file_id, title_path, owed_at, reads, next_read_at) VALUES
            (1, 1, '/m/Ahead', '2026-11-25 00:00:00', 1, '2027-11-25 00:00:00'),
            (1, 2, '/m/Soon', '2026-11-25 00:00:00', 1, '2026-11-25 00:10:00'),
            (1, 3, '/m/Passed', '2026-11-25 00:00:00', 1, '2026-11-24 23:59:00')");
    }

    public function testATimeFartherAheadThanAnyWaitIsDueAndOneWithinTheWaitsIsNot(): void
    {
        $due = (new MediaServerOwedReadRepository($this->main, $this->factory, $this->logger))->due('2026-11-25 00:00:00');

        self::assertTrue($due->isSuccess(), $due->getMessage());
        self::assertSame(['/m/Passed', '/m/Ahead'], array_map(static fn(array $read): string => (string) $read['title_path'], $due->getValue()));
    }
}

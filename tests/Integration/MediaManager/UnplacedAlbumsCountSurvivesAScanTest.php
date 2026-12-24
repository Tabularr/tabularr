<?php

declare(strict_types=1);

namespace Tests\Integration\MediaManager;

use App\Core\Database\Changes\SharedCounts;
use App\Core\Models\Result;
use App\Library\Owed\OwedWorkLedger;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Library\BootsTheAppOnItsOwnRoot;

/**
 * The stored count of Unplaced Albums reads the owed reads of the media managers from the ledger of
 * owed work, which every library scan writes for reasons of its own. Only a write of a media
 * manager's owed read makes the count stale, so a page after a scan reads the stored count.
 */
final class UnplacedAlbumsCountSurvivesAScanTest extends TestCase
{
    use BootsTheAppOnItsOwnRoot;

    protected function setUp(): void
    {
        $this->bootTheApp('unplaced-albums-count');
        $db = $this->appDb();
        self::assertTrue($db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'lidarr-1', 'Lidarr', 'lidarr')"));
        self::assertTrue($db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Album', '/music/Artist/Album', 'album', 'now', 'now'), (2, 'Other', '/music/Artist/Other', 'album', 'now', 'now')"));
    }

    protected function tearDown(): void
    {
        $this->shutDownTheApp();
        parent::tearDown();
    }

    public function testOnlyAMediaManagersOwedReadMakesTheCountStale(): void
    {
        $counted = 0;
        $count = function () use (&$counted): int {
            return $this->service(SharedCounts::class)->remember('unanswered-albums-test', function () use (&$counted): Result {
                $counted++;

                return $this->service(MediaManagerSatelliteRepository::class)->countUnansweredAlbumTitles('/music', 1);
            })->getValue();
        };
        self::assertSame(2, $count());
        self::assertSame(2, $count());
        self::assertSame(1, $counted, 'The second page reads the stored count.');

        // What every library scan writes and settles, and what a scan that found files writes.
        foreach ([OwedWorkLedger::CANONICAL_MERGE, OwedWorkLedger::TITLE_MERGE, OwedWorkLedger::TITLE_READ, OwedWorkLedger::PROVIDER_FETCH, OwedWorkLedger::MEDIA_SERVER_READ] as $reason) {
            $this->write("INSERT INTO scan_owed_work_items (reason, subject_id, subject_path, written_at, written_seq) VALUES ('{$reason}', 1, '/music/Artist/Album', 'now', 1)");
            $this->write("UPDATE scan_owed_work_items SET attempts = attempts + 1 WHERE reason = '{$reason}'");
            $this->write("DELETE FROM scan_owed_work_items WHERE reason = '{$reason}'");
            self::assertSame(2, $count(), $reason);
        }
        self::assertSame(1, $counted, 'A write for another reason leaves the stored count as it is.');

        $owed = "INSERT INTO scan_owed_work_items (reason, subject_path, written_at, written_seq) VALUES ('" . OwedWorkLedger::MEDIA_MANAGER_READ . "', '/music/Artist/Album', 'now', 1)";
        foreach ([[$owed, 1], ["UPDATE scan_owed_work_items SET attempts = 1", 2], ['UPDATE scan_owed_work_items SET attempts = 0', 1], ['DELETE FROM scan_owed_work_items', 2]] as $write => [$sql, $albums]) {
            $this->write($sql);
            self::assertSame($albums, $count(), 'An album whose read is owed and not made yet does not count.');
            self::assertSame($write + 2, $counted);
        }
    }

    private function write(string $sql): void
    {
        self::assertTrue($this->appDb()->exec($sql), $this->appDb()->lastErrorMsg());
    }
}

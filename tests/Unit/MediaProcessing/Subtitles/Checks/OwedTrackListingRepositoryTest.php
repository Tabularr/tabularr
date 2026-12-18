<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Checks;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Library\Owed\OwedWorkLedger;
use App\MediaProcessing\Subtitles\Checks\OwedTrackListingRepository;
use PHPUnit\Framework\TestCase;

final class OwedTrackListingRepositoryTest extends TestCase
{
    private SqliteConnection $db;
    private OwedTrackListingRepository $owed;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec("ATTACH DATABASE ':memory:' AS runtime");
        (new RuntimeSchema())->ensure($this->db);
        foreach (\App\Core\Database\Schema\CurrentSchema::owedWorkStatements() as $sql) {
            $this->db->exec($sql);
        }
        $this->db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, deleted_at TEXT)');
        $this->db->exec("INSERT INTO media_files (id, deleted_at) VALUES (1, NULL), (2, NULL), (3, '2026-11-29 10:00:00'), (4, NULL)");
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->owed = new OwedTrackListingRepository($main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory(), new OwedWorkLedger($main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory()));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** Only live videos are owed, and a video owed twice has one row. */
    public function testOnlyLiveVideosAreOwedOnce(): void
    {
        self::assertTrue($this->owed->owe([1, 2, 3, 1])->isSuccess());
        self::assertTrue($this->owed->owe([2])->isSuccess());

        self::assertSame(2, $this->db->querySingle("SELECT COUNT(*) FROM scan_owed_work_items WHERE reason = 'subtitle-track-listing'"));
    }

    /** Taking some videos leaves the others owed, and a taken video is not taken again. */
    public function testTakingTheseLeavesTheOthersOwed(): void
    {
        self::assertTrue($this->owed->owe([1, 2, 4])->isSuccess());

        self::assertSame([2], $this->owed->take([2, 3])->getValue());
        self::assertSame([], $this->owed->take([2])->getValue());
        $all = $this->owed->take()->getValue();
        sort($all);
        self::assertSame([1, 4], $all);
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM scan_owed_work_items WHERE reason = 'subtitle-track-listing'"));
    }

    /** A video that is gone since it was owed is dropped, not taken. */
    public function testAVideoGoneSinceIsDropped(): void
    {
        self::assertTrue($this->owed->owe([1, 4])->isSuccess());
        $this->db->exec("UPDATE media_files SET deleted_at = '2026-11-29 11:00:00' WHERE id = 4");

        self::assertSame([1], $this->owed->take()->getValue());
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM scan_owed_work_items WHERE reason = 'subtitle-track-listing'"));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Files;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Library\Files\FileHistoryStorageRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/** Exercises history measurements against SQLite and the current table and index definitions. */
final class FileHistoryStorageRepositoryTest extends TestCase
{
    use AssertsResults;

    private SqliteConnection $db;
    private FileHistoryStorageRepository $repository;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $this->repository = new FileHistoryStorageRepository($main, new SqliteRunnerFactory(), $logger, new ResultHandler($logger));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testHistoryCountsAndValueBytesExcludeLiveRowsAndCountIndexValues(): void
    {
        $this->insertFile('/live.mkv', null, null, null);
        $this->insertFile('/café.mkv', '2026-10-28 12:00:00', 'missing', "\x00\xff\x00");
        $this->insertFile('/gone.mkv', '2026-10-28 13:00:00', null, null);

        $usage = self::assertSucceeded($this->repository->measure());

        self::assertSame(3, $usage->totalCount);
        self::assertSame(2, $usage->historyCount);
        // Two paths use 10 and 9 UTF-8 bytes. Integer file sizes represent media bytes, not database bytes.
        self::assertSame(19 + 16 + 6 + 3 + 38 + 7 + 38, $usage->rowValueBytes);
        self::assertSame(19 + 38, $usage->indexValueBytes);
        self::assertSame(127 + 57 + 350, $usage->estimatedBytes());
        self::assertEqualsWithDelta(200 / 3, $usage->sharePercent(), 0.00001);
    }

    public function testAnEmptyDatabaseHasNoHistoryOrSize(): void
    {
        $usage = self::assertSucceeded($this->repository->measure());

        self::assertSame(0, $usage->totalCount);
        self::assertSame(0, $usage->historyCount);
        self::assertSame(0, $usage->rowValueBytes);
        self::assertSame(0, $usage->indexValueBytes);
        self::assertSame(0, $usage->estimatedBytes());
        self::assertSame(0.0, $usage->sharePercent());
    }

    public function testMeasurementsReadNewRowsOnTheSameRepository(): void
    {
        $this->insertFile('/live.mkv', null, null, null);
        $before = self::assertSucceeded($this->repository->measure());
        self::assertSame(1, $before->totalCount);
        self::assertSame(0, $before->historyCount);
        self::assertSame(0, $before->estimatedBytes());

        $this->insertFile('/gone.mkv', '2026-10-28 12:00:00', 'missing', null);
        $after = self::assertSucceeded($this->repository->measure());
        self::assertSame(2, $after->totalCount);
        self::assertSame(1, $after->historyCount);
        self::assertSame(50.0, $after->sharePercent());
        self::assertGreaterThan(0, $after->estimatedBytes());
    }

    public function testTheIndexEstimateCoversEveryHistoryBearingIndex(): void
    {
        $indexes = $this->db->querySingle(
            "SELECT group_concat(name, ',') FROM
             (SELECT name FROM sqlite_schema WHERE type = 'index' AND tbl_name = 'media_files'
                 AND sql IS NOT NULL AND sql NOT LIKE '%WHERE deleted_at IS NULL' ORDER BY name)",
        );
        self::assertSame('idx_media_files_deleted_at,idx_media_files_edge_replaced,idx_media_files_media_item_id,idx_media_files_path_range', $indexes);
        self::assertSame('edge_hash,file_size', $this->db->querySingle("SELECT group_concat(name) FROM pragma_index_info('idx_media_files_edge_replaced')"));
        self::assertSame('deleted_at', $this->db->querySingle("SELECT group_concat(name) FROM pragma_index_info('idx_media_files_deleted_at')"));
        self::assertSame('media_item_id', $this->db->querySingle("SELECT group_concat(name) FROM pragma_index_info('idx_media_files_media_item_id')"));
        self::assertSame('file_path', $this->db->querySingle("SELECT group_concat(name) FROM pragma_index_info('idx_media_files_path_range')"));
        $liveOnly = $this->db->querySingle(
            "SELECT COUNT(*) FROM sqlite_schema WHERE type = 'index' AND tbl_name = 'media_files'
             AND sql LIKE '%WHERE deleted_at IS NULL'",
        );
        self::assertSame(17, $liveOnly);
    }

    public function testAQueryFailureDoesNotBecomeAnEmptyMeasurement(): void
    {
        $this->db->exec('DROP TABLE media_files');
        $result = $this->repository->measure();
        self::assertTrue($result->isFailure());
        self::assertTrue($result->isHandled());
    }

    /** Inserts a file with nullable history values and a media size larger than its database record. */
    private function insertFile(string $path, ?string $deletedAt, ?string $reason, ?string $hash): void
    {
        $stmt = $this->db->prepare(
            "INSERT INTO media_files (file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at, deleted_reason, edge_hash)
             VALUES (:path, 'file.mkv', 'mkv', 9000000000, 1793200000, '2026-10-28 00:00:00', :deleted_at, :reason, :hash)",
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->bindValue(':deleted_at', $deletedAt, $deletedAt === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->bindValue(':reason', $reason, $reason === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->bindValue(':hash', $hash, $hash === null ? SQLITE3_NULL : SQLITE3_BLOB);
        $result = $stmt->execute();
        self::assertNotFalse($result);
        $result->finalize();
        $stmt->close();
    }
}

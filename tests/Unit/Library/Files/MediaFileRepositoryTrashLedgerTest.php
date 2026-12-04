<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Files;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\VolumeIdentity;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Library\Files\DeleteReason;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Files\TrashRemovalReason;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The durable trash ledger's two repository-side halves, against a real database built by
 * the production {@see SchemaMigrator}. The behavior lives entirely in the SQL.
 *
 *  - Writing. A re-trash of a row that was previously restored or expired must clear
 *    the marking, or a file that is demonstrably in the trash right now stays filed under
 *    "no longer restorable" and disappears from every restore surface.
 *  - Reading. {@see MediaFileRepository::findFileById()} feeds `TrashSourceResolver`,
 *    `FileRestoreService`, `PlayableFileLocator` and the history presenter. A marked row
 *    must reach all of them as a row with no trash copy, which is what row DELETION used
 *    to guarantee and the join guard now guarantees instead.
 */
final class MediaFileRepositoryTrashLedgerTest extends TestCase
{
    use \Tests\Support\AssertsResults;
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private string $now = '2026-09-01 12:00:00';

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('repo-trash');
    }

    public function testSoftDeletingWithATrashPathRecordsALivePointer(): void
    {
        $db = $this->freshDb();
        $id = $this->insertFile($db, $this->tempDir . '/Show/ep.mkv');

        self::assertSucceeded($this->lifecycleRepo()->softDeleteFile($id, $this->now, DeleteReason::TRASHED, '/trash/ep.mkv'));

        $row = $this->ledgerRow($db, $id);
        self::assertNotNull($row);
        self::assertSame('/trash/ep.mkv', $row['trashed_path']);
        self::assertNull($row['deleted_at']);
        self::assertNull($row['deleted_reason']);
    }

    /**
     * The entry records the volume the copy's folder is on, read when the copy lands there, so
     * a later answer at the same path from another volume is not taken for this one. A path
     * whose folder does not exist records none.
     */
    public function testSoftDeletingRecordsTheVolumeTheCopyWentTo(): void
    {
        $db = $this->freshDb();
        $id = $this->insertFile($db, $this->tempDir . '/Show/ep.mkv');
        $other = $this->insertFile($db, $this->tempDir . '/Show/other.mkv');
        mkdir($this->tempDir . '/.trash');

        self::assertSucceeded($this->lifecycleRepo()->softDeleteFile($id, $this->now, DeleteReason::TRASHED, $this->tempDir . '/.trash/ep.mkv'));
        self::assertSucceeded($this->lifecycleRepo()->softDeleteFile($other, $this->now, DeleteReason::TRASHED, '/nowhere/.trash/other.mkv'));

        $recorded = $this->ledgerRow($db, $id);
        $unknown = $this->ledgerRow($db, $other);
        self::assertNotNull($recorded);
        self::assertNotNull($unknown);
        self::assertSame((new VolumeIdentity())->of($this->tempDir . '/.trash'), $recorded['trash_volume']);
        self::assertNull($unknown['trash_volume']);
    }

    /**
     *  The upsert's marking reset. Since a ledger row now survives its copy, the row being
     * re-trashed is very often one that was marked restored or expired earlier, and a
     * stale marking there is worse than a stale pointer used to be: it hides a file that IS
     * recoverable.
     */
    public function testReTrashingARemovedRowClearsTheMarking(): void
    {
        $db = $this->freshDb();
        $id = $this->insertFile($db, $this->tempDir . '/Show/ep.mkv');
        $lifecycleRepo = $this->lifecycleRepo();

        self::assertSucceeded($lifecycleRepo->softDeleteFile($id, $this->now, DeleteReason::TRASHED, '/trash/first.mkv'));
        $this->markRemoved($db, $id, TrashRemovalReason::RESTORED);
        self::assertNotNull($this->ledgerRow($db, $id)['deleted_at'] ?? null, 'fixture precondition');

        self::assertSucceeded($lifecycleRepo->softDeleteFile($id, $this->now, DeleteReason::TRASHED, '/trash/second.mkv'));

        $row = $this->ledgerRow($db, $id);
        self::assertNotNull($row);
        self::assertSame('/trash/second.mkv', $row['trashed_path'], 'The newest destination wins.');
        self::assertNull($row['deleted_at'], 'A file back in the trash is not "no longer restorable".');
        self::assertNull($row['deleted_reason']);
    }

    /** The read-path guard, at the query every restore surface is fed by. */
    public function testFindFileByIdSurfacesALivePointer(): void
    {
        $db = $this->freshDb();
        $id = $this->insertFile($db, $this->tempDir . '/Show/ep.mkv');
        $repo = $this->repo();
        $lifecycleRepo = $this->lifecycleRepo();
        self::assertSucceeded($lifecycleRepo->softDeleteFile($id, $this->now, DeleteReason::TRASHED, '/trash/ep.mkv'));

        $file = $repo->findFileById($id)->getValue();

        self::assertNotNull($file);
        self::assertSame('/trash/ep.mkv', $file->trashedPath);
    }

    public function testFindFileByIdHidesARemovedPointer(): void
    {
        $db = $this->freshDb();
        $id = $this->insertFile($db, $this->tempDir . '/Show/ep.mkv');
        $repo = $this->repo();
        $lifecycleRepo = $this->lifecycleRepo();
        self::assertSucceeded($lifecycleRepo->softDeleteFile($id, $this->now, DeleteReason::TRASHED, '/trash/ep.mkv'));
        $this->markRemoved($db, $id, TrashRemovalReason::EXPIRED);

        $file = $repo->findFileById($id)->getValue();

        self::assertNotNull($file, 'The media_files row itself is untouched — only the pointer is hidden.');
        self::assertSame(
            '',
            (string) $file->trashedPath,
            'A removed row must read exactly as a row that never had a trash copy.',
        );

        // …and the row is still in the ledger, which is what the Trash page reads.
        self::assertNotNull($this->ledgerRow($db, $id));
    }

    // Fixture plumbing

    /** @return array{trashed_path: string, deleted_at: ?string, deleted_reason: ?string, trash_volume: ?string}|null */
    private function ledgerRow(SqliteConnection $db, int $mediaFileId): ?array
    {
        $result = $db->query(
            'SELECT trashed_path, deleted_at, deleted_reason, trash_volume
             FROM media_file_trash_entries WHERE media_file_id = ' . $mediaFileId,
        );
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_ASSOC);
        $result->finalize();
        if (!is_array($row)) {
            return null;
        }

        return [
            'trashed_path' => RowCast::string($row['trashed_path'] ?? null),
            'deleted_at' => RowCast::nullableString($row['deleted_at'] ?? null),
            'deleted_reason' => RowCast::nullableString($row['deleted_reason'] ?? null),
            'trash_volume' => RowCast::nullableString($row['trash_volume'] ?? null),
        ];
    }

    /** Stands in for the sweeper or a restore having marked the row. */
    private function markRemoved(SqliteConnection $db, int $mediaFileId, string $reason): void
    {
        $db->exec(
            "UPDATE media_file_trash_entries
                SET deleted_at = '2026-09-01 13:00:00', deleted_reason = '{$reason}'
              WHERE media_file_id = {$mediaFileId}",
        );
    }

    private function insertFile(SqliteConnection $db, string $path): int
    {
        $stmt = $db->prepare(
            'INSERT INTO media_files
                (media_item_id, library_id, file_path, filename, file_extension, file_size,
                 edge_hash, file_mtime, created_at)
             VALUES (NULL, NULL, :path, :fn, :ext, 1024, NULL, 1700000000, :now)',
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->bindValue(':fn', basename($path), SQLITE3_TEXT);
        $stmt->bindValue(':ext', strtolower((string) pathinfo($path, PATHINFO_EXTENSION)), SQLITE3_TEXT);
        $stmt->bindValue(':now', $this->now, SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());

        return (int) $db->lastInsertRowID();
    }

    private function freshDb(): SqliteConnection
    {
        $db = $this->createMainDatabase()->getDb();

        $taskDb = self::createStub(RuntimeDatabase::class);
        $taskDb->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        (new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->createMainDatabase(),
            self::createStub(LoggerInterface::class),
            $taskDb,
            $cacheDb,
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();

        return $db;
    }

    private function repo(): MediaFileRepository
    {
        $mainDatabase = $this->createMainDatabase();
        $logger = self::createStub(LoggerInterface::class);
        $runnerFactory = new SqliteRunnerFactory();

        return new MediaFileRepository(
            $mainDatabase,
            $logger,
            $runnerFactory,
        );
    }

    private function lifecycleRepo(): MediaFileLifecycleRepository
    {
        $mainDatabase = $this->createMainDatabase();
        $logger = self::createStub(LoggerInterface::class);
        $runnerFactory = new SqliteRunnerFactory();

        return new MediaFileLifecycleRepository(
            $mainDatabase,
            $logger,
            $runnerFactory,
            new MediaWriteTransaction($mainDatabase, $logger, $runnerFactory),
            new MediaFileRepository($mainDatabase, $logger, $runnerFactory),
        );
    }

    private function createMainDatabase(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);


        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
    }
}

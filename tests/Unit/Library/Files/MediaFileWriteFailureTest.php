<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Files;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationLock;
use App\Core\Database\Migration\MigrationState;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Library\Files\DeleteReason;
use App\Library\Files\LiveFileSnapshotRepository;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRemovalRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\ValueObjects\TitleMetadata;
use PHPUnit\Framework\TestCase;
use SQLite3;
use Tests\Support\AssertsResults;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\SeedsMediaTableRows;

/** Pins file transitions, scoped reads, and failure outcomes against a migrated temporary database. */
final class MediaFileWriteFailureTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;
    use SeedsMediaTableRows;

    private const string NOW = '2026-10-06 12:00:00';
    private string $root;
    private SqliteConnection $db;
    private MainDatabase $main;
    private SpyLogger $logger;
    private MediaFileRepository $files;
    private MediaFileLifecycleRepository $lifecycle;
    private MediaFileRemovalRepository $removal;
    private LiveFileSnapshotRepository $snapshots;

    protected function setUp(): void
    {
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('file-repositories-coverage'));
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->root);
        $this->logger = new SpyLogger();
        $this->main = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, $this->logger);
        $this->db = $this->main->getDb();
        (new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->main,
            $this->logger,
            new RuntimeDatabase($this->logger, $this->root),
            new CacheSchema($this->logger),
            new MigrationState($this->root . '/migration.json'),
            new MigrationLock($this->root . '/migration.lock'),
        ))->migrate();
        $factory = new SqliteRunnerFactory();
        $this->files = new MediaFileRepository($this->main, $this->logger, $factory);
        $this->lifecycle = new MediaFileLifecycleRepository(
            $this->main,
            $this->logger,
            $factory,
            new MediaWriteTransaction($this->main, $this->logger, $factory),
            $this->files,
        );
        $this->removal = new MediaFileRemovalRepository($this->main, $this->logger, $factory);
        $this->snapshots = new LiveFileSnapshotRepository($this->main, $this->logger, $factory);
        $this->seedTitle(1, 'Example', $this->root . '/Library/Example');
        $this->seedFile(1, 1, $this->root . '/Library/Example/episode.mkv');
        $this->insert('libraries', ['id' => 1, 'name' => 'First']);
        $this->insert('library_paths', ['library_id' => 1, 'path' => $this->root . '/Library']);
    }

    protected function tearDown(): void
    {
        $this->db->setAuthorizer(null);
        $this->db->close();
    }

    /** Denies one SQLite operation while every other statement uses the real database. */
    private function deny(int $action, string $table): void
    {
        $this->db->setAuthorizer(static fn(int $op, ?string $target): int => $op === $action && $target === $table ? SQLite3::DENY : SQLite3::OK);
    }

    public function testProbeRelinkExecutionFailureReturnsFailure(): void
    {
        $this->seedTitle(2, 'Other', $this->root . '/Other');
        $this->db->exec("CREATE TRIGGER refuse_update BEFORE UPDATE ON media_files BEGIN SELECT RAISE(ABORT, 'update refused'); END");
        $result = $this->lifecycle->relinkMediaFileItem(1, 20);
        self::assertSame([true, 10], [$result->isFailure(), $this->db->querySingle('SELECT media_item_id FROM media_files WHERE id = 1')]);
    }

    public function testProbePathRemovalExecutionFailureReturnsFailure(): void
    {
        $this->db->exec("CREATE TRIGGER refuse_update BEFORE UPDATE ON media_files BEGIN SELECT RAISE(ABORT, 'update refused'); END");
        $result = $this->removal->softDeleteFilesUnderPath($this->root . '/Library', self::NOW, DeleteReason::LIBRARY_PATH_DELETED);
        self::assertSame([true, null], [$result->isFailure(), $this->db->querySingle('SELECT deleted_at FROM media_files WHERE id = 1')]);
    }

    public function testProbeTrashRestoreExecutionFailureReturnsFailure(): void
    {
        $this->db->exec("UPDATE media_files SET deleted_at = '2026-10-05 12:00:00', deleted_reason = 'trashed' WHERE id = 1");
        $this->db->exec("CREATE TRIGGER refuse_update BEFORE UPDATE ON media_files BEGIN SELECT RAISE(ABORT, 'update refused'); END");
        $result = $this->lifecycle->restoreTrashedVersion(1, self::NOW);
        self::assertSame([true, '2026-10-05 12:00:00'], [$result->isFailure(), $this->db->querySingle('SELECT deleted_at FROM media_files WHERE id = 1')]);
    }

    public function testProbeMoveInsertFailureDoesNotRetireSource(): void
    {
        $destination = $this->root . '/destination.mkv';
        file_put_contents($destination, 'moved');
        $this->deny(SQLite3::INSERT, 'media_files');
        $result = $this->lifecycle->recordFileMoved(1, $destination, self::NOW, static fn(): ?string => null);
        self::assertSame([false, null], [$result['ok'], $this->db->querySingle('SELECT deleted_at FROM media_files WHERE id = 1')]);
    }

    /** A refused soft delete reports failure and leaves the live row unchanged. */
    public function testSoftDeleteRefusesTheUpdate(): void
    {
        $this->db->exec("CREATE TRIGGER refuse_write BEFORE UPDATE ON media_files BEGIN SELECT RAISE(ABORT, 'write refused'); END");
        $result = $this->lifecycle->softDeleteFile(1, self::NOW, DeleteReason::TRASHED);
        self::assertTrue($result->isDatabaseFailure());
        self::assertNull($this->db->querySingle('SELECT deleted_at FROM media_files WHERE id = 1'));
    }

    /** A refused trash path rolls back the preceding soft delete. */
    public function testTrashPathRefusalKeepsTheFileLive(): void
    {
        $this->db->exec("CREATE TRIGGER refuse_write BEFORE INSERT ON media_file_trash_entries BEGIN SELECT RAISE(ABORT, 'write refused'); END");
        $result = $this->lifecycle->softDeleteFile(1, self::NOW, DeleteReason::TRASHED, $this->root . '/trash.mkv');
        self::assertTrue($result->isDatabaseFailure());
        self::assertNull($this->db->querySingle('SELECT deleted_at FROM media_files WHERE id = 1'));
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM media_file_trash_entries'));
    }

    /** A refused trash removal rolls back the restore and the successor retirement. */
    public function testTrashRemovalRefusalRollsBackBothVersions(): void
    {
        $this->db->exec("UPDATE media_files SET deleted_at = '2026-10-05 12:00:00', deleted_reason = 'trashed' WHERE id = 1");
        $this->insert('media_file_trash_entries', ['media_file_id' => 1, 'trashed_path' => $this->root . '/trash.mkv']);
        $this->seedFile(2, 1, $this->root . '/Library/Example/episode.mkv');
        $this->db->exec("CREATE TRIGGER refuse_write BEFORE UPDATE ON media_file_trash_entries BEGIN SELECT RAISE(ABORT, 'write refused'); END");
        $result = $this->lifecycle->restoreTrashedVersion(1, self::NOW, 2, $this->root . '/successor.mkv');
        self::assertTrue($result->isDatabaseFailure());
        self::assertSame('2026-10-05 12:00:00', $this->db->querySingle('SELECT deleted_at FROM media_files WHERE id = 1'));
        self::assertNull($this->db->querySingle('SELECT deleted_at FROM media_files WHERE id = 2'));
        self::assertNull($this->db->querySingle('SELECT deleted_at FROM media_file_trash_entries WHERE media_file_id = 1'));
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM media_file_trash_entries'));
    }

    /** A refused missing-file restore returns no restored id. */
    public function testMissingRestoreRefusalKeepsTheDeletedRow(): void
    {
        $stmt = $this->db->prepare("UPDATE media_files SET deleted_at = :now, deleted_reason = 'missing', edge_hash = :hash WHERE id = 1");
        self::assertNotFalse($stmt);
        $stmt->bindValue(':now', self::NOW);
        $stmt->bindValue(':hash', 'fingerprint', SQLITE3_BLOB);
        $result = $stmt->execute();
        self::assertNotFalse($result);
        $result->finalize();
        $stmt->close();
        $this->db->exec("CREATE TRIGGER refuse_write BEFORE UPDATE ON media_files BEGIN SELECT RAISE(ABORT, 'write refused'); END");
        self::assertTrue($this->lifecycle->tryRestoreDeletedFile($this->root . '/Library/Example/episode.mkv', 1024, 1, 'fingerprint')->isFailure());
        self::assertSame(self::NOW, $this->db->querySingle('SELECT deleted_at FROM media_files WHERE id = 1'));
    }

    /** A refused file insert never exposes the previous insertion's id. */
    public function testFileInsertRefusalReturnsFailure(): void
    {
        $this->db->exec("CREATE TRIGGER refuse_write BEFORE INSERT ON media_files BEGIN SELECT RAISE(ABORT, 'write refused'); END");
        $result = $this->lifecycle->insertMediaFile(10, $this->root . '/new.mkv', 'new.mkv', 'mkv', 1, null, 1, self::NOW);
        self::assertTrue($result->isDatabaseFailure());
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM media_files'));
    }

    /** A refused processed-file insert rolls back its source and trash entry. */
    public function testProcessedInsertRefusalKeepsTheSourceLive(): void
    {
        $destination = $this->root . '/processed.mkv';
        file_put_contents($destination, 'processed');
        $this->db->exec("CREATE TRIGGER refuse_write BEFORE INSERT ON media_files BEGIN SELECT RAISE(ABORT, 'write refused'); END");
        self::assertNull($this->lifecycle->replaceProcessedFile($this->root . '/Library/Example/episode.mkv', $destination, DeleteReason::PROCESSED, self::NOW, null, 1, $this->root . '/trash.mkv'));
        self::assertNull($this->db->querySingle('SELECT deleted_at FROM media_files WHERE id = 1'));
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM media_file_trash_entries'));
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM media_files'));
    }

    /** A refused destination insert rolls back the move's source retirement. */
    public function testMoveInsertTriggerKeepsTheSourceLive(): void
    {
        $destination = $this->root . '/moved.mkv';
        file_put_contents($destination, 'moved');
        $this->db->exec("CREATE TRIGGER refuse_write BEFORE INSERT ON media_files BEGIN SELECT RAISE(ABORT, 'write refused'); END");
        $result = $this->lifecycle->recordFileMoved(1, $destination, self::NOW, static fn(): ?string => null);
        self::assertFalse($result['ok']);
        self::assertNull($this->db->querySingle('SELECT deleted_at FROM media_files WHERE id = 1'));
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM media_files'));
    }

    /** A refused duplicate retirement reports no successful purge candidates. */
    public function testDedupeRefusalKeepsBothLiveRows(): void
    {
        $this->seedFile(2, 1, $this->root . '/Library/Example/episode.mkv');
        $this->db->exec("CREATE TRIGGER refuse_write BEFORE UPDATE ON media_files BEGIN SELECT RAISE(ABORT, 'write refused'); END");
        $result = $this->removal->dedupeLiveRowsForPath($this->root . '/Library/Example/episode.mkv', self::NOW);
        self::assertTrue($result->isDatabaseFailure());
        self::assertSame(2, $this->db->querySingle('SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL'));
    }

    /** A refused later snapshot chunk rolls back the earlier chunk. */
    public function testMissingPathRefusalRollsBackEveryChunk(): void
    {
        $paths = [$this->root . '/Library/Example/episode.mkv'];
        for ($id = 2; $id <= 501; $id++) {
            $path = $this->root . '/Library/Example/' . $id . '.mkv';
            $this->seedFile($id, 1, $path);
            $paths[] = $path;
        }
        $this->db->exec("CREATE TRIGGER refuse_write BEFORE UPDATE ON media_files WHEN OLD.id = 501 BEGIN SELECT RAISE(ABORT, 'write refused'); END");
        $result = $this->snapshots->markMissingLivePathsDeleted($paths, self::NOW);
        self::assertTrue($result->isDatabaseFailure());
        self::assertSame(501, $this->db->querySingle('SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL'));
    }

    /** A refused title creation never returns another title's id. */
    public function testTitleInsertRefusalReturnsFailure(): void
    {
        $this->db->exec("CREATE TRIGGER refuse_write BEFORE INSERT ON media_titles BEGIN SELECT RAISE(ABORT, 'write refused'); END");
        $identity = new MediaIdentityRepository($this->main, $this->logger, new SqliteRunnerFactory());
        $result = $identity->createTitle(new TitleMetadata($this->root . '/Other', 'Other', null, null, null), self::NOW);
        self::assertTrue($result->isDatabaseFailure());
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM media_titles'));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Files;

use App\Config\Config;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Library\Files\MediaFileRepository;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Tasks\User\Subtitles\RemoveNonEnglishSubtitles;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Self-write custody: {@see MediaFileRepository::findProducedFingerprintByPath()}.
 *
 * Driven against a real database built by the production {@see SchemaMigrator},
 * because the whole behavior lives in the SQL. Specifically in the EXISTS
 * against `media_file_events`, which is what distinguishes a row this app
 * PRODUCED from one a scan merely OBSERVED. That distinction is the safety
 * boundary of the custody feature (an observational row's fingerprint only
 * proves "unchanged since we last looked", which is not the same as "the writer
 * has exited"), so it is asserted here rather than mocked.
 */
final class MediaFileRepositoryCustodyTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private string $now = '2026-07-28 13:14:05';

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('repo-custody');
    }

    public function testAProducedRowYieldsItsRecordedFingerprint(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Show');
        $path = $this->tempDir . '/Show/ep [CMv1].mkv';

        $oldId = $this->insertFile($db, $itemId, $this->tempDir . '/Show/ep.mkv', 100, 1_700_000_000, deletedAt: $this->now);
        $newId = $this->insertFile($db, $itemId, $path, 4200, 1_785_269_645);
        $this->seedReplacementEvent($db, $oldId, $newId);

        $result = $this->repo()->findProducedFingerprintByPath($path);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['file_size' => 4200, 'file_mtime' => 1_785_269_645], $result->getValue());
    }

    /**
     * The boundary that keeps custody honest. A scanner-registered row carries a
     * fingerprint too, but nothing proves the writer that made those bytes has
     * exited. So it must NOT grant custody.
     */
    public function testAnObservedRowWithNoProductionEventGrantsNoCustody(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Show');
        $path = $this->tempDir . '/Show/scanned.mkv';
        $this->insertFile($db, $itemId, $path, 4200, 1_785_269_645);

        $result = $this->repo()->findProducedFingerprintByPath($path);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], $result->getValue(), 'a scan observing a file is not the app producing it');
    }

    /**
     * An event whose `new_media_file_id` is NULL is a disposition that changed
     * nothing at this path (or trashed it). Not a production.
     */
    public function testAnEventThatNamesNoOutputRowGrantsNoCustody(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Show');
        $path = $this->tempDir . '/Show/ep.mkv';
        $id = $this->insertFile($db, $itemId, $path, 4200, 1_785_269_645);

        self::assertTrue($db->exec("INSERT INTO jobs (id, task_key) VALUES (1, '" . TaskKeys::of(CleanSubtitleFiles::class) . "')"));
        self::assertTrue($db->exec(
            "INSERT INTO media_file_events (media_file_id, new_media_file_id, job_id, task_key, kind, created_at)
             VALUES ({$id}, NULL, 1, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'evaluated', '{$this->now}')",
        ));

        self::assertSame([], $this->repo()->findProducedFingerprintByPath($path)->getValue());
    }

    /** A superseded version is not what is on disk at that path any more. */
    public function testASoftDeletedProducedRowGrantsNoCustody(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Show');
        $path = $this->tempDir . '/Show/ep.mkv';

        $oldId = $this->insertFile($db, $itemId, $this->tempDir . '/Show/prior.mkv', 100, 1_700_000_000, deletedAt: $this->now);
        $deadId = $this->insertFile($db, $itemId, $path, 4200, 1_785_269_645, deletedAt: $this->now);
        $this->seedReplacementEvent($db, $oldId, $deadId);

        self::assertSame([], $this->repo()->findProducedFingerprintByPath($path)->getValue());
    }

    public function testAnUnknownPathGrantsNoCustody(): void
    {
        $this->freshDb();

        self::assertSame([], $this->repo()->findProducedFingerprintByPath($this->tempDir . '/nope.mkv')->getValue());
        self::assertSame([], $this->repo()->findProducedFingerprintByPath('')->getValue());
    }

    /**
     * A chain that rewrites the same path twice (rename disabled, so each version
     * reuses the filename) must answer with the NEWEST live generation. The older
     * one's fingerprint describes bytes that no longer exist.
     */
    public function testTheNewestLiveGenerationWinsWhenAPathWasProducedTwice(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Show');
        $path = $this->tempDir . '/Show/ep.mkv';

        $genOne = $this->insertFile($db, $itemId, $path, 100, 1_700_000_000, deletedAt: $this->now);
        $this->seedReplacementEvent($db, $genOne - 1 > 0 ? $genOne - 1 : $genOne, $genOne);

        $genTwo = $this->insertFile($db, $itemId, $path, 4200, 1_785_269_645);
        $this->seedReplacementEvent($db, $genOne, $genTwo);

        self::assertSame(
            ['file_size' => 4200, 'file_mtime' => 1_785_269_645],
            $this->repo()->findProducedFingerprintByPath($path)->getValue(),
        );
    }

    // Helpers

    /** The durable old-to-new edge TaskRunHistory writes when a task installs a replacement. */
    private function seedReplacementEvent(SqliteConnection $db, int $oldId, int $newId): void
    {
        self::assertTrue($db->exec("INSERT OR IGNORE INTO jobs (id, task_key) VALUES (23702, '" . TaskKeys::of(RemoveNonEnglishSubtitles::class) . "')"));
        $stmt = $db->prepare(
            'INSERT INTO media_file_events (media_file_id, new_media_file_id, job_id, task_key, kind, created_at)
             VALUES (:old, :new, 23702, :task, :status, :now)',
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':old', $oldId, SQLITE3_INTEGER);
        $stmt->bindValue(':new', $newId, SQLITE3_INTEGER);
        $stmt->bindValue(':task', TaskKeys::of(RemoveNonEnglishSubtitles::class), SQLITE3_TEXT);
        $stmt->bindValue(':status', 'success', SQLITE3_TEXT);
        $stmt->bindValue(':now', $this->now, SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());
    }

    private function insertFile(
        SqliteConnection $db,
        int     $itemId,
        string  $path,
        int     $size,
        int     $mtime,
        ?string $deletedAt = null,
    ): int {
        $stmt = $db->prepare(
            'INSERT INTO media_files
                (media_item_id, library_id, file_path, filename, file_extension, file_size,
                 edge_hash, file_mtime, created_at, deleted_at)
             VALUES (:item, NULL, :path, :fn, :ext, :size, NULL, :mtime, :now, :del)',
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':item', $itemId, SQLITE3_INTEGER);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->bindValue(':fn', basename($path), SQLITE3_TEXT);
        $stmt->bindValue(':ext', strtolower((string) pathinfo($path, PATHINFO_EXTENSION)), SQLITE3_TEXT);
        $stmt->bindValue(':size', $size, SQLITE3_INTEGER);
        $stmt->bindValue(':mtime', $mtime, SQLITE3_INTEGER);
        $stmt->bindValue(':now', $this->now, SQLITE3_TEXT);
        $stmt->bindValue(':del', $deletedAt, $deletedAt === null ? SQLITE3_NULL : SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());

        return (int) $db->lastInsertRowID();
    }

    private function seedChain(SqliteConnection $db, string $titlePath): int
    {
        $stmt = $db->prepare(
            'INSERT INTO media_titles (title, title_path, created_at, updated_at)
             VALUES (:title, :title_path, :now, :now)',
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':title', 'Title ' . basename($titlePath), SQLITE3_TEXT);
        $stmt->bindValue(':title_path', $titlePath, SQLITE3_TEXT);
        $stmt->bindValue(':now', $this->now, SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());
        $titleId = (int) $db->lastInsertRowID();

        $db->exec(
            "INSERT INTO media_items (media_title_id, created_at, updated_at)
             VALUES ({$titleId}, '{$this->now}', '{$this->now}')",
        );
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
        $cache = self::createStub(VersionedCache::class);
        $cache->method('bump')->willReturn(Result::success());

        return new MediaFileRepository(
            $mainDatabase,
            $logger,
            $runnerFactory,
        );
    }

    private function createMainDatabase(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);


        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
    }
}

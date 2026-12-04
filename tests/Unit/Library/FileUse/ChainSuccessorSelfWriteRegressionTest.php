<?php

declare(strict_types=1);

namespace Tests\Unit\Library\FileUse;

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
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\FileUse\FileUseInspector;
use App\Library\FileUse\FileUseState;
use App\Library\FileUse\Probes\DotSiblingProbe;
use App\Library\FileUse\Probes\MtimeRecencyProbe;
use App\Library\FileUse\WriterHandoverRegistry;
use App\Tasks\User\Subtitles\RemoveNonEnglishSubtitles;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileUse\CompletenessInspectors;
use Tests\Support\MigrationStates;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The production defect, reproduced end-to-end over the REAL probe stack: real
 * {@see MtimeRecencyProbe}, real {@see MediaFileRepository}, real database built
 * by the production {@see SchemaMigrator}, real file on disk.
 *
 * The observed sequence (2026-07-28, one webhook chain, one worker pid), where a
 * chain of tasks runs against a single file, serialized by the queue's per-path
 * lock:
 *
 * ```
 * 13:14:05.420  [FileInstaller] New version installed.                ← step N writes the file
 * 13:14:05.424  Processed replacement tracked old=1124630 new=1124631 ← produced row committed
 * 13:14:05.432  [TaskRunHistory] Event recorded.                      ← media_file_events committed
 * 13:14:05.585  Skipping. Modified 0s ago … (mtime)                  ← step N+1, 165ms later
 * 13:14:05.588  Completed: 0 checked, 1 skipped of 1.                 ← reported as SUCCESS
 * ```
 *
 * The writer was the app itself and it had finished. Because chains hand off in
 * milliseconds and the hot window is 120 seconds, every step after the first
 * mutating one was dead. Silently, since a skip finalizes as "Completed".
 *
 * These tests fail on the pre-custody probe and pass after it, and the second one
 * is what stops the fix from degenerating into "disable the check for hot files".
 */
final class ChainSuccessorSelfWriteRegressionTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private string $now = '2026-07-28 13:14:05';

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('chain-custody') . '/chain-custody';
        mkdir($this->tempDir . '/Movies', 0777, true);
    }

    /**
     * Step N+1 of a webhook chain, inspecting the file step N installed 0 seconds
     * ago. Before custody this returned InUse and the whole chain no-opped.
     */
    public function testTheFileAChainStepJustInstalledIsNotReportedInUse(): void
    {
        $db = $this->freshDb();
        $path = $this->installedFile('Home Team (2022) [CMv1].mkv', 'REWRITTEN');
        $this->recordProduction($db, $path);

        $verdict = $this->inspector()->inspect($path);

        self::assertSame(
            FileUseState::Free,
            $verdict->state,
            "the app must not treat its own finished install as somebody else's live write; "
            . 'verdict was: ' . $verdict->describe(),
        );
    }

    /**
     * The counterweight. An identical-looking hot file that the app did NOT produce
     *, a Servarr import still copying in, must still read InUse. Without this,
     * "fixing" the chain would just be switching the safety check off for every
     * recently-touched file.
     */
    public function testAHotFileWeDidNotProduceIsStillReportedInUse(): void
    {
        $this->freshDb();
        $path = $this->installedFile('Someone Elses Import.mkv', 'HALF WRITTEN');

        $verdict = $this->inspector()->inspect($path);

        self::assertSame(FileUseState::InUse, $verdict->state);
        self::assertStringContainsString('open for writing', $verdict->reason);
    }

    /**
     * Custody is granted by byte-identity, not by authorship alone: a file we
     * produced and something else has since appended to must go back to InUse.
     */
    public function testCustodyDoesNotSurviveAnExternalWriteAfterOurInstall(): void
    {
        $db = $this->freshDb();
        $path = $this->installedFile('Home Team (2022) [CMv1].mkv', 'REWRITTEN');
        $this->recordProduction($db, $path);

        // Somebody else appends after our install. The fingerprint no longer holds.
        file_put_contents($path, 'REWRITTEN plus an external append');
        clearstatcache(true, $path);

        self::assertSame(FileUseState::InUse, $this->inspector()->inspect($path)->state);
    }

    /**
     * Custody vetoes only the mtime probe's recency inference. It is not a blanket
     * "this file is free". An encoder temp file sitting beside our own fresh output
     * still wins, because something IS writing there.
     */
    public function testCustodyDoesNotMuteTheOtherProbes(): void
    {
        $db = $this->freshDb();
        $path = $this->installedFile('Home Team (2022) [CMv1].mkv', 'REWRITTEN');
        $this->recordProduction($db, $path);

        touch(dirname($path) . DIRECTORY_SEPARATOR . '.' . basename($path));

        $verdict = $this->inspector()->inspect($path);

        self::assertSame(FileUseState::InUse, $verdict->state);
        self::assertStringContainsString('encoder', $verdict->describe());
    }

    // Harness

    /** The real cost-ordered probe stack, minus the Tdarr probe (no HTTP in a unit test). */
    private function inspector(): FileUseInspector
    {
        return new FileUseInspector([
            // An unseeded handover registry: this chain's writer was the app, so
            // custody has to carry the whole case on its own.
            new MtimeRecencyProbe(
                $this->repo(),
                self::createStub(ResultHandler::class),
                new WriterHandoverRegistry(),
                self::createStub(LoggerInterface::class),
                CompletenessInspectors::silent(),
                $this->fileUseConfig(),
            ),
            new DotSiblingProbe($this->fileUseConfig()),
        ]);
    }

    private function fileUseConfig(): Config
    {
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturn(true);
        $config->method('settingString')->willReturn('.');

        return $config;
    }

    /** Write a real file and return its path. Mtime is "now", i.e. deep inside the hot window. */
    private function installedFile(string $filename, string $contents): string
    {
        $path = $this->tempDir . '/Movies/' . $filename;
        file_put_contents($path, $contents);
        clearstatcache(true, $path);

        return $path;
    }

    /**
     * The DB state a completed install leaves behind: a live `media_files` row whose
     * size/mtime were stat()'d from the installed file, plus the `media_file_events`
     * row naming it as the output of the task that produced it.
     */
    private function recordProduction(SqliteConnection $db, string $path): void
    {
        $itemId = $this->seedChain($db, $this->tempDir . '/Movies');
        $oldId = $this->insertFile($db, $itemId, $this->tempDir . '/Movies/prior.mkv', 100, 1_700_000_000, deletedAt: $this->now);
        $newId = $this->insertFile($db, $itemId, $path, (int) filesize($path), (int) filemtime($path));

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
        $stmt->bindValue(':title', 'Home Team', SQLITE3_TEXT);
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

<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Libraries;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Library\Libraries\LibraryFirstScans;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A walked root stamps the library paths at or under it once, and a library is pending while
 * any live path of it is unstamped and its folder holds something. A work folder is never
 * pending, because no scan fills it, and Purge Scanned Data clears the stamp again. A path has
 * started its first scan once a library scan recorded the start, which a file that a task
 * registered does not do.
 */
final class LibraryFirstScansTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir = '';

    private string $media = '';

    private ?MainDatabase $mainDatabase = null;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('library-first-scans');
        $this->media = $this->tempDir . '/media';
        $this->runMigration();
    }

    protected function tearDown(): void
    {
        $this->mainDatabase = null;
    }

    public function testANewLibraryIsPendingForItsOwnPathsAndForNoOthers(): void
    {
        $movies = $this->seedLibrary('movies', 'Movies', 'library', [$this->filled('Movies')]);
        $this->seedLibrary('series', 'Series', 'library', [$this->filled('Series')]);
        $this->stampAll($this->media . '/Series');

        self::assertSame([['id' => $movies, 'name' => 'Movies']], $this->pending([$this->media . '/Movies/Film (2020)/film.mkv']));
        self::assertSame([['id' => $movies, 'name' => 'Movies']], $this->pending([$this->media]));
        self::assertSame([], $this->pending([$this->media . '/Series/Show']));
        self::assertSame([['id' => $movies, 'name' => 'Movies']], $this->pending([]));
    }

    /** A work folder and a removed path never finished a first scan anyone waited for. */
    public function testTheLastStampedPathIsTheNewestOfALiveLibrary(): void
    {
        self::assertSame([], $this->firstScans()->lastStamped()->getValue());
        $this->seedLibrary('movies', 'Movies', 'library', [$this->filled('Movies')]);
        $this->seedLibrary('series', 'Series', 'library', [$this->filled('Series')]);
        $this->seedLibrary('incoming', 'Incoming', 'work_folder', [$this->filled('Incoming')]);
        $this->seedLibrary('gone', 'Gone', 'library', [$this->filled('Gone')]);
        foreach (['Movies' => '2026-11-20 10:00:00', 'Series' => '2026-11-19 10:00:00', 'Incoming' => '2026-11-21 10:00:00', 'Gone' => '2026-11-22 10:00:00'] as $folder => $stamp) {
            $this->db()->exec("UPDATE library_paths SET first_scanned_at = '" . $stamp . "' WHERE path = '" . $this->media . '/' . $folder . "'");
        }
        $this->db()->exec("UPDATE library_paths SET deleted_at = CURRENT_TIMESTAMP WHERE path LIKE '%/Gone'");

        self::assertSame(['path' => $this->media . '/Movies', 'stamped_at' => '2026-11-20 10:00:00'], $this->firstScans()->lastStamped()->getValue());
    }

    public function testAWalkStampsThePathsUnderItsRootOnce(): void
    {
        $archive = $this->tempDir . '/archive/Movies';
        $this->fill($archive);
        $movies = $this->seedLibrary('movies', 'Movies', 'library', [$this->filled('Movies'), $archive]);

        self::assertSame(1, $this->firstScans()->recordWalked([$this->media])->getValue());
        self::assertSame([['id' => $movies, 'name' => 'Movies']], $this->pending([]));
        $first = $this->stampOf($this->media . '/Movies');

        self::assertSame(1, $this->firstScans()->recordWalked([$archive, $this->media . '/Movies'])->getValue());
        self::assertSame([], $this->pending([]));
        self::assertSame($first, $this->stampOf($this->media . '/Movies'));
    }

    public function testAWalkBelowALibraryPathStampsNothing(): void
    {
        $this->seedLibrary('movies', 'Movies', 'library', [$this->filled('Movies')]);

        self::assertSame(0, $this->firstScans()->recordWalked([$this->media . '/Movies/Film (2020)'])->getValue());
        self::assertCount(1, $this->pending([]));
    }

    public function testAWorkFolderAndARemovedLibraryAreNeverPending(): void
    {
        $this->seedLibrary('downloads', 'downloads', 'work_folder', [$this->filled('downloads')]);
        $old = $this->seedLibrary('old', 'Old', 'library', [$this->filled('Old')]);
        $this->db()->exec("UPDATE libraries SET deleted_at = '2026-09-01 00:00:00' WHERE id = {$old}");

        self::assertSame([], $this->pending([]));
    }

    public function testALibraryWhoseFoldersAreEmptyOrMissingIsNeverPending(): void
    {
        $empty = $this->media . '/Trash';
        self::assertTrue(mkdir($empty, 0777, true));
        $this->seedLibrary('trash', 'Trash', 'library', [$empty]);
        $this->seedLibrary('gone', 'Gone', 'library', [$this->media . '/Gone']);

        self::assertSame([], $this->pending([]), 'An empty or missing folder holds nothing a scan has yet to read.');

        $this->fill($empty);
        self::assertCount(1, $this->pending([]), 'The first file to arrive makes the library wait for its first scan.');
    }

    public function testALibraryWithOneFilledUnstampedPathIsPending(): void
    {
        $empty = $this->media . '/Empty';
        self::assertTrue(mkdir($empty, 0777, true));
        $movies = $this->seedLibrary('movies', 'Movies', 'library', [$empty, $this->filled('Movies')]);

        self::assertSame([['id' => $movies, 'name' => 'Movies']], $this->pending([]));
    }

    public function testASilentShareIsNeverPending(): void
    {
        $this->seedLibrary('nas', 'NAS', 'library', ['//nas/media/Movies']);

        $firstScans = new LibraryFirstScans(
            $this->mainDatabase(),
            new SqliteRunnerFactory(),
            self::createStub(LoggerInterface::class),
            ProbeGuardFactory::silentShare('//nas/media'),
        );
        $result = $firstScans->pendingFor([]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], $result->getValue(), 'A share that gives no answer cannot show that a scan has anything to read.');
    }

    public function testForgettingALibraryClearsEveryPathOfItAndNoOther(): void
    {
        $movies = $this->seedLibrary('movies', 'Movies', 'library', [$this->filled('Movies'), $this->filled('Movies4K')]);
        $this->seedLibrary('series', 'Series', 'library', [$this->filled('Series')]);
        $this->stampAll($this->media);

        self::assertSame(2, $this->firstScans()->forgetLibrary($movies)->getValue());

        self::assertSame([['id' => $movies, 'name' => 'Movies']], $this->pending([]));
        self::assertNotNull($this->stampOf($this->media . '/Series'), 'Another library keeps its stamp.');
        self::assertSame(0, $this->firstScans()->forgetLibrary($movies)->getValue(), 'A second forget finds nothing stamped.');
    }

    public function testForgettingAPathClearsThePathsAtAboveAndUnderItOnly(): void
    {
        $this->seedLibrary('movies', 'Movies', 'library', [$this->filled('Movies')]);
        $this->seedLibrary('movies-extra', 'Movies Extra', 'library', [$this->filled('Movies Extra')]);
        $this->stampAll($this->media);

        self::assertSame(1, $this->firstScans()->forgetPath($this->media . '/Movies/Film (2020)')->getValue());

        self::assertNull($this->stampOf($this->media . '/Movies'), 'The library path above the purged folder is read anew.');
        self::assertNotNull($this->stampOf($this->media . '/Movies Extra'), 'A path that only shares a name prefix keeps its stamp.');
        self::assertSame(1, $this->firstScans()->forgetPath($this->media)->getValue(), 'A purge above a library path clears it too.');
    }

    /**
     * A path has not started its first scan while it holds no stamp and no library scan has
     * recorded that it indexed a file there. A file row that a task registered, live or
     * removed, starts nothing, because only a library scan records the start.
     */
    public function testAPathHasNotStartedItsFirstScanUntilALibraryScanRecordsIt(): void
    {
        $movies = $this->seedLibrary('movies', 'Movies', 'library', [$this->filled('Movies')]);
        $empty = $this->media . '/Empty';
        self::assertTrue(mkdir($empty, 0777, true));
        $this->seedLibrary('empty', 'Empty', 'library', [$empty]);
        $this->seedLibrary('series', 'Series', 'library', [$this->filled('Series')]);
        $this->seedLibrary('anime', 'Anime', 'library', [$this->filled('Anime')]);
        $this->seedLibrary('incoming', 'Incoming', 'work_folder', [$this->filled('Incoming')]);
        $this->stampAll($this->media . '/Series');
        $this->seedFileRow($this->media . '/Anime/Show/episode.mkv', deleted: true);
        $this->seedFileRow($this->media . '/Movies/Film (2020)/film.mkv');

        self::assertSame([
            ['library_id' => $movies + 3, 'name' => 'Anime', 'path' => $this->media . '/Anime'],
            ['library_id' => $movies + 1, 'name' => 'Empty', 'path' => $empty],
            ['library_id' => $movies, 'name' => 'Movies', 'path' => $this->media . '/Movies'],
        ], $this->notStarted(), 'A file that a task registered starts no first scan.');

        $moviesPath = $this->pathIdOf($this->media . '/Movies');
        self::assertSame(1, $this->firstScans()->recordStarted($moviesPath)->getValue());
        $started = $this->startOf($this->media . '/Movies');
        self::assertNotNull($started);
        self::assertSame(0, $this->firstScans()->recordStarted($moviesPath)->getValue(), 'A path that has started keeps the time it started.');
        self::assertSame(['Anime', 'Empty'], array_column($this->notStarted(), 'name'));
        self::assertNotNull($this->startOf($this->media . '/Series'), 'A walk that stamps a path records its start too.');
        self::assertSame(
            [$empty, $this->media . '/Anime', $this->media . '/Incoming'],
            array_column($this->firstScans()->unstartedPathIds()->getValue(), 'path'),
            'The paths a scan records starts on are those with no start, work folders among them.',
        );
    }

    /** Purge Scanned Data clears the recorded start with the stamp, so the library waits again. */
    public function testForgettingClearsTheRecordedStartWithTheStamp(): void
    {
        $movies = $this->seedLibrary('movies', 'Movies', 'library', [$this->filled('Movies')]);
        $this->seedLibrary('series', 'Series', 'library', [$this->filled('Series')]);
        self::assertSame(1, $this->firstScans()->recordStarted($this->pathIdOf($this->media . '/Movies'))->getValue());
        self::assertSame(1, $this->firstScans()->recordStarted($this->pathIdOf($this->media . '/Series'))->getValue());
        self::assertSame([], $this->notStarted());

        self::assertSame(1, $this->firstScans()->forgetLibrary($movies)->getValue(), 'A path with only a recorded start is cleared.');
        self::assertSame(['Movies'], array_column($this->notStarted(), 'name'));
        self::assertSame(1, $this->firstScans()->forgetPath($this->media . '/Series/Show')->getValue());
        self::assertSame(['Movies', 'Series'], array_column($this->notStarted(), 'name'));
    }

    public function testNamesAreJoinedAsOnePhrase(): void
    {
        self::assertSame('Movies', LibraryFirstScans::namesOf([['id' => 1, 'name' => 'Movies']]));
        self::assertSame('Anime, Movies, and Series', LibraryFirstScans::namesOf([
            ['id' => 1, 'name' => 'Anime'], ['id' => 2, 'name' => 'Movies'], ['id' => 3, 'name' => 'Series'],
        ]));
    }

    /**
     * @param list<string> $targets
     * @return list<array{id: int, name: string}>
     */
    private function pending(array $targets): array
    {
        $result = $this->firstScans()->pendingFor($targets);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /** @return list<array{library_id: int, name: string, path: string}> */
    private function notStarted(): array
    {
        $result = $this->firstScans()->notStartedPaths();
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    private function seedFileRow(string $path, bool $deleted = false): void
    {
        $stmt = $this->db()->prepare(
            'INSERT INTO media_files (file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at)'
            . " VALUES (:path, :name, 'mkv', 1, 1, CURRENT_TIMESTAMP, :deleted)",
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->bindValue(':name', basename($path), SQLITE3_TEXT);
        $stmt->bindValue(':deleted', $deleted ? '2026-11-27 10:00:00' : null, $deleted ? SQLITE3_TEXT : SQLITE3_NULL);
        self::assertNotFalse($stmt->execute());
    }

    private function stampAll(string $root): void
    {
        self::assertTrue($this->firstScans()->recordWalked([$root])->isSuccess());
    }

    private function startOf(string $path): mixed
    {
        $stmt = $this->db()->prepare('SELECT first_scan_started_at FROM library_paths WHERE path = :path');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $rows = $stmt->execute();
        self::assertNotFalse($rows);
        $row = $rows->fetchArray(SQLITE3_ASSOC);

        return is_array($row) ? $row['first_scan_started_at'] : null;
    }

    private function pathIdOf(string $path): int
    {
        $stmt = $this->db()->prepare('SELECT id FROM library_paths WHERE path = :path');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $rows = $stmt->execute();
        self::assertNotFalse($rows);
        $row = $rows->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($row);

        return \App\Core\Utils\Cast::toInt($row['id']);
    }

    private function stampOf(string $path): mixed
    {
        $stmt = $this->db()->prepare('SELECT first_scanned_at FROM library_paths WHERE path = :path');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $rows = $stmt->execute();
        self::assertNotFalse($rows);
        $row = $rows->fetchArray(SQLITE3_ASSOC);

        return is_array($row) ? $row['first_scanned_at'] : null;
    }

    /** A library folder under the media root holding one file, as a library a scan has yet to read does. */
    private function filled(string $name): string
    {
        $folder = $this->media . '/' . $name;
        $this->fill($folder);

        return $folder;
    }

    private function fill(string $folder): void
    {
        if (!is_dir($folder)) {
            self::assertTrue(mkdir($folder, 0777, true));
        }
        self::assertNotFalse(file_put_contents($folder . '/film.mkv', 'x'));
    }

    /** @param list<string> $paths */
    private function seedLibrary(string $key, string $name, string $kind, array $paths): int
    {
        $db = $this->db();
        $stmt = $db->prepare('INSERT INTO libraries (config_key, name, kind) VALUES (:key, :name, :kind)');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':key', $key, SQLITE3_TEXT);
        $stmt->bindValue(':name', $name, SQLITE3_TEXT);
        $stmt->bindValue(':kind', $kind, SQLITE3_TEXT);
        $stmt->execute();
        $libraryId = (int) $db->lastInsertRowID();

        foreach ($paths as $path) {
            $pathStmt = $db->prepare('INSERT INTO library_paths (library_id, path) VALUES (:id, :path)');
            self::assertNotFalse($pathStmt);
            $pathStmt->bindValue(':id', $libraryId, SQLITE3_INTEGER);
            $pathStmt->bindValue(':path', $path, SQLITE3_TEXT);
            $pathStmt->execute();
        }

        return $libraryId;
    }

    private function firstScans(): LibraryFirstScans
    {
        return new LibraryFirstScans(
            $this->mainDatabase(),
            new SqliteRunnerFactory(),
            self::createStub(LoggerInterface::class),
            ProbeGuardFactory::probesEverything(),
        );
    }

    private function db(): SqliteConnection
    {
        return $this->mainDatabase()->getDb();
    }

    private function mainDatabase(): MainDatabase
    {
        if ($this->mainDatabase !== null) {
            return $this->mainDatabase;
        }

        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);
        $this->mainDatabase = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));

        return $this->mainDatabase;
    }

    private function runMigration(): void
    {
        $runtime = self::createStub(RuntimeDatabase::class);
        $runtime->method('ensureAttached')
            ->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cache = self::createStub(CacheSchema::class);
        $cache->method('ensure')
            ->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        (new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->mainDatabase(),
            self::createStub(LoggerInterface::class),
            $runtime,
            $cache,
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();
    }
}

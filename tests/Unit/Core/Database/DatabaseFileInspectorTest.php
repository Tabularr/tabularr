<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\DatabaseFileInspector;
use App\Core\Database\DatabaseFileState;
use App\Core\Database\SqliteConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\DatabaseFileFixtures;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Each state the startup check acts on, read from a real file the way a start meets it.
 */
final class DatabaseFileInspectorTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('inspector');
    }

    /** @return iterable<string, array{\Closure(string): mixed, DatabaseFileState}> */
    public static function files(): iterable
    {
        yield 'sound database' => [static fn(string $path) => DatabaseFileFixtures::usable($path), DatabaseFileState::Usable];
        yield 'no file' => [static function (string $path): void {}, DatabaseFileState::Missing];
        yield 'no bytes' => [static fn(string $path) => file_put_contents($path, ''), DatabaseFileState::Empty];
        yield 'a header and no tables' => [static fn(string $path) => DatabaseFileFixtures::headerOnly($path), DatabaseFileState::Empty];
        yield 'no tables at a schema version' => [static function (string $path): void {
            $db = new SqliteConnection($path);
            $db->exec('PRAGMA user_version = 12');
            $db->close();
        }, DatabaseFileState::Usable];
        yield 'a folder' => [static fn(string $path) => mkdir($path), DatabaseFileState::Unopenable];
        yield 'text' => [static fn(string $path) => DatabaseFileFixtures::garbage($path), DatabaseFileState::NotADatabase];
        yield 'damaged schema' => [static fn(string $path) => DatabaseFileFixtures::schemaDamaged($path), DatabaseFileState::Damaged];
        // The inspector reads the header and the schema only, so damage elsewhere is for
        // quick_check in Optimize Databases to find.
        yield 'damaged data page' => [static fn(string $path) => DatabaseFileFixtures::dataDamaged($path), DatabaseFileState::Usable];
    }

    /** @param \Closure(string): mixed $make */
    #[DataProvider('files')]
    public function testNamesTheStateOfTheFile(\Closure $make, DatabaseFileState $expected): void
    {
        $path = $this->dir . '/tabularr.db';
        $make($path);

        $inspection = (new DatabaseFileInspector(new SpyLogger()))->inspect($path);

        self::assertSame($expected, $inspection->state, $inspection->detail);
        self::assertSame($path, $inspection->path);
    }

    /** @param \Closure(string): mixed $make */
    #[DataProvider('files')]
    public function testALookWithoutATraceSeesTheSameAndLeavesTheFolderAsItWas(\Closure $make, DatabaseFileState $expected): void
    {
        // Every character a URI gives a meaning to, because the look names the file in one.
        $folder = $this->dir . '/50% off #1 & more';
        mkdir($folder);
        $path = $folder . '/tabularr.db';
        $make($path);
        $before = $this->contents($folder);

        $inspection = (new DatabaseFileInspector(new SpyLogger()))->inspectWithoutTrace($path);

        self::assertSame($expected, $inspection->state, $inspection->detail);
        self::assertSame($before, $this->contents($folder));
    }

    public function testALookWithoutATraceLeavesNoSidecarsBesideADatabaseInWalMode(): void
    {
        $path = $this->walDatabase();
        $before = $this->contents($this->dir);

        $inspection = (new DatabaseFileInspector(new SpyLogger()))->inspectWithoutTrace($path);

        self::assertSame(DatabaseFileState::Usable, $inspection->state, $inspection->detail);
        self::assertSame(7, $inspection->schemaVersion);
        self::assertSame($before, $this->contents($this->dir));
    }

    public function testALookWithoutATraceReadsARelativePath(): void
    {
        $this->walDatabase();
        $cwd = (string) getcwd();
        chdir(dirname($this->dir));
        try {
            foreach (['', './'] as $prefix) {
                $relative = $prefix . basename($this->dir) . '/tabularr.db';
                $inspection = (new DatabaseFileInspector(new SpyLogger()))->inspectWithoutTrace($relative);
                self::assertSame(DatabaseFileState::Usable, $inspection->state, $relative . ' ' . $inspection->detail);
            }
        } finally {
            chdir($cwd);
        }
        self::assertFileDoesNotExist($this->dir . '/tabularr.db-wal');
    }

    /** A hot journal holds pages the main file does not, so a look and a start agree on it. */
    public function testALookWithoutATraceReadsAJournalAsAStartDoes(): void
    {
        $path = $this->dir . '/tabularr.db';
        $source = new SqliteConnection($this->dir . '/source.db');
        $source->exec('PRAGMA journal_mode=DELETE');
        $source->exec('CREATE TABLE t(v)');
        $source->exec('PRAGMA cache_size=1');
        $source->exec('BEGIN');
        for ($i = 0; $i < 200; $i++) {
            $source->exec("INSERT INTO t VALUES ('" . str_repeat('x', 900) . "')");
        }
        self::assertFileExists($this->dir . '/source.db-journal');
        file_put_contents($path, (string) @file_get_contents($this->dir . '/source.db'));
        copy($this->dir . '/source.db-journal', $path . '-journal');
        $source->exec('ROLLBACK');
        $source->close();

        $inspector = new DatabaseFileInspector(new SpyLogger());

        self::assertSame($inspector->inspect($path)->state, $inspector->inspectWithoutTrace($path)->state);
    }

    public function testALookWithoutATraceReadsTheWriteAheadLogOfARunningApp(): void
    {
        $path = $this->dir . '/tabularr.db';
        $running = new SqliteConnection($path);
        $running->exec('PRAGMA journal_mode=WAL');
        $running->exec('CREATE TABLE t(v)');
        $running->exec('PRAGMA user_version = 8');
        $before = $this->mainAndLog($path);

        $inspection = (new DatabaseFileInspector(new SpyLogger()))->inspectWithoutTrace($path);

        self::assertSame(DatabaseFileState::Usable, $inspection->state);
        self::assertSame(8, $inspection->schemaVersion);
        self::assertSame($before, $this->mainAndLog($path));
        $running->close();
    }

    public function testALookWithoutATraceSeesADatabaseAnotherProcessHoldsLocked(): void
    {
        $path = DatabaseFileFixtures::usable($this->dir . '/tabularr.db');
        $holder = new SqliteConnection($path);
        $holder->exec('BEGIN EXCLUSIVE');
        $files = array_keys($this->names($this->dir));

        $inspection = (new DatabaseFileInspector(new SpyLogger()))->inspectWithoutTrace($path);

        self::assertSame(DatabaseFileState::Usable, $inspection->state, $inspection->detail);
        self::assertSame($files, array_keys($this->names($this->dir)));
        $holder->exec('ROLLBACK');
        $holder->close();
    }

    public function testCarriesSqlitesWordsForAFileItRefuses(): void
    {
        $path = DatabaseFileFixtures::schemaDamaged($this->dir . '/tabularr.db');

        $inspection = (new DatabaseFileInspector(new SpyLogger()))->inspect($path);

        self::assertSame('database disk image is malformed', $inspection->detail);
        self::assertStringContainsString('SQLite says: database disk image is malformed.', $inspection->summary());
    }

    public function testNeverCreatesAMissingFile(): void
    {
        $path = $this->dir . '/tabularr.db';

        (new DatabaseFileInspector(new SpyLogger()))->inspect($path);

        self::assertFileDoesNotExist($path);
    }

    /** SQLite deletes a log beside a file of no bytes, and the log may belong to a database that was moved. */
    public function testAnEmptyFileKeepsTheWriteAheadLogBesideIt(): void
    {
        $source = new SqliteConnection($this->dir . '/source.db');
        $source->exec('PRAGMA journal_mode=WAL');
        $source->exec('CREATE TABLE t(v)');
        $path = $this->dir . '/tabularr.db';
        copy($this->dir . '/source.db-wal', $path . '-wal');
        $source->close();
        file_put_contents($path, '');
        $log = file_get_contents($path . '-wal');

        $inspector = new DatabaseFileInspector(new SpyLogger());

        self::assertSame(DatabaseFileState::Empty, $inspector->inspect($path)->state);
        self::assertSame(DatabaseFileState::Empty, $inspector->inspectWithoutTrace($path)->state);
        self::assertStringEqualsFile($path . '-wal', (string) $log);
    }

    private function walDatabase(): string
    {
        $path = $this->dir . '/tabularr.db';
        $db = new SqliteConnection($path);
        $db->exec('PRAGMA journal_mode=WAL');
        $db->exec('CREATE TABLE t(v)');
        $db->exec('PRAGMA user_version = 7');
        $db->close();
        self::assertFileDoesNotExist($path . '-wal');

        return $path;
    }

    /** @return array<string, string> The hash of each file in `$folder`, by name. */
    private function contents(string $folder): array
    {
        return array_map(static fn(string $path): string => is_dir($path) ? 'folder' : (string) md5_file($path), $this->names($folder));
    }

    /** @return array<string, string> The path of each entry of `$folder`, by name. */
    private function names(string $folder): array
    {
        $names = [];
        foreach (array_diff(scandir($folder) ?: [], ['.', '..']) as $name) {
            $names[$name] = $folder . '/' . $name;
        }

        return $names;
    }

    /** @return array{string, string} */
    private function mainAndLog(string $path): array
    {
        return [(string) file_get_contents($path), (string) file_get_contents($path . '-wal')];
    }

    public function testOnlyNotADatabaseAndDamagedAreUnreadable(): void
    {
        $unreadable = array_values(array_filter(
            DatabaseFileState::cases(),
            static fn(DatabaseFileState $state): bool => $state->isUnreadable(),
        ));

        self::assertSame([DatabaseFileState::NotADatabase, DatabaseFileState::Damaged], $unreadable);
    }

    /**
     * The folders a start checks are the paths in use in the database, without a removed path, a
     * path of a removed library, or a blank one, and with each folder once.
     */
    public function testTheLibraryPathsAreThoseInUseInTheDatabase(): void
    {
        $path = $this->dir . '/tabularr.db';
        $db = new SqliteConnection($path);
        $db->exec('CREATE TABLE libraries (id INTEGER PRIMARY KEY, deleted_at TEXT)');
        $db->exec('CREATE TABLE library_paths (id INTEGER PRIMARY KEY, library_id INTEGER, path TEXT, deleted_at TEXT)');
        $db->exec("INSERT INTO libraries (id, deleted_at) VALUES (1, NULL), (2, '2026-12-18 00:00:00')");
        $db->exec("INSERT INTO library_paths (library_id, path, deleted_at) VALUES
            (1, '/media/Shows', NULL), (1, '/media/Movies', NULL), (1, '/media/Movies', NULL),
            (1, '/media/Gone', '2026-12-18 00:00:00'), (2, '/media/Removed Library', NULL), (1, '', NULL)");
        $db->close();

        self::assertSame(['/media/Movies', '/media/Shows'], DatabaseFileInspector::libraryPathsOf($path));
    }

    /** No database, an empty file, and a file that is not a database give no answer, so the start checks no folder. */
    public function testNoReadableDatabaseGivesNoLibraryPaths(): void
    {
        $path = $this->dir . '/tabularr.db';
        self::assertNull(DatabaseFileInspector::libraryPathsOf($path));
        file_put_contents($path, '');
        self::assertNull(DatabaseFileInspector::libraryPathsOf($path));
        DatabaseFileFixtures::usable($path);
        self::assertNull(DatabaseFileInspector::libraryPathsOf($path), 'A database without the library tables gives no answer.');
    }
}

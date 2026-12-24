<?php

declare(strict_types=1);

namespace Tests\Support\Web;

use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Core\Database\BuiltQuery;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationLock;
use App\Core\Database\Migration\MigrationState;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\SystemMonotonicClock;
use App\Core\Utils\TitleNormalizer;
use App\Web\Models\GeneralSearchResult;
use App\Web\Repositories\GeneralSearchCloseMatches;
use App\Web\Repositories\GeneralSearchFamilies;
use App\Web\Repositories\GeneralSearchFileScan;
use App\Web\Repositories\GeneralSearchRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Sqlite\RowCountingSqliteConnection;
use Tests\Support\Tasks\MigratedDatabaseFiles;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Executes search predicates over a disposable migrated library with bound fixture values. */
abstract class SearchDatabaseTest extends TestCase
{
    use CreatesTemporaryDirectories;

    protected RowCountingSqliteConnection $db;
    private SqliteStatementRunner $runner;

    protected function setUp(): void
    {
        $root = $this->createTemporaryDirectory('search-query');
        MigratedDatabaseFiles::putInto($root, 'app');
        $this->openDatabase($root);
        MigratedDatabaseFiles::keep($root, $this->db, 'app');
    }

    /** Opens the databases of a folder, which are migrated when they are not yet. */
    protected function openDatabase(string $root): void
    {
        $this->db = new RowCountingSqliteConnection($root . '/tabularr.db');
        $this->db->enableExceptions(true);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn($root . '/tabularr.db');
        $logger = new SpyLogger();
        (new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $main,
            $logger,
            new RuntimeDatabase($logger, $root),
            new CacheSchema($logger),
            new MigrationState($root . '/migration.json'),
            new MigrationLock($root . '/migration.lock'),
        ))->migrate();
        $this->runner = new SqliteStatementRunner($this->db, $logger);
    }

    /**
     * The search over the test's database.
     *
     * @param list<string> $workFolders
     * @param array<string, string> $libraries each library's folder by its name
     */
    protected function searchRepository(?MonotonicClock $clock = null, array $workFolders = [], array $libraries = []): GeneralSearchRepository
    {
        $clock ??= new SystemMonotonicClock();
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = new SpyLogger();
        $runners = new SqliteRunnerFactory();
        $families = new GeneralSearchFamilies($clock, $main, $logger, $runners);

        return new GeneralSearchRepository(
            $clock,
            $main,
            $logger,
            $runners,
            FixedLibraryRegistry::of([
                ...array_map(
                    static fn(string $path): Library => new Library(basename($path), $path, '', [new LibraryPath($path, 'unknown', 1, null, false)], LibraryKind::WorkFolder),
                    $workFolders,
                ),
                ...array_map(
                    static fn(string $name, string $path): Library => new Library('library-' . $name, $name, '', [new LibraryPath($path, 'tv', 1, null, false)]),
                    array_keys($libraries),
                    array_values($libraries),
                ),
            ]),
            new GeneralSearchFileScan($clock, $main, $logger, $runners),
            $families,
            new GeneralSearchCloseMatches($main, $logger, $runners, $families),
        );
    }

    /**
     * The `type:id` keys of hits.
     *
     * @param list<GeneralSearchResult> $hits
     * @return list<string>
     */
    protected static function keys(array $hits): array
    {
        return array_map(static fn(GeneralSearchResult $hit): string => $hit->entityType . ':' . $hit->entityId, $hits);
    }

    protected function tearDown(): void
    {
        $this->runner->forgetCachedStatements();
        $this->db->close();
    }

    /**
     * Seeds identifiers and values through prepared statements.
     * @param array<string, int|float|string|null> $values
     */
    protected function insert(string $table, array $values): void
    {
        if (in_array($table, ['media_titles', 'media_items', 'media_volumes', 'media_entries', 'media_files', 'people', 'media_title_people', 'media_entry_people'], true)) {
            $values += ['created_at' => '2026-01-01 00:00:00'];
            if ($table !== 'media_files') {
                $values += ['updated_at' => '2026-01-01 00:00:00'];
            }
        }
        $names = array_keys($values);
        $sql = 'INSERT INTO ' . $table . ' (' . implode(', ', $names) . ') VALUES ('
            . implode(', ', array_map(static fn(string $name): string => ':' . $name, $names)) . ')';
        $bindings = [];
        foreach ($values as $name => $value) {
            $bindings[':' . $name] = [$value, match (true) {
                $value === null => SQLITE3_NULL,
                is_int($value) => SQLITE3_INTEGER,
                is_float($value) => SQLITE3_FLOAT,
                default => SQLITE3_TEXT,
            }];
        }
        $result = $this->runner->execute($sql, $bindings, 'Search fixture');
        if ($result->isFailure()) {
            self::fail($result->getMessage());
        }
    }

    /**
     * Seeds a searchable title with its file and canonical identity.
     * @param array<string, int|string|null> $extra
     */
    protected function title(int $id, string $title, array $extra = [], ?string $filename = null, int|float $fileSize = 1): void
    {
        $this->insert('media_titles', $extra + ['id' => $id, 'title' => $title,
            'title_normalized' => TitleNormalizer::normalize($title), 'title_path' => '/library/' . $id,
            'kind' => 'movie']);
        $this->insert('media_items', ['id' => $id, 'media_title_id' => $id]);
        $this->insert('media_files', ['id' => $id, 'media_item_id' => $id,
            'file_path' => '/library/' . $id . '/file.mkv', 'filename' => $filename ?? $title . '.mkv',
            'file_extension' => 'mkv', 'file_size' => $fileSize, 'file_mtime' => 1]);
    }

    /**
     * Executes the production SQL and returns its rows.
     * @return list<array<string, mixed>>
     */
    protected function rows(BuiltQuery|SqlFragment $query, bool $table = false): array
    {
        $sql = $table ? 'SELECT mf.id FROM media_files mf JOIN media_items mi ON mi.id = mf.media_item_id
            JOIN media_titles mt ON mt.id = mi.media_title_id WHERE ' . $query->sql . ' ORDER BY mf.id LIMIT 100' : $query->sql;
        $result = $this->runner->fetchAll($sql, $query->bindings, 'Search query test');
        if ($result->isFailure()) {
            self::fail($result->getMessage());
        }
        return $result->getValue();
    }
}

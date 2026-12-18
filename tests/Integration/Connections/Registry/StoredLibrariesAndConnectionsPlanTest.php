<?php

declare(strict_types=1);

namespace Tests\Integration\Connections\Registry;

use App\Config\Config;
use App\Connections\Registry\StoredLibrariesAndConnections;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The reads of {@see StoredLibrariesAndConnections}, which a request runs whenever the cached
 * libraries and connections are gone, find their live rows through an index and the media servers
 * and the media manager of a path by their keys, so no read scans a whole table and the read stays
 * as quick with hundreds of paths and many removed rows as with one.
 *
 * The plans are read with EXPLAIN QUERY PLAN on the current schema, with statistics that make
 * every table large, so a plan that scans a table it should seek shows here.
 */
final class StoredLibrariesAndConnectionsPlanTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('stored-libraries-plan');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $logger = self::createStub(LoggerInterface::class);
        $main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $this->db = $main->getDb();
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $this->db->exec('ANALYZE');
        $this->db->exec('DELETE FROM sqlite_stat1');
        foreach (['libraries' => 200, 'library_paths' => 2000, 'connections' => 50, 'library_path_media_servers' => 6000] as $table => $rows) {
            $this->db->exec("INSERT INTO sqlite_stat1 (tbl, idx, stat) VALUES ('{$table}', NULL, '{$rows}')");
        }
        $this->db->exec("INSERT INTO sqlite_stat1 (tbl, idx, stat) SELECT tbl_name, name, '6000 3 1' FROM sqlite_master WHERE type = 'index' AND tbl_name = 'library_path_media_servers'");
        $this->db->exec('ANALYZE sqlite_schema');
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** @return iterable<string, array{string}> */
    public static function statements(): iterable
    {
        yield 'whether any row is there' => ['ANY_ROW_SQL'];
        yield 'the connections' => ['CONNECTIONS_SQL'];
        yield 'the libraries' => ['LIBRARIES_SQL'];
        yield 'the library paths' => ['PATHS_SQL'];
    }

    #[DataProvider('statements')]
    public function testNoReadScansAWholeTable(string $constant): void
    {
        $sql = (new \ReflectionClassConstant(StoredLibrariesAndConnections::class, $constant))->getValue();
        self::assertIsString($sql);
        $plan = $this->plan($sql);

        $scans = [];
        foreach ($plan as $line) {
            // A scan of a covering index is the EXISTS of whether any row is there, which stops at
            // the first entry.
            if (preg_match('/^SCAN (?!CONSTANT ROW)(\w+)\b(?! USING COVERING INDEX)/', $line, $match) === 1) {
                $scans[] = $match[1];
            }
        }
        self::assertSame([], $scans, implode("\n", $plan));
        if ($constant === 'PATHS_SQL') {
            $joined = implode("\n", $plan);
            self::assertMatchesRegularExpression('/SEARCH lpms USING (?:COVERING )?INDEX/', $joined);
            self::assertMatchesRegularExpression('/SEARCH server USING INTEGER PRIMARY KEY/', $joined);
            self::assertMatchesRegularExpression('/SEARCH manager USING INTEGER PRIMARY KEY/', $joined);
        }
    }

    /** @return list<string> */
    private function plan(string $sql): array
    {
        $result = $this->db->query('EXPLAIN QUERY PLAN ' . $sql);
        self::assertNotFalse($result, $this->db->lastErrorMsg());
        $lines = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $lines[] = \App\Core\Utils\Cast::toString($row['detail'] ?? '');
        }

        return $lines;
    }
}

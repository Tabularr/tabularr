<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V308ProviderIdSearchIndexes;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\TitleSearch;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V308ProviderIdSearchIndexes.php
 *
 * V308 gives a database of V307 the indexes of the provider records by the IDs they name, as a
 * fresh database has them, and keeps every row. A database whose statistics cover the table gets
 * a statistics row of each index, one without statistics stays without, and a second run makes the
 * indexes again no more.
 *
 * A search of Metadata Matches by an ID reads the indexes rather than every provider record, which
 * is what made an ID search take about 90 ms on a large library where a name took 34 ms. The plan
 * of each kind of ID search names its index, so a change that drops an index, or a search that no
 * longer reaches it, fails here.
 */
final class V308ProviderIdSearchIndexesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const array INDEXES = ['idx_metadataprovider_titles_tmdb_id', 'idx_metadataprovider_titles_tvdb_id', 'idx_metadataprovider_titles_imdb_id'];

    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('provider-id-search-indexes');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $logger = self::createStub(LoggerInterface::class);
        $this->main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $this->db = $this->main->getDb();
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, $logger)))->create();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheStepNamesItsOwnIndexes(): void
    {
        $file = (new \ReflectionClass(V308ProviderIdSearchIndexes::class))->getFileName();
        self::assertIsString($file);
        $source = (string) file_get_contents($file);

        self::assertStringNotContainsString('CurrentSchema::PROVIDER_ID_SEARCH_INDEXES;', $source, 'The step reads the live indexes.');
        self::assertStringContainsString('private const array INDEXES', $source);
    }

    public function testTheStepGivesADatabaseOfV307TheIndexesAFreshOneHasAndKeepsEveryRow(): void
    {
        $fresh = $this->indexes();
        self::assertSame(self::INDEXES, array_keys($fresh), 'A fresh database has the indexes.');
        $this->seed();
        foreach (self::INDEXES as $name) {
            $this->exec('DROP INDEX ' . $name);
        }
        self::assertSame([], $this->indexes());
        $rows = $this->rows();
        $step = new V308ProviderIdSearchIndexes();
        self::assertSame(308, $step->targetVersion());

        self::assertTrue($this->apply($step));
        self::assertSame($fresh, $this->indexes());
        self::assertSame($rows, $this->rows(), 'No row changed.');
        self::assertSame('ok', $this->db->querySingle('PRAGMA integrity_check'));
        self::assertSame(0, $this->statisticsRows(), 'A database without statistics of the table stays without.');

        $pages = $this->db->querySingle("SELECT group_concat(rootpage) FROM sqlite_master WHERE name LIKE 'idx_metadataprovider_titles_%_id'");
        self::assertTrue($this->apply($step));
        self::assertSame($pages, $this->db->querySingle("SELECT group_concat(rootpage) FROM sqlite_master WHERE name LIKE 'idx_metadataprovider_titles_%_id'"), 'A second run makes no index again.');
        self::assertFalse($this->db->inTransaction());
    }

    public function testADatabaseWithStatisticsOfTheTableGetsTheIndexStatistics(): void
    {
        $this->seed();
        foreach (self::INDEXES as $name) {
            $this->exec('DROP INDEX ' . $name);
        }
        $this->exec('ANALYZE metadataprovider_titles');

        self::assertTrue($this->apply(new V308ProviderIdSearchIndexes()));
        foreach (self::INDEXES as $name) {
            self::assertSame(1, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_stat1 WHERE idx = '" . $name . "'"), $name);
        }
    }

    /**
     * Each kind of ID reads its index, and a word of digits, which may be a TMDB or a TheTVDB ID,
     * reads both of theirs, rather than reading every provider record.
     *
     * @param list<string> $indexes
     * @param list<int> $titles
     */
    #[DataProvider('idSearches')]
    public function testAnIdSearchReadsTheIndexOfItsId(string $typed, array $indexes, array $titles): void
    {
        $this->seed();
        $details = $this->searchPlan($typed);
        $plan = implode("\n", $details);

        foreach ($indexes as $index) {
            // A word of digits reads each index for the rows it names, so its plan names no COVERING.
            self::assertMatchesRegularExpression('/SEARCH metadataprovider_titles USING (COVERING )?INDEX ' . $index . ' \(/', $plan, $plan);
        }
        self::assertDoesNotMatchRegularExpression('/SCAN metadataprovider_titles\b/', $plan, 'An ID search reads every provider record.');
        self::assertSame($titles, $this->found($typed));
    }

    /** @return iterable<string, array{string, list<string>, list<int>}> */
    public static function idSearches(): iterable
    {
        yield 'a TMDB ID' => ['tmdb-1399', ['idx_metadataprovider_titles_tmdb_id'], [1]];
        yield 'a TheTVDB ID' => ['tvdb-81189', ['idx_metadataprovider_titles_tvdb_id'], [2]];
        yield 'an IMDb ID' => ['tt0944947', ['idx_metadataprovider_titles_imdb_id'], [1]];
        yield 'a word of digits' => ['1396', ['idx_metadataprovider_titles_tmdb_id', 'idx_metadataprovider_titles_tvdb_id'], [2]];
    }

    /** The statistics rows of `metadataprovider_titles`, or 0 when the database keeps none. */
    private function statisticsRows(): int
    {
        if ($this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'sqlite_stat1'") !== 1) {
            return 0;
        }

        return RowCast::int($this->db->querySingle("SELECT COUNT(*) FROM sqlite_stat1 WHERE tbl = 'metadataprovider_titles'"));
    }

    private function apply(V308ProviderIdSearchIndexes $step): bool
    {
        $logger = self::createStub(LoggerInterface::class);

        return $step->apply($this->db, new SchemaDdlOperations($this->main, $logger), $logger)->isSuccess();
    }

    private function seed(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (10, 'tmdb', 'TMDB', 'themoviedb'), (11, 'tvdb', 'TVDB', 'thetvdb')");
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'A Show', '/s/A Show', 'series', 'now', 'now'), (2, 'B Show', '/s/B Show', 'series', 'now', 'now'), (3, 'C Show', '/s/C Show', 'series', 'now', 'now')");
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, tmdb_id, tvdb_id, imdb_id, created_at, updated_at)
            VALUES (1, 10, 'themoviedb', '1399', 'search', 1399, 121361, 'tt0944947', 'now', 'now'),
                   (2, 11, 'thetvdb', '81189', 'search', 1396, 81189, NULL, 'now', 'now'),
                   (3, 10, 'themoviedb', '500', 'search', NULL, NULL, NULL, 'now', 'now')");
    }

    /** @return list<string> */
    private function plan(string $sql): array
    {
        $plan = $this->db->query('EXPLAIN QUERY PLAN ' . $sql);
        self::assertNotFalse($plan);
        $details = [];
        while (($row = $plan->fetchArray(SQLITE3_ASSOC)) !== false) {
            $details[] = RowCast::string($row['detail'] ?? null);
        }

        return $details;
    }

    /** @return array<string, string> the SQL of each index of the step, by its name */
    private function indexes(): array
    {
        $found = [];
        foreach (self::INDEXES as $name) {
            $sql = $this->db->querySingle("SELECT sql FROM sqlite_master WHERE type = 'index' AND name = '" . $name . "'");
            if (is_string($sql)) {
                $found[$name] = $sql;
            }
        }

        return $found;
    }

    /**
     * The titles the search finds, by the condition TitleSearch builds, with its words bound.
     *
     * @return list<int>
     */
    private function found(string $typed): array
    {
        $search = TitleSearch::of($typed);
        self::assertNotNull($search);
        $condition = $search->condition('mt', ':search');
        $statement = $this->db->prepare('SELECT mt.id FROM media_titles mt WHERE ' . $condition->sql . ' ORDER BY mt.id');
        self::assertNotFalse($statement);
        foreach ($condition->bindings as $name => [$value, $type]) {
            $statement->bindValue($name, $value, $type);
        }
        $rows = $statement->execute();
        self::assertNotFalse($rows);
        $ids = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $ids[] = RowCast::int($row['id'] ?? null);
        }

        return $ids;
    }

    /**
     * The query plan of the search, by the condition TitleSearch builds.
     *
     * @return list<string>
     */
    private function searchPlan(string $typed): array
    {
        $search = TitleSearch::of($typed);
        self::assertNotNull($search);

        return $this->plan('SELECT mt.id FROM media_titles mt WHERE ' . $search->condition('mt', ':search')->sql);
    }

    /** @return list<array<string, mixed>> */
    private function rows(): array
    {
        $found = $this->db->query('SELECT * FROM metadataprovider_titles ORDER BY id');
        self::assertNotFalse($found);
        $out = [];
        while (($row = $found->fetchArray(SQLITE3_ASSOC)) !== false) {
            $out[] = $row;
        }

        return $out;
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}

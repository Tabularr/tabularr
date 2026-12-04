<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V293MatchesFetchedIndex;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V293MatchesFetchedIndex.php
 *
 * V293 gives a database of V292 the index of the fetched provider records that the counts of
 * Metadata Matches read, as a fresh database has it, and keeps every row. A database whose
 * statistics cover the table gets a statistics row of the index, one without statistics stays
 * without, and a second run makes the index again no more. The counts read the index alone on a
 * database without statistics, which is what a fresh install has.
 */
final class V293MatchesFetchedIndexTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string INDEX = 'idx_metadataprovider_titles_fetched';

    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('matches-fetched-index');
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

    public function testTheStepNamesItsOwnIndex(): void
    {
        $file = (new \ReflectionClass(V293MatchesFetchedIndex::class))->getFileName();
        self::assertIsString($file);
        $source = (string) file_get_contents($file);

        self::assertStringNotContainsString('CurrentSchema::MATCHES_FETCHED_INDEX;', $source, 'The step reads the live index.');
        self::assertStringContainsString('private const string INDEX', $source);
    }

    public function testTheStepGivesADatabaseOfV292TheIndexAFreshOneHasAndKeepsEveryRow(): void
    {
        $fresh = $this->index();
        self::assertNotNull($fresh, 'A fresh database has the index.');
        $this->seed();
        $this->exec('DROP INDEX ' . self::INDEX);
        self::assertNull($this->index());
        $rows = $this->rows();
        $step = new V293MatchesFetchedIndex();
        self::assertSame(293, $step->targetVersion());

        self::assertTrue($this->apply($step));
        self::assertSame($fresh, $this->index());
        self::assertSame($rows, $this->rows(), 'No row changed.');
        self::assertSame('ok', $this->db->querySingle('PRAGMA integrity_check'));
        self::assertSame(0, $this->statisticsRows(), 'A database without statistics of the table stays without.');

        $page = $this->db->querySingle("SELECT rootpage FROM sqlite_master WHERE name = '" . self::INDEX . "'");
        self::assertTrue($this->apply($step));
        self::assertSame($page, $this->db->querySingle("SELECT rootpage FROM sqlite_master WHERE name = '" . self::INDEX . "'"), 'A second run makes no index again.');
        self::assertFalse($this->db->inTransaction());
    }

    public function testADatabaseWithStatisticsOfTheTableGetsTheIndexStatistics(): void
    {
        $this->seed();
        $this->exec('DROP INDEX ' . self::INDEX);
        $this->exec('ANALYZE metadataprovider_titles');
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_stat1 WHERE idx = '" . self::INDEX . "'"));

        self::assertTrue($this->apply(new V293MatchesFetchedIndex()));
        self::assertSame(1, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_stat1 WHERE idx = '" . self::INDEX . "'"));
        self::assertGreaterThan(1, $this->statisticsRows(), 'The other indexes of the table are analyzed again too.');
    }

    /**
     * Without statistics, the titles a connection holds a fetched row for are read from the index,
     * which leads with the connection, where the older index of a connection's provider ids would
     * read a row of the table for each.
     */
    public function testTheFetchedTitlesReadTheIndexAloneWithoutStatistics(): void
    {
        $this->seed();
        $details = $this->plan('SELECT COUNT(*) FROM media_titles mt WHERE +mt.id IN (SELECT r.media_title_id FROM metadataprovider_titles r WHERE r.connection_id = 10 AND r.fetched = 1)');

        // SQLite names the index without COVERING, because `fetched` is generated, and reads no row
        // of the table, because the index's condition answers it.
        self::assertContains('SEARCH r USING INDEX ' . self::INDEX . ' (connection_id=?)', $details, implode("\n", $details));
    }

    /** The statistics rows of `metadataprovider_titles`, or 0 when the database keeps none. */
    private function statisticsRows(): int
    {
        if ($this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'sqlite_stat1'") !== 1) {
            return 0;
        }

        return RowCast::int($this->db->querySingle("SELECT COUNT(*) FROM sqlite_stat1 WHERE tbl = 'metadataprovider_titles'"));
    }

    private function apply(V293MatchesFetchedIndex $step): bool
    {
        $logger = self::createStub(LoggerInterface::class);

        return $step->apply($this->db, new SchemaDdlOperations($this->main, $logger), $logger)->isSuccess();
    }

    private function seed(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (10, 'tmdb', 'TMDB', 'themoviedb')");
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'A Film', '/m/A Film', 'movie', 'now', 'now'), (2, 'B Film', '/m/B Film', 'movie', 'now', 'now')");
        // `fetched` is generated from `fetched_at`, so the second row is one that was never fetched.
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, created_at, updated_at)
            VALUES (1, 10, 'themoviedb', '11', 'search', 'now', 'now', 'now'), (2, 10, 'themoviedb', '12', 'search', NULL, 'now', 'now')");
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

    private function index(): ?string
    {
        $sql = $this->db->querySingle("SELECT sql FROM sqlite_master WHERE type = 'index' AND name = '" . self::INDEX . "'");

        return is_string($sql) ? $sql : null;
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

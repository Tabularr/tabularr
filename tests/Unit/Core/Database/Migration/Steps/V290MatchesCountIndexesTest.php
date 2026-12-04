<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V290MatchesCountIndexes;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V290MatchesCountIndexes.php
 *
 * V290 gives a database of V289 the three indexes the counts of Metadata Matches read, as a fresh
 * database has them, and keeps every row. The episodes each media server shows read the index on
 * `mediaserver_titles` alone, and a second run makes none of the indexes again.
 */
final class V290MatchesCountIndexesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const array INDEXES = ['idx_media_titles_kind', 'idx_mediaserver_titles_series_leaves', 'idx_metadataprovider_volumes_seasons'];

    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('matches-count-indexes');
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
        $file = (new \ReflectionClass(V290MatchesCountIndexes::class))->getFileName();
        self::assertIsString($file);
        $source = (string) file_get_contents($file);

        self::assertStringNotContainsString('INDEXES = CurrentSchema', $source, 'The step reads the live indexes.');
        self::assertStringNotContainsString('(CurrentSchema::MATCHES_COUNT_INDEXES', $source, 'The step reads the live indexes.');
        self::assertStringContainsString('private const array INDEXES', $source);
    }

    public function testTheStepGivesADatabaseOfV289TheIndexesAFreshOneHasAndKeepsEveryRow(): void
    {
        $fresh = $this->indexes();
        self::assertSame(self::INDEXES, array_keys($fresh), 'A fresh database has the three indexes.');
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (5, 'plex', 'Plex', 'plex')");
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Some Show', '/tv/Some Show', 'series', 'now', 'now')");
        $this->exec("INSERT INTO mediaserver_titles (connection_id, service, remote_id, media_title_id, library_type, leaf_count, created_at, updated_at)
            VALUES (5, 'plex', '1', 1, 'series', 12, 'now', 'now'), (5, 'plex', '2', 1, 'movie', 1, 'now', 'now')");
        foreach (self::INDEXES as $name) {
            $this->exec('DROP INDEX ' . $name);
        }
        self::assertSame([], $this->indexes());
        $rows = $this->rows();
        $logger = self::createStub(LoggerInterface::class);
        $step = new V290MatchesCountIndexes();
        self::assertSame(290, $step->targetVersion());

        self::assertTrue($step->apply($this->db, new SchemaDdlOperations($this->main, $logger), $logger)->isSuccess());
        self::assertSame($fresh, $this->indexes());
        self::assertSame($rows, $this->rows(), 'No row changed.');
        self::assertSame('ok', $this->db->querySingle('PRAGMA integrity_check'));

        $pages = $this->rootPages();
        self::assertTrue($step->apply($this->db, new SchemaDdlOperations($this->main, $logger), $logger)->isSuccess());
        self::assertSame($pages, $this->rootPages(), 'A second run makes no index again.');
        self::assertFalse($this->db->inTransaction());
    }

    /** The sum of the episodes each media server shows reads the new index alone, not a row of the table. */
    public function testTheEpisodesEachServerShowsReadTheIndexAlone(): void
    {
        $plan = $this->db->query("EXPLAIN QUERY PLAN SELECT c.id, SUM(x.leaf_count) FROM mediaserver_titles x JOIN connections c ON c.id = x.connection_id
            WHERE x.library_type = 'series' GROUP BY c.id");
        self::assertNotFalse($plan);
        $details = [];
        while (($row = $plan->fetchArray(SQLITE3_ASSOC)) !== false) {
            $details[] = RowCast::string($row['detail'] ?? null);
        }

        self::assertNotSame([], array_filter($details, static fn(string $detail): bool => str_contains($detail, 'x USING COVERING INDEX idx_mediaserver_titles_series_leaves')), implode("
", $details));
    }

    /** @return array<string, string> Each of the three indexes that exists, by name, with its DDL. */
    private function indexes(): array
    {
        $found = $this->db->query("SELECT name, sql FROM sqlite_master WHERE type = 'index' AND name IN ('" . implode("', '", self::INDEXES) . "') ORDER BY name");
        self::assertNotFalse($found);
        $out = [];
        while (($row = $found->fetchArray(SQLITE3_NUM)) !== false) {
            $out[RowCast::string($row[0] ?? null)] = RowCast::string($row[1] ?? null);
        }

        return $out;
    }

    /** @return array<string, int> Each index's root page, which moves only when the index is made again. */
    private function rootPages(): array
    {
        $found = $this->db->query("SELECT name, rootpage FROM sqlite_master WHERE type = 'index' AND name IN ('" . implode("', '", self::INDEXES) . "') ORDER BY name");
        self::assertNotFalse($found);
        $out = [];
        while (($row = $found->fetchArray(SQLITE3_NUM)) !== false) {
            $out[RowCast::string($row[0] ?? null)] = RowCast::int($row[1] ?? null);
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function rows(): array
    {
        $found = $this->db->query('SELECT * FROM mediaserver_titles ORDER BY id');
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

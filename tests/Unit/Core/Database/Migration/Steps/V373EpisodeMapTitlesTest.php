<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V373EpisodeMapTitles;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\EpisodeMapOnTheProviderRow;
use Tests\Support\Database\SourceJudgmentsOnTheSourceRows;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V373EpisodeMapTitles.php
 *
 * A database of v371 keeps what the episode map works out on each provider row. The step moves every
 * value to `metadataprovider_episode_map_titles` as it is, drops the columns, and leaves the database
 * with the tables, indexes, triggers, and counts a fresh one of its day has, before V374 moved the ID
 * conflicts and the NFO echoes, and a second run changes nothing.
 */
final class V373EpisodeMapTitlesTest extends TestCase
{
    private const string NOW = '2026-12-21 12:00:00';

    /** @var list<string> */
    private const array MOVED = ['episodes_fit', 'episodes_at_number', 'episodes_at_another', 'episodes_at_special', 'episodes_without_match', 'episodes_to_review', 'newest_episode_fits', 'episode_map_key'];

    private SqliteConnection $db;

    private SchemaDdlOperations $ddl;

    private LoggerInterface $logger;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->logger = self::createStub(LoggerInterface::class);
        $this->ddl = new SchemaDdlOperations($main, $this->logger);
        (new CurrentSchema($main, $this->ddl))->create();
        // The database V373 left, before V374 moved the ID conflicts and the NFO echoes.
        SourceJudgmentsOnTheSourceRows::whole($this->db);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheStepGivesADatabaseOfV371WhatAFreshOneHas(): void
    {
        $fresh = $this->objects();
        EpisodeMapOnTheProviderRow::whole($this->db);
        self::assertNotSame($fresh, $this->objects());

        $step = new V373EpisodeMapTitles();
        self::assertSame(373, $step->targetVersion());
        self::assertTrue($step->apply($this->db, $this->ddl, $this->logger)->isSuccess());
        self::assertSame($fresh, $this->objects());
        self::assertSame($this->counted(), $this->counted(), 'The counted columns are read the same twice.');
        self::assertTrue($step->apply($this->db, $this->ddl, $this->logger)->isSuccess(), 'A second run finds the columns gone.');
        self::assertSame($fresh, $this->objects());
    }

    public function testEveryValueMovesAsItIsAndARowWithNoneGetsNoRow(): void
    {
        EpisodeMapOnTheProviderRow::whole($this->db);
        $this->seed();
        $this->exec("UPDATE metadataprovider_titles SET episodes_fit = 0, episodes_at_number = 4, episodes_at_another = 2, episodes_at_special = 1, episodes_without_match = 1,
            episodes_to_review = 3, newest_episode_fits = 0, episode_map_key = 'v11:abc' WHERE media_title_id = 1 AND connection_id = 3");
        $this->exec("UPDATE metadataprovider_titles SET episode_map_key = 'v11:def' WHERE media_title_id = 1 AND connection_id = 4");
        $before = $this->rows('SELECT id, ' . implode(', ', self::MOVED) . ' FROM metadataprovider_titles ORDER BY id');

        self::assertTrue((new V373EpisodeMapTitles())->apply($this->db, $this->ddl, $this->logger)->isSuccess());

        self::assertSame(
            array_values(array_filter($before, static fn(array $row): bool => $row['episode_map_key'] !== null)),
            $this->rows('SELECT provider_title_id AS id, ' . implode(', ', self::MOVED) . ' FROM metadataprovider_episode_map_titles ORDER BY provider_title_id'),
            'The two counted rows move whole, and the row of the movie gets none.',
        );
        self::assertSame(3, count($this->rows('SELECT id FROM metadataprovider_titles')), 'Every provider row stays.');
        self::assertSame([], array_intersect(self::MOVED, array_map(RowCast::string(...), array_column($this->rows('SELECT name FROM pragma_table_xinfo(\'metadataprovider_titles\')'), 'name'))));
    }

    public function testTheCountsAndTheGroupsFollowTheNewTable(): void
    {
        EpisodeMapOnTheProviderRow::whole($this->db);
        $this->seed();
        self::assertTrue((new V373EpisodeMapTitles())->apply($this->db, $this->ddl, $this->logger)->isSuccess());
        $this->exec('UPDATE cache_episode_order_groups SET owed = 0');
        $counts = $this->counts();

        $this->exec('INSERT INTO metadataprovider_episode_map_titles (provider_title_id, episodes_fit) SELECT id, 1 FROM metadataprovider_titles WHERE media_title_id = 1 AND connection_id = 3');

        self::assertSame($counts['metadataprovider_titles'], $this->counts()['metadataprovider_titles'], 'A map write leaves the provider rows\' count.');
        self::assertNotSame($counts['metadataprovider_episode_map_titles'], $this->counts()['metadataprovider_episode_map_titles']);
        self::assertSame([['media_title_id' => 1]], $this->rows('SELECT media_title_id FROM cache_episode_order_groups WHERE owed = 1'), 'Whether the files fit marks the series owed a new group.');
        self::assertStringNotContainsString('episodes_fit', $this->counted());
    }

    public function testAProviderRowsDeletionTakesItsMapRow(): void
    {
        $this->seed();
        $this->exec('PRAGMA foreign_keys = ON');
        $this->exec("INSERT INTO metadataprovider_episode_map_titles (provider_title_id, episodes_fit, episode_map_key) SELECT id, 1, 'k' FROM metadataprovider_titles");

        $this->exec('DELETE FROM metadataprovider_titles WHERE media_title_id = 1 AND connection_id = 3');

        self::assertSame(2, count($this->rows('SELECT provider_title_id FROM metadataprovider_episode_map_titles')));
    }

    /** A series with a TMDB and a TheTVDB row, and a movie with a TMDB row. */
    private function seed(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'tmdb-3', 'TMDB', 'themoviedb'), (4, 'tvdb-4', 'TheTVDB', 'thetvdb')");
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Show', '/tv/Show', 'series', '" . self::NOW . "', '" . self::NOW . "'),
            (2, 'Film', '/movies/Film', 'movie', '" . self::NOW . "', '" . self::NOW . "')");
        foreach ([[1, 3, 'themoviedb'], [1, 4, 'thetvdb'], [2, 3, 'themoviedb']] as [$title, $connection, $service]) {
            $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, created_at, updated_at)
                VALUES ({$title}, {$connection}, '{$service}', '{$title}{$connection}', 'source_id', '" . self::NOW . "', '" . self::NOW . "')");
        }
    }

    /**
     * Every table, index, and trigger with its SQL, and every column with its type, keyed by name.
     *
     * @return array<string, string>
     */
    private function objects(): array
    {
        $objects = [];
        foreach ($this->rows("SELECT type, name, sql FROM sqlite_master WHERE name NOT LIKE 'sqlite_%' ORDER BY type, name") as $row) {
            $name = RowCast::string($row['type'] ?? null) . ' ' . RowCast::string($row['name'] ?? null);
            $objects[$name] = (string) preg_replace('/\s+/', ' ', RowCast::string($row['sql'] ?? null));
            if (($row['type'] ?? null) === 'table') {
                // A column a step adds is written into the stored SQL after the others, so the columns are compared by name.
                $columns = array_map(static fn(array $column): string => RowCast::string($column['name'] ?? null) . ' ' . RowCast::string($column['type'] ?? null), $this->rows("SELECT name, type FROM pragma_table_xinfo('" . RowCast::string($row['name'] ?? null) . "')"));
                sort($columns);
                $objects[$name] = implode(', ', $columns);
            }
        }

        return $objects;
    }

    private function counted(): string
    {
        return RowCast::string($this->rows("SELECT columns FROM app_table_changes WHERE name = 'metadataprovider_titles'")[0]['columns'] ?? null);
    }

    /** @return array<string, int> */
    private function counts(): array
    {
        $counts = [];
        foreach ($this->rows('SELECT name, changes FROM app_table_changes') as $row) {
            $counts[RowCast::string($row['name'] ?? null)] = RowCast::int($row['changes'] ?? null);
        }

        return $counts;
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result, $this->db->lastErrorMsg());
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }
}

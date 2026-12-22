<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V374SourceJudgmentTables;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\SourceJudgmentsOnTheSourceRows;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V374SourceJudgmentTables.php
 *
 * A database of v373 keeps `echoes_nfo` on the media server rows and `id_conflict` on the provider
 * rows and the NFO files' rows. The step moves every set value into the tables of their own as it is,
 * drops the columns, and leaves the database with the tables, triggers, and counts a fresh one has,
 * and a second run changes nothing.
 */
final class V374SourceJudgmentTablesTest extends TestCase
{
    private const string NOW = '2026-12-22 12:00:00';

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
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheStepGivesADatabaseOfV373WhatAFreshOneHas(): void
    {
        $fresh = $this->objects();
        SourceJudgmentsOnTheSourceRows::whole($this->db);
        self::assertNotSame($fresh, $this->objects());

        $step = new V374SourceJudgmentTables();
        self::assertSame(374, $step->targetVersion());
        self::assertTrue($step->apply($this->db, $this->ddl, $this->logger)->isSuccess());
        self::assertSame($fresh, $this->objects());
        self::assertTrue($step->apply($this->db, $this->ddl, $this->logger)->isSuccess(), 'A second run finds the columns gone.');
        self::assertSame($fresh, $this->objects());
    }

    public function testEverySetValueMovesAsItIsAndAZeroGetsNoRow(): void
    {
        SourceJudgmentsOnTheSourceRows::whole($this->db);
        $this->seed();
        $this->exec("UPDATE metadataprovider_titles SET id_conflict = 1 WHERE media_title_id = 1 AND connection_id = 4");
        $this->exec('UPDATE nfo_titles SET id_conflict = 1 WHERE media_title_id = 2');
        $this->exec('UPDATE mediaserver_titles SET echoes_nfo = 1 WHERE id = 1');
        $this->exec('UPDATE mediaserver_volumes SET echoes_nfo = 1 WHERE id = 1');
        $this->exec('UPDATE mediaserver_entries SET echoes_nfo = 1 WHERE id = 2');

        self::assertTrue((new V374SourceJudgmentTables())->apply($this->db, $this->ddl, $this->logger)->isSuccess());

        self::assertSame(
            [['media_title_id' => 1, 'connection_id' => 4], ['media_title_id' => 2, 'connection_id' => 0]],
            $this->rows('SELECT media_title_id, connection_id FROM media_title_id_conflicts ORDER BY media_title_id'),
            'The TheTVDB row of the series and the NFO file of the movie conflict, and the TMDB row of the series does not.',
        );
        self::assertSame([['server_row_id' => 1]], $this->rows('SELECT server_row_id FROM mediaserver_title_nfo_echoes'));
        self::assertSame([['server_row_id' => 1]], $this->rows('SELECT server_row_id FROM mediaserver_volume_nfo_echoes'));
        self::assertSame([['server_row_id' => 2]], $this->rows('SELECT server_row_id FROM mediaserver_entry_nfo_echoes'));
        foreach (['metadataprovider_titles' => 'id_conflict', 'nfo_titles' => 'id_conflict', 'mediaserver_titles' => 'echoes_nfo', 'mediaserver_volumes' => 'echoes_nfo', 'mediaserver_entries' => 'echoes_nfo'] as $table => $column) {
            self::assertFalse($this->ddl->columnExists($table, $column), $table . '.' . $column);
        }
        self::assertSame(2, count($this->rows('SELECT id FROM mediaserver_entries')), 'Every server row stays.');
        self::assertStringNotContainsString('id_conflict', $this->counted());
    }

    public function testTheNewTablesCountTheirWritesAndTheirRowsGoWithTheirSourceRows(): void
    {
        $this->seed();
        $counts = $this->counts();
        $this->exec('INSERT INTO media_title_id_conflicts (media_title_id, connection_id) VALUES (1, 3), (1, 4)');
        $this->exec('INSERT INTO mediaserver_entry_nfo_echoes (server_row_id) VALUES (1), (2)');
        foreach (['media_title_id_conflicts', 'mediaserver_entry_nfo_echoes'] as $table) {
            self::assertNotSame($counts[$table], $this->counts()[$table], $table);
        }

        $this->exec('DELETE FROM metadataprovider_titles WHERE media_title_id = 1 AND connection_id = 3');
        self::assertSame([['connection_id' => 4]], $this->rows('SELECT connection_id FROM media_title_id_conflicts'), 'A provider row takes its own conflict.');

        // The app opens its database with foreign keys on.
        $this->exec('PRAGMA foreign_keys = ON');
        $this->exec('DELETE FROM mediaserver_entries WHERE id = 1');
        self::assertSame([['server_row_id' => 2]], $this->rows('SELECT server_row_id FROM mediaserver_entry_nfo_echoes'), 'A server row takes its mark.');
    }

    /**
     * A series with a TMDB and a TheTVDB row, a season, and two episodes, each with a Plex row; and a
     * movie with an NFO file.
     */
    private function seed(): void
    {
        $now = "'" . self::NOW . "'";
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'tmdb-3', 'TMDB', 'themoviedb'), (4, 'tvdb-4', 'TheTVDB', 'thetvdb'), (5, 'plex-5', 'Plex', 'plex')");
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Show', '/tv/Show', 'series', {$now}, {$now}), (2, 'Film', '/movies/Film', 'movie', {$now}, {$now})");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (1, 1, 1, {$now}, {$now})");
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (1, 1, 1, 1, {$now}, {$now}), (2, 1, 1, 2, {$now}, {$now})");
        foreach ([3 => 'themoviedb', 4 => 'thetvdb'] as $connection => $service) {
            $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, created_at, updated_at)
                VALUES (1, {$connection}, '{$service}', '1{$connection}', 'source_id', {$now}, {$now})");
        }
        $this->exec("INSERT INTO mediaserver_titles (id, media_title_id, connection_id, service, remote_id, created_at, updated_at) VALUES (1, 1, 5, 'plex', '10', {$now}, {$now})");
        $this->exec("INSERT INTO mediaserver_volumes (id, media_volume_id, connection_id, service, remote_id, created_at, updated_at) VALUES (1, 1, 5, 'plex', '11', {$now}, {$now})");
        $this->exec("INSERT INTO mediaserver_entries (id, media_entry_id, connection_id, service, remote_id, created_at, updated_at) VALUES (1, 1, 5, 'plex', '12', {$now}, {$now}), (2, 2, 5, 'plex', '13', {$now}, {$now})");
        $this->exec("INSERT INTO nfo_files (id, file_path, role_kind, media_title_id, file_size, file_mtime, created_at, updated_at) VALUES (1, '/movies/Film/movie.nfo', 'movie', 2, 1, 1, {$now}, {$now})");
        $this->exec("INSERT INTO nfo_titles (nfo_file_id, media_title_id, is_winner, created_at, updated_at) VALUES (1, 2, 1, {$now}, {$now})");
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

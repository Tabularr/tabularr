<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V331TitleMergeAndHistory;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Utils\RowCast;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V331TitleMergeAndHistory.php
 *
 * V331 gives a database of V330 the merged column of the titles, the Title History with its
 * triggers, and the pairs kept apart, as a fresh database has them. It keeps each pair a person
 * kept apart with Keep Both, drops the moved title pairs and their count, and cancels a queued
 * Keep as One Title. A second run changes nothing.
 */
final class V331TitleMergeAndHistoryTest extends LibraryMutationDatabaseTest
{
    public function testTheStepKeepsThePairsKeptApartAndBuildsTheHistory(): void
    {
        $this->becomeV330();
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES
                     (1, 'A', '/m/old/A', 'movie', 'now', 'now'), (2, 'A', '/m/new/A', 'movie', 'now', 'now'),
                     (3, 'B', '/m/old/B', 'movie', 'now', 'now'), (4, 'B', '/m/new/B', 'movie', 'now', 'now')");
        // Pair 1 waits for a decision, and pair 2 a person kept apart with Keep Both.
        $this->exec("INSERT INTO media_title_move_pairs (id, media_title_id, new_media_title_id, found_at, kept_apart_at, matched_while_away, open) VALUES
                     (1, 1, 2, 'now', NULL, 0, 1), (2, 3, 4, 'now', '2026-12-01 00:00:00', 0, 0)");
        $this->exec("INSERT INTO jobs (id, task_key, status, created_at) VALUES (1, '7c4ee5d0', 'queued', 'now'), (2, '7c4ee5d0', 'completed', 'now')");

        $step = new V331TitleMergeAndHistory();
        self::assertSame(331, $step->targetVersion());
        foreach ([1, 2] as $run) {
            self::assertTrue($step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger)->isSuccess(), 'Run ' . $run);
            self::assertSame(['3:4:2026-12-01 00:00:00'], $this->column("SELECT media_title_id || ':' || other_media_title_id || ':' || kept_apart_at FROM media_title_split_choices"), 'Run ' . $run);
        }
        self::assertSame(0, RowCast::int($this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'media_title_move_pairs'")));
        self::assertSame(0, RowCast::int($this->db->querySingle("SELECT COUNT(*) FROM app_table_changes WHERE name = 'media_title_move_pairs'")));
        self::assertSame(['1:canceled', '2:completed'], $this->column("SELECT id || ':' || status FROM jobs ORDER BY id"));
        self::assertSame($this->freshShape(), $this->shape(), 'The tables, indexes, and triggers are the ones a fresh database has.');

        $this->exec("UPDATE media_titles SET title_path = '/m/newer/A' WHERE id = 2");
        self::assertSame(['2:1:/m/new/A'], $this->column("SELECT media_title_id || ':' || action || ':' || value FROM media_title_events"), 'The triggers record a folder change.');
    }

    /** Takes V331's work away again and gives back the pairs table of V330. */
    private function becomeV330(): void
    {
        foreach ($this->column("SELECT name FROM sqlite_master WHERE type = 'trigger' AND name LIKE 'title_history_%'") as $trigger) {
            $this->exec('DROP TRIGGER ' . $trigger);
        }
        $this->exec('DROP TABLE media_title_events');
        $this->exec('DROP TABLE media_title_split_choices');
        $this->exec('DROP INDEX idx_media_titles_merged_into');
        $this->exec('ALTER TABLE media_titles DROP COLUMN merged_into_id');
        $this->exec('CREATE TABLE media_title_move_pairs (
            id INTEGER PRIMARY KEY AUTOINCREMENT, media_title_id INTEGER NOT NULL, new_media_title_id INTEGER NOT NULL,
            found_at TEXT NOT NULL, kept_apart_at TEXT, matched_while_away INTEGER NOT NULL DEFAULT 0, open INTEGER NOT NULL DEFAULT 0,
            UNIQUE (media_title_id, new_media_title_id))');
        $this->exec("INSERT OR IGNORE INTO app_table_changes (name, changes, columns) VALUES ('media_title_move_pairs', 5, NULL)");
    }

    /** @return list<string> */
    private function shape(): array
    {
        return $this->column("SELECT name || ' ' || sql FROM sqlite_master WHERE name LIKE '%title_history%' OR name LIKE '%media_title_events%'
            OR name LIKE '%kept_apart%' OR name = 'idx_media_titles_merged_into' ORDER BY name");
    }

    /** @return list<string> */
    private function freshShape(): array
    {
        $other = new \App\Core\Database\SqliteConnection(':memory:');
        $main = self::createStub(\App\Core\Database\MainDatabase::class);
        $main->method('getDb')->willReturn($other);
        (new CurrentSchema($main, new SchemaDdlOperations($main, $this->logger)))->create();
        $rows = [];
        $read = $other->query("SELECT name || ' ' || sql FROM sqlite_master WHERE name LIKE '%title_history%' OR name LIKE '%media_title_events%'
            OR name LIKE '%kept_apart%' OR name = 'idx_media_titles_merged_into' ORDER BY name");
        while ($read !== false && ($row = $read->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = RowCast::string($row[0] ?? null);
        }
        $other->close();

        return $rows;
    }

    /** @return list<string> */
    private function column(string $sql): array
    {
        return array_map(static fn(array $row): string => RowCast::string(array_values($row)[0] ?? null), $this->rows($sql));
    }
}

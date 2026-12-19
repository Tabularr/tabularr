<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V292MediaChangeJournal;
use App\Core\Database\Schema\MediaChangeJournal;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Utils\RowCast;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V292MediaChangeJournal.php
 *
 * V292 gives a database of V291 the journal of changed files and its triggers, which a fresh
 * database has. A write that gives a file, a media item, a title, or an item's entry link a new
 * value writes the id it changed, a write of the values a row holds writes nothing, a new file
 * writes nothing, and a second run of the step changes nothing.
 */
final class V292MediaChangeJournalTest extends LibraryMutationDatabaseTest
{
    public function testTheStepNamesItsOwnTables(): void
    {
        $file = (new \ReflectionClass(V292MediaChangeJournal::class))->getFileName();
        self::assertIsString($file);
        $source = (string) file_get_contents($file);

        self::assertStringNotContainsString('MediaChangeJournal::TABLES', $source, 'The step reads the live list of tables.');
        $tables = (new \ReflectionClassConstant(V292MediaChangeJournal::class, 'TABLES'))->getValue();
        $later = ['mediainfo_general_tracks' => true, 'mediainfo_video_tracks' => true, 'mediainfo_audio_tracks' => true, 'mediainfo_text_tracks' => true];
        self::assertSame(array_diff_key(MediaChangeJournal::TABLES, $later), $tables, 'The step writes the triggers a fresh database has, but those of V295 and V297.');
    }

    public function testTheStepBuildsWhatAFreshDatabaseHas(): void
    {
        $fresh = $this->objects();
        self::assertCount(11, $fresh, 'A fresh database has the two tables and nine triggers, besides those of V295.');
        foreach ($this->rows("SELECT name, type FROM sqlite_master WHERE name LIKE 'media_change%'") as $row) {
            $this->exec('DROP ' . RowCast::string($row['type'] ?? null) . ' IF EXISTS ' . RowCast::string($row['name'] ?? null));
        }
        self::assertSame([], $this->objects());

        $step = new V292MediaChangeJournal();
        self::assertSame(292, $step->targetVersion());
        foreach ([1, 2] as $run) {
            self::assertTrue($step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger)->isSuccess(), 'Run ' . $run);
            self::assertSame($fresh, $this->objects(), 'Run ' . $run);
        }
        self::assertSame(0, RowCast::int($this->db->querySingle('SELECT through FROM media_change_marks WHERE id = 1')));
    }

    public function testAChangeThatMattersWritesTheIdItChanged(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'A', '/m/A', 'movie', 'now', 'now'), (2, 'B', '/m/B', 'series', 'now', 'now')");
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (5, 1, 'media', 'now', 'now')");
        $this->exec("INSERT INTO media_files (id, media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (9, 5, NULL, '/m/A/a.mkv', 'a.mkv', 'mkv', 1, 1, 'now')");
        self::assertSame([], $this->journal(), 'A new file, item, or title writes nothing.');

        $this->exec("UPDATE media_files SET file_size = 1, filename = 'a.mkv' WHERE id = 9");
        $this->exec("UPDATE media_titles SET updated_at = 'later' WHERE id = 1");
        $this->exec("UPDATE media_items SET updated_at = 'later' WHERE id = 5");
        self::assertSame([], $this->journal(), 'A write of the values a row holds writes nothing.');

        $this->exec("UPDATE media_files SET deleted_at = 'now' WHERE id = 9");
        $this->exec("UPDATE media_items SET media_title_id = 2 WHERE id = 5");
        $this->exec("UPDATE media_titles SET kind = 'movie' WHERE id = 2");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, created_at, updated_at) VALUES (4, 2, 'now', 'now')");
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (3, 4, 2, 1, 'now', 'now')");
        $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (3, 5, 2, 1, 'now')");
        $this->exec("DELETE FROM media_files WHERE id = 9");
        self::assertSame(
            [[MediaChangeJournal::FILE, 9], [MediaChangeJournal::ITEM, 5], [MediaChangeJournal::TITLE, 2], [MediaChangeJournal::ITEM, 5], [MediaChangeJournal::FILE, 9]],
            $this->journal(),
        );
    }

    /** @return list<array{0: int, 1: int}> */
    private function journal(): array
    {
        return array_map(
            static fn(array $row): array => [RowCast::int($row['kind'] ?? null), RowCast::int($row['ref_id'] ?? null)],
            $this->rows('SELECT kind, ref_id FROM media_changes ORDER BY seq'),
        );
    }

    /** @return list<string> */
    private function objects(): array
    {
        return array_map(
            static fn(array $row): string => RowCast::string($row['name'] ?? null) . ' ' . RowCast::string($row['sql'] ?? null),
            $this->rows("SELECT name, sql FROM sqlite_master WHERE name LIKE 'media_change%' AND name NOT LIKE 'media_changes_mediainfo_%' ORDER BY 1"),
        );
    }
}

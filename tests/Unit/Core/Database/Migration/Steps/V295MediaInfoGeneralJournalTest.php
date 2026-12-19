<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V295MediaInfoGeneralJournal;
use App\Core\Database\Migration\Steps\V351MediaInfoDerivationVersions;
use App\Core\Database\Schema\MediaChangeJournal;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Utils\RowCast;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V295MediaInfoGeneralJournal.php
 *
 * V295 gives a database of V294 the triggers that write to the journal of changed files the id of
 * each file whose general MediaInfo row is added, changed, or removed, which a fresh database has.
 * A write of the values a row holds writes nothing, a change of a column no filter reads writes
 * nothing, and a second run of the step changes nothing.
 */
final class V295MediaInfoGeneralJournalTest extends LibraryMutationDatabaseTest
{
    public function testTheStepNamesItsOwnTable(): void
    {
        $file = (new \ReflectionClass(V295MediaInfoGeneralJournal::class))->getFileName();
        self::assertIsString($file);

        self::assertStringNotContainsString('MediaChangeJournal::TABLES', (string) file_get_contents($file), 'The step reads the live list of tables.');
        $tables = (new \ReflectionClassConstant(V295MediaInfoGeneralJournal::class, 'TABLES'))->getValue();
        // V349 adds the stamp of the MediaInfo rules and the mark of a file that waits for a read to the list.
        $fresh = array_intersect_key(MediaChangeJournal::TABLES, ['mediainfo_general_tracks' => true]);
        $fresh['mediainfo_general_tracks']['columns'] = array_values(array_diff($fresh['mediainfo_general_tracks']['columns'], ['derivation_version', 'waits_for_read']));
        self::assertSame($fresh, $tables, 'The step writes the triggers a fresh database had at the step.');
        $later = (new \ReflectionClassConstant(V351MediaInfoDerivationVersions::class, 'GENERAL_JOURNAL'))->getValue();
        self::assertSame(array_intersect_key(MediaChangeJournal::TABLES, ['mediainfo_general_tracks' => true]), $later, "V349 writes the general rows' triggers a fresh database has.");
    }

    public function testTheStepBuildsWhatAFreshDatabaseHas(): void
    {
        $fresh = $this->triggers();
        self::assertCount(3, $fresh, 'A fresh database journals an insert, a change, and a delete of a general MediaInfo row.');
        foreach ($fresh as $name => $sql) {
            $this->exec('DROP TRIGGER ' . $name);
        }

        $step = new V295MediaInfoGeneralJournal();
        self::assertSame(295, $step->targetVersion());
        foreach ([1, 2] as $run) {
            self::assertTrue($step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger)->isSuccess(), 'Run ' . $run);
            // V349 then writes the general rows' change trigger with the stamp and the mark.
            self::assertTrue((new V351MediaInfoDerivationVersions())->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger)->isSuccess(), 'Run ' . $run);
            self::assertSame($fresh, $this->triggers(), 'Run ' . $run);
        }
    }

    public function testAChangeOfTheGeneralRowWritesItsFile(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'A', '/m/A', 'movie', 'now', 'now')");
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (5, 1, 'media', 'now', 'now')");
        $this->exec("INSERT INTO media_files (id, media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (9, 5, NULL, '/m/A/a.mkv', 'a.mkv', 'mkv', 1, 1, 'now')");
        $this->exec('DELETE FROM media_changes');

        $this->exec("INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, video_count, audio_count, text_count) VALUES (9, 1, 1, 1, 1, 0)");
        $this->exec('UPDATE mediainfo_general_tracks SET text_count = 0, video_count = 1 WHERE media_file_id = 9');
        $this->exec("UPDATE mediainfo_general_tracks SET updated_at = 'later' WHERE media_file_id = 9");
        $this->exec('UPDATE mediainfo_general_tracks SET text_count = 2 WHERE media_file_id = 9');
        $this->exec('DELETE FROM mediainfo_general_tracks WHERE media_file_id = 9');

        self::assertSame([[MediaChangeJournal::FILE, 9], [MediaChangeJournal::FILE, 9], [MediaChangeJournal::FILE, 9]], array_map(
            static fn(array $row): array => [RowCast::int($row['kind'] ?? null), RowCast::int($row['ref_id'] ?? null)],
            $this->rows('SELECT kind, ref_id FROM media_changes ORDER BY seq'),
        ), 'The insert, the change of the subtitle count, and the delete each write the file, and the writes that change nothing a filter reads write nothing.');
    }

    /** @return array<string, string> */
    private function triggers(): array
    {
        $triggers = [];
        foreach ($this->rows("SELECT name, sql FROM sqlite_master WHERE type = 'trigger' AND name LIKE 'media_changes_mediainfo_general_tracks_%' ORDER BY 1") as $row) {
            $triggers[RowCast::string($row['name'] ?? null)] = RowCast::string($row['sql'] ?? null);
        }

        return $triggers;
    }
}

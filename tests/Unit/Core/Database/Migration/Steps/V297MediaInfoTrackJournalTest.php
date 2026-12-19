<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V297MediaInfoTrackJournal;
use App\Core\Database\Migration\Steps\V351MediaInfoDerivationVersions;
use App\Core\Database\Schema\MediaChangeJournal;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Utils\RowCast;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V297MediaInfoTrackJournal.php
 *
 * V297 gives a database of V296 the triggers that write to the journal of changed files the id of
 * each file whose video, audio, or text track is added, changed, or removed, which a fresh database
 * has. A write of the values a row holds writes nothing, and a second run of the step changes
 * nothing.
 */
final class V297MediaInfoTrackJournalTest extends LibraryMutationDatabaseTest
{
    private const array TRACK_TABLES = ['mediainfo_video_tracks' => true, 'mediainfo_audio_tracks' => true, 'mediainfo_text_tracks' => true];

    public function testTheStepNamesItsOwnTables(): void
    {
        $file = (new \ReflectionClass(V297MediaInfoTrackJournal::class))->getFileName();
        self::assertIsString($file);

        self::assertStringNotContainsString('MediaChangeJournal::TABLES', (string) file_get_contents($file), 'The step reads the live list of tables.');
        $tables = (new \ReflectionClassConstant(V297MediaInfoTrackJournal::class, 'TABLES'))->getValue();
        // V349 adds the two columns of the bitrate Tabularr reads to the video tracks' list.
        $fresh = array_intersect_key(MediaChangeJournal::TABLES, self::TRACK_TABLES);
        $fresh['mediainfo_video_tracks']['columns'] = array_values(array_diff($fresh['mediainfo_video_tracks']['columns'], ['bit_rate_figure', 'bit_rate_figure_source']));
        self::assertSame($fresh, $tables, 'The step writes the triggers a fresh database had at the step.');
        $later = (new \ReflectionClassConstant(V351MediaInfoDerivationVersions::class, 'VIDEO_JOURNAL'))->getValue();
        self::assertSame(array_intersect_key(MediaChangeJournal::TABLES, ['mediainfo_video_tracks' => true]), $later, 'V349 writes the video tracks\' triggers a fresh database has.');
    }

    public function testTheStepBuildsWhatAFreshDatabaseHas(): void
    {
        $fresh = $this->triggers();
        self::assertCount(9, $fresh, 'A fresh database journals an insert, a change, and a delete of each kind of track.');
        foreach ($fresh as $name => $sql) {
            $this->exec('DROP TRIGGER ' . $name);
        }

        $step = new V297MediaInfoTrackJournal();
        self::assertSame(297, $step->targetVersion());
        foreach ([1, 2] as $run) {
            self::assertTrue($step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger)->isSuccess(), 'Run ' . $run);
            // V349 then writes the video tracks' change trigger with the two bitrate columns.
            self::assertTrue((new V351MediaInfoDerivationVersions())->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger)->isSuccess(), 'Run ' . $run);
            self::assertSame($fresh, $this->triggers(), 'Run ' . $run);
        }
    }

    public function testAChangeOfATrackWritesItsFile(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'A', '/m/A', 'movie', 'now', 'now')");
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (5, 1, 'media', 'now', 'now')");
        $this->exec("INSERT INTO media_files (id, media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (9, 5, NULL, '/m/A/a.mkv', 'a.mkv', 'mkv', 1, 1, 'now')");
        $this->exec('DELETE FROM media_changes');

        $this->exec('INSERT INTO mediainfo_video_tracks (media_file_id, stream_order, width, height) VALUES (9, 0, 1920, 1080)');
        $this->exec('UPDATE mediainfo_video_tracks SET width = 1920 WHERE media_file_id = 9');
        $this->exec('UPDATE mediainfo_video_tracks SET width = 3840, height = 2160 WHERE media_file_id = 9');
        $this->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, stream_order, language) VALUES (9, 1, 'en')");
        $this->exec("INSERT INTO mediainfo_text_tracks (media_file_id, stream_order, language) VALUES (9, 2, 'en')");
        $this->exec('DELETE FROM mediainfo_audio_tracks WHERE media_file_id = 9');
        $this->exec('DELETE FROM mediainfo_video_tracks WHERE media_file_id = 9');

        self::assertSame(array_fill(0, 6, [MediaChangeJournal::FILE, 9]), array_map(
            static fn(array $row): array => [RowCast::int($row['kind'] ?? null), RowCast::int($row['ref_id'] ?? null)],
            $this->rows('SELECT kind, ref_id FROM media_changes ORDER BY seq'),
        ), 'Each insert, the change of the width, and each delete write the file, and the write of the width it held writes nothing.');
    }

    /** @return array<string, string> */
    private function triggers(): array
    {
        $triggers = [];
        foreach ($this->rows("SELECT name, sql FROM sqlite_master WHERE type = 'trigger' AND (name LIKE 'media_changes_mediainfo_video_tracks_%' OR name LIKE 'media_changes_mediainfo_audio_tracks_%' OR name LIKE 'media_changes_mediainfo_text_tracks_%') ORDER BY 1") as $row) {
            $triggers[RowCast::string($row['name'] ?? null)] = RowCast::string($row['sql'] ?? null);
        }

        return $triggers;
    }
}

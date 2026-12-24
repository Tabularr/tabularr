<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\MediaInfoTrackFigures;
use App\Core\Database\Migration\Steps\V377StoredFigures;
use App\Core\Database\ProviderYears;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\Schema\TableChangeCounts;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V377StoredFigures.php
 *
 * A database of v376 works out the figures of a file's tracks and a provider's year at every read. The
 * step gives it the tables, triggers, counts, and column a new database has, fills them, and changes
 * nothing when it runs again. RowsTabularrMadeAreDeletedTest covers the rows of New Subtitles it deletes.
 */
final class V377StoredFiguresTest extends TestCase
{
    private const string NOW = "'2026-12-23 12:00:00'";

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

    public function testTheStepGivesADatabaseOfV376WhatANewOneHasAndRunsTwice(): void
    {
        $fresh = $this->objects();
        $this->asOfV376();
        self::assertNotSame($fresh, $this->objects());
        self::assertSame(377, (new V377StoredFigures())->targetVersion());

        for ($run = 1; $run <= 2; $run++) {
            $this->step();
            self::assertSame($fresh, $this->objects(), 'Run ' . $run);
        }
    }

    public function testTheStepStoresTheFiguresOfEveryFileAndTheYearOfEveryTitle(): void
    {
        $this->asOfV376();
        foreach ([1, 2, 3] as $id) {
            $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ({$id}, 'T{$id}', '/tv/T{$id}', 'series', " . self::NOW . ', ' . self::NOW . ')');
            $this->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ({$id}, '/tv/{$id}.mkv', '{$id}.mkv', 'mkv', 1000, 1, " . self::NOW . ')');
        }
        $this->exec('INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, video_count) VALUES (1, 1, 1000, 1), (2, 1, 1000, NULL)');
        $this->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, stream_size, title, \"forced\", language_normalized) VALUES (1, 300, 'Commentary', 1, 'EN'), (1, NULL, NULL, 0, 'FR')");
        $this->exec("INSERT INTO mediainfo_text_tracks (media_file_id, stream_size, title, \"forced\", language_normalized) VALUES (1, 20, 'English for the hearing impaired', 0, 'EN')");
        $this->exec("INSERT INTO connections (id, config_key, name, type, enabled) VALUES (1, 'a', 'TVDB', 'thetvdb', 1), (2, 'b', 'TMDB', 'themoviedb', 1)");
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, year, created_at, updated_at) VALUES
            (1, 2, 'themoviedb', '1', 'search', 2005, 'now', 'now'), (1, 1, 'thetvdb', '2', 'search', 2004, 'now', 'now'), (2, 2, 'themoviedb', '3', 'search', NULL, 'now', 'now')");

        for ($run = 1; $run <= 2; $run++) {
            $this->step();
            self::assertSame([[1, 320, 2, 1, 1, 0, 1], [2, null, null, null, null, null, null]], $this->rows('SELECT * FROM mediainfo_track_figures ORDER BY 1'), 'Run ' . $run);
            self::assertSame([[1, 2004]], $this->rows('SELECT * FROM media_title_provider_years ORDER BY 1'), 'Run ' . $run);
        }
    }

    /** The number of a checked track is read from the check's own row, or from the video its key names, and only while that is the video of the check. */
    public function testTheStepKeepsTheNumberOfACheckedTrackWhereItIsProven(): void
    {
        $this->asOfV376();
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'T', '/tv/T', 'series', " . self::NOW . ', ' . self::NOW . ')');
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (1, 1, 'media', " . self::NOW . ', ' . self::NOW . ')');
        foreach ([10 => 'AA', 20 => 'BB'] as $id => $edge) {
            $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, edge_hash, created_at) VALUES ({$id}, 1, '/tv/{$id}.mp4', '{$id}.mp4', 'mp4', {$id}, 1, X'{$edge}', " . self::NOW . ')');
        }
        $this->exec("INSERT INTO media_subtitle_checks (id, media_item_id, subtitle_kind, subtitle_hash, video_edge_hash, video_size, check_kind, checked_at) VALUES
            (1, 1, 'track', 'track:10:order:2', X'AA', 10, 'marked', 'now'),
            (2, 1, 'track', 'track:10:order:2', X'BB', 20, 'marked', 'now'),
            (3, 1, 'track', 'track:10:uid:7', X'BB', 20, 'marked', 'now'),
            (4, 1, 'track', 'track:10:order:3', X'CC', 30, 'marked', 'now'),
            (5, 1, 'file', 'a hash', X'AA', 10, 'marked', 'now')");
        $this->exec("INSERT INTO media_new_subtitles (media_item_id, media_file_id, track_number, subtitle_hash, source_kind, reason_kind, listed_at, checked_at, media_subtitle_check_id) VALUES
            (1, 20, 1, 'track:10:order:2', 'embedded', 'new', 'now', 'now', 2), (1, 10, 4, 'track:10:uid:7', 'embedded', 'new', 'now', 'now', 3)");

        $this->step();

        self::assertSame(
            [[1, 2], [2, 1], [3, null], [4, null], [5, null]],
            $this->rows('SELECT id, track_number FROM media_subtitle_checks ORDER BY id'),
            'The key of 1 names the video of its check, the row of 2 is on it, the row of 3 is on another video, and nothing knows the video of 4.',
        );
    }

    private function step(): void
    {
        $result = (new V377StoredFigures())->apply($this->db, $this->ddl, $this->logger);
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** Gives the database the shape of v376: no stored figures, years, or track numbers, and every write to the ledger counted. */
    private function asOfV376(): void
    {
        foreach ($this->rows("SELECT name FROM sqlite_master WHERE type = 'trigger' AND (sql LIKE '%" . ProviderYears::TABLE . "%' OR name LIKE 'app_table_changes_scan_owed_work_items%' OR name LIKE 'app_table_changes_mediainfo_track_figures%')") as [$name]) {
            $this->exec('DROP TRIGGER ' . RowCast::string($name));
        }
        $this->exec('DROP TABLE ' . MediaInfoTrackFigures::TABLE);
        $this->exec('DROP TABLE ' . ProviderYears::TABLE);
        $this->exec("DELETE FROM app_table_changes WHERE name IN ('" . MediaInfoTrackFigures::TABLE . "', '" . ProviderYears::TABLE . "')");
        $this->exec('ALTER TABLE media_subtitle_checks DROP COLUMN track_number');
        foreach (TableChangeCounts::statements(['scan_owed_work_items' => ['columns' => ['reason', 'subject_path', 'attempts'], 'inserts' => true, 'changed' => true]]) as $sql) {
            $this->exec($sql);
        }
    }

    /**
     * Every table, index, and trigger with its SQL, and every column with its type, keyed by name, and
     * the tables whose writes are counted.
     *
     * @return array<string, mixed>
     */
    private function objects(): array
    {
        $objects = ['counted' => $this->rows('SELECT name, columns FROM app_table_changes ORDER BY name')];
        foreach ($this->rows("SELECT type, name, sql FROM sqlite_master WHERE name NOT LIKE 'sqlite_%' ORDER BY type, name") as [$type, $name, $sql]) {
            $objects[RowCast::string($name)] = $type === 'table'
                ? $this->rows("SELECT name, type, \"notnull\", dflt_value, pk FROM pragma_table_xinfo('" . RowCast::string($name) . "') ORDER BY cid")
                : preg_replace('/\s+/', ' ', RowCast::string($sql));
        }

        return $objects;
    }

    /** @return list<list<mixed>> */
    private function rows(string $sql): array
    {
        $rows = [];
        $read = $this->db->query($sql);
        self::assertNotFalse($read, $this->db->lastErrorMsg());
        while (($row = $read->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = array_values($row);
        }

        return $rows;
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg() . "\n" . $sql);
    }
}

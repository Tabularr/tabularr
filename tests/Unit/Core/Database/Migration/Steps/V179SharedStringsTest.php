<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V179SharedStrings;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SharedStrings;
use App\Core\Utils\RowCast;
use Tests\Support\Database\ChangeCountsBeforeV279;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * V179 moves each encoder settings string and each overview into `shared_strings`, one row per
 * distinct value and kind, and leaves every row naming the text it held. An empty overview
 * becomes no reference, and applying it twice changes nothing.
 */
final class V179SharedStringsTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-11-14 12:00:00';

    /** The five tables whose `summary` V179 replaces. */
    private const array OVERVIEW_TABLES = ['mediaserver_titles', 'mediaserver_volumes', 'mediaserver_entries', 'mediamanager_titles', 'mediamanager_entries'];

    public function testItTargetsOneHundredSeventyNine(): void
    {
        self::assertSame(179, (new V179SharedStrings())->targetVersion());
    }

    public function testEachRowNamesTheTextItHeldAndEqualTextIsStoredOnce(): void
    {
        $this->restoreTheV178Shape();
        // The satellite rows need no canonical parents for a column move.
        $this->exec('PRAGMA foreign_keys = OFF');
        $this->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (1, '/m/a.mkv', 'a.mkv', 'mkv', 1, 1, '" . self::NOW . "')");
        $this->exec('INSERT INTO mediainfo_video_tracks (id, media_file_id) VALUES (1, 1), (2, 1), (3, 1)');
        $this->exec("INSERT INTO mediainfo_video_track_settings (mediainfo_video_track_id, encoded_library_settings) VALUES (1, 'crf=18'), (2, 'crf=18')");
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex-1', 'Plex', 'plex'), (2, 'sonarr-2', 'Sonarr', 'sonarr')");
        $this->exec("INSERT INTO mediaserver_titles (id, media_title_id, connection_id, service, remote_id, summary, created_at, updated_at)
            VALUES (1, 1, 1, 'plex', 't1', 'A story.', '" . self::NOW . "', '" . self::NOW . "'),
                   (2, 2, 1, 'plex', 't2', '', '" . self::NOW . "', '" . self::NOW . "'),
                   (3, 3, 1, 'plex', 't3', NULL, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO mediamanager_entries (id, media_entry_id, connection_id, service, summary, created_at, updated_at)
            VALUES (1, 1, 2, 'sonarr', 'A story.', '" . self::NOW . "', '" . self::NOW . "'),
                   (2, 2, 2, 'sonarr', 'crf=18', '" . self::NOW . "', '" . self::NOW . "')");
        $step = new V179SharedStrings();
        $ddl = new SchemaDdlOperations($this->main, $this->logger);

        $first = $step->apply($this->db, $ddl, $this->logger);
        self::assertTrue($first->isSuccess(), $first->getMessage());
        $second = $step->apply($this->db, $ddl, $this->logger);
        self::assertTrue($second->isSuccess(), $second->getMessage());

        self::assertFalse($ddl->columnExists('mediainfo_video_track_settings', 'encoded_library_settings'));
        foreach (self::OVERVIEW_TABLES as $table) {
            self::assertFalse($ddl->columnExists($table, 'summary'), $table);
            self::assertTrue($ddl->columnExists($table, 'summary_id'), $table);
        }
        self::assertSame(
            [[1, 'crf=18'], [2, 'A story.'], [2, 'crf=18']],
            array_map(
                static fn(array $row): array => [RowCast::int($row['kind'] ?? null), RowCast::string($row['value'] ?? null)],
                $this->rows('SELECT kind, value FROM shared_strings ORDER BY kind, value'),
            ),
        );
        self::assertSame(['crf=18', 'crf=18', null], $this->texts('mediainfo_video_tracks', 'encoded_library_settings_id'));
        self::assertSame(['A story.', null, null], $this->texts('mediaserver_titles', 'summary_id'));
        self::assertSame(['A story.', 'crf=18'], $this->texts('mediamanager_entries', 'summary_id'));
        foreach ($this->rows('SELECT hash, value FROM shared_strings') as $row) {
            self::assertSame(SharedStrings::hash(RowCast::string($row['value'] ?? null)), RowCast::int($row['hash'] ?? null));
        }
    }

    /** The settings side table and the five text columns, as v178 had them. */
    private function restoreTheV178Shape(): void
    {
        ChangeCountsBeforeV279::main($this->db);
        $this->exec('CREATE TABLE mediainfo_video_track_settings (
            mediainfo_video_track_id INTEGER PRIMARY KEY,
            encoded_library_settings TEXT NOT NULL,
            FOREIGN KEY(mediainfo_video_track_id) REFERENCES mediainfo_video_tracks(id) ON DELETE CASCADE
        )');
        $this->exec('ALTER TABLE mediainfo_video_tracks DROP COLUMN encoded_library_settings_id');
        foreach (self::OVERVIEW_TABLES as $table) {
            $this->exec('ALTER TABLE ' . $table . ' DROP COLUMN summary_id');
            $this->exec('ALTER TABLE ' . $table . ' ADD COLUMN summary TEXT');
        }
        $this->exec('DROP TABLE shared_strings');
    }

    /** @return list<string|null> the text each row of `$table` names, by row id */
    private function texts(string $table, string $column): array
    {
        return array_map(
            static fn(array $row): ?string => RowCast::nullableString($row['value'] ?? null),
            $this->rows('SELECT s.value FROM ' . $table . ' t LEFT JOIN shared_strings s ON s.id = t.' . $column . ' ORDER BY t.id'),
        );
    }
}

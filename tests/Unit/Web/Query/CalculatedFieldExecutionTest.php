<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\MainDatabase;
use App\Core\Database\MediaInfoTrackFigures;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\MediaInfoDerivation;
use App\MediaTable\Fields\CalculatedFieldCatalog;
use App\Web\Models\MediaQueryState;
use App\Web\Query\CalculatedRollupMaterializer;
use App\Web\Query\MediaTableQueryBuilder;
use PHPUnit\Framework\TestCase;
use Tests\Support\DeclaredCatalogs;

/**
 * End-to-end execution tests for calculated fields: a real SQLite schema, the real
 * query builder, and real bound statements.
 *
 * A calculated field is only correct if the generated SQL *runs*. Its expression
 * references aliases (mi, me, mg) and derived-table aliases that another part of the
 * builder is responsible for joining. A unit test on the catalog alone cannot catch a
 * missing join; this can, because SQLite raises "no such column" the moment one is absent.
 */
final class CalculatedFieldExecutionTest extends TestCase
{
    private function createDb(): SqliteConnection
    {
        $db = new SqliteConnection(':memory:');
        $db->exec('CREATE TABLE media_files (
            id INTEGER PRIMARY KEY, media_item_id INTEGER, library_id INTEGER,
            file_path TEXT, filename TEXT, file_extension TEXT, file_size INTEGER,
            edge_hash BLOB, file_mtime INTEGER, deleted_at TEXT, deleted_reason TEXT, created_at TEXT,
            directory TEXT
        )');
        $db->exec("CREATE TABLE media_items (id INTEGER PRIMARY KEY, media_title_id INTEGER, part_number INTEGER, kind TEXT NOT NULL DEFAULT 'media', extra_key TEXT, media_title_extra_id INTEGER, video_item_id INTEGER)");
        $db->exec('CREATE TABLE media_titles (id INTEGER PRIMARY KEY, title TEXT, kind TEXT)');
        $db->exec('CREATE TABLE media_file_server_added_dates (media_file_id INTEGER PRIMARY KEY, added_at INTEGER NOT NULL)');
        $db->exec('CREATE TABLE media_file_first_mtimes (media_file_id INTEGER PRIMARY KEY, first_mtime INTEGER NOT NULL)');
        $db->exec('CREATE TABLE media_title_details (media_title_id INTEGER PRIMARY KEY, genres_json TEXT)');
        $db->exec('CREATE TABLE mediamanager_titles (id INTEGER PRIMARY KEY, media_title_id INTEGER, connection_id INTEGER)');
        $db->exec('CREATE TABLE media_volumes (id INTEGER PRIMARY KEY, media_title_id INTEGER, number INTEGER)');
        $db->exec('CREATE TABLE media_entries (id INTEGER PRIMARY KEY, media_volume_id INTEGER, media_title_id INTEGER, number INTEGER)');
        $db->exec('CREATE TABLE media_entry_items (media_entry_id INTEGER, media_item_id INTEGER, media_title_id INTEGER, position INTEGER)');
        $db->exec('CREATE TABLE mediainfo_general_tracks (media_file_id INTEGER, duration REAL, overall_bit_rate INTEGER,
            video_count INTEGER, audio_count INTEGER, text_count INTEGER, image_count INTEGER, menu_count INTEGER, other_count INTEGER, derivation_version INTEGER NOT NULL DEFAULT ' . MediaInfoDerivation::VERSION . ', waits_for_read INTEGER NOT NULL DEFAULT 0)');
        $db->exec('CREATE TABLE mediainfo_audio_tracks (id INTEGER PRIMARY KEY, media_file_id INTEGER, language_normalized TEXT,
            format TEXT, channels INTEGER, bit_rate INTEGER, stream_size INTEGER, title TEXT, "default" INTEGER, "forced" INTEGER)');
        $db->exec('CREATE TABLE mediainfo_text_tracks (id INTEGER PRIMARY KEY, media_file_id INTEGER, language_normalized TEXT,
            format TEXT, stream_size INTEGER, title TEXT, "default" INTEGER, "forced" INTEGER)');
        $db->exec('CREATE TABLE mediainfo_video_tracks (id INTEGER PRIMARY KEY, media_file_id INTEGER, height INTEGER, hdr_format TEXT, stream_size INTEGER, format TEXT, extra_json TEXT, frame_count INTEGER)');
        $db->exec(MediaInfoTrackFigures::DDL);
        $db->exec('CREATE TABLE media_title_people (media_title_id INTEGER, person_id INTEGER, role_kind TEXT, sort_order INTEGER, id INTEGER, provider_connection_id INTEGER, server_connection_id INTEGER)');
        $db->exec('CREATE TABLE connections (id INTEGER PRIMARY KEY, type TEXT, enabled INTEGER NOT NULL DEFAULT 1, deleted_at TEXT)');
        // The rule that picks a title's main provider reads the source order and a title's chosen first source.
        $db->exec('CREATE TABLE app_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT, deleted_at TEXT)');
        $db->exec('CREATE TABLE media_title_metadata_choices (media_title_id INTEGER PRIMARY KEY, first_source TEXT)');
        $db->exec('CREATE TABLE media_entry_people (media_entry_id INTEGER, person_id INTEGER, role_kind TEXT, sort_order INTEGER, id INTEGER)');
        $db->exec('CREATE TABLE people (id INTEGER PRIMARY KEY, name TEXT)');

        // The data query pins its sort index with INDEXED BY, which is a hard error when
        // the index is absent. So the harness must carry the ones the builder can name.
        $db->exec('CREATE INDEX idx_media_files_sort_created_at ON media_files(created_at, id DESC) WHERE deleted_at IS NULL');
        $db->exec('CREATE INDEX idx_media_files_sort_file_path ON media_files(file_path, id ASC) WHERE deleted_at IS NULL');
        $db->exec('CREATE INDEX idx_media_files_sort_group_file_extension ON media_files(directory, file_extension COLLATE NOCASE, id DESC) WHERE deleted_at IS NULL');

        return $db;
    }

    /**
     * Two titles. Title 1 holds two files: file 1 has English + German audio, file 2 has
     * English only. Title 2 holds a single file with no audio rows at all.
     */
    private function seed(SqliteConnection $db): void
    {
        $db->exec("INSERT INTO media_titles (id, title) VALUES (1, 'Show A'), (2, 'Show B')");
        $db->exec("INSERT INTO media_title_details (media_title_id, genres_json) VALUES (1, '[\"Drama\",\"Comedy\"]')");
        $db->exec('INSERT INTO media_items (id, media_title_id, part_number) VALUES (1, 1, 1), (2, 1, 1), (3, 2, 1)');
        $db->exec('INSERT INTO media_volumes (id, media_title_id, number) VALUES (1, 1, 1)');
        $db->exec('INSERT INTO media_entries (id, media_volume_id, media_title_id, number) VALUES (1, 1, 1, 1), (2, 1, 1, 2), (3, 1, 1, 3)');
        // Entries 1 and 2 have a file; entry 3 is a missing episode.
        $db->exec('INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position) VALUES (1, 1, 1, 1), (2, 2, 1, 1)');

        $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, deleted_at, created_at, directory)
                   VALUES (1, 1, '/m/A/e1.mkv', 'e1.mkv', 'mkv', 1000, NULL, '2026-01-01 00:00:00', '/m/A')");
        $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, deleted_at, created_at, directory)
                   VALUES (2, 2, '/m/A/e2.mkv', 'e2.mkv', 'mkv', 3000, NULL, '2026-01-02 00:00:00', '/m/A')");
        $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, deleted_at, created_at, directory)
                   VALUES (3, 3, '/m/B/f.mkv', 'f.mkv', 'mkv', 500, NULL, '2026-01-03 00:00:00', '/m/B')");

        // File 1: two languages. File 2: one. File 3: none.
        $db->exec("INSERT INTO mediainfo_audio_tracks (id, media_file_id, language_normalized, format, channels) VALUES (1, 1, 'en', 'AC-3', 6)");
        $db->exec("INSERT INTO mediainfo_audio_tracks (id, media_file_id, language_normalized, format, channels) VALUES (2, 1, 'de', 'AC-3', 2)");
        $db->exec("INSERT INTO mediainfo_audio_tracks (id, media_file_id, language_normalized, format, channels) VALUES (3, 2, 'en', 'AAC', 2)");

        $db->exec('INSERT INTO mediainfo_general_tracks (media_file_id, duration, overall_bit_rate, video_count, audio_count, text_count, image_count, menu_count, other_count)
                   VALUES (1, 100.0, 1000, 1, 2, 0, 0, 0, 0), (2, 300.0, 3000, 1, 1, 0, 0, 0, 0), (3, 50.0, 500, 1, 0, 0, 0, 0, 0)');
        $db->exec(MediaInfoTrackFigures::writeSql('1 = 1'));
    }

    /** @param array<int, array<string, mixed>> $filterRules */
    private function makeState(array $filterRules): MediaQueryState
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = 'created_at';
        $state->dir = 'desc';
        $state->page = 1;
        $state->perPage = 1000;
        $state->view = 'flat';
        $state->path = '';
        $state->activeLibraryIds = [];
        $state->filterPresetId = null;
        $state->columnPresetId = null;
        $state->mode = 'paged';
        $state->filterRules = $filterRules;

        return $state;
    }

    /** @return list<int> media_file ids matching the filter, via the real count+data queries. */
    private function runFilter(SqliteConnection $db, string $source, string $field, string $operator, string $value): array
    {
        return $this->runFilterValues($db, $source, $field, $operator, [$value]);
    }

    /** @param list<string> $values
     * @return list<int>
     */
    private function runFilterValues(SqliteConnection $db, string $source, string $field, string $operator, array $values): array
    {
        $state = $this->makeState([[
            'source' => $source, 'field' => $field, 'operator' => $operator, 'values' => $values,
        ]]);

        $runner = new SqliteStatementRunner($db, self::createStub(LoggerInterface::class));

        // The count query must execute too. It resolves dependencies separately from the
        // data query (forCount = true), so a join wired only for projection would slip past.
        $countQuery = (new MediaTableQueryBuilder())->buildCountQuery($state);
        $countResult = $runner->fetchScalarInt($countQuery->sql, $countQuery->bindings, 'calc count', 'Test');
        self::assertTrue($countResult->isSuccess(), "Count query failed for {$source}.{$field}: " . $countQuery->sql);

        $dataQuery = (new MediaTableQueryBuilder())->buildDataQuery($state, ['file.filename']);
        $rowsResult = $runner->fetchAll($dataQuery->sql, $dataQuery->bindings, 'calc data', 'Test');
        self::assertTrue($rowsResult->isSuccess(), "Data query failed for {$source}.{$field}: " . $dataQuery->sql);

        $ids = [];
        foreach ($rowsResult->getValue() as $row) {
            $ids[] = Cast::toInt($row['id'] ?? 0);
        }
        sort($ids);

        self::assertSame(count($ids), $countResult->getValue(), 'Count and data queries disagree.');

        return $ids;
    }

    /**
     * A title's running time sums each item's longest video. Two versions of part 1 count as the
     * longer one, part 2 adds its own, and the extra adds nothing. Each item counts its own files.
     */
    public function testTitleTotalDurationCountsEachItemsLongestVideoAndNoExtra(): void
    {
        $db = $this->createDb();
        $this->seed($db);
        $db->exec("INSERT INTO media_titles (id, title, kind) VALUES (3, 'Film', 'movie')");
        $db->exec("INSERT INTO media_items (id, media_title_id, part_number, kind, extra_key, media_title_extra_id) VALUES (4, 3, 1, 'media', NULL, NULL), (5, 3, 2, 'media', NULL, NULL), (6, 3, 1, 'extra', 'trailer:film', 1)");
        foreach ([[4, 4, 90.0], [5, 4, 120.0], [6, 5, 60.0], [7, 6, 30.0]] as [$file, $item, $duration]) {
            $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, created_at, directory)
                       VALUES ({$file}, {$item}, '/m/F/{$file}.mkv', '{$file}.mkv', 'mkv', 1, '2026-01-0{$file} 00:00:00', '/m/F')");
            $db->exec("INSERT INTO mediainfo_general_tracks (media_file_id, duration) VALUES ({$file}, {$duration})");
        }

        self::assertSame([4, 5, 6, 7], $this->runFilter($db, 'calc_title', 'total_duration', 'eq', '180'));
        self::assertSame([1, 2], $this->runFilter($db, 'calc_title', 'total_duration', 'eq', '400'));
        // Files on This Item counts the film with its version, and the extra alone.
        self::assertSame([4, 5], $this->runFilter($db, 'calc_file', 'item_file_count', 'eq', '2'));
    }

    /**
     * Each copy of a film or an episode has a line of versions, an item, of its own. The rollups
     * that counted the files of one item count them across the lines of one identity, so two
     * copies of a film's first part count once in its running time and are two files on it.
     */
    public function testCopiesOnLinesOfTheirOwnCountAsOneIdentity(): void
    {
        $db = $this->createDb();
        $this->seed($db);
        $db->exec("INSERT INTO media_titles (id, title, kind) VALUES (3, 'Film', 'movie')");
        $db->exec("INSERT INTO media_items (id, media_title_id, part_number, kind) VALUES (4, 3, 1, 'media'), (8, 3, 1, 'media'), (5, 3, 2, 'media'), (9, 1, 1, 'media'), (10, 1, 1, 'media')");
        $db->exec('INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position) VALUES (3, 9, 1, 1), (3, 10, 1, 1)');
        foreach ([[4, 4, 90.0], [8, 8, 100.0], [6, 5, 120.0], [9, 9, 40.0], [10, 10, 40.0]] as [$file, $item, $duration]) {
            $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, created_at, directory)
                       VALUES ({$file}, {$item}, '/m/F/{$file}.mkv', '{$file}.mkv', 'mkv', 1, '2026-01-0" . ($file % 10) . " 00:00:00', '/m/F')");
            $db->exec("INSERT INTO mediainfo_general_tracks (media_file_id, duration) VALUES ({$file}, {$duration})");
        }

        self::assertSame([4, 6, 8], $this->runFilter($db, 'calc_title', 'total_duration', 'eq', '220'));
        self::assertSame([4, 8, 9, 10], $this->runFilter($db, 'calc_file', 'item_file_count', 'eq', '2'));
        self::assertSame([4, 6, 8], $this->runFilter($db, 'calc_title', 'item_count', 'eq', '2'));
        self::assertSame([1, 2, 9, 10], $this->runFilter($db, 'calc_entry', 'item_count', 'eq', '1'));
    }

    public function testCorrelatedAudioLanguageCountFiltersOnDistinctLanguages(): void
    {
        $db = $this->createDb();
        $this->seed($db);

        // Only file 1 carries more than one distinct audio language.
        self::assertSame([1], $this->runFilter($db, 'calc_audio', 'language_count', 'gt', '1'));
    }

    /**
     * The affinity trap: eq on a physical column takes the IN-list route, which binds
     * TEXT and leans on column affinity to coerce it. An expression has no affinity, so
     * `(SELECT COUNT(…)) = '2'` would compare integer to string and match nothing.
     */
    public function testEqualityOnACalculatedFieldMatchesNumerically(): void
    {
        $db = $this->createDb();
        $this->seed($db);

        self::assertSame([1], $this->runFilter($db, 'calc_audio', 'language_count', 'eq', '2'));
        self::assertSame([2], $this->runFilter($db, 'calc_audio', 'language_count', 'eq', '1'));
        // Files with no audio rows count as zero, not NULL.
        self::assertSame([3], $this->runFilter($db, 'calc_audio', 'language_count', 'eq', '0'));
        self::assertSame([1, 2], $this->runFilter($db, 'calc_audio', 'language_count', 'neq', '0'));
    }

    /**
     * eq/neq take a value list, like the physical-column IN route. A second value must
     * not be silently dropped.
     */
    public function testEqualityOnACalculatedFieldAcceptsAValueList(): void
    {
        $db = $this->createDb();
        $this->seed($db);

        // Language counts: file 1 to 2, file 2 to 1, file 3 to 0.
        self::assertSame([1, 3], $this->runFilterValues($db, 'calc_audio', 'language_count', 'eq', ['0', '2']));
        self::assertSame([2], $this->runFilterValues($db, 'calc_audio', 'language_count', 'neq', ['0', '2']));
    }

    /**
     * Container overhead must be NULL. Not the full file size. When no track reports a
     * stream size (unscanned files, containers without per-stream sizes). Reporting the
     * whole file as "overhead" would turn every `>` filter into false positives.
     */
    public function testContainerOverheadIsNullWhenNoStreamSizeIsMeasured(): void
    {
        $db = $this->createDb();
        $this->seed($db);
        // File 1 (size 1000) gets measured streams: 200 + 100 audio bytes to 700 overhead.
        $db->exec('UPDATE mediainfo_audio_tracks SET stream_size = 200 WHERE id = 1');
        $db->exec('UPDATE mediainfo_audio_tracks SET stream_size = 100 WHERE id = 2');
        $db->exec(MediaInfoTrackFigures::writeSql('1 = 1'));

        self::assertSame([1], $this->runFilter($db, 'calc_general', 'container_overhead_bytes', 'eq', '700'));
        self::assertSame([1], $this->runFilterValues($db, 'calc_general', 'container_overhead_bytes', 'is_not_null', []));
        // Files 2 and 3 carry no measured stream sizes at all to NULL, never file_size.
        self::assertSame([2, 3], $this->runFilterValues($db, 'calc_general', 'container_overhead_bytes', 'is_null', []));
        self::assertSame([], $this->runFilter($db, 'calc_general', 'container_overhead_bytes', 'gt', '700'));
    }

    public function testDerivedTitleFileCountFiltersAcrossTheWholeTitle(): void
    {
        $db = $this->createDb();
        $this->seed($db);

        // Title 1 has two files (ids 1, 2); title 2 has one (id 3).
        self::assertSame([1, 2], $this->runFilter($db, 'calc_title', 'file_count', 'gt', '1'));
        self::assertSame([3], $this->runFilter($db, 'calc_title', 'file_count', 'eq', '1'));
    }

    public function testDerivedFieldSpanningTwoRollupsExecutes(): void
    {
        $db = $this->createDb();
        $this->seed($db);

        // Title 1 defines 3 entries and 2 of them have a file to 1 missing.
        self::assertSame([1, 2], $this->runFilter($db, 'calc_title', 'missing_entry_count', 'eq', '1'));
    }

    public function testVolumeAverageAndDeviationExecuteThroughTheEntriesJoin(): void
    {
        $db = $this->createDb();
        $this->seed($db);

        // Season average size = (1000 + 3000) / 2 = 2000. File 1 is 50% below it,
        // file 2 is 50% above. The FindAbnormalEpisodeSize measure, in SQL.
        self::assertSame([1], $this->runFilter($db, 'calc_volume', 'file_size_deviation_pct', 'lt', '0'));
        self::assertSame([2], $this->runFilter($db, 'calc_volume', 'file_size_deviation_pct', 'gt', '0'));
        self::assertSame([1, 2], $this->runFilter($db, 'calc_volume', 'avg_file_size', 'eq', '2000'));
    }

    /** A subtitle beside its episode has a size, a duration, and a bitrate, and is in no average. */
    public function testAveragesLeaveOutFilesThatCarryNoMedia(): void
    {
        $db = $this->createDb();
        $this->seed($db);
        $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, deleted_at, created_at, directory)
                   VALUES (4, 1, '/m/A/e1.srt', 'e1.srt', 'srt', 10, NULL, '2026-01-04 00:00:00', '/m/A')");
        $db->exec('INSERT INTO mediainfo_general_tracks (media_file_id, duration, overall_bit_rate) VALUES (4, 90.0, 1)');

        foreach (['calc_volume', 'calc_title'] as $source) {
            self::assertSame([1, 2, 4], $this->runFilter($db, $source, 'avg_file_size', 'eq', '2000'));
            self::assertSame([1, 2, 4], $this->runFilter($db, $source, 'avg_duration', 'eq', '200'));
            self::assertSame([1, 2, 4], $this->runFilter($db, $source, 'avg_bit_rate', 'eq', '2000'));
            self::assertSame([1, 2, 4], $this->runFilter($db, $source, 'file_count', 'eq', '3'));
            self::assertSame([1, 2, 4], $this->runFilter($db, $source, 'total_file_size', 'eq', '4010'));
        }
    }

    /** A director who also acts is one person, and a genre may hold a comma in its name. */
    public function testPeopleAndGenresAreCountedOnce(): void
    {
        $db = $this->createDb();
        $this->seed($db);
        $db->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind) VALUES (1, 7, 'actor'), (1, 7, 'director'), (1, 8, 'actor')");
        $db->exec("UPDATE media_title_details SET genres_json = '[\"Folk, World, & Country\",\"Rock\"]' WHERE media_title_id = 1");

        self::assertSame([1, 2], $this->runFilter($db, 'calc_title', 'people_count', 'eq', '2'));
        self::assertSame([1, 2], $this->runFilter($db, 'calc_people', 'credit_count', 'eq', '2'));
        self::assertSame([1, 2], $this->runFilter($db, 'calc_title', 'genre_count', 'eq', '2'));
        self::assertSame([3], $this->runFilter($db, 'calc_title', 'genre_count', 'eq', '0'));
    }

    public function testFileGrainRollupsExecuteWithoutTheIdentityChain(): void
    {
        $db = $this->createDb();
        $this->seed($db);

        // Files 1 and 2 share a folder; file 3 is alone in its own.
        self::assertSame([1, 2], $this->runFilter($db, 'calc_file', 'directory_file_count', 'gt', '1'));
        self::assertSame([3], $this->runFilter($db, 'calc_file', 'directory_file_count', 'eq', '1'));
    }

    /**
     * "Duplicate" means the whole signature, `(edge_hash, file_size)`. Never the hash alone.
     * `edge_hash` is a content SAMPLE (xxh3 of the first and last 64KB), so two files can carry
     * it while differing in size and therefore in content; grouping on the hash by itself
     * counts them as copies of each other. Same key the scan's rename/move detection uses.
     */
    public function testDuplicateGroupSizeCountsTheSignatureNotTheHashAlone(): void
    {
        $db = $this->createDb();
        $this->seed($db);

        // All three files share one edge hash. Files 1 and 3 also share a size. Those two are
        // the real duplicate pair; file 2 merely samples the same bytes at both ends.
        $db->exec("UPDATE media_files SET edge_hash = X'0102030405060708090A0B0C0D0E0F10'");
        $db->exec('UPDATE media_files SET file_size = 1000 WHERE id = 3');

        self::assertSame([1, 3], $this->runFilter($db, 'calc_file', 'duplicate_group_size', 'eq', '2'));
        self::assertSame([2], $this->runFilter($db, 'calc_file', 'duplicate_group_size', 'eq', '1'));
    }

    public function testGeneralAndTitleExpressionsExecuteThroughTheirOwnJoins(): void
    {
        $db = $this->createDb();
        $this->seed($db);

        // track_count_total reads mg.*, so the mediainfo_general_tracks join must be forced.
        self::assertSame([1], $this->runFilter($db, 'calc_general', 'track_count_total', 'gt', '2'));
        // genre_count reads mtd.genres_json, so the media_title_details join must be forced.
        self::assertSame([1, 2], $this->runFilter($db, 'calc_title', 'genre_count', 'eq', '2'));
        self::assertSame([3], $this->runFilter($db, 'calc_title', 'genre_count', 'eq', '0'));
    }

    public function testPeopleCreditCountExecutesAcrossBothCreditGrains(): void
    {
        $db = $this->createDb();
        $this->seed($db);
        $db->exec("INSERT INTO people (id, name) VALUES (1, 'Ada'), (2, 'Grace')");
        // One title-level credit, one entry-level credit on the same file's item.
        $db->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, sort_order, id) VALUES (1, 1, 'director', 0, 1)");
        $db->exec("INSERT INTO media_entry_people (media_entry_id, person_id, role_kind, sort_order, id) VALUES (1, 2, 'composer', 0, 1)");

        // File 1's item is on entry 1, so it sees both credits; file 2 sees only the title one.
        self::assertSame([1], $this->runFilter($db, 'calc_people', 'credit_count', 'eq', '2'));
    }

    /** A calculated column must survive projection, not just filtering. */
    public function testCalculatedColumnsProjectTheirValueIntoTheRow(): void
    {
        $db = $this->createDb();
        $this->seed($db);

        $state = $this->makeState([]);
        $query = (new MediaTableQueryBuilder())->buildDataQuery(
            $state,
            ['file.filename', 'calc_audio.language_count', 'calc_title.file_count', 'calc_volume.avg_file_size'],
        );

        $runner = new SqliteStatementRunner($db, self::createStub(LoggerInterface::class));
        $result = $runner->fetchAll($query->sql, $query->bindings, 'calc projection', 'Test');
        self::assertTrue($result->isSuccess(), 'Projection query failed: ' . $query->sql);

        $byId = [];
        foreach ($result->getValue() as $row) {
            $byId[Cast::toInt($row['id'] ?? 0)] = $row;
        }

        self::assertCount(3, $byId);
        self::assertSame(2, Cast::toInt($byId[1]['col_calc_audio_language_count'] ?? null));
        self::assertSame(1, Cast::toInt($byId[2]['col_calc_audio_language_count'] ?? null));
        self::assertSame(0, Cast::toInt($byId[3]['col_calc_audio_language_count'] ?? null));

        self::assertSame(2, Cast::toInt($byId[1]['col_calc_title_file_count'] ?? null));
        self::assertSame(1, Cast::toInt($byId[3]['col_calc_title_file_count'] ?? null));

        self::assertSame(2000, Cast::toInt($byId[1]['col_calc_volume_avg_file_size'] ?? null));
    }

    /**
     * Subtitle Provider and Subtitle Score read what a subtitle manager recorded only while its
     * connection is in use, as every column of a Sonarr, a Radarr, or a Plex does, so a Bazarr
     * that is off or deleted leaves both empty, in the cell and for a filter.
     */
    public function testSubtitleProviderAndScoreFollowAConnectionThatIsOff(): void
    {
        $db = $this->createDb();
        $this->seed($db);
        $db->exec('CREATE TABLE media_new_subtitles (media_file_id INTEGER, subtitle_hash TEXT, track_number INTEGER)');
        $db->exec('CREATE TABLE media_subtitle_downloads (subtitle_hash TEXT PRIMARY KEY, connection_id INTEGER NOT NULL, outcome TEXT NOT NULL, provider TEXT NOT NULL DEFAULT \'\', score REAL)');
        $db->exec("INSERT INTO connections (id, enabled, deleted_at) VALUES (1, 1, NULL), (2, 0, NULL), (3, 1, '2026-11-30 00:00:00')");
        $db->exec("INSERT INTO media_new_subtitles (media_file_id, subtitle_hash, track_number) VALUES (1, 'on', NULL), (2, 'off', NULL), (3, 'deleted', NULL)");
        $db->exec("INSERT INTO media_subtitle_downloads (subtitle_hash, connection_id, outcome, provider, score) VALUES
                   ('on', 1, 'found', 'opensubtitles', 91.5), ('off', 2, 'found', 'podnapisi', 80.0), ('deleted', 3, 'found', 'addic7ed', 70.0)");

        $query = (new MediaTableQueryBuilder())->buildDataQuery($this->makeState([]), ['file.filename', 'calc_text.download_provider', 'calc_text.download_score']);
        $result = (new SqliteStatementRunner($db, self::createStub(LoggerInterface::class)))->fetchAll($query->sql, $query->bindings, 'subtitle download', 'Test');
        self::assertTrue($result->isSuccess(), 'Projection query failed: ' . $query->sql);
        $byId = [];
        foreach ($result->getValue() as $row) {
            $byId[Cast::toInt($row['id'] ?? 0)] = [$row['col_calc_text_download_provider'] ?? null, $row['col_calc_text_download_score'] ?? null];
        }
        ksort($byId);

        self::assertSame([1 => ['opensubtitles', 91.5], 2 => [null, null], 3 => [null, null]], array_map(
            static fn(array $cells): array => [$cells[0], $cells[1] === null ? null : (float) Cast::toString($cells[1])],
            $byId,
        ), 'Only the Bazarr in use fills the two cells.');
        self::assertSame([1], $this->runFilter($db, 'calc_text', 'download_provider', 'is_not_null', ''));
        self::assertSame([1], $this->runFilter($db, 'calc_text', 'download_score', 'gt', '0'));
    }

    /** Every wider-grain declaration must compile into executable page rollup SQL. */
    public function testEveryDerivedCalculatedColumnExecutesOnThePagedProjectionPath(): void
    {
        $db = $this->createDb();
        $this->seed($db);
        $builder = new MediaTableQueryBuilder();
        $runner = new SqliteStatementRunner($db, self::createStub(LoggerInterface::class));

        foreach (CalculatedFieldCatalog::subgroups() as $source => $_label) {
            foreach (CalculatedFieldCatalog::fieldsForSource($source) as $field => $_meta) {
                if (CalculatedFieldCatalog::derivedTablesFor($source, $field) === []) {
                    continue;
                }

                $key = $source . '.' . $field;
                $query = $builder->buildDataQuery($this->makeState([]), ['file.filename', $key]);
                $result = $runner->fetchAll($query->sql, $query->bindings, 'scoped calc projection', 'Test');
                self::assertTrue($result->isSuccess(), "Page rollup failed for {$key}: " . $query->sql);
            }
        }
    }

    /**
     * The single-row re-render (Mercure file.updated to one <tr>) is bounded to one row
     * by primary key with no filter or sort, so a calculated column must never drag a
     * whole-library rollup into it. It groups the one title instead.
     */
    public function testSingleRowQueryScopesCalculatedProjectionWithoutAGlobalRollup(): void
    {
        $db = $this->createDb();
        $this->seed($db);
        $builder = new MediaTableQueryBuilder();
        $runner = new SqliteStatementRunner($db, self::createStub(LoggerInterface::class));

        $query = $builder->buildSingleRowQuery(1, ['file.filename', 'calc_title.file_count']);
        self::assertStringContainsString('LEFT JOIN calc_page_title_files ctf ON', $query->sql);
        self::assertStringNotContainsString(') ctf ON ctf.title_id', $query->sql);

        $result = $runner->fetchAll($query->sql, $query->bindings, 'single-row scoped calc', 'Test');
        self::assertTrue($result->isSuccess(), $query->sql);
        $rows = $result->getValue();
        self::assertCount(1, $rows);
        // Title 1 holds two live files, so the page's rollup must still see both.
        self::assertSame(2, Cast::toInt($rows[0]['col_calc_title_file_count'] ?? null));
    }

    /**
     * A deleted file must not inflate a rollup. Every derived table filters on
     * deleted_at, and a regression there would silently overstate every count.
     */
    public function testSoftDeletedFilesAreExcludedFromRollups(): void
    {
        $db = $this->createDb();
        $this->seed($db);
        $db->exec("UPDATE media_files SET deleted_at = '2026-02-01 00:00:00' WHERE id = 2");

        // Title 1 now has one live file, so no title has more than one. And file 1 joins
        // file 3 in the single-file bucket rather than the deleted row keeping it at two.
        self::assertSame([], $this->runFilter($db, 'calc_title', 'file_count', 'gt', '1'));
        self::assertSame([1, 3], $this->runFilter($db, 'calc_title', 'file_count', 'eq', '1'));
    }

    /** File Added is the media servers' date, then a modification time from 1990 on. */
    public function testFileAddedFallsBackFromTheServerToTheModificationTime(): void
    {
        $db = $this->createDb();
        $this->seed($db);
        $db->exec('INSERT INTO media_file_server_added_dates (media_file_id, added_at) VALUES (1, 1736928000)');
        $db->exec('UPDATE media_files SET file_mtime = 1748000000 WHERE id IN (1, 2)');
        $db->exec('UPDATE media_files SET file_mtime = 0 WHERE id = 3');

        $since = (string) strtotime('2025-03-01 00:00:00 UTC');
        self::assertSame([2], $this->runFilter($db, 'calc_file', 'added_at', 'gte', $since));
        self::assertSame([1], $this->runFilter($db, 'calc_file', 'added_at', 'lt', $since));
        self::assertSame([3], $this->runFilter($db, 'calc_file', 'added_at', 'is_null', ''));
    }

    public function testCalculatedFilterCombinesWithAPhysicalFilter(): void
    {
        $db = $this->createDb();
        $this->seed($db);

        $state = $this->makeState([
            ['source' => 'calc_title', 'field' => 'file_count', 'operator' => 'gt', 'values' => ['1']],
            ['source' => 'file', 'field' => 'file_size', 'operator' => 'gt', 'values' => ['2000']],
        ]);

        $runner = new SqliteStatementRunner($db, self::createStub(LoggerInterface::class));
        $query = (new MediaTableQueryBuilder())->buildCountQuery($state);
        $result = $runner->fetchScalarInt($query->sql, $query->bindings, 'mixed filter', 'Test');

        self::assertTrue($result->isSuccess(), 'Mixed calculated/physical filter failed: ' . $query->sql);
        // Only file 2: in a multi-file title AND larger than 2000 bytes.
        self::assertSame(1, $result->getValue());
    }

    public function testPagedMixedOrFilterKeepsMatchesFromEveryBranch(): void
    {
        $db = $this->createDb();
        $this->seed($db);
        $state = $this->makeState([
            [
                'source' => 'calc_title', 'field' => 'file_count', 'operator' => 'gt',
                'values' => ['1'], 'connector' => 'or',
            ],
            ['source' => 'file', 'field' => 'filename', 'operator' => 'eq', 'values' => ['f.mkv']],
        ]);
        $state->perPage = 2;
        $builder = new MediaTableQueryBuilder();
        $runner = new SqliteStatementRunner($db, self::createStub(LoggerInterface::class));

        $countQuery = $builder->buildCountQuery($state);
        $count = $runner->fetchScalarInt($countQuery->sql, $countQuery->bindings, 'mixed OR count', 'Test');
        self::assertTrue($count->isSuccess(), $countQuery->sql);
        self::assertSame(3, $count->getValue());

        $ids = [];
        foreach ([1, 2] as $page) {
            $state->page = $page;
            $query = $builder->buildDataQuery($state, ['file.filename']);
            $rows = $runner->fetchAll($query->sql, $query->bindings, 'mixed OR page', 'Test');
            self::assertTrue($rows->isSuccess(), $query->sql);
            foreach ($rows->getValue() as $row) {
                $ids[] = Cast::toInt($row['id'] ?? 0);
            }
        }
        sort($ids);
        self::assertSame([1, 2, 3], $ids);
    }

    /** Projection-only rollups scope to the selected page; filters keep the global form. */
    public function testPagedDataQueryScopesProjectionOnlyRollupsToTheSelectedRows(): void
    {
        $db = $this->createDb();
        $this->seed($db);
        $builder = new MediaTableQueryBuilder();
        $fingerprint = 'GROUP BY mi_c.media_title_id';
        $runner = new SqliteStatementRunner($db, self::createStub(LoggerInterface::class));

        // Filter only to the rollup lives in the ID subquery alone…
        $filterState = $this->makeState([
            ['source' => 'calc_title', 'field' => 'file_count', 'operator' => 'gt', 'values' => ['1']],
        ]);
        $filterOnly = $builder->buildDataQuery($filterState, ['file.filename']);
        self::assertStringContainsString('mf.id IN (SELECT', $filterOnly->sql, 'Expected the ID-subquery pagination path.');
        self::assertSame(1, substr_count($filterOnly->sql, $fingerprint), $filterOnly->sql);
        // …and still filters correctly through it.
        $rows = $runner->fetchAll($filterOnly->sql, $filterOnly->bindings, 'rollup once, filter', 'Test');
        self::assertTrue($rows->isSuccess(), 'Filter-only paged query failed: ' . $filterOnly->sql);
        $ids = array_map(static fn(array $row): int => Cast::toInt($row['id'] ?? 0), $rows->getValue());
        sort($ids);
        self::assertSame([1, 2], $ids);

        // Projection only: one rollup of the page's titles, no global join.
        $projectionOnly = $builder->buildDataQuery($this->makeState([]), ['file.filename', 'calc_title.file_count']);
        self::assertSame(1, substr_count($projectionOnly->sql, $fingerprint), $projectionOnly->sql);
        self::assertStringContainsString('LEFT JOIN calc_page_title_files ctf ON', $projectionOnly->sql);
        self::assertStringContainsString('mi_c.media_title_id IN (SELECT mi.media_title_id FROM', $projectionOnly->sql);
        self::assertStringNotContainsString(') ctf ON ctf.title_id', $projectionOnly->sql);

        // Filter AND projection of the same rollup to once per side, and the projected
        // value still arrives.
        $both = $builder->buildDataQuery($filterState, ['file.filename', 'calc_title.file_count']);
        self::assertSame(2, substr_count($both->sql, $fingerprint), $both->sql);
        $rows = $runner->fetchAll($both->sql, $both->bindings, 'rollup once per side', 'Test');
        self::assertTrue($rows->isSuccess(), 'Filter+projection paged query failed: ' . $both->sql);
        foreach ($rows->getValue() as $row) {
            self::assertSame(2, Cast::toInt($row['col_calc_title_file_count'] ?? null));
        }
    }

    private function makeMaterializer(SqliteConnection $db): CalculatedRollupMaterializer
    {
        $libraryDb = new class ($db) extends MainDatabase {
            public function __construct(private SqliteConnection $d) {}

            public function getDb(): SqliteConnection
            {
                return $this->d;
            }
        };

        return new CalculatedRollupMaterializer(
            new \App\Core\Utils\SystemMonotonicClock(),
            $libraryDb,
            new SqliteRunnerFactory(),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            new MediaTableQueryBuilder(),
            new \App\Core\Database\Changes\ConnectionChangeProbe($libraryDb, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class)),
            \Tests\Support\Web\SharedQuerySetsFixture::store($libraryDb, self::createStub(LoggerInterface::class)),
        );
    }

    /**
     * The request-scoped TEMP-table path must produce byte-identical results to the
     * inline form. Same filter matches, same projected values. And clean up after
     * itself so nothing lingers on the (worker-lifetime) connection.
     */
    public function testMaterializedRollupsProduceIdenticalResultsAndCleanUp(): void
    {
        $db = $this->createDb();
        $this->seed($db);
        $builder = new MediaTableQueryBuilder();
        $runner = new SqliteStatementRunner($db, self::createStub(LoggerInterface::class));
        $materializer = $this->makeMaterializer($db);

        $state = $this->makeState([
            ['source' => 'calc_title', 'field' => 'file_count', 'operator' => 'gt', 'values' => ['1']],
        ]);
        $visible = ['file.filename', 'calc_title.file_count'];

        self::assertTrue($materializer->materializeForRequest($state, $visible));
        self::assertTrue($state->useMaterializedCalcRollups);

        // Every query for this state now joins the TEMP table. No inline GROUP BY left.
        $dataQuery = $builder->buildDataQuery($state, $visible);
        self::assertStringNotContainsString('GROUP BY mi_c.media_title_id', $dataQuery->sql, $dataQuery->sql);
        self::assertStringContainsString('calc_rollup_title_files', $dataQuery->sql);
        $countQuery = $builder->buildCountQuery($state, $visible);
        self::assertStringContainsString('calc_rollup_title_files', $countQuery->sql);

        $rowsResult = $runner->fetchAll($dataQuery->sql, $dataQuery->bindings, 'materialized data', 'Test');
        self::assertTrue($rowsResult->isSuccess(), 'Materialized data query failed: ' . $dataQuery->sql);
        $ids = [];
        foreach ($rowsResult->getValue() as $row) {
            $ids[] = Cast::toInt($row['id'] ?? 0);
            self::assertSame(2, Cast::toInt($row['col_calc_title_file_count'] ?? null));
        }
        sort($ids);
        self::assertSame([1, 2], $ids, 'Materialized filter must match the inline form.');

        // Cleanup drops the TEMP tables; a fresh (inline) state keeps working.
        $materializer->cleanup();
        self::assertSame(
            0,
            (int) $db->querySingle("SELECT COUNT(*) FROM sqlite_temp_master WHERE type = 'table' AND name LIKE 'calc_rollup_%'"),
            'cleanup() must drop every TEMP rollup.',
        );
        self::assertSame([1, 2], $this->runFilter($db, 'calc_title', 'file_count', 'gt', '1'));
    }

    /**
     * A request that references no calculated field must not pay anything. No flag
     * flip, no TEMP tables, no cleanup obligation.
     */
    public function testMaterializerIsANoOpWithoutCalculatedFields(): void
    {
        $db = $this->createDb();
        $this->seed($db);
        $materializer = $this->makeMaterializer($db);

        $state = $this->makeState([
            ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv']],
        ]);

        self::assertFalse($materializer->materializeForRequest($state, ['file.filename']));
        self::assertFalse($state->useMaterializedCalcRollups);
        self::assertSame(
            0,
            (int) $db->querySingle("SELECT COUNT(*) FROM sqlite_temp_master WHERE type = 'table' AND name LIKE 'calc_rollup_%'"),
        );
    }

    public function testMaterializerSkipsProjectionOnlyRollupsForABoundedPhysicalSort(): void
    {
        $db = $this->createDb();
        $this->seed($db);
        $materializer = $this->makeMaterializer($db);
        $state = $this->makeState([]);

        self::assertFalse($materializer->materializeForRequest(
            $state,
            ['file.filename', 'calc_volume.avg_file_size'],
        ));
        self::assertFalse($state->useMaterializedCalcRollups);
        self::assertSame(
            0,
            (int) $db->querySingle("SELECT COUNT(*) FROM sqlite_temp_master WHERE type = 'table' AND name LIKE 'calc_rollup_%'"),
        );
    }

    public function testFolderPaginationSkipsTheGlobalProjectionRollup(): void
    {
        $state = $this->makeState([]);
        $state->view = 'folder';

        self::assertSame(
            [],
            (new MediaTableQueryBuilder())->requiredCalculatedRollups(
                $state,
                ['file.filename', 'calc_volume.avg_file_size'],
            ),
        );
    }

    public function testFolderPaginationStillScopesProjectionWithANonRollupCalculatedFilter(): void
    {
        $state = $this->makeState([
            ['source' => 'calc_audio', 'field' => 'language_count', 'operator' => 'gt', 'values' => ['1']],
        ]);
        $state->view = 'folder';

        self::assertSame(
            [],
            (new MediaTableQueryBuilder())->requiredCalculatedRollups(
                $state,
                ['file.filename', 'calc_volume.avg_file_size'],
            ),
        );
    }

    /**
     * Every derived table's materialization DDL must be executable and index EVERY column its
     * ON clause joins on. A bad key-column parse would silently degrade every probe into a
     * scan of the temp table, and a compound key (file_edge joins on the whole
     * `edge_hash + file_size` signature) that indexed only its first column would degrade the
     * probe on any library where the first column is not selective on its own.
     */
    public function testEveryDerivedRollupMaterializesWithItsJoinKeyIndexed(): void
    {
        $db = $this->createDb();
        $this->seed($db);

        foreach (array_keys(DeclaredCatalogs::derivedTables()) as $derivedKey) {
            $statements = CalculatedFieldCatalog::materializationStatements($derivedKey);
            self::assertNotNull($statements, "No materialization DDL for {$derivedKey}.");

            foreach (['drop' => $statements['drop'], 'create' => $statements['create'], 'index' => $statements['index']] as $step => $sql) {
                self::assertTrue(
                    $db->exec($sql),
                    "{$derivedKey} {$step} failed: " . $db->lastErrorMsg(),
                );
            }

            $table = DeclaredCatalogs::derivedTables()[$derivedKey] ?? null;
            self::assertNotNull($table);

            $keyColumns = [];
            foreach (explode(' AND ', $table['on']) as $conjunct) {
                $keyColumns[] = trim(substr(
                    trim(explode('=', $conjunct, 2)[0]),
                    strlen($table['alias']) + 1,
                ));
            }

            $tableColumns = [];
            $info = $db->query('PRAGMA table_info("' . CalculatedFieldCatalog::materializedTableName($derivedKey) . '")');
            self::assertNotFalse($info);
            while (($column = $info->fetchArray(SQLITE3_ASSOC)) !== false) {
                $tableColumns[] = Cast::toString($column['name'] ?? '');
            }

            $indexedColumns = [];
            $indexInfo = $db->query('PRAGMA index_info("idx_' . CalculatedFieldCatalog::materializedTableName($derivedKey) . '")');
            self::assertNotFalse($indexInfo);
            while (($column = $indexInfo->fetchArray(SQLITE3_ASSOC)) !== false) {
                $indexedColumns[] = Cast::toString($column['name'] ?? '');
            }

            foreach ($keyColumns as $keyColumn) {
                self::assertContains($keyColumn, $tableColumns, "{$derivedKey}: join-key column '{$keyColumn}' missing from the temp table.");
            }
            self::assertSame($keyColumns, $indexedColumns, "{$derivedKey}: the temp index must cover the whole join key, in order.");

            $db->exec($statements['drop']);
        }
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Library\Exclusions\ScanExclusionPolicy;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\MediaInfo\MediaInfoDerivation;
use App\Web\Models\MediaQueryState;
use App\Web\Query\FilterConditionBuilder;
use App\Web\Query\MediaTableQueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every filter operator and every semi-join {@see \App\Web\Query\FilterConditionBuilder}
 * compiles, RUN against the real schema, asserted by the file ids that come back.
 *
 * ## Why the ids and not the SQL
 *
 * Most of this class assembles SQL by string concatenation, and most of that SQL is a
 * subquery: an EXISTS over a satellite, a `mf.media_item_id IN (…)` semi-join over the
 * identity chain, a per-track EXISTS, a UNION of two people grains. Those fragments have a
 * property that makes text assertions nearly worthless. A shuffled one still parses.
 * Swap the two halves of `_mtp.media_title_id = mt.id`, move a service predicate from the
 * ON clause to the WHERE, drop a `(` and its `)` together, join `media_entry_people`
 * directly instead of through `media_entries`: SQLite accepts every one of them and
 * returns a *different set of rows*. A test that asserts the emitted string catches the
 * ones that change the string, which is all of them and therefore none of the interesting
 * ones; a test that runs the statement catches exactly the ones that change the answer.
 *
 * So the fixture below is built so that every operator and every join has rows on both sides of
 * it: a title with genres and one without, an entry-level credit and a title-level one, a file
 * the satellite knows and a file it does not, a file with no media_item at all, which is the
 * NULL side of every LEFT JOIN and of `NULL IN (…)`, and a deleted file that nothing may ever
 * return. An assertion is then a list of ids, and a fragment that reads the wrong side of a
 * correlation returns the wrong list.
 *
 * The query is built through {@see MediaTableQueryBuilder::buildAllIdsQuery()} rather than
 * from the fragment alone, because half of these conditions are only *meaningful* against
 * the joins the builder emits for them. A condition on `mt.status` needs `mt` joined, and
 * whether it is joined is itself part of the contract.
 *
 * ## The fixture, in one place
 *
 * | file | title | item | volume/entry | notes |
 * |------|--------------------|------|------------------|--------------------------------|
 * | 1 | T1 Blade Runner | 11 | v101 #1 / e1001 #1| servarr + plex + full mediainfo|
 * | 2 | T2 Alien | 21 | v201 #2 / e2001 #5| servarr file, no custom formats|
 * | 3 | T2 Alien | 22 | v201 #2 / e2002 #6| no mediainfo_general_tracks (unanalyzed)|
 * | 4 | T3 Shades of Purple| 31 | v301 #1 / e3001 #3| music tags, entry-level credit |
 * | 5 | (none) |. |. | orphan: no identity chain |
 * | 6 | T1 Blade Runner | 12 |. | DELETED. Never returned |
 */
final class FilterConditionExecutionTest extends TestCase
{
    /** Every live file, in id order. The "this filter excluded nothing" answer. */
    private const array ALL_LIVE = [1, 2, 3, 4, 5];

    private SqliteConnection $db;
    private SqliteStatementRunner $runner;
    private MediaTableQueryBuilder $builder;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();
        $this->runner = new SqliteStatementRunner($this->db, $logger);
        $this->builder = new MediaTableQueryBuilder();

        $this->seed();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    private function seed(): void
    {
        $now = '2026-08-01 00:00:00';

        $this->exec("INSERT INTO libraries (id, name, created_at, updated_at) VALUES (1, 'Movies', '{$now}', '{$now}')");
        $this->exec("INSERT INTO libraries (id, name, created_at, updated_at) VALUES (2, 'Music', '{$now}', '{$now}')");

        // Two Servarr connections of different instance types + one media server, so the
        // per-type id scoping in the typed-id-array conditions has something to scope by.
        $this->exec(
            "INSERT INTO connections (id, config_key, name, type, created_at, updated_at) VALUES
                (1, 'radarr1', 'Radarr', 'radarr', '{$now}', '{$now}'),
                (2, 'sonarr1', 'Sonarr', 'sonarr', '{$now}', '{$now}'),
                (3, 'plex1', 'Plex', 'plex', '{$now}', '{$now}')",
        );

        // T1 carries genres; T3 carries none. Both sides of every JSON text-array operator.
        $this->exec(
            "INSERT INTO media_titles
                (id, title, title_normalized, title_path, kind, artist, release_year, added_at, created_at, updated_at)
             VALUES
                (1, 'Blade Runner', 'blade runner', '/Movies/Blade Runner', 'movie', NULL, 1982, 1700000000, '{$now}', '{$now}'),
                (2, 'Alien', 'alien', '/Movies/Alien', 'movie', NULL, 1979, 1720000000, '{$now}', '{$now}'),
                (3, 'Shades of Purple', 'shades of purple', '/Music/M2M/Shades', 'album', 'M2M', 2000, NULL, '{$now}', '{$now}')",
        );
        $this->exec(
            "INSERT INTO media_title_details (media_title_id, status, studio, genres_json, metadata_sources_json) VALUES
                (1, 'ended', 'A24', '[\"Sci-Fi\",\"Thriller\"]', '{\"radarr\":14,\"themoviedb\":6}'),
                (2, 'continuing', 'Fox', '[\"Horror\"]', '{\"sonarr\":4,\"plex\":3}')",
        );

        $this->exec(
            "INSERT INTO media_items (id, media_title_id, part_number, created_at, updated_at) VALUES
                (11, 1, 1, '{$now}', '{$now}'),
                (12, 1, 2, '{$now}', '{$now}'),
                (21, 2, 1, '{$now}', '{$now}'),
                (22, 2, 2, '{$now}', '{$now}'),
                (31, 3, 1, '{$now}', '{$now}')",
        );

        $this->exec(
            "INSERT INTO media_volumes (id, media_title_id, number, name, created_at, updated_at) VALUES
                (101, 1, 1, 'Volume One', '{$now}', '{$now}'),
                (201, 2, 2, 'Season 2', '{$now}', '{$now}'),
                (301, 3, 1, 'Disc 1', '{$now}', '{$now}')",
        );

        $this->exec(
            "INSERT INTO media_entries (id, media_volume_id, media_title_id, number, name, created_at, updated_at) VALUES
                (1001, 101, 1, 1, 'Only', '{$now}', '{$now}'),
                (2001, 201, 2, 5, 'Pilot', '{$now}', '{$now}'),
                (2002, 201, 2, 6, 'Second', '{$now}', '{$now}'),
                (3001, 301, 3, 3, 'Everything', '{$now}', '{$now}')",
        );

        $this->exec(
            "INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES
                (1001, 11, 1, 1, '{$now}'),
                (2001, 21, 2, 1, '{$now}'),
                (2002, 22, 2, 1, '{$now}'),
                (3001, 31, 3, 1, '{$now}')",
        );

        // file 5 has no media_item: the NULL side of every LEFT JOIN, and the row that
        // proves `NULL IN (SELECT …)` does not match. file 6 is deleted.
        $this->exec(
            "INSERT INTO media_files
                (id, media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at)
             VALUES
                (1, 11, 1, '/Movies/Blade Runner/Blade Runner (1982).mkv', 'Blade Runner (1982).mkv', 'mkv', 8000000000, 1700000000, '2026-01-01 00:00:00', NULL),
                (2, 21, 1, '/Movies/Alien/Alien S02E05.mkv', 'Alien S02E05.mkv', 'mkv', 4000000000, 1710000000, '2026-02-01 00:00:00', NULL),
                (3, 22, 1, '/Movies/Alien/Alien S02E06.mkv', 'Alien S02E06.mkv', 'mkv', 2000000000, 1720000000, '2026-03-01 00:00:00', NULL),
                (4, 31, 2, '/Music/M2M/Shades/03 - Everything.flac', '03 - Everything.flac', 'flac', 30000000, 1730000000, '2026-04-01 00:00:00', NULL),
                (5, NULL, 1, '/Movies/Loose/orphan.avi', 'orphan.avi', 'avi', 1000000, 1740000000, '2026-05-01 00:00:00', NULL),
                (6, 12, 1, '/Movies/Blade Runner/deleted.mkv', 'deleted.mkv', 'mkv', 500, 1750000000, '2026-06-01 00:00:00', '2026-06-02 00:00:00')",
        );

        // T3 stands for a title nothing dates, which a trigger dated by file 4 as it arrived.
        $this->exec('UPDATE media_titles SET added_at = NULL WHERE id = 3');

        // mediainfo_general_tracks on 1/2/4 only. File 3 and the orphan are "not analyzed".
        $this->exec(
            "INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, format, audio_count, duration, extra_json) VALUES
                (1, 1700000000, 8000000000, 'Matroska', 2, 7200.0, '{\"IsTruncated\":\"Yes\"}'),
                (2, 1710000000, 4000000000, 'Matroska', 2, 6600.0, '[]'),
                (4, 1730000000, 30000000, 'FLAC', 1, 240.0, NULL)",
        );
        $this->exec('UPDATE mediainfo_general_tracks SET derivation_version = ' . MediaInfoDerivation::VERSION);

        // Two audio tracks on file 2 so the same-track EXISTS group has a row that
        // satisfies each rule separately but no single row that satisfies both.
        $this->exec(
            "INSERT INTO mediainfo_audio_tracks (media_file_id, format, language, language_normalized, channels, bit_rate) VALUES
                (1, 'DTS', 'en', 'en', 6, 1500000),
                (2, 'AAC', 'en', 'en', 2, 128000),
                (2, 'AC-3', 'ja', 'ja', 6, 448000),
                (4, 'FLAC', 'en', 'en', 2, 900000)",
        );
        $this->exec("UPDATE mediainfo_audio_tracks SET service_kind = 'CM C', \"default\" = 1 WHERE media_file_id = 1");
        $this->exec("UPDATE mediainfo_audio_tracks SET service_kind = 'CM HI', forced = 1 WHERE media_file_id = 2 AND format = 'AAC'");

        $this->exec(
            "INSERT INTO mediainfo_video_tracks (media_file_id, format, width, height) VALUES
                (1, 'AVC', 1920, 1080),
                (2, 'HEVC', 3840, 2160),
                (2, 'AVC', 640, 360),
                (3, 'AVC', 1280, 720)",
        );

        // The one video column stored once in shared_strings. File 1's track has settings,
        // file 3's has none, and file 2 carries them on its SECOND track. So a rule
        // pairing this column with one on the parent row proves the value is read from
        // the track the other rule matched rather than from any track of the file.
        $this->exec(
            "INSERT INTO shared_strings (id, kind, hash, value) VALUES
                (71, 1, 0, 'cabac=1 / ref=3 / crf=18.0'),
                (72, 1, 0, 'cabac=0 / ref=1 / crf=23.0')",
        );
        $this->exec('UPDATE mediainfo_video_tracks SET encoded_library_settings_id = 71 WHERE media_file_id = 1');
        $this->exec('UPDATE mediainfo_video_tracks SET encoded_library_settings_id = 72 WHERE id = (SELECT MAX(id) FROM mediainfo_video_tracks WHERE media_file_id = 2)');

        $this->exec(
            "INSERT INTO mediainfo_text_tracks (media_file_id, format, language) VALUES
                (1, 'SubRip', 'en')",
        );

        $this->exec(
            "INSERT INTO mediainfo_music_tags (media_file_id, album, track_position, genre) VALUES
                (4, 'Shades of Purple', 3, 'Pop')",
        );

        // People: Alice credits T1 at the album/title grain, Bob credits entry 3001 at the
        // track grain, Carol credits T2. The unified people filter must reconcile the two
        // grains; the title-only filter must see the title one and not the track one.
        $this->exec(
            "INSERT INTO people (id, name, created_at, updated_at) VALUES
                (1, 'Alice', '{$now}', '{$now}'),
                (2, 'Bob', '{$now}', '{$now}'),
                (3, 'Carol', '{$now}', '{$now}')",
        );
        $this->exec(
            "INSERT INTO media_title_people (media_title_id, person_id, role_kind, sort_order, created_at, updated_at) VALUES
                (1, 1, 'actor', 0, '{$now}', '{$now}'),
                (2, 3, 'director', 0, '{$now}', '{$now}')",
        );
        $this->exec(
            "INSERT INTO media_entry_people (media_entry_id, person_id, role_kind, sort_order, created_at, updated_at) VALUES
                (3001, 2, 'composer', 0, '{$now}', '{$now}')",
        );

        // Servarr: T1 linked with tags on the radarr connection, T2 linked with none,
        // T3 not linked at all. Two connections of different types so the typed id sets
        // have something to be scoped by.
        $this->exec(
            "INSERT INTO mediamanager_titles
                (id, media_title_id, connection_id, remote_id, title, tags_json, quality_profile, monitored, created_at, updated_at, service)
             VALUES
                (1, 1, 1, 501, 'Blade Runner', '[3,4]', 'HD-1080p', 1, '{$now}', '{$now}', 'radarr'),
                (2, 2, 1, 502, 'Alien', '[]', 'Any', 0, '{$now}', '{$now}', 'radarr')",
        );
        $this->exec(
            "INSERT INTO mediamanager_files
                (id, media_file_id, remote_file_id, quality_name, languages_json, release_group, created_at, updated_at, connection_id, service)
             VALUES
                (1, 1, 9001, 'WEBDL-1080p', '[\"English\"]', 'NTb', '{$now}', '{$now}', 1, 'radarr'),
                (2, 2, 9002, 'Bluray-720p', '[\"English\",\"Japanese\"]', 'FLUX', '{$now}', '{$now}', 1, 'radarr')",
        );
        // File 1 holds the radarr formats 7 and 8. The sonarr connection reuses remote id 7
        // for another format, which file 1 must not match.
        $this->exec(
            "INSERT INTO mediamanager_custom_formats (id, connection_id, remote_id, name) VALUES
                (1, 1, 7, 'x265'), (2, 1, 8, 'HDR'), (3, 2, 7, 'DV')",
        );
        $this->exec('INSERT INTO mediamanager_file_custom_formats (mediamanager_file_id, mediamanager_custom_format_id, position) VALUES (1, 1, 1), (1, 2, 2)');
        $this->exec("INSERT INTO mediamanager_volumes (media_volume_id, connection_id, monitored, created_at, updated_at, service) VALUES (201, 1, 1, '{$now}', '{$now}', 'radarr')");
        $this->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, remote_id, title, monitored, created_at, updated_at, service) VALUES (2001, 1, 701, 'Pilot', 0, '{$now}', '{$now}', 'radarr')");

        // Media server: T1 only, so "linked"/"missing" both have rows. Two libraries so
        // the file-grain EXISTS has a row it must not confuse with the other.
        $this->exec("INSERT INTO mediaserver_libraries (connection_id, service, remote_library_id, title, last_walked_at, created_at, updated_at) VALUES (3, 'plex', 'L1', 'Movies', '{$now}', '{$now}', '{$now}')");
        $this->exec("INSERT INTO mediaserver_libraries (connection_id, service, remote_library_id, title, last_walked_at, created_at, updated_at) VALUES (3, 'plex', 'L2', 'Extras', '{$now}', '{$now}', '{$now}')");
        $this->exec(
            "INSERT INTO mediaserver_titles
                (media_title_id, connection_id, service, remote_library_id, remote_id, title, studio, genres_json, collections_json, year, created_at, updated_at)
             VALUES
                (1, 3, 'plex', 'L1', 'r1', 'Blade Runner', 'A24', '[\"Sci-Fi\"]', '[\"\\\"Blind\\\" Trilogy\",\"Noir\"]', 1982, '{$now}', '{$now}')",
        );
        // T2's item matched another work, so it is neither linked nor feeds any column.
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, title, matched_another_work, created_at, updated_at) VALUES (2, 3, 'plex', 'L1', 'r2', 'Another Work', 1, '{$now}', '{$now}')");
        $this->exec("INSERT INTO mediaserver_volumes (media_volume_id, connection_id, service, remote_id, title, created_at, updated_at) VALUES (201, 3, 'plex', 'rv1', 'Season 2', '{$now}', '{$now}')");
        $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_id, title, entry_number, created_at, updated_at) VALUES (2001, 3, 'plex', 're1', 'Pilot', 5, '{$now}', '{$now}')");
        $this->exec(
            "INSERT INTO mediaserver_files
                (media_file_id, connection_id, service, remote_library_id, remote_id, remote_file_id, file_exists, created_at, updated_at)
             VALUES
                (1, 3, 'plex', 'L1', 'rf1', 'rf1', 1, '{$now}', '{$now}'),
                (2, 3, 'plex', 'L2', 'rf2', 'rf2', 0, '{$now}', '{$now}')",
        );
    }

    // -------------------------------------------------------------------------
    // Plain column operators. One provider row per operator, on a text column and
    // on a numeric one, because the two take different routes out of
    // buildColumnCondition() (IN-list / LIKE / CAST-and-compare).
    // -------------------------------------------------------------------------

    /** @return iterable<string, array{array<int, array<string, mixed>>, list<int>}> */
    public static function columnOperatorProvider(): iterable
    {
        /**
         * @param list<string> $values
         * @return array<int, array<string, mixed>>
         */
        $file = static function (string $field, string $op, array $values): array {
            return [self::rule('file', $field, $op, $values)];
        };

        yield 'eq, one value' => [$file('filename', 'eq', ['orphan.avi']), [5]];
        // Two values take the IN-list branch rather than the single `=` branch.
        yield 'eq, two values' => [$file('filename', 'eq', ['orphan.avi', 'Alien S02E05.mkv']), [2, 5]];
        yield 'neq, one value' => [$file('filename', 'neq', ['orphan.avi']), [1, 2, 3, 4]];
        yield 'neq, two values' => [$file('filename', 'neq', ['orphan.avi', 'Alien S02E05.mkv']), [1, 3, 4]];
        yield 'contains' => [$file('filename', 'contains', ['Alien']), [2, 3]];
        // Two contains values are OR-ed; two not_contains values are AND-ed. Getting the
        // glue backwards is a `Concat` mutant that still emits valid SQL.
        yield 'contains, two values are OR-ed' => [$file('filename', 'contains', ['Alien', 'orphan']), [2, 3, 5]];
        yield 'not_contains' => [$file('filename', 'not_contains', ['Alien']), [1, 4, 5]];
        yield 'not_contains, two values are AND-ed' => [$file('filename', 'not_contains', ['Alien', 'orphan']), [1, 4]];
        yield 'starts_with' => [$file('filename', 'starts_with', ['Alien']), [2, 3]];
        // ends_with must anchor at the END: 'mkv' as a contains would also match nothing
        // extra here, so the discriminating case is a prefix that is not a suffix.
        yield 'ends_with' => [$file('filename', 'ends_with', ['.flac']), [4]];
        yield 'ends_with does not match a prefix' => [$file('filename', 'ends_with', ['Alien']), []];
        yield 'starts_with does not match a suffix' => [$file('filename', 'starts_with', ['.mkv']), []];
        yield 'is_null' => [$file('library_id', 'is_null', []), []];
        yield 'is_not_null' => [$file('library_id', 'is_not_null', []), self::ALL_LIVE];

        // Numeric range operators: the boundary value is in the fixture (file 2 is
        // exactly 4 GB), so gt/gte and lt/lte give different answers.
        yield 'gt' => [$file('file_size', 'gt', ['4000000000']), [1]];
        yield 'gte' => [$file('file_size', 'gte', ['4000000000']), [1, 2]];
        yield 'lt' => [$file('file_size', 'lt', ['4000000000']), [3, 4, 5]];
        yield 'lte' => [$file('file_size', 'lte', ['4000000000']), [2, 3, 4, 5]];
        // A bytes field parses its unit suffix: 4GB is 4,000,000,000 and 4GiB is more,
        // so the same number with a different suffix must return a different set.
        yield 'a bytes value with a decimal unit' => [$file('file_size', 'gte', ['4GB']), [1, 2]];
        yield 'a bytes value with a binary unit' => [$file('file_size', 'gte', ['4GiB']), [1]];
        // A value that survives no numeric parse matches nothing, so the rule widens no group.
        yield 'a non-numeric range value matches nothing' => [$file('file_size', 'gt', ['huge']), []];
        yield 'an empty value list matches nothing' => [$file('filename', 'eq', []), []];
        // An epoch-stored timestamp compares directly; a text datetime goes through
        // strftime first, and comparing the text column numerically would read the YEAR.
        yield 'epoch-stored timestamp range' => [$file('file_mtime', 'gt', ['1715000000']), [3, 4, 5]];
        yield 'text datetime range' => [$file('created_at', 'gte', ['2026-04-01']), [4, 5]];
        // File Type compares the name its cells show, which is worked out from the extension.
        yield 'file type eq' => [$file('file_type', 'eq', ['MKV Video']), [1, 2, 3]];
        yield 'file type contains a kind' => [$file('file_type', 'contains', ['Audio']), [4]];
        yield 'file type starts with the extension' => [$file('file_type', 'starts_with', ['AVI']), [5]];
        // The folder fields read parts of the file path: the holding folder, its name, and the
        // first folder of the path.
        yield 'folder path eq' => [$file('folder_path', 'eq', ['/Movies/Alien']), [2, 3]];
        yield 'folder path starts with' => [$file('folder_path', 'starts_with', ['/Music']), [4]];
        yield 'folder path leaves out the file name' => [$file('folder_path', 'contains', ['.mkv']), []];
        yield 'folder name eq' => [$file('folder_name', 'eq', ['Alien']), [2, 3]];
        yield 'folder name is the last folder only' => [$file('folder_name', 'contains', ['M2M']), []];
        yield 'folder name of a deeper folder' => [$file('folder_name', 'eq', ['Shades']), [4]];
        yield 'root directory eq' => [$file('root_dir', 'eq', ['/Movies']), [1, 2, 3, 5]];
        yield 'root directory neq' => [$file('root_dir', 'neq', ['/Movies']), [4]];
    }

    /**
     * One filter rule, typed. The providers build every row through this so the declared
     * provider shape is the shape they actually yield.
     *
     * @param array<array-key, mixed> $values
     * @param array<array-key, mixed> $resolvedLookup The resolver payload for a typed id array.
     * @return array<string, mixed>
     */
    private static function rule(
        string $source,
        string $field,
        string $operator,
        array $values,
        array $resolvedLookup = [],
    ): array {
        $rule = ['source' => $source, 'field' => $field, 'operator' => $operator, 'values' => $values];
        if ($resolvedLookup !== []) {
            $rule['resolved_lookup'] = $resolvedLookup;
        }

        return $rule;
    }

    /**
     * @param array<int, array<string, mixed>> $filterRules
     * @param list<int> $expectedIds
     */
    #[DataProvider('columnOperatorProvider')]
    public function testAColumnOperatorReturnsTheRowsItNames(array $filterRules, array $expectedIds): void
    {
        self::assertSame($expectedIds, $this->idsFor($filterRules));
    }

    // -------------------------------------------------------------------------
    // The subquery families: EXISTS over a 1:N side, and the `mf.media_item_id IN (…)`
    // semi-join rewrite. These are the fragments assembled by concatenation.
    // -------------------------------------------------------------------------

    /** @return iterable<string, array{array<int, array<string, mixed>>, list<int>}> */
    public static function subqueryFamilyProvider(): iterable
    {
        /**
         * @param list<string> $values
         * @param array<string, mixed> $lookup
         * @return array<int, array<string, mixed>>
         */
        $rule = static function (string $source, string $field, string $op, array $values, array $lookup = []): array {
            return [self::rule($source, $field, $op, $values, $lookup)];
        };

        // --- Title semi-join (`mf.media_item_id IN (SELECT …)`), and its EXISTS fallback.
        // The orphan (5) has a NULL media_item_id: `NULL IN (…)` is NULL, so it is not
        // matched. Which is exactly what the correlated EXISTS would also find.
        yield 'title eq compiles to a semi-join' => [$rule('title', 'title', 'eq', ['Alien']), [2, 3]];
        yield 'title eq, two values' => [$rule('title', 'title', 'eq', ['Alien', 'Blade Runner']), [1, 2, 3]];
        // neq stays a predicate on the joined alias, and a file with no title row has NULL
        // status, which `IS NOT` matches.
        yield 'title neq keeps the joined form' => [$rule('title', 'status', 'neq', ['ended']), [2, 3, 4, 5]];
        yield 'title is_null matches the unlinked side' => [$rule('title', 'status', 'is_null', []), [4, 5]];
        yield 'title contains' => [$rule('title', 'title', 'contains', ['Shades']), [4]];
        yield 'title genres eq is an array-contains' => [$rule('title', 'genres', 'eq', ['Sci-Fi']), [1]];
        yield 'title genres eq, two values are OR-ed' => [$rule('title', 'genres', 'eq', ['Sci-Fi', 'Horror']), [1, 2, 3]];
        // `neq` is the complement of `eq`, so a title with no genres document is matched.
        yield 'title genres neq excludes the members alone' => [$rule('title', 'genres', 'neq', ['Horror']), [1, 4, 5]];
        yield 'title genres contains flattens the list' => [$rule('title', 'genres', 'contains', ['thrill']), [1]];
        yield 'title genres is_null treats an empty document as absent' => [$rule('title', 'genres', 'is_null', []), [4, 5]];
        // Title Added stores an epoch, so a date value compares with no strftime.
        yield 'title added from a date' => [$rule('title', 'added_at', 'gte', ['2024-01-01']), [2, 3]];
        yield 'title added before a date' => [$rule('title', 'added_at', 'lt', ['2024-01-01 00:00 UTC']), [1]];
        yield 'title added is_null matches an undated title' => [$rule('title', 'added_at', 'is_null', []), [4, 5]];
        yield 'title genres is_not_null' => [$rule('title', 'genres', 'is_not_null', []), [1, 2, 3]];
        // The sources a title's details came from are the keys of a JSON object, and its counts are no source.
        yield 'title metadata sources eq matches a source the title stores' => [$rule('title', 'metadata_sources', 'eq', ['themoviedb']), [1]];
        yield 'title metadata sources eq, two values are OR-ed' => [$rule('title', 'metadata_sources', 'eq', ['themoviedb', 'plex']), [1, 2, 3]];
        yield 'title metadata sources eq never matches a count' => [$rule('title', 'metadata_sources', 'eq', ['14']), []];
        yield 'title metadata sources neq matches a title without the source' => [$rule('title', 'metadata_sources', 'neq', ['plex']), [1, 4, 5]];
        yield 'title metadata sources is_null matches a title that stores none' => [$rule('title', 'metadata_sources', 'is_null', []), [4, 5]];
        // A media manager's upstream is a source of its titles, as the column names it after the manager.
        yield 'title metadata sources eq finds a title from Sonarr under TheTVDB' => [$rule('title', 'metadata_sources', 'eq', ['thetvdb']), [2, 3]];
        yield 'title metadata sources eq finds a title that stores its upstream itself' => [$rule('title', 'metadata_sources', 'eq', ['themoviedb']), [1]];
        yield 'title metadata sources neq leaves out a title from Sonarr under TheTVDB' => [$rule('title', 'metadata_sources', 'neq', ['thetvdb']), [1, 4, 5]];

        // --- Title-grain people: a semi-join for the narrow operators, a correlated
        // EXISTS for the broad ones. Both must find the same rows for the same person.
        yield 'title actor via semi-join' => [$rule('title', 'actors', 'eq', ['Alice']), [1]];
        yield 'title person, any role' => [$rule('title', 'person', 'eq', ['Carol']), [2, 3]];
        // Carol is a DIRECTOR, so the actor-scoped field must not match her. The role
        // clause is a separate concatenated fragment from the name condition.
        yield 'title actor is scoped by role' => [$rule('title', 'actors', 'eq', ['Carol']), []];
        yield 'title person neq keeps the files without a credit' => [$rule('title', 'person', 'neq', ['Alice']), [2, 3, 4, 5]];

        // --- Unified people: album grain OR track grain, UNION-ed in the semi-join and
        // OR-ed as two EXISTS for the broad operators.
        yield 'people person finds the title grain' => [$rule('people', 'person', 'eq', ['Alice']), [1]];
        yield 'people person finds the track grain' => [$rule('people', 'person', 'eq', ['Bob']), [4]];
        yield 'people composer is the track-grain role' => [$rule('people', 'composer', 'eq', ['Bob']), [4]];
        yield 'people actor does not match a composer' => [$rule('people', 'actor', 'eq', ['Bob']), []];
        yield 'people person neq reads both grains' => [$rule('people', 'person', 'neq', ['Alice']), [2, 3, 4, 5]];
        yield 'people person, two values' => [$rule('people', 'person', 'eq', ['Alice', 'Bob']), [1, 4]];

        // --- Entry-linked EXISTS (media_entry_items to media_entries to media_volumes).
        yield 'entry number' => [$rule('entry', 'number', 'eq', ['6']), [3]];
        yield 'entry number range' => [$rule('entry', 'number', 'gte', ['5']), [2, 3]];
        yield 'volume number' => [$rule('volume', 'number', 'eq', ['2']), [2, 3]];
        yield 'volume name' => [$rule('volume', 'name', 'contains', ['Disc']), [4]];
        // The packed ordinal spans the entry and its parent volume: entry 5 of volume 2
        // is 2005, so a filter on the pair must not answer from either half alone.
        yield 'volume_plus_entry packs both numbers' => [$rule('entry', 'volume_plus_entry', 'eq', ['2005']), [2]];
        yield 'volume_plus_entry range' => [$rule('entry', 'volume_plus_entry', 'gt', ['2005']), [3]];

        // --- Servarr satellites, reached through their own copy of the identity chain.
        yield 'servarr volume monitored' => [$rule('mediamanager_volume', 'monitored', 'eq', ['1']), [2, 3]];
        yield 'servarr entry monitored' => [$rule('mediamanager_entry', 'monitored', 'eq', ['0']), [2]];
        yield 'servarr entry title' => [$rule('mediamanager_entry', 'title', 'eq', ['Pilot']), [2]];
        yield 'servarr title quality profile' => [$rule('mediamanager_title', 'quality_profile', 'eq', ['HD-1080p']), [1]];
        yield 'servarr file quality name' => [$rule('mediamanager_file', 'quality_name', 'eq', ['Bluray-720p']), [2]];
        yield 'servarr file languages is a json text array' => [$rule('mediamanager_file', 'languages', 'eq', ['Japanese']), [2]];

        // --- Media-server grains. The title/volume/entry grains join a winning row; the
        // file grain is 1:N and compiles to an EXISTS scoped by service.
        yield 'media server title studio' => [$rule('plex_title', 'studio', 'eq', ['A24']), [1]];
        yield 'media server title genres' => [$rule('plex_title', 'genres', 'eq', ['Sci-Fi']), [1]];
        // The collections are `"Blind" Trilogy` and `Noir`, stored with JSON's escaped quotes.
        yield 'media server collection holding quotes, eq' => [$rule('plex_title', 'collections', 'eq', ['"Blind" Trilogy']), [1]];
        yield 'media server collection holding quotes, contains' => [$rule('plex_title', 'collections', 'contains', ['"blind"']), [1]];
        yield 'media server collection, starts_with reads every element' => [$rule('plex_title', 'collections', 'starts_with', ['No']), [1]];
        yield 'media server collection, ends_with reads every element' => [$rule('plex_title', 'collections', 'ends_with', ['Trilogy']), [1]];
        yield 'media server collection, contains stays inside one element' => [$rule('plex_title', 'collections', 'contains', ['Trilogy","Noir']), []];
        yield 'media server volume title' => [$rule('plex_volume', 'title', 'eq', ['Season 2']), [2, 3]];
        yield 'media server entry title' => [$rule('plex_entry', 'title', 'eq', ['Pilot']), [2]];
        yield 'media server file remote id' => [$rule('plex_file', 'remote_id', 'eq', ['rf2']), [2]];
        yield 'media server file exists flag' => [$rule('plex_file', 'file_exists', 'eq', ['1']), [1]];
        // Plex sends hasThumbnail only for a part that has previews, so an empty value on a
        // Plex row means none. A file Plex does not hold has no value either.
        yield 'media server file empty thumbnails holds a file without a Plex row' => [$rule('plex_file', 'has_preview_thumbnails', 'is_null', []), [1, 2, 3, 4, 5]];
        // library_title lives on mediaserver_libraries, joined INSIDE the file-grain
        // EXISTS. A file in the 'Extras' library must not answer for the 'Movies' one.
        yield 'media server file library title' => [$rule('plex_file', 'library_title', 'eq', ['Extras']), [2]];
        yield 'media server title library title' => [$rule('plex_title', 'library_title', 'eq', ['Movies']), [1]];

        // --- Multi-track EXISTS. `neq` is the positive condition inside a NOT EXISTS,
        // which is a different claim from "some track is not English". It holds only for a
        // file MediaInfo has read, because the tracks of an unread file are unknown, so files
        // 3 and 5, which have no general row, are left out and no file is left.
        yield 'audio language eq' => [$rule('audio', 'language', 'eq', ['ja']), [2]];
        yield 'audio language neq is a NOT EXISTS over a read file' => [$rule('audio', 'language', 'neq', ['en']), []];
        yield 'audio channels range' => [$rule('audio', 'channels', 'gte', ['6']), [1, 2]];
        yield 'audio service kind token' => [$rule('audio', 'service_kind', 'contains_token', ['CM']), [1, 2]];
        yield 'audio service kind token does not match a longer token' => [$rule('audio', 'service_kind', 'contains_token', ['C']), [1]];
        yield 'audio default flag' => [$rule('audio', 'default', 'eq', ['1']), [1]];
        yield 'text format' => [$rule('text', 'format', 'eq', ['SubRip']), [1]];
        yield 'video format' => [$rule('video', 'format', 'eq', ['HEVC']), [2]];

        // --- The resolution pseudo-column: a tier match is "meets this tier on one
        // dimension AND is below the next tier on both".
        yield 'resolution 1080p' => [$rule('video', 'resolution', 'eq', ['1080p']), [1]];
        yield 'resolution 4K' => [$rule('video', 'resolution', 'eq', ['4K']), [2]];
        yield 'resolution 720p' => [$rule('video', 'resolution', 'eq', ['720p']), [3]];
        yield 'resolution neq, on a read file' => [$rule('video', 'resolution', 'neq', ['4K']), [1, 4]];
        yield 'resolution is_null means no video track' => [$rule('video', 'resolution', 'is_null', []), [4, 5]];
        yield 'two resolution labels are OR-ed' => [$rule('video', 'resolution', 'eq', ['1080p', '720p']), [1, 3]];

        // --- Presence pseudo-columns, mirroring the library-health tooltip's SQL.
        yield 'mediainfo analyzed' => [$rule('general', 'analyzed', 'eq', ['analyzed']), [1, 2, 4]];
        yield 'mediainfo missing' => [$rule('general', 'analyzed', 'eq', ['missing']), [3, 5]];
        yield 'mediainfo analyzed, negated' => [$rule('general', 'analyzed', 'neq', ['analyzed']), [3, 5]];
        yield 'servarr title linked' => [$rule('mediamanager_title', 'linked', 'eq', ['linked']), [1, 2, 3]];
        yield 'servarr title missing' => [$rule('mediamanager_title', 'linked', 'eq', ['missing']), [4, 5]];
        yield 'media server title linked' => [$rule('plex_title', 'linked', 'eq', ['linked']), [1]];
        yield 'media server title missing' => [$rule('plex_title', 'linked', 'eq', ['missing']), [2, 3, 4, 5]];
        yield 'media server title matched another work' => [$rule('plex_title', 'linked', 'eq', ['another_work']), [2, 3]];
        yield 'media server title matched no other work' => [$rule('plex_title', 'linked', 'neq', ['another_work']), [1, 4, 5]];

        // --- Calculated fields: an expression with no column affinity, so every
        // comparison must bind numerically or match nothing.
        yield 'calculated title file count eq' => [$rule('calc_title', 'file_count', 'eq', ['2']), [2, 3]];
        yield 'calculated title file count gt' => [$rule('calc_title', 'file_count', 'gt', ['1']), [2, 3]];
        yield 'calculated general track count' => [$rule('calc_general', 'track_count_total', 'gte', ['2']), [1, 2]];
        yield 'calculated audio language count' => [$rule('calc_audio', 'language_count', 'eq', ['2']), [2]];

        // --- Custom formats: a name matches the format row of the file's own connection.
        yield 'servarr custom formats eq' => [$rule('mediamanager_file', 'custom_formats', 'eq', ['x265']), [1]];
        yield 'servarr custom formats, two names are OR-ed' => [$rule('mediamanager_file', 'custom_formats', 'eq', ['x265', 'Remux']), [1]];
        yield 'servarr custom formats ignore ASCII case' => [$rule('mediamanager_file', 'custom_formats', 'eq', ['X265']), [1]];
        // Another connection's format with the same remote id is another format.
        yield 'servarr custom formats are scoped by connection' => [$rule('mediamanager_file', 'custom_formats', 'eq', ['DV']), []];
        yield 'servarr custom formats neq' => [$rule('mediamanager_file', 'custom_formats', 'neq', ['x265']), [2, 3, 4, 5]];
        // An unknown name: positive matches nothing, and its negation must then match
        // everything rather than inheriting the empty answer.
        yield 'servarr custom formats with an unknown name matches nothing' => [$rule('mediamanager_file', 'custom_formats', 'eq', ['Remux']), []];
        yield 'servarr custom formats with an unknown name, negated, matches everything' => [
            $rule('mediamanager_file', 'custom_formats', 'neq', ['Remux']),
            self::ALL_LIVE,
        ];
        yield 'servarr custom formats is_not_null' => [$rule('mediamanager_file', 'custom_formats', 'is_not_null', []), [1]];
        yield 'servarr custom formats is_null' => [$rule('mediamanager_file', 'custom_formats', 'is_null', []), [2, 3, 4, 5]];
        // mediamanager_title.tags `eq` takes its own semi-join, which starts from the
        // satellite and keeps only the title's WINNING row.
        yield 'servarr title tags eq takes the semi-join' => [
            $rule('mediamanager_title', 'tags', 'eq', [], [
                'ids_by_type' => ['radarr' => [4]],
                'connection_ids_by_type' => ['radarr' => [1]],
            ]),
            [1],
        ];
        yield 'servarr title tags neq keeps the joined form' => [
            $rule('mediamanager_title', 'tags', 'neq', [], [
                'ids_by_type' => ['radarr' => [4]],
                'connection_ids_by_type' => ['radarr' => [1]],
            ]),
            [2, 3, 4, 5],
        ];
        yield 'servarr title tags is_null covers the empty document' => [$rule('mediamanager_title', 'tags', 'is_null', []), [2, 3, 4, 5]];

        // --- A raw JSON blob column is never SQL NULL: an empty document counts as
        // absent, or `is_null` would match zero rows on the whole library forever.
        yield 'json blob is_not_null skips the empty document' => [$rule('general', 'extra', 'is_not_null', []), [1]];
        yield 'json blob is_null counts the empty document as absent' => [$rule('general', 'extra', 'is_null', []), [2, 3, 4, 5]];

        // --- Music tags.
        yield 'music album' => [$rule('music', 'album', 'eq', ['Shades of Purple']), [4]];
        yield 'music track position' => [$rule('music', 'track_position', 'eq', ['3']), [4]];

        // --- A field the catalog does not allow matches nothing, and names no column the FROM
        // clause cannot resolve.
        yield 'an unknown field matches nothing' => [$rule('file', 'password', 'eq', ['x']), []];
        yield 'an unknown source matches nothing' => [$rule('secrets', 'filename', 'eq', ['x']), []];
    }

    /**
     * @param array<int, array<string, mixed>> $filterRules
     * @param list<int> $expectedIds
     */
    #[DataProvider('subqueryFamilyProvider')]
    public function testASubqueryFilterReturnsTheRowsItNames(array $filterRules, array $expectedIds): void
    {
        self::assertSame($expectedIds, $this->idsFor($filterRules));
    }

    /**
     * The media manager and media server rules of {@see subqueryFamilyProvider()}, each with what it
     * finds once every connection is turned off: nothing, because a connection that is off gives the
     * Media Table nothing, and every file for a rule that asks for a missing source.
     *
     * @return iterable<string, array{array<int, array<string, mixed>>, list<int>}>
     */
    public static function connectionsOffProvider(): iterable
    {
        $rule = static fn(string $source, string $field, string $op, array $values): array => [self::rule($source, $field, $op, $values)];

        yield 'servarr volume monitored' => [$rule('mediamanager_volume', 'monitored', 'eq', ['1']), []];
        yield 'servarr entry title' => [$rule('mediamanager_entry', 'title', 'eq', ['Pilot']), []];
        yield 'servarr title quality profile' => [$rule('mediamanager_title', 'quality_profile', 'eq', ['HD-1080p']), []];
        yield 'servarr file quality name' => [$rule('mediamanager_file', 'quality_name', 'eq', ['Bluray-720p']), []];
        yield 'servarr custom formats' => [$rule('mediamanager_file', 'custom_formats', 'eq', ['x265']), []];
        yield 'servarr title linked' => [$rule('mediamanager_title', 'linked', 'eq', ['linked']), []];
        yield 'servarr title missing' => [$rule('mediamanager_title', 'linked', 'eq', ['missing']), self::ALL_LIVE];
        yield 'media server title studio' => [$rule('plex_title', 'studio', 'eq', ['A24']), []];
        yield 'media server title genres' => [$rule('plex_title', 'genres', 'eq', ['Sci-Fi']), []];
        yield 'media server volume title' => [$rule('plex_volume', 'title', 'eq', ['Season 2']), []];
        yield 'media server entry title' => [$rule('plex_entry', 'title', 'eq', ['Pilot']), []];
        yield 'media server file remote id' => [$rule('plex_file', 'remote_id', 'eq', ['rf2']), []];
        yield 'media server file library title' => [$rule('plex_file', 'library_title', 'eq', ['Extras']), []];
        yield 'media server title library title' => [$rule('plex_title', 'library_title', 'eq', ['Movies']), []];
        yield 'media server title linked' => [$rule('plex_title', 'linked', 'eq', ['linked']), []];
        yield 'media server title matched another work' => [$rule('plex_title', 'linked', 'eq', ['another_work']), []];
    }

    /**
     * @param array<int, array<string, mixed>> $filterRules
     * @param list<int> $expectedIds
     */
    #[DataProvider('connectionsOffProvider')]
    public function testARuleOnTheRowsOfAConnectionThatIsOffFindsNothing(array $filterRules, array $expectedIds): void
    {
        $this->exec('UPDATE connections SET enabled = 0');

        self::assertSame($expectedIds, $this->idsFor($filterRules));
    }

    /** The alternate titles a media manager gave a title match while it is on and nothing while it is off. */
    public function testTheAlternateTitlesOfAMediaManagerThatIsOffMatchNothing(): void
    {
        $this->exec("INSERT INTO media_title_names (media_title_id, connection_id, kind, language, name, name_normalized)
            VALUES (1, 1, 'alternate', 'en', 'Replicants', 'replicants')");
        $rule = [self::rule('mediamanager_title', 'alternate_titles', 'eq', ['Replicants'])];

        self::assertSame([1], $this->idsFor($rule));

        $this->exec('UPDATE connections SET enabled = 0 WHERE id = 1');

        self::assertSame([], $this->idsFor($rule));
    }

    /** Episode 1001 of season 2 is one number, after its 1000th episode and before season 3. */
    public function testAnEpisodePast999FiltersInsideItsSeason(): void
    {
        $this->exec('UPDATE media_entries SET number = 1001 WHERE id = 2002');
        $rule = static fn(string $operator, string $value): array => [['source' => 'entry', 'field' => 'volume_plus_entry', 'operator' => $operator, 'values' => [$value]]];

        self::assertSame([3], $this->idsFor($rule('eq', '2999.001001')));
        self::assertSame([], $this->idsFor($rule('eq', '3001')), 'It is no episode of season 3.');
        self::assertSame([3], $this->idsFor($rule('gt', '2999.001')));
        self::assertSame([1, 2, 3, 4], $this->idsFor($rule('lt', '3000')));
        self::assertSame([1, 2, 4], $this->idsFor($rule('lte', '2999')));
    }

    // -------------------------------------------------------------------------
    // Rule composition: how several rules combine.
    // -------------------------------------------------------------------------

    /**
     * Two Same rules on the same multi-track source must be satisfied by ONE track
     * row, not by two different ones. File 2 has an English 2-channel track and a
     * Japanese 6-channel track, so "English AND 6 channels" is true of the file across
     * its tracks and false of every single track. Which is the whole point of folding
     * same-source Same rules into one EXISTS.
     */
    public function testTwoPositiveTrackRulesMustBeSatisfiedByTheSameTrack(): void
    {
        // File 1's one track is English AND 6-channel, so it matches. File 2 satisfies
        // each rule on a different track and must not. That is the whole claim, and the
        // positive half is what stops it from being satisfied by a filter matching nothing.
        self::assertSame([1], $this->idsFor([
            ['source' => 'audio', 'field' => 'language', 'operator' => 'eq', 'values' => ['en'], 'track' => 'same'],
            ['source' => 'audio', 'field' => 'channels', 'operator' => 'eq', 'values' => ['6'], 'track' => 'same'],
        ]));

        // On any track each rule checks every track by itself, so file 2 matches.
        self::assertSame([1, 2], $this->idsFor([
            ['source' => 'audio', 'field' => 'language', 'operator' => 'eq', 'values' => ['en']],
            ['source' => 'audio', 'field' => 'channels', 'operator' => 'eq', 'values' => ['6']],
        ]));

        // Each rule alone does reach file 2, so its absence above is the same-track rule
        // and not a fixture that simply lacks the rows.
        self::assertSame([1, 2, 4], $this->idsFor([
            ['source' => 'audio', 'field' => 'language', 'operator' => 'eq', 'values' => ['en']],
        ]));
        self::assertSame([1, 2], $this->idsFor([
            ['source' => 'audio', 'field' => 'channels', 'operator' => 'eq', 'values' => ['6']],
        ]));
    }

    /**
     * The video column stored once in `shared_strings` filters exactly as it did as text on
     * the track row. Matching, negating, and both null tests.
     *
     * The track holds an id, and every operator the builder offers compares the string the
     * id names, never the id.
     */
    public function testASharedStringColumnFiltersOnItsText(): void
    {
        self::assertSame([1], $this->idsFor([
            ['source' => 'video', 'field' => 'encoded_library_settings', 'operator' => 'eq', 'values' => ['cabac=1 / ref=3 / crf=18.0']],
        ]));

        self::assertSame([2], $this->idsFor([
            ['source' => 'video', 'field' => 'encoded_library_settings', 'operator' => 'contains', 'values' => ['cabac=0']],
        ]));

        self::assertSame([1, 2], $this->idsFor([
            ['source' => 'video', 'field' => 'encoded_library_settings', 'operator' => 'is_not_null', 'values' => []],
        ]));

        // `is_null` on a multi-track source asks for a TRACK with no value, which is what
        // it asked for while the column sat on the track row. File 2 qualifies on its HEVC
        // track even though its AVC track has settings; files 4 and 5 have no video at all
        // and so have no track to qualify. A track with no reference reads NULL, which is
        // what the operator matches.
        self::assertSame([2, 3], $this->idsFor([
            ['source' => 'video', 'field' => 'encoded_library_settings', 'operator' => 'is_null', 'values' => []],
        ]));
    }

    /**
     * The value is read from the track the group's other rule matched, not from any track
     * of the file. File 2 carries the settings on its AVC track and not on its HEVC one, so
     * the HEVC pairing has to come back empty. A read keyed by `media_file_id` instead of
     * the track would return file 2 for both.
     */
    public function testASharedStringRuleIsSatisfiedOnTheSameTrackAsItsGroup(): void
    {
        self::assertSame([2], $this->idsFor([
            ['source' => 'video', 'field' => 'format', 'operator' => 'eq', 'values' => ['AVC'], 'track' => 'same'],
            ['source' => 'video', 'field' => 'encoded_library_settings', 'operator' => 'contains', 'values' => ['cabac=0'], 'track' => 'same'],
        ]));

        self::assertSame([], $this->idsFor([
            ['source' => 'video', 'field' => 'format', 'operator' => 'eq', 'values' => ['HEVC'], 'track' => 'same'],
            ['source' => 'video', 'field' => 'encoded_library_settings', 'operator' => 'contains', 'values' => ['cabac=0'], 'track' => 'same'],
        ]));
    }

    /**
     * A rule whose connector is `or` ends its AND-group; the group expressions are
     * OR-ed. With the partitioning wrong, these two rules would AND into nothing.
     */
    public function testAnOrConnectorEndsTheAndGroup(): void
    {
        self::assertSame([1, 4], $this->idsFor([
            ['source' => 'file', 'field' => 'filename', 'operator' => 'contains', 'values' => ['Blade'], 'connector' => 'or'],
            ['source' => 'music', 'field' => 'album', 'operator' => 'eq', 'values' => ['Shades of Purple'], 'connector' => 'and'],
        ]));
    }

    /**
     * Across OR-groups the same multi-track source is evaluated independently, so the
     * same-track requirement applies WITHIN a group only. File 2's two tracks then
     * satisfy the pair that a single group refuses.
     */
    public function testTheSameTrackRequirementIsPerGroup(): void
    {
        self::assertSame([1, 2, 4], $this->idsFor([
            ['source' => 'audio', 'field' => 'language', 'operator' => 'eq', 'values' => ['en'], 'connector' => 'or', 'track' => 'same'],
            ['source' => 'audio', 'field' => 'channels', 'operator' => 'eq', 'values' => ['6'], 'connector' => 'and', 'track' => 'same'],
        ]));
    }

    /**
     * The No track rules on one source find a file none of whose tracks meets all of them. File 1's
     * English track has no Forced value and file 4's has none either, so both have an English track
     * that is not forced. File 2's only English track is forced, so it matches. Files 3 and 5 have
     * no general row, so MediaInfo has not read them and their tracks are unknown, and neither
     * matches. A rule on any track would read each rule by itself, so `≠ Yes` on any track is "no
     * forced track", which leaves file 2 out.
     */
    public function testNoTrackFindsAFileNoneOfWhoseTracksMeetsEveryNoTrackRule(): void
    {
        $englishNotForced = [
            ['source' => 'audio', 'field' => 'language', 'operator' => 'eq', 'values' => ['en'], 'track' => 'none'],
            ['source' => 'audio', 'field' => 'forced', 'operator' => 'neq', 'values' => ['1'], 'track' => 'none'],
        ];
        self::assertSame([2], $this->idsFor($englishNotForced));

        // A lone No track rule is a read file with no such track, and every read file has English audio.
        self::assertSame([], $this->idsFor([
            ['source' => 'audio', 'field' => 'language', 'operator' => 'eq', 'values' => ['en'], 'track' => 'none'],
        ]));

        // A rule on another source still has to hold, so only file 2 has audio and no unforced English.
        self::assertSame([2], $this->idsFor([
            ['source' => 'general', 'field' => 'audio_count', 'operator' => 'gte', 'values' => ['1']],
            ...$englishNotForced,
        ]));

        // The Same rules beside them still name one track that exists: file 2's Japanese track.
        self::assertSame([2], $this->idsFor([
            ...$englishNotForced,
            ['source' => 'audio', 'field' => 'language', 'operator' => 'eq', 'values' => ['ja'], 'track' => 'same'],
            ['source' => 'audio', 'field' => 'channels', 'operator' => 'eq', 'values' => ['6'], 'track' => 'same'],
        ]));

        // Each OR group finds its own tracks, so the second group adds file 4, which has a FLAC track.
        self::assertSame([2, 4], $this->idsFor([
            $englishNotForced[0],
            ['connector' => 'or'] + $englishNotForced[1],
            ['source' => 'audio', 'field' => 'format', 'operator' => 'eq', 'values' => ['FLAC']],
        ]));
    }

    /**
     * A file MediaInfo has read and that has no subtitle track has none, a known fact, so No Track
     * and a negated rule on any track find it: files 2 and 4 have a general row and no subtitle
     * track. Files 3 and 5 have no general row, so MediaInfo has not read them, their subtitle
     * tracks are unknown, and neither rule finds them. The same holds for a rule on the filter-set
     * path, which reads the keys of the positive rule and keeps the read files outside them.
     */
    public function testAFileMediaInfoReadWithNoTrackOfAKindHasNoneAndAnUnreadFileIsUnknown(): void
    {
        self::assertSame([2, 4], $this->idsFor([
            ['source' => 'text', 'field' => 'language', 'operator' => 'eq', 'values' => ['en'], 'track' => 'none'],
        ]));
        self::assertSame([2, 4], $this->idsFor([
            ['source' => 'text', 'field' => 'language', 'operator' => 'neq', 'values' => ['en']],
        ]));
        self::assertSame([2, 4], $this->idsFor([
            ['source' => 'text', 'field' => 'format', 'operator' => 'not_contains', 'values' => ['Sub']],
        ]));
        // A track count of a read file is 0, and an unread file's is empty, so `= 0` finds the read ones.
        $this->exec('UPDATE mediainfo_general_tracks SET text_count = CASE media_file_id WHEN 1 THEN 1 ELSE 0 END');
        self::assertSame([2, 4], $this->idsFor([
            ['source' => 'general', 'field' => 'text_count', 'operator' => 'eq', 'values' => ['0']],
        ]));
    }

    /**
     * A Yes or No field takes `≠`, which counts a track without a value as not Yes, as the
     * other negated rules on one track do.
     */
    public function testAYesOrNoFieldNotYesCountsAnEmptyValue(): void
    {
        // On one track: file 1's DTS has no Forced value, file 2's Japanese track neither.
        self::assertSame([1, 2], $this->idsFor([
            ['source' => 'audio', 'field' => 'forced', 'operator' => 'neq', 'values' => ['1'], 'track' => 'same'],
            ['source' => 'audio', 'field' => 'channels', 'operator' => 'eq', 'values' => ['6'], 'track' => 'same'],
        ]));
    }

    /**
     * A group whose rule names no field matches nothing, and the other OR group applies.
     */
    public function testAGroupThatNamesNoFieldMatchesNothing(): void
    {
        self::assertSame([4], $this->idsFor([
            ['source' => 'music', 'field' => 'album', 'operator' => 'eq', 'values' => ['Shades of Purple'], 'connector' => 'or'],
            ['source' => 'file', 'field' => 'password', 'operator' => 'eq', 'values' => ['x'], 'connector' => 'and'],
        ]));
    }

    /**
     * MediaInfo missing lists the files the enrichment rules cover and have no row, which is
     * what the library band's MediaInfo row counts. File 5 is an avi with no row, so it is
     * missing only once the only-list names avi, and `neq analyzed` lists it either way.
     */
    public function testMediaInfoMissingListsOnlyTheFilesTheEnrichmentRulesCover(): void
    {
        $policy = ScanExclusionPolicy::fromLists([], [], [], [], [], ['mkv', 'flac']);
        $policies = self::createStub(ScanExclusionPolicyFactory::class);
        $policies->method('current')->willReturnCallback(static function () use (&$policy): ScanExclusionPolicy {
            return $policy;
        });
        $this->builder = new MediaTableQueryBuilder(new FilterConditionBuilder($policies));
        $rule = static fn(string $op, string $value): array => [['source' => 'general', 'field' => 'analyzed', 'operator' => $op, 'values' => [$value]]];

        self::assertSame([3], $this->idsFor($rule('eq', 'missing')), 'the unprobed mkv is missing and the skipped avi is not');
        self::assertSame([1, 2, 4], $this->idsFor($rule('eq', 'analyzed')));
        self::assertSame([3, 5], $this->idsFor($rule('neq', 'analyzed')), 'not analyzed is every file without a row');
        self::assertSame([1, 2, 4, 5], $this->idsFor($rule('neq', 'missing')));

        $policy = ScanExclusionPolicy::fromLists([], [], [], [], [], ['mkv', 'flac', 'avi']);
        self::assertSame([3, 5], $this->idsFor($rule('eq', 'missing')), 'adding avi to the only-list makes the avi owed a probe');
    }

    /** Every filter runs on top of the live-file predicate: the deleted file never returns. */
    public function testADeletedFileIsNeverReturnedByAnyFilter(): void
    {
        self::assertSame(self::ALL_LIVE, $this->idsFor([]));
        self::assertSame([1], $this->idsFor([
            ['source' => 'title', 'field' => 'title', 'operator' => 'eq', 'values' => ['Blade Runner']],
        ]));
    }

    /**
     * The semi-join rewrite and the correlated EXISTS it replaces must agree on every
     * row. Including the orphan, whose NULL media_item_id makes `NULL IN (…)` NULL.
     * `title.title eq` compiles to the rewrite and `title.title contains` does not, so
     * asserting the same expectation through both is a direct comparison of the two.
     */
    public function testTheSemiJoinRewriteAgreesWithTheCorrelatedForm(): void
    {
        $viaSemiJoin = $this->idsFor([['source' => 'title', 'field' => 'title', 'operator' => 'eq', 'values' => ['Alien']]]);
        $viaJoinedAlias = $this->idsFor([['source' => 'title', 'field' => 'title', 'operator' => 'contains', 'values' => ['Alien']]]);

        self::assertSame([2, 3], $viaSemiJoin);
        self::assertSame($viaSemiJoin, $viaJoinedAlias);
    }

    /**
     * A Library rule reads every library of the server that holds the title or file, as the
     * Library column lists them. Title 1 and file 1 go into Extras beside Movies, so a positive
     * rule matches through either library and a negated rule leaves both out, and keeps what the
     * server does not list.
     */
    public function testALibraryRuleMatchesEveryLibraryThatHoldsTheTitleOrFile(): void
    {
        $rule = static fn(string $source, string $operator, string $library): array => [
            ['source' => $source, 'field' => 'library_title', 'operator' => $operator, 'values' => [$library]],
        ];
        self::assertSame([[], self::ALL_LIVE, [1, 3, 4, 5], [1, 2]], [
            $this->idsFor($rule('plex_title', 'eq', 'Extras')),
            $this->idsFor($rule('plex_title', 'neq', 'Extras')),
            $this->idsFor($rule('plex_file', 'neq', 'Extras')),
            $this->idsFor($rule('plex_file', 'is_not_null', '')),
        ]);

        $now = date('Y-m-d H:i:s');
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, title, created_at, updated_at) VALUES (1, 3, 'plex', 'L2', 'r1b', 'Blade Runner', '{$now}', '{$now}')");
        $this->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_library_id, remote_id, remote_file_id, file_exists, created_at, updated_at) VALUES (1, 3, 'plex', 'L2', 'rf1b', 'rf1b', 1, '{$now}', '{$now}')");

        self::assertSame([[1], [1], [2, 3, 4, 5], [2, 3, 4, 5], [3, 4, 5]], [
            $this->idsFor($rule('plex_title', 'eq', 'Extras')),
            $this->idsFor($rule('plex_title', 'eq', 'Movies')),
            $this->idsFor($rule('plex_title', 'neq', 'Extras')),
            $this->idsFor($rule('plex_title', 'neq', 'Movies')),
            $this->idsFor($rule('plex_file', 'neq', 'Extras')),
        ]);
        self::assertSame([[1], [1, 2], [2, 3, 4, 5]], [
            $this->idsFor($rule('plex_file', 'eq', 'Movies')),
            $this->idsFor($rule('plex_file', 'eq', 'Extras')),
            $this->idsFor($rule('plex_file', 'neq', 'Movies')),
        ]);
    }

    /**
     * Every rule the providers above use compiles to a statement SQLite can prepare and
     * to a binding set that covers its placeholders. `fetchAll` fails loudly on either,
     * and {@see idsFor()} asserts success. But only for rules a test happens to name.
     * This walks the whole allowed catalog, so a source that gains a field it cannot
     * compile fails here rather than on the request that first filters by it.
     */
    public function testEveryAllowedFilterFieldCompilesToAnExecutableStatement(): void
    {
        $checked = 0;
        foreach (\App\MediaTable\Fields\MediaTableMetadata::allowedFilterFields() as $source => $fields) {
            foreach ($fields as $field) {
                foreach (['eq', 'neq', 'contains', 'gt', 'is_null', 'is_not_null'] as $operator) {
                    $this->idsFor([[
                        'source' => $source,
                        'field' => $field,
                        'operator' => $operator,
                        'values' => ['1'],
                    ]]);
                    $checked++;
                }
            }
        }

        self::assertGreaterThan(2000, $checked, 'The allowed-field catalog should not have shrunk to a handful.');
    }

    /**
     * Run the filter rules through the real builder and return the matching file ids,
     * sorted, so an assertion reads as a set rather than as a page order.
     *
     * @param array<int, array<string, mixed>> $filterRules
     * @return list<int>
     */
    private function idsFor(array $filterRules): array
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = 'created_at';
        $state->dir = 'asc';
        $state->page = 1;
        $state->perPage = 1000;
        $state->view = 'flat';
        $state->path = '';
        $state->activeLibraryIds = [];
        $state->filterPresetId = null;
        $state->columnPresetId = null;
        $state->mode = 'paged';
        $state->filterRules = $filterRules;

        $query = $this->builder->buildAllIdsQuery($state);
        $result = $this->runner->fetchAll($query->sql, $query->bindings, 'filter execution', 'Test');
        self::assertTrue(
            $result->isSuccess(),
            'The compiled filter must execute: ' . $result->getMessage() . "\n" . $query->sql,
        );

        $ids = array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $result->getValue());
        sort($ids);

        return $ids;
    }

    /**
     * A style and a filter with the same rule on a path or name column pick the same files.
     * The filter's answer is the compiled SQL run on the fixture, and the style's is the cell the
     * table draws for each live file, from the columns the table selects, so a value the cell is
     * built from and a value the filter compares can never drift apart unseen.
     *
     * @return iterable<string, array{string}>
     */
    public static function pathAndNameColumnProvider(): iterable
    {
        foreach (['file.file_path', 'file.filename', 'file.folder_path', 'file.folder_name', 'file.root_dir'] as $column) {
            yield $column => [$column];
        }
    }

    /**
     * Release Info's Notes and Real Revision, which a person types in the Release Info dialog,
     * are offered by the filter and style builders, and a style and a filter with one rule on
     * either pick the same files, including a file with no release row and one whose fields are
     * empty.
     *
     * @return iterable<string, array{string, list<string>}>
     */
    public static function releaseInfoColumnProvider(): iterable
    {
        yield 'Notes' => ['release.notes', ['remastered', 'Director', 'cut, remastered', 'nothing', '']];
        yield 'Real Revision' => ['release.revision_real', ['0', '1', '2', '3']];
    }

    /** @param list<string> $values */
    #[DataProvider('releaseInfoColumnProvider')]
    public function testAStyleMarksTheReleaseInfoFilesAFilterWithItsRuleFinds(string $column, array $values): void
    {
        $now = '2026-08-01 00:00:00';
        $this->exec(
            "INSERT INTO media_file_releases (media_file_id, notes, revision_real, parsed_from, parser_version, created_at, updated_at) VALUES
                (1, 'Director cut, remastered', 2, 'filename', 1, '{$now}', '{$now}'),
                (2, 'remastered', 0, 'filename', 1, '{$now}', '{$now}'),
                (3, NULL, NULL, 'filename', 1, '{$now}', '{$now}'),
                (4, '', 1, 'filename', 1, '{$now}', '{$now}')",
        );
        [$source, $field] = explode('.', $column, 2);
        $metadata = \App\MediaTable\Fields\MediaTableMetadata::filterFields()[$column] ?? [];
        $operators = array_map(static fn(mixed $operator): string => \App\Core\Utils\Cast::toString($operator), (array) ($metadata['operators'] ?? []));
        self::assertNotSame([], $operators, $column . ' is offered by the filter and style builders.');
        self::assertSame(['release.notes' => 'Notes', 'release.revision_real' => 'Real Revision'][$column], $metadata['label'] ?? null);

        $checked = 0;
        foreach ($operators as $operator) {
            $sets = match (true) {
                in_array($operator, ['is_null', 'is_not_null', 'is_empty', 'is_not_empty'], true) => [[]],
                $operator === 'between' => [['0', '1'], ['1', '3']],
                default => array_map(static fn(string $v): array => [$v], $values),
            };
            foreach ($sets as $ruleValues) {
                $rule = self::rule($source, $field, $operator, $ruleValues);
                self::assertSame(
                    $this->idsFor([$rule]),
                    $this->idsStyledBy($rule),
                    $column . ' ' . $operator . ' ' . implode(',', $ruleValues),
                );
                $checked++;
            }
        }
        self::assertGreaterThan(5, $checked);
        // A file with no release row, and a release with no value, match no comparison.
        self::assertSame($field === 'notes' ? [1, 2] : [1, 2, 4], $this->idsFor([self::rule($source, $field, $field === 'notes' ? 'contains' : 'lt', [$field === 'notes' ? 'remastered' : '3'])]));
    }

    /**
     * A file's Library Folder is the deepest folder of a library that holds it, by its
     * `library_paths` id, so a rule on a folder finds the files under it and not those of a folder
     * nested inside it, the cell shows the folder's path, a style on the column marks the files the
     * filter finds, and a removed folder holds no file, as a removed library holds none.
     */
    public function testALibraryFolderConditionFindsTheFilesItsFolderHolds(): void
    {
        $now = '2026-08-01 00:00:00';
        $this->exec("INSERT INTO library_paths (id, library_id, path, created_at, updated_at) VALUES
            (7, 1, '/Movies', '{$now}', '{$now}'),
            (8, 2, '/music', '{$now}', '{$now}'),
            (9, 1, '/Movies/Alien/', '{$now}', '{$now}')");
        $this->exec("INSERT INTO library_paths (id, library_id, path, deleted_at, created_at, updated_at) VALUES (10, 1, '/Movies/Loose', '{$now}', '{$now}', '{$now}')");
        $rule = static fn(string $operator, array $values): array => self::rule('file', 'library_folder', $operator, $values);

        self::assertSame([1, 5], $this->idsFor([$rule('eq', ['7'])]), 'The folder holds the files its nested folder and its removed folder do not take.');
        self::assertSame([2, 3], $this->idsFor([$rule('eq', ['9'])]), 'A folder with a slash at its end holds its files.');
        self::assertSame([4], $this->idsFor([$rule('eq', ['8'])]), 'A folder holds its files whatever the capitals of its path.');
        self::assertSame([1, 2, 3, 5], $this->idsFor([$rule('eq', ['7', '9'])]));
        self::assertSame([], $this->idsFor([$rule('eq', ['10'])]), 'A removed folder holds no file.');
        self::assertSame([2, 3, 4], $this->idsFor([$rule('neq', ['7'])]));
        self::assertSame(self::ALL_LIVE, $this->idsFor([$rule('is_not_null', [])]));

        $select = \App\MediaTable\Fields\MediaColumnReferenceCatalog::sqlSelectExpressionsForKeys(['file.library_folder']);
        $cells = $this->runner->fetchAll('SELECT mf.id, ' . implode(', ', $select) . ' FROM media_files mf WHERE mf.deleted_at IS NULL ORDER BY mf.id LIMIT 100', [], 'library folder cells', 'Test');
        self::assertTrue($cells->isSuccess(), $cells->getMessage());
        self::assertSame(
            ['/Movies', '/Movies/Alien/', '/Movies/Alien/', '/music', '/Movies'],
            array_map(static fn(array $row): string => RowCast::string($row['col_file_library_folder'] ?? null), $cells->getValue()),
        );
    }

    #[DataProvider('pathAndNameColumnProvider')]
    public function testAStyleMarksTheFilesAFilterWithItsRuleFinds(string $column): void
    {
        [$source, $field] = explode('.', $column, 2);
        $operators = \App\Core\Utils\Cast::toStringList(\App\MediaTable\Fields\MediaTableMetadata::filterFields()[$column]['operators'] ?? []);
        self::assertNotSame([], $operators, $column . ' is offered by the filter and style builders.');
        $values = ['Alien', '/Movies', '/Movies/Alien', 'Blade Runner', '.mkv', 'S02', 'Shades', '/Music', 'Loose', 'orphan.avi', 'M2M', 'mkv'];

        foreach ($operators as $operator) {
            foreach (in_array($operator, ['is_null', 'is_not_null'], true) ? [[]] : array_map(static fn(string $v): array => [$v], $values) as $ruleValues) {
                $rule = self::rule($source, $field, $operator, $ruleValues);
                self::assertSame(
                    $this->idsFor([$rule]),
                    $this->idsStyledBy($rule),
                    $column . ' ' . $operator . ' ' . implode(',', $ruleValues),
                );
            }
        }
    }

    /**
     * The live files whose cell in the rule's column a style with the rule decorates.
     *
     * @param array<string, mixed> $rule
     * @return list<int>
     */
    private function idsStyledBy(array $rule): array
    {
        $source = \App\Core\Utils\Cast::toString($rule['source'] ?? '');
        $field = \App\Core\Utils\Cast::toString($rule['field'] ?? '');
        $column = $source . '.' . $field;
        $evaluator = new \App\Web\Services\StyleEvaluator(
            [new \App\MediaTable\Presets\UiPreset(1, 'style', 'Parity', false, false, ['version' => 2, 'styles' => [[
                'id' => 'parity', 'enabled' => true, 'columns' => [['source' => $source, 'field' => $field]],
                'operator' => $rule['operator'], 'values' => $rule['values'],
                'decoration' => ['icon' => '', 'iconColor' => '', 'borderColor' => '', 'fillColor' => 'style-red', 'textColor' => ''],
            ]]], '', '')],
            new \App\Web\Services\MediaServerGroupVisibility(\Tests\Support\StubConnectionRegistry::allScanProviders()->providers()),
        );
        $presenter = new \App\Web\Presenters\MediaRowPresenter([], null, $evaluator, new \App\Core\Utils\LanguageUtils(), new \App\Core\Utils\ByteFormatter());
        $select = \App\MediaTable\Fields\MediaColumnReferenceCatalog::sqlSelectExpressionsForKeys([$column]);
        $rows = $this->runner->fetchAll(
            'SELECT mf.id, mf.file_path, mf.filename, mf.file_extension, ' . implode(', ', $select) . ' FROM media_files mf LEFT JOIN media_file_releases mfr ON mfr.media_file_id = mf.id WHERE mf.deleted_at IS NULL ORDER BY mf.id LIMIT 100',
            [],
            'style parity',
            'Test',
        );
        self::assertTrue($rows->isSuccess(), $rows->getMessage());

        $ids = [];
        foreach ($rows->getValue() as $row) {
            $cell = $presenter->renderCellFromMetadata($column, $row, \App\MediaTable\Fields\MediaColumnReferenceCatalog::columns(), []);
            if (str_contains($cell, 'style-deco')) {
                $ids[] = RowCast::int($row['id'] ?? null);
            }
        }

        return $ids;
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), 'Fixture statement failed: ' . $this->db->lastErrorMsg());
    }
}

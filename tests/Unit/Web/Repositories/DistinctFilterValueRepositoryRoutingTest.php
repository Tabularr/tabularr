<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaTableMetadata;
use App\Web\Repositories\DistinctFilterValueRepository;
use PHPUnit\Framework\TestCase;
use SQLite3;

/**
 * `fetchDistinctFilterValues()` is one method with eight routes, and the route is chosen
 * by a chain of `$source === … && $safeField === …` guards. The sibling
 * {@see DistinctFilterValueRepositoryTest} pins the SORT the suggestions come back in, through the
 * one plain-column route; this file pins WHICH query each source/field pair reaches.
 *
 * Every guard here fails the same quiet way. A JSON list column that falls through to the
 * generic tail returns the raw `["Drama","Crime"]` text as one suggestion instead of two
 * names; a joined pseudo-column that falls through compiles
 * `SELECT DISTINCT "library_title" FROM mediaserver_titles` and fails prepare; a role that
 * loses its map entry offers every person's name for "Directors". In all three the filter
 * dropdown still opens, still lists something, and still filters. On the wrong set.
 */
final class DistinctFilterValueRepositoryRoutingTest extends TestCase
{
    public function testTitleGenresAreFlattenedOutOfTheirJsonList(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO media_title_details (media_title_id, genres_json) VALUES (1, '[\"Drama\",\"Crime\"]')");
        $db->exec("INSERT INTO media_title_details (media_title_id, genres_json) VALUES (2, '[\"Crime\",\"Thriller\"]')");
        $db->exec("INSERT INTO media_title_details (media_title_id, genres_json) VALUES (3, '[]')");

        self::assertSame(
            ['Crime', 'Drama', 'Thriller'],
            $this->values($db, 'title', 'genres'),
            'Each genre is its own suggestion — the raw JSON text is not one.',
        );
    }

    public function testServarrFileLanguagesAreFlattenedOutOfTheirJsonList(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO mediamanager_files (id, languages_json, connection_id, service) VALUES (1, '[\"English\",\"Japanese\"]', 1, 'sonarr')");
        $db->exec("INSERT INTO mediamanager_files (id, languages_json, connection_id, service) VALUES (2, '[\"English\"]', 1, 'sonarr')");

        self::assertSame(['English', 'Japanese'], $this->values($db, 'mediamanager_file', 'languages'));
    }

    /**
     * The three media servers share one `mediaserver_titles` table, so a per-service
     * subgroup must be scoped by `service`. Otherwise `plex_title.genres` offers genres
     * only Jellyfin ever wrote, which match no row the filter can return.
     */
    public function testAMediaServerTitleListIsFlattenedAndScopedToItsService(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO mediaserver_titles (id, service, genres_json, labels_json) VALUES (1, 'plex', '[\"Sci-Fi\"]', '[\"Kids\"]')");
        $db->exec("INSERT INTO mediaserver_titles (id, service, genres_json, labels_json) VALUES (2, 'jellyfin', '[\"Western\"]', '[\"Adult\"]')");

        self::assertSame(['Sci-Fi'], $this->values($db, 'plex_title', 'genres'), 'Jellyfin genres must not be offered for Plex.');
        self::assertSame(['Western'], $this->values($db, 'jellyfin_title', 'genres'));
        self::assertSame(['Kids'], $this->values($db, 'plex_title', 'labels'));
    }

    /**
     * A search reads only the lists holding it. A search with a limit of 1 samples 1,500
     * rows, so a label first held on row 1,501 would otherwise never be offered.
     */
    public function testASearchFindsALabelPastTheSampleOfUnsearchedRows(): void
    {
        $db = $this->db();
        $db->exec("WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 1500)
            INSERT INTO mediaserver_titles (id, service, genres_json, labels_json) SELECT i, 'plex', '[]', '[\"Filler\"]' FROM n");
        $db->exec("INSERT INTO mediaserver_titles (id, service, genres_json, labels_json) VALUES (1501, 'plex', '[]', '[\"Filler\",\"\\\"Blind\\\" Trilogy\"]')");

        $result = $this->makeRepo($db)->fetchDistinctFilterValues('plex_title', 'labels', 1, '"blind"');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['"Blind" Trilogy'], $result->getValue()['values']);
    }

    /**
     * `library_title` lives on `mediaserver_libraries`, not on the satellite row. The
     * filter and the projection both special-case it, and the generic tail cannot compile
     * a column that is not on the table.
     */
    public function testTheMediaServerLibraryTitleComesFromTheLibrariesTable(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO mediaserver_libraries (id, service, title) VALUES (1, 'plex', 'Movies')");
        $db->exec("INSERT INTO mediaserver_libraries (id, service, title) VALUES (2, 'plex', 'Anime')");
        $db->exec("INSERT INTO mediaserver_libraries (id, service, title) VALUES (3, 'jellyfin', 'Shows')");
        $db->exec("INSERT INTO mediaserver_titles (id, service, genres_json, labels_json) VALUES (1, 'plex', '[]', '[]')");

        self::assertSame(['Anime', 'Movies'], $this->values($db, 'plex_title', 'library_title'));
    }

    /** "Person (any role)" spans every role; the role-scoped fields do not. */
    public function testTitlePersonSpansEveryRoleWhileEachRoleFieldIsScoped(): void
    {
        $db = $this->db();
        $this->seedPeople($db, [
            'Denis Villeneuve' => 'director',
            'Timothee Chalamet' => 'actor',
            'Eric Roth' => 'writer',
            'Mary Parent' => 'producer',
        ]);

        self::assertSame(
            ['Denis Villeneuve', 'Eric Roth', 'Mary Parent', 'Timothee Chalamet'],
            $this->values($db, 'title', 'person'),
        );
        self::assertSame(['Timothee Chalamet'], $this->values($db, 'title', 'actors'));
        self::assertSame(['Denis Villeneuve'], $this->values($db, 'title', 'directors'));
        self::assertSame(['Eric Roth'], $this->values($db, 'title', 'writers'));
        self::assertSame(['Mary Parent'], $this->values($db, 'title', 'producers'));
    }

    /**
     * `volume_plus_entry` is derived across two tables, as EpisodeOrdinal packs them, so it
     * needs the mapped-expression query rather than a plain DISTINCT on a column that
     * does not exist.
     */
    public function testTheEntryVolumePlusEntryValueIsComputedAcrossBothTables(): void
    {
        $db = $this->db();
        $db->exec('INSERT INTO media_volumes (id, number) VALUES (10, 2)');
        $db->exec('INSERT INTO media_entries (id, media_volume_id, number) VALUES (100, 10, 5)');
        $db->exec('INSERT INTO media_entries (id, media_volume_id, number) VALUES (101, 10, 12)');

        $db->exec('INSERT INTO media_entries (id, media_volume_id, number) VALUES (102, 10, 1001)');

        self::assertSame(['2005', '2012', '2999.001001'], $this->values($db, 'entry', 'volume_plus_entry'));
    }

    /**
     * A shared string column suggests the strings its rows reference, never the ids, and
     * never a string only another column or kind references.
     */
    public function testASharedStringColumnSuggestsTheStringsItsRowsReference(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO shared_strings (id, kind, hash, value) VALUES
                   (1, 1, 0, 'crf=18.0'), (2, 1, 0, 'crf=22.0'), (3, 1, 0, 'unreferenced'), (4, 2, 0, 'An overview.')");
        $db->exec("INSERT INTO mediainfo_video_tracks (id, media_file_id, format, encoded_library_settings_id) VALUES (1, 1, 'AVC', 1), (2, 1, 'HEVC', 2), (3, 2, 'AVC', 2)");

        self::assertSame(['crf=18.0', 'crf=22.0'], $this->values($db, 'video', 'encoded_library_settings'));
    }

    /** A media server's overview suggestions come from that server's rows alone. */
    public function testASharedStringColumnKeepsItsServiceScope(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO shared_strings (id, kind, hash, value) VALUES (4, 2, 0, 'Plex overview.'), (5, 2, 0, 'Jellyfin overview.')");
        $db->exec("INSERT INTO mediaserver_titles (id, service, summary_id) VALUES (1, 'plex', 4), (2, 'jellyfin', 5)");

        self::assertSame(['Plex overview.'], $this->values($db, 'plex_title', 'summary'));
    }

    /** Its unmoved siblings still come from the track table. */
    public function testTheTrackTableStillAnswersForItsOwnColumns(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO mediainfo_video_tracks (id, media_file_id, format) VALUES (1, 1, 'AVC'), (2, 1, 'HEVC')");

        self::assertSame(['AVC', 'HEVC'], $this->values($db, 'video', 'format'));
    }

    /**
     * The release group reads `media_file_releases`, which is keyed by `media_file_id`
     * like the other file-grain satellites, and its suggestions come from that table.
     */
    public function testAReleaseFieldIsSuggestedFromTheReleaseTable(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO media_file_releases (media_file_id, source, release_group) VALUES
                   (1, 'WEB-DL', 'NTb'), (2, 'BluRay', 'FraMeSToR'), (3, 'WEB-DL', 'NTb'), (4, NULL, '')");

        self::assertSame(['FraMeSToR', 'NTb'], $this->values($db, 'release', 'release_group'));
        self::assertSame(['BluRay', 'WEB-DL'], $this->values($db, 'release', 'source'));
    }

    /**
     * Every filter source the builder offers suggestions for resolves to a table.
     *
     * A source missing from the map fails as "Unknown source" at warning level, so the
     * dropdown stays empty and each keystroke writes an Events row. Calculated groups
     * take template suggestions in the browser and never reach this endpoint.
     */
    public function testEveryNonCalculatedFilterSourceResolvesToATable(): void
    {
        $tables = MediaColumnReferenceCatalog::groupTables();
        foreach (MediaTableMetadata::filterBuilderCatalog() as $group) {
            if ($group['calculated'] === true) {
                continue;
            }
            $source = $group['group'];
            self::assertIsString($source);
            self::assertNotSame('', $tables[$source] ?? '', 'Filter source without a table: ' . $source);
        }
    }

    // Helpers

    /** @return list<string> */
    private function values(SqliteConnection $db, string $source, string $field): array
    {
        $result = $this->makeRepo($db)->fetchDistinctFilterValues($source, $field);
        self::assertTrue($result->isSuccess(), $source . '.' . $field . ': ' . $result->getMessage());

        $values = $result->getValue()['values'];
        self::assertIsArray($values);

        $out = [];
        foreach ($values as $value) {
            $out[] = is_scalar($value) ? (string) $value : '';
        }

        return $out;
    }

    /** @param array<string, string> $peopleByRole name => role_kind */
    private function seedPeople(SqliteConnection $db, array $peopleByRole): void
    {
        $id = 0;
        foreach ($peopleByRole as $name => $role) {
            $id++;
            $db->exec("INSERT INTO people (id, name) VALUES ({$id}, '" . SQLite3::escapeString($name) . "')");
            $db->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind) VALUES (1, {$id}, '{$role}')");
        }
    }

    private function db(): SqliteConnection
    {
        $db = new SqliteConnection(':memory:');
        foreach ([
            'media_titles'          => 'id INTEGER PRIMARY KEY',
            'media_title_details'   => 'media_title_id INTEGER PRIMARY KEY, genres_json TEXT, studio TEXT',
            'mediamanager_files'         => 'id INTEGER PRIMARY KEY, languages_json TEXT, connection_id INTEGER, service TEXT',
            'mediaserver_titles'    => 'id INTEGER PRIMARY KEY, service TEXT, genres_json TEXT, labels_json TEXT, collections_json TEXT, studio TEXT, summary_id INTEGER, connection_id INTEGER DEFAULT 1',
            'mediaserver_libraries' => 'id INTEGER PRIMARY KEY, service TEXT, title TEXT, connection_id INTEGER DEFAULT 1',
            'people'                => 'id INTEGER PRIMARY KEY, name TEXT',
            'media_title_people'    => 'media_title_id INTEGER, person_id INTEGER, role_kind TEXT, provider_connection_id INTEGER, server_connection_id INTEGER',
            // Every source row here belongs to connection 1, which is on, because a connection that is off offers nothing.
            'connections'           => 'id INTEGER PRIMARY KEY, type TEXT, enabled INTEGER, deleted_at TEXT',
            // The rule that picks a title's main provider reads the source order and a title's chosen first source.
            'app_settings'          => 'setting_key TEXT PRIMARY KEY, setting_value TEXT, deleted_at TEXT',
            'media_title_metadata_choices' => 'media_title_id INTEGER PRIMARY KEY, first_source TEXT',
            'media_entry_people'    => 'media_entry_id INTEGER, person_id INTEGER, role_kind TEXT',
            'media_volumes'         => 'id INTEGER PRIMARY KEY, number INTEGER',
            'media_entries'         => 'id INTEGER PRIMARY KEY, media_volume_id INTEGER, number INTEGER',
            'mediainfo_video_tracks'       => 'id INTEGER PRIMARY KEY, media_file_id INTEGER, format TEXT, encoded_library_settings_id INTEGER',
            'shared_strings'        => 'id INTEGER PRIMARY KEY, kind INTEGER, hash INTEGER, value TEXT',
            'media_file_releases'    => 'media_file_id INTEGER PRIMARY KEY, source TEXT, release_group TEXT',
        ] as $table => $columns) {
            $db->exec("CREATE TABLE {$table} ({$columns})");
        }
        $db->exec('INSERT INTO connections (id, enabled, deleted_at) VALUES (1, 1, NULL)');

        return $db;
    }

    private function makeRepo(SqliteConnection $db): DistinctFilterValueRepository
    {
        $libraryDb = new class ($db) extends MainDatabase {
            public function __construct(private SqliteConnection $d) {}

            public function getDb(): SqliteConnection
            {
                return $this->d;
            }
        };

        return new DistinctFilterValueRepository(
            $libraryDb,
            self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
        );
    }

    /** JSON suggestions trim entries and collapse case variants after omitting blanks. */
    public function testNullEmptyAndMixedCaseJsonSuggestions(): void
    {
        $db = $this->db();
        try {
            $db->exec("INSERT INTO media_title_details (media_title_id, genres_json) VALUES (1, NULL), (2, ''), (3, '[]'), (4, '[null,\"\",\"   \",\" Drama \",\"drama\",\"Comedy\"]'), (5, '[\"Comedy\u{A0}\",\"\u{A0}\"]')");
            $repo = $this->makeRepo($db);
            $all = $repo->fetchDistinctFilterValues('title', 'genres', 10);
            if ($all->isFailure()) {
                self::fail($all->getMessage());
            }
            self::assertSame(['values' => ['Comedy', 'Drama'], 'over_limit' => false, 'limit' => 10], $all->getValue());
            $filtered = $repo->fetchDistinctFilterValues('title', 'genres', 10, ' dRa ');
            if ($filtered->isFailure()) {
                self::fail($filtered->getMessage());
            }
            self::assertSame(['Drama'], $filtered->getValue()['values']);
        } finally {
            $db->close();
        }
    }

    /** A missing JSON table produces a database failure instead of empty suggestions. */
    public function testMissingJsonTableIsNotAnEmptySuggestionList(): void
    {
        $db = $this->db();
        try {
            $db->exec('DROP TABLE media_title_details');
            self::assertTrue($this->makeRepo($db)->fetchDistinctFilterValues('title', 'genres')->isDatabaseFailure());
        } finally {
            $db->close();
        }
    }


    /** Suggestion routes keep one extra value to report a full page. */
    public function testDerivedSuggestionsReportTheirLimitAndSearchBindings(): void
    {
        $db = $this->db();
        try {
            self::assertTrue($db->exec("INSERT INTO people VALUES (1, 'Alpha'), (2, 'Bravo'), (3, 'Charlie')"));
            self::assertTrue($db->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind) VALUES (1, 1, 'actor'), (1, 2, 'actor'), (1, 3, 'actor')"));
            self::assertTrue($db->exec("INSERT INTO mediaserver_libraries (id, service, title) VALUES (1, 'plex', 'Alpha'), (2, 'plex', 'Bravo'), (3, 'plex', 'Charlie')"));
            self::assertTrue($db->exec('INSERT INTO media_volumes VALUES (1, 1)'));
            self::assertTrue($db->exec('INSERT INTO media_entries VALUES (1, 1, 1), (2, 1, 2), (3, 1, 3)'));
            $repo = $this->makeRepo($db);
            foreach ([['title', 'person'], ['title', 'actors'], ['people', 'actor'], ['plex_title', 'library_title']] as [$source, $field]) {
                $result = $repo->fetchDistinctFilterValues($source, $field, 1);
                self::assertTrue($result->isSuccess(), $result->getMessage());
                self::assertSame(['values' => ['Alpha'], 'over_limit' => true, 'limit' => 1], $result->getValue());
                $searched = $repo->fetchDistinctFilterValues($source, $field, 1, ' rAv ');
                self::assertTrue($searched->isSuccess(), $searched->getMessage());
                self::assertSame(['values' => ['Bravo'], 'over_limit' => false, 'limit' => 1], $searched->getValue());
            }
            $result = $repo->fetchDistinctFilterValues('entry', 'volume_plus_entry', 1, '1002');
            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertSame(['values' => ['1002'], 'over_limit' => false, 'limit' => 1], $result->getValue());
            $result = $repo->fetchDistinctFilterValues('entry', 'volume_plus_entry', 1);
            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertSame(['values' => ['1001'], 'over_limit' => true, 'limit' => 1], $result->getValue());
        } finally {
            $db->close();
        }
    }

    /** Scalar and people suggestions clamp both ends of the requested limit. */
    public function testSuggestionLimitBoundsAndDefault(): void
    {
        $db = $this->db();
        try {
            for ($id = 1; $id <= 502; $id++) {
                $name = sprintf('Name%04d', $id);
                self::assertTrue($db->exec("INSERT INTO people VALUES ($id, '$name')"));
                self::assertTrue($db->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind) VALUES (1, $id, 'actor')"));
                self::assertTrue($db->exec("INSERT INTO mediainfo_video_tracks (id, format) VALUES ($id, '$name')"));
            }
            $repo = $this->makeRepo($db);
            foreach ([['video', 'FORMAT'], ['people', 'actor']] as [$source, $field]) {
                foreach ([0 => 1, 900 => 500] as $requested => $expected) {
                    $result = $repo->fetchDistinctFilterValues($source, $field, $requested);
                    self::assertTrue($result->isSuccess(), $result->getMessage());
                    self::assertSame($expected, $result->getValue()['limit']);
                    $values = $result->getValue()['values'];
                    self::assertIsArray($values);
                    self::assertCount($expected, $values);
                    self::assertTrue($result->getValue()['over_limit']);
                }
            }
            $result = $repo->fetchDistinctFilterValues('video', 'format');
            self::assertTrue($result->isSuccess(), $result->getMessage());
            $values = $result->getValue()['values'];
            self::assertIsArray($values);
            self::assertCount(100, $values);
            self::assertSame(100, $result->getValue()['limit']);
        } finally {
            $db->close();
        }
    }

    /** JSON suggestion caps apply after flattening and deduplication. */
    public function testJsonSuggestionsAtAndPastTheLimit(): void
    {
        $db = $this->db();
        try {
            self::assertTrue($db->exec("INSERT INTO media_title_details (media_title_id, genres_json) VALUES (1, '[\"2\",\"10\",\"Alpha\"]')"));
            $repo = $this->makeRepo($db);
            foreach ([2 => true, 3 => false] as $limit => $over) {
                $result = $repo->fetchDistinctFilterValues('title', 'genres', $limit);
                self::assertTrue($result->isSuccess(), $result->getMessage());
                self::assertSame(['values' => array_slice(['2', '10', 'Alpha'], 0, $limit), 'over_limit' => $over, 'limit' => $limit], $result->getValue());
            }
        } finally {
            $db->close();
        }
    }

}

<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Web\Repositories\DistinctFilterValueRepository;
use PHPUnit\Framework\TestCase;

/**
 * The order and the cap of {@see DistinctFilterValueRepository}'s suggestions.
 *
 * The ordering these tests pin belongs to the filter dropdown, not to a comparator: SQL
 * returns a capped DISTINCT set in whatever order the index gave it, and the sort happens in
 * PHP on the way out. So they drive the public fetchDistinctFilterValues() and read the
 * `values` payload the controller actually renders.
 */
final class DistinctFilterValueRepositoryTest extends TestCase
{
    private function createInMemoryDb(): SqliteConnection
    {
        $db = new SqliteConnection(':memory:');
        $db->exec(
            'CREATE TABLE mediainfo_audio_tracks (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_file_id INTEGER NOT NULL,
                stream_order INTEGER,
                format TEXT
            )',
        );
        // The video table, because one of its columns holds a shared string id.
        $db->exec(
            'CREATE TABLE mediainfo_video_tracks (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_file_id INTEGER NOT NULL,
                stream_order INTEGER,
                format TEXT,
                encoded_library_settings_id INTEGER
            )',
        );
        $db->exec('CREATE TABLE shared_strings (id INTEGER PRIMARY KEY, kind INTEGER NOT NULL, hash INTEGER NOT NULL, value TEXT NOT NULL)');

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

    /**
     * Whole numbers do NOT prove the numeric comparison: `strnatcasecmp` alone already
     * orders "2" before "10", so a suggestion list of integers looks correct either way.
     * (The reflection test this replaced pinned exactly that, and stayed green with the
     * numeric branch disabled.)
     *
     * Decimals are where the two disagree, and mediainfo hands us decimals constantly.
     * frame rates above all. Natural order compares the digit run after the point as a
     * whole number, so it reads "23.976" as bigger than "23.98" (976 > 98). Only the
     * numeric compare puts a frame-rate list in the order a user reads it in.
     */
    public function testDistinctFilterValuesSortDecimalsByNumericValueNotDigitRun(): void
    {
        $db = $this->createInMemoryDb();
        // Inserted in an order SQLite would happily hand back as-is.
        foreach (['24', '23.976', '9', '23.98'] as $i => $format) {
            $db->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, stream_order, format) VALUES ({$i}, 0, '{$format}')");
        }

        $result = $this->makeRepo($db)->fetchDistinctFilterValues('audio', 'format');

        self::assertTrue($result->isSuccess());
        // Natural-order-only would give 9, 23.98, 23.976, 24. 23.98 ahead of 23.976.
        self::assertSame(['9', '23.976', '23.98', '24'], $result->getValue()['values']);
    }

    /**
     * File Type lists the types of the extensions the library's live files have, read from the
     * extension index, with the file without an extension as File and a deleted file left out.
     */
    public function testFileTypesAreTheTypesOfTheLiveFilesExtensions(): void
    {
        $db = $this->createInMemoryDb();
        $db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_extension TEXT, deleted_at TEXT)');
        $db->exec('CREATE INDEX idx_media_files_sort_file_extension ON media_files(file_extension COLLATE NOCASE, id DESC) WHERE deleted_at IS NULL');
        foreach (["'mkv'", "'MKV'", "'srt'", "'bak'", "''", 'NULL'] as $extension) {
            $db->exec("INSERT INTO media_files (file_extension, deleted_at) VALUES ({$extension}, NULL)");
        }
        $db->exec("INSERT INTO media_files (file_extension, deleted_at) VALUES ('avi', '2026-11-01 00:00:00')");
        $repo = $this->makeRepo($db);

        $all = $repo->fetchDistinctFilterValues('file', 'file_type');
        self::assertTrue($all->isSuccess(), $all->getMessage());
        self::assertSame(['BAK File', 'File', 'MKV Video', 'SRT Subtitle'], $all->getValue()['values']);

        $typed = $repo->fetchDistinctFilterValues('file', 'file_type', 100, 'sub');
        self::assertSame(['SRT Subtitle'], $typed->getValue()['values']);

        $capped = $repo->fetchDistinctFilterValues('file', 'file_type', 2);
        self::assertSame(['BAK File', 'File'], $capped->getValue()['values']);
        self::assertTrue($capped->getValue()['over_limit']);
    }

    /** The Extension list offers what the library's live files have, and never what a deleted file alone had. */
    public function testExtensionsAreThoseOfTheLiveFiles(): void
    {
        $db = $this->createInMemoryDb();
        $db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_extension TEXT, deleted_at TEXT)');
        $db->exec('CREATE INDEX idx_media_files_sort_file_extension ON media_files(file_extension COLLATE NOCASE, id DESC) WHERE deleted_at IS NULL');
        $db->exec("INSERT INTO media_files (file_extension, deleted_at) VALUES ('mkv', NULL), ('mkv', NULL), ('srt', NULL), ('', NULL), (NULL, NULL), ('avi', '2026-11-01 00:00:00')");
        $repo = $this->makeRepo($db);

        self::assertSame(['mkv', 'srt'], $repo->fetchDistinctFilterValues('file', 'file_extension')->getValue()['values']);
        self::assertSame(['srt'], $repo->fetchDistinctFilterValues('file', 'file_extension', 100, 'R')->getValue()['values']);
        self::assertSame([], $repo->fetchDistinctFilterValues('file', 'file_extension', 100, 'av')->getValue()['values']);
    }

    public function testDistinctFilterValuesSortWholeNumbersByValue(): void
    {
        $db = $this->createInMemoryDb();
        foreach (['10', '2', '1', '02', '11'] as $i => $format) {
            $db->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, stream_order, format) VALUES ({$i}, 0, '{$format}')");
        }

        $result = $this->makeRepo($db)->fetchDistinctFilterValues('audio', 'format');

        self::assertTrue($result->isSuccess());
        // '2' and '02' compare numerically equal, so the natural tiebreak decides them.
        self::assertSame(['1', '2', '02', '10', '11'], $result->getValue()['values']);
    }

    public function testDistinctFilterValuesSortTextUsingNaturalCaseInsensitiveOrder(): void
    {
        $db = $this->createInMemoryDb();
        foreach (['b10', 'B2', 'a11', 'A1'] as $i => $format) {
            $db->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, stream_order, format) VALUES ({$i}, 0, '{$format}')");
        }

        $result = $this->makeRepo($db)->fetchDistinctFilterValues('audio', 'format');

        self::assertTrue($result->isSuccess());
        self::assertSame(['A1', 'a11', 'B2', 'b10'], $result->getValue()['values']);
    }

    /**
     * How the cap actually works, spelled out because it is not "the N smallest values in
     * the library": SQL reads `LIMIT $limit + 1` rows. One more than the cap, purely so
     * PHP can tell "there are more" from "that was all". And only that sample is sorted
     * and then trimmed to $limit.
     *
     * Exactly `$limit + 1` distinct values are inserted so the probe reads *all* of them.
     * That matters: the SELECT carries no ORDER BY, so which rows a larger set would hand
     * back is the planner's business and not a contract. Asserting a trimmed sample of a
     * bigger table would pin an index choice, and the next schema change would "fail" this
     * test with nothing wrong. With the whole set in the sample, the sort and the trim are
     * the only things deciding the answer, which is what this test is about.
     */
    public function testDistinctFilterValuesSortsAndTrimsTheOverLimitProbeSample(): void
    {
        $db = $this->createInMemoryDb();
        // Four distinct values, cap of 3 to the limit+1 probe reads every row.
        foreach (['50', '9', '7', '100'] as $i => $format) {
            $db->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, stream_order, format) VALUES ({$i}, 0, '{$format}')");
        }

        $result = $this->makeRepo($db)->fetchDistinctFilterValues('audio', 'format', 3);

        self::assertTrue($result->isSuccess());
        $payload = $result->getValue();
        self::assertSame(['7', '9', '50'], $payload['values'], 'Sorted numerically, then trimmed to the cap.');
        self::assertTrue($payload['over_limit'], 'The limit+1 probe read a 4th value, so there are more.');
        self::assertSame(3, $payload['limit']);
    }

    /** The other side of the probe: a set that fits is not flagged, and is complete. */
    public function testDistinctFilterValuesUnderTheCapIsNotFlaggedOverLimit(): void
    {
        $db = $this->createInMemoryDb();
        foreach (['9', '7', '8'] as $i => $format) {
            $db->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, stream_order, format) VALUES ({$i}, 0, '{$format}')");
        }

        $result = $this->makeRepo($db)->fetchDistinctFilterValues('audio', 'format', 3);

        self::assertTrue($result->isSuccess());
        $payload = $result->getValue();
        self::assertSame(['7', '8', '9'], $payload['values']);
        self::assertFalse($payload['over_limit'], 'Exactly $limit values is not over the limit.');
    }

    /** The profiles of one format's tracks, a track with none as null, and no other format's. */
    public function testTrackProfilesAreReadForOneFormat(): void
    {
        $db = $this->createInMemoryDb();
        $db->exec('ALTER TABLE mediainfo_audio_tracks ADD COLUMN format_profile TEXT');
        $db->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, format, format_profile) VALUES (1, 'MPEG Audio', 'Layer 3'), (2, 'MPEG Audio', 'Layer 3'), (3, 'MPEG Audio', NULL), (4, 'MPEG Audio', 'Layer 2'), (5, 'AAC', 'LC')");

        $profiles = $this->makeRepo($db)->fetchDistinctTrackProfiles('audio', 'MPEG Audio');

        self::assertTrue($profiles->isSuccess(), $profiles->getMessage());
        $read = $profiles->getValue();
        sort($read);
        self::assertSame([null, 'Layer 2', 'Layer 3'], $read);
        self::assertTrue($this->makeRepo($db)->fetchDistinctTrackProfiles('text', 'UTF-8')->isFailure(), 'A kind with no profile was read.');
    }

    public function testDistinctFilterValuesRejectsAnUnknownSource(): void
    {
        $result = $this->makeRepo($this->createInMemoryDb())->fetchDistinctFilterValues('not_a_source', 'format');

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('not_a_source', $result->getMessage());
    }

    /** Scalar suggestions omit null and blank values while preserving case variants. */
    public function testNullEmptyAndMixedCaseScalarSuggestions(): void
    {
        $db = $this->createInMemoryDb();
        try {
            $db->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, format) VALUES (1, NULL), (2, ''), (3, '   '), (4, 'aAc'), (5, 'AAC'), (6, 'aAc'), (7, 'FLAC')");
            $result = $this->makeRepo($db)->fetchDistinctFilterValues('audio', 'format', 10, ' aAc ');
            if ($result->isFailure()) {
                self::fail($result->getMessage());
            }
            self::assertSame(['values' => ['aAc', 'AAC'], 'over_limit' => false, 'limit' => 10], $result->getValue());
            $all = $this->makeRepo($db)->fetchDistinctFilterValues('audio', 'format', 10);
            if ($all->isFailure()) {
                self::fail($all->getMessage());
            }
            self::assertSame(['aAc', 'AAC', 'FLAC'], $all->getValue()['values']);
        } finally {
            $db->close();
        }
    }

    /** A `%` or `_` typed in the search matches that character, not any text. */
    public function testASearchMatchesLikeWildcardsAsTyped(): void
    {
        $db = $this->createInMemoryDb();
        try {
            $db->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, format) VALUES (1, 'AAC'), (2, 'E_AC3'), (3, 'EXAC3'), (4, '50%')");
            $found = function (string $search) use ($db): array {
                $result = $this->makeRepo($db)->fetchDistinctFilterValues('audio', 'format', 10, $search);
                self::assertTrue($result->isSuccess(), $result->getMessage());

                $values = $result->getValue()['values'] ?? null;
                self::assertIsArray($values);

                return $values;
            };

            self::assertSame(['50%'], $found('%'));
            self::assertSame(['E_AC3'], $found('E_A'));
        } finally {
            $db->close();
        }
    }

    /** Metadata Sources suggests the sources the titles store, the keys of their counts and never a count. */
    public function testMetadataSourcesSuggestTheStoredSources(): void
    {
        $db = $this->createInMemoryDb();
        try {
            $db->exec('CREATE TABLE media_title_details (media_title_id INTEGER PRIMARY KEY, metadata_sources_json TEXT)');
            $db->exec("INSERT INTO media_title_details VALUES (1, '{\"radarr\":14,\"themoviedb\":6}'), (2, '{\"plex\":3,\"radarr\":1}'), (3, NULL)");

            $result = $this->makeRepo($db)->fetchDistinctFilterValues('title', 'metadata_sources', 10);

            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertSame(['plex', 'radarr', 'themoviedb'], $result->getValue()['values']);
        } finally {
            $db->close();
        }
    }

    /** Every stored source is offered, however many titles come before the first that names it. */
    public function testMetadataSourcesSuggestASourceOnlyALateTitleNames(): void
    {
        $db = $this->createInMemoryDb();
        try {
            $db->exec('CREATE TABLE media_title_details (media_title_id INTEGER PRIMARY KEY, metadata_sources_json TEXT)');
            $db->exec("WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 6000) INSERT INTO media_title_details SELECT i, '{\"lidarr\":6,\"plex\":1}' FROM n");
            $db->exec("INSERT INTO media_title_details VALUES (6001, '{\"radarr\":14,\"themoviedb\":6}')");

            $result = $this->makeRepo($db)->fetchDistinctFilterValues('title', 'metadata_sources', 10);

            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertSame(['lidarr', 'musicbrainz', 'plex', 'radarr', 'themoviedb'], $result->getValue()['values']);
        } finally {
            $db->close();
        }
    }

    /** Metadata Sources offers each media manager's upstream, which the column names after it, MusicBrainz included. */
    public function testMetadataSourcesSuggestTheUpstreamOfEachStoredManager(): void
    {
        $db = $this->createInMemoryDb();
        try {
            $db->exec('CREATE TABLE media_title_details (media_title_id INTEGER PRIMARY KEY, metadata_sources_json TEXT)');
            $db->exec("INSERT INTO media_title_details VALUES (1, '{\"sonarr\":14,\"plex\":2}'), (2, '{\"lidarr\":9}')");

            $result = $this->makeRepo($db)->fetchDistinctFilterValues('title', 'metadata_sources', 10);

            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertSame(['lidarr', 'musicbrainz', 'plex', 'sonarr', 'thetvdb'], $result->getValue()['values']);
        } finally {
            $db->close();
        }
    }

    /** A names column suggests the names of its own kind, narrowed by the typed text. */
    public function testTitleNameSuggestionsReadOneKindOfName(): void
    {
        $db = $this->createInMemoryDb();
        try {
            $db->exec('CREATE TABLE media_title_names (id INTEGER PRIMARY KEY, media_title_id INTEGER, connection_id INTEGER, kind TEXT, language TEXT, name TEXT)');
            $db->exec('CREATE TABLE connections (id INTEGER PRIMARY KEY, enabled INTEGER, deleted_at TEXT)');
            $db->exec('INSERT INTO connections (id, enabled, deleted_at) VALUES (4, 1, NULL), (14, 1, NULL)');
            $db->exec("INSERT INTO media_title_names (media_title_id, connection_id, kind, language, name) VALUES
                (1, 4, 'alternate', NULL, 'Haruhi'),
                (1, 14, 'alternate', NULL, 'Haruhi'),
                (2, 4, 'alternate', NULL, 'Firefly Series'),
                (1, 4, 'translation', 'German', 'Die Melancholie der Haruhi Suzumiya'),
                (1, 4, 'original', NULL, '涼宮ハルヒの憂鬱')");

            $alternates = $this->makeRepo($db)->fetchDistinctFilterValues('mediamanager_title', 'alternate_titles');
            $translations = $this->makeRepo($db)->fetchDistinctFilterValues('mediamanager_title', 'translated_titles', 10, 'haruhi');

            self::assertTrue($alternates->isSuccess(), $alternates->getMessage());
            self::assertSame(['Firefly Series', 'Haruhi'], $alternates->getValue()['values']);
            self::assertTrue($translations->isSuccess(), $translations->getMessage());
            self::assertSame(['Die Melancholie der Haruhi Suzumiya'], $translations->getValue()['values']);
        } finally {
            $db->close();
        }
    }

    /** A missing scalar table produces a database failure instead of empty suggestions. */
    public function testMissingScalarTableIsNotAnEmptySuggestionList(): void
    {
        $db = $this->createInMemoryDb();
        try {
            $db->exec('DROP TABLE mediainfo_audio_tracks');
            self::assertTrue($this->makeRepo($db)->fetchDistinctFilterValues('audio', 'format')->isDatabaseFailure());
        } finally {
            $db->close();
        }
    }

}

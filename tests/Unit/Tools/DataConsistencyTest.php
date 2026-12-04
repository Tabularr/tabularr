<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use DataConsistencyAudit;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\Temp\CreatesTemporaryDirectories;

require_once __DIR__ . '/../../../tools/data-consistency.php';

/** Exercises the audit queries against seeded SQLite without changing application data. */
final class DataConsistencyTest extends LibraryMutationDatabaseTest
{
    use CreatesTemporaryDirectories;

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        (new RuntimeSchema())->ensure($this->db);
        $this->seedTrack();
    }

    public function testAValidLibraryHasNoViolationsAndQueriesRemainReadOnly(): void
    {
        $audit = new DataConsistencyAudit($this->db);
        $this->exec('PRAGMA query_only = ON');
        $results = $audit->run();
        self::assertGreaterThan(150, count($results));
        foreach ($results as $name => $result) {
            self::assertSame(['count' => 0, 'examples' => []], $result, $name);
        }
    }

    #[DataProvider('violations')]
    public function testEachCheckDetectsASeededViolation(string $sql, string $check, string $id): void
    {
        $this->exec($sql);
        $results = (new DataConsistencyAudit($this->db))->run();
        self::assertSame(['count' => 1, 'examples' => [$id]], $results[$check]);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function violations(): iterable
    {
        yield 'volume title' => ['UPDATE media_volumes SET media_title_id = 99', 'identity.media_volumes.media_title_id', '1'];
        yield 'entry volume' => ['UPDATE media_entries SET media_volume_id = 99', 'identity.media_entries.media_volume_id', '1'];
        yield 'entry title' => ['UPDATE media_entries SET media_title_id = 99', 'identity.media_entries.media_title_id', '1'];
        yield 'item title' => ['UPDATE media_items SET media_title_id = 99', 'identity.media_items.media_title_id', '1'];
        yield 'junction entry' => ['UPDATE media_entry_items SET media_entry_id = 99', 'identity.media_entry_items.media_entry_id', '99:1'];
        yield 'junction item' => ['UPDATE media_entry_items SET media_item_id = 99', 'identity.media_entry_items.media_item_id', '1:99'];
        yield 'junction title' => ['UPDATE media_entry_items SET media_title_id = 99', 'identity.media_entry_items.media_title_id', '1:1'];
        yield 'file item' => ['UPDATE media_files SET media_item_id = 99', 'identity.media_files.media_item_id', '1'];
        yield 'volume title mismatch' => ['UPDATE media_entries SET media_title_id = 99', 'identity.entry_title_mismatch', '1'];
        yield 'junction title mismatch' => ['UPDATE media_entry_items SET media_title_id = 99', 'identity.junction_title_mismatch', '1:1'];
        yield 'mediainfo missing file' => ['INSERT INTO mediainfo_audio_tracks (id, media_file_id) VALUES (8, 99)', 'satellite.main.mediainfo_audio_tracks.media_file_id', '8'];
        yield 'mediainfo deleted file' => ["INSERT INTO mediainfo_audio_tracks (id, media_file_id) VALUES (8, 1); UPDATE media_files SET deleted_at = '2026-01-02 00:00:00'", 'satellite.main.mediainfo_audio_tracks.media_file_id', '8'];
        yield 'missing encoder settings' => ['INSERT INTO mediainfo_video_tracks (id, media_file_id, encoded_library_settings_id) VALUES (8, 1, 99)', 'shared_strings.mediainfo_video_tracks.encoded_library_settings_id', '8'];
        yield 'overview of another kind' => ["INSERT INTO shared_strings (id, kind, hash, value) VALUES (7, 1, 0, 'settings'); INSERT INTO mediaserver_titles (id, media_title_id, connection_id, service, summary_id, created_at, updated_at) VALUES (8, 1, 1, 'plex', 7, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)", 'shared_strings.mediaserver_titles.summary_id', '8'];
        yield 'server missing title' => ["INSERT INTO mediaserver_titles (id, media_title_id, connection_id, service, created_at, updated_at) VALUES (8, 99, 1, 'plex', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)", 'satellite.main.mediaserver_titles.media_title_id', '8'];
        yield 'manager missing entry' => ["INSERT INTO mediamanager_entries (id, media_entry_id, connection_id, service, created_at, updated_at) VALUES (8, 99, 1, 'sonarr', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)", 'satellite.main.mediamanager_entries.media_entry_id', '8'];
        yield 'title tag missing title' => ["INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, created_at, updated_at) VALUES (99, 8, 'manual', '', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)", 'satellite.main.media_title_tags.media_title_id', '99:8:manual:'];
        yield 'duplicate name group' => ["INSERT INTO people (id, name, created_at, updated_at) VALUES (8, 'Artist', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP), (9, 'ARTIST', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)", 'people.duplicate_names', '8'];
        yield 'duplicate mbid group' => ["INSERT INTO people (id, name, musicbrainz_artist_id, created_at, updated_at) VALUES (8, 'A', 'abc', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP), (9, 'B', 'ABC', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)", 'people.duplicate_musicbrainz_id', '8'];
        yield 'multiple mbids' => ["INSERT INTO people (id, name, musicbrainz_artist_id, created_at, updated_at) VALUES (8, 'Artist', 'one / two', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)", 'people.multiple_ids.musicbrainz_artist_id', '8'];
        yield 'multiple plex ids' => ["INSERT INTO people (id, name, mediaserver_person_key, created_at, updated_at) VALUES (8, 'Actor', 'one;two', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)", 'people.multiple_ids.mediaserver_person_key', '8'];
        yield 'path separators' => ["UPDATE media_files SET file_path = 'C:' || char(92) || 'Music' || char(92) || 'a.flac'", 'paths.noncanonical', '1'];
        yield 'old running job' => ["INSERT INTO jobs (id, task_key, status, started_at, created_at, updated_at) VALUES (8, 'test', 'running', '2000-01-01 00:00:00', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)", 'jobs.stale_running', '8'];
        yield 'old queued job' => ["INSERT INTO jobs (id, task_key, status, queued_at, created_at, updated_at) VALUES (8, 'test', 'queued', '2000-01-01 00:00:00', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)", 'jobs.stale_queued', '8'];
        yield 'orphan runtime log' => ["INSERT INTO runtime.job_logs (id, job_id, raw_output) VALUES (8, 99, 'log')", 'jobs.runtime.job_logs.job_id', '8'];
        yield 'orphan runtime file' => ["INSERT INTO runtime.job_files (id, job_id, media_file_id, file_path, status) VALUES (8, 99, 1, '/file', 'failed')", 'jobs.runtime.job_files.job_id', '8'];
        yield 'orphan runtime group' => ["INSERT INTO runtime.job_data_groups (id, job_id, group_key, group_label, data_json) VALUES (8, 99, 'k', 'g', '{}')", 'jobs.runtime.job_data_groups.job_id', '8'];
        yield 'datetime offset' => ["UPDATE media_files SET created_at = '2026-01-01T00:00:00Z'", 'datetime.main.media_files.created_at', '1'];
        yield 'datetime empty' => ["UPDATE media_files SET created_at = ''", 'datetime.main.media_files.created_at', '1'];
        yield 'datetime invalid date' => ["UPDATE media_files SET created_at = '2026-02-30 00:00:00'", 'datetime.main.media_files.created_at', '1'];
        yield 'runtime datetime' => ["INSERT INTO runtime.job_logs (id, job_id, raw_output, created_at) VALUES (8, 99, 'log', '2026-01-01T00:00:00+00:00')", 'datetime.runtime.job_logs.created_at', '8'];
    }

    public function testCountsUseDistinctTitlesAndConnectionScopedUnicodeLabels(): void
    {
        $this->exec("INSERT INTO mediaserver_labels (id, connection_id, service, remote_tag_id, name, title_count) VALUES (8, 1, 'plex', 'x', 'MÉDIA', 2), (9, 2, 'plex', 'x', 'MÉDIA', 0)");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, labels_json, created_at, updated_at) VALUES (1, 1, 'plex', 'a', '[\"Média\",\"média\"]', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP), (1, 1, 'plex', 'b', '[\"MÉDIA\"]', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $this->exec("INSERT INTO mediamanager_tags (id, connection_id, service, remote_tag_id, name, title_count) VALUES (8, 1, 'sonarr', '42', 'tag', 2), (9, 2, 'sonarr', '42', 'tag', 0)");
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, tags_json, created_at, updated_at) VALUES (1, 1, 'sonarr', 'a', '[42,42]', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $results = (new DataConsistencyAudit($this->db))->run();
        self::assertSame(['count' => 1, 'examples' => ['8']], $results['tags.mediaserver_label_count']);
        self::assertSame(['count' => 1, 'examples' => ['8']], $results['tags.mediamanager_tag_count']);
        $this->exec('UPDATE mediaserver_labels SET title_count = 1 WHERE id = 8');
        $this->exec('UPDATE mediamanager_tags SET title_count = 1 WHERE id = 8');
        $results = (new DataConsistencyAudit($this->db))->run();
        self::assertSame(0, $results['tags.mediaserver_label_count']['count']);
        self::assertSame(0, $results['tags.mediamanager_tag_count']['count']);
    }

    public function testPathPairsCountSeparatorVariantsAndIgnoreDeletedRows(): void
    {
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at) VALUES
            (2, 1, '/MUSIC/Album 1/01.flac', '01.flac', 'flac', 1, 1, CURRENT_TIMESTAMP, NULL),
            (3, 1, char(92) || 'music' || char(92) || 'Album 1' || char(92) || '01.flac', '01.flac', 'flac', 1, 1, CURRENT_TIMESTAMP, NULL),
            (4, 1, '/Music/Album 1/01.flac', '01.flac', 'flac', 1, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $results = (new DataConsistencyAudit($this->db))->run();
        self::assertSame(['count' => 1, 'examples' => ['1:3']], $results['paths.separator_pairs']);
    }

    public function testNameGroupsWithDistinctMusicBrainzIdsAreSeparateArtists(): void
    {
        $this->exec("INSERT INTO people (id, name, musicbrainz_artist_id, created_at, updated_at) VALUES
            (8, 'LiSA', 'one', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
            (9, 'LISA', 'two', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
            (10, 'Lisa', NULL, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
            (11, 'Artist', 'three', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
            (12, 'ARTIST', NULL, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $results = (new DataConsistencyAudit($this->db))->run();
        self::assertSame(['count' => 1, 'examples' => ['11']], $results['people.duplicate_names']);
    }

    /** Plex keeps namesakes apart by person key, and a shared key or a keyless namesake is a duplicate. */
    public function testNameGroupsWithDistinctPlexKeysAreSeparatePeople(): void
    {
        $this->exec("INSERT INTO people (id, name, mediaserver_person_key, created_at, updated_at) VALUES
            (8, 'Kim Ji-won', '101', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
            (9, 'Kim Ji-won', '202', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
            (10, 'Lee Min-ho', '303', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
            (11, 'Lee Min-ho', '303', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
            (12, 'Park Ji-hoon', '404', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
            (13, 'Park Ji-hoon', NULL, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
            (14, 'Song Kang', '505', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
            (15, 'Song Kang', '606', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
            (16, 'Song Kang', '505', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $results = (new DataConsistencyAudit($this->db))->run();
        self::assertSame(['count' => 3, 'examples' => ['10', '12', '14']], $results['people.duplicate_names']);
    }

    public function testExampleLimitDoesNotLimitTheCountAndNullableFileIdentityIsAllowed(): void
    {
        $this->exec('UPDATE media_files SET media_item_id = NULL');
        for ($id = 1; $id <= 7; $id++) {
            $statement = $this->db->prepare('INSERT INTO mediainfo_audio_tracks (id, media_file_id) VALUES (:id, 99)');
            self::assertNotFalse($statement);
            $statement->bindValue(':id', $id, SQLITE3_INTEGER);
            $result = $statement->execute();
            self::assertNotFalse($result);
            $result->finalize();
            $statement->close();
        }
        $results = (new DataConsistencyAudit($this->db))->run();
        self::assertSame(['count' => 7, 'examples' => ['1', '2', '3', '4', '5']], $results['satellite.main.mediainfo_audio_tracks.media_file_id']);
        self::assertSame(0, $results['identity.media_files.media_item_id']['count']);
    }

    public function testSourceDatesAndIntegerRemoteTimestampsAreExcluded(): void
    {
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, originally_available_at, created_at, updated_at) VALUES (1, 1, 'plex', '2026-01-01', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $queries = (new DataConsistencyAudit($this->db))->queries();
        self::assertArrayNotHasKey('datetime.main.mediaserver_titles.originally_available_at', $queries);
        self::assertArrayNotHasKey('datetime.main.mediaserver_libraries.remote_updated_at', $queries);
        self::assertArrayHasKey('datetime.main.mediaserver_titles.remote_updated_at', $queries);
    }


    public function testEventTimestampsUseTheirDeclaredMillisecondContract(): void
    {
        $this->exec("INSERT INTO runtime.events (id, created_at, last_at, level, kind, message, source_tag, pid, match_key) VALUES (8, '2026-01-01 00:00:00.123', '2026-01-01 00:00:00.456', 'info', 'task.finished', 'Finished', 'test', 1, 'key')");
        $results = (new DataConsistencyAudit($this->db))->run();
        self::assertArrayNotHasKey('datetime.runtime.events.created_at', $results);
        self::assertSame(0, $results['event_timestamp.runtime.events.created_at']['count']);
        self::assertSame(0, $results['event_timestamp.runtime.events.last_at']['count']);
        $this->exec("UPDATE runtime.events SET created_at = '2026-01-01T00:00:00.123Z', last_at = '2026-02-30 00:00:00.123'");
        $results = (new DataConsistencyAudit($this->db))->run();
        self::assertSame(['count' => 1, 'examples' => ['8']], $results['event_timestamp.runtime.events.created_at']);
        self::assertSame(['count' => 1, 'examples' => ['8']], $results['event_timestamp.runtime.events.last_at']);
    }

    public function testTheCommandReportsEveryCheckAndPreservesBothFiles(): void
    {
        $directory = $this->createTemporaryDirectory('consistency-cli');
        foreach (['main' => 'tabularr.db', 'runtime' => 'runtime.db'] as $schema => $name) {
            $statement = $this->db->prepare('VACUUM ' . $schema . ' INTO :path');
            self::assertNotFalse($statement);
            $statement->bindValue(':path', $directory . '/' . $name, SQLITE3_TEXT);
            $result = $statement->execute();
            self::assertNotFalse($result);
            $result->finalize();
            $statement->close();
        }
        $hashes = [hash_file('sha256', $directory . '/tabularr.db'), hash_file('sha256', $directory . '/runtime.db')];
        $command = new Process([PHP_BINARY, dirname(__DIR__, 3) . '/tools/data-consistency.php', $directory . '/tabularr.db']);
        self::assertSame(0, $command->run(), $command->getErrorOutput());
        self::assertSame(count((new DataConsistencyAudit($this->db))->queries()), count(explode("\n", trim($command->getOutput()))));
        self::assertSame($hashes, [hash_file('sha256', $directory . '/tabularr.db'), hash_file('sha256', $directory . '/runtime.db')]);
        $writer = new SqliteConnection($directory . '/tabularr.db');
        self::assertTrue($writer->exec("INSERT INTO people (name, musicbrainz_artist_id, created_at, updated_at) VALUES ('Artist', 'one;two', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"));
        $writer->close();
        self::assertSame(1, $command->run());
        self::assertStringContainsString('people.multiple_ids.musicbrainz_artist_id count=1', $command->getOutput());
        self::assertSame(2, (new Process([PHP_BINARY, dirname(__DIR__, 3) . '/tools/data-consistency.php']))->run());
        $missing = new Process([PHP_BINARY, dirname(__DIR__, 3) . '/tools/data-consistency.php', $directory . '/missing.db']);
        self::assertSame(2, $missing->run());
        self::assertFileDoesNotExist($directory . '/missing.db');
    }

    public function testAMissingRequiredTableIsAnError(): void
    {
        $this->exec('DROP TABLE runtime.job_logs');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Required table is missing: runtime.job_logs');
        (new DataConsistencyAudit($this->db))->run();
    }

    public function testBothDatabaseFilesAreOpenedReadOnly(): void
    {
        $directory = $this->createTemporaryDirectory('consistency');
        foreach (['tabularr.db', 'runtime.db'] as $name) {
            $db = new SqliteConnection($directory . '/' . $name);
            self::assertTrue($db->exec('CREATE TABLE marker (id INTEGER)'));
            $db->close();
        }
        $db = DataConsistencyAudit::open($directory . '/tabularr.db');
        self::assertFalse($db->exec('INSERT INTO main.marker VALUES (1)'));
        self::assertFalse($db->exec('INSERT INTO runtime.marker VALUES (1)'));
        $db->close();
    }

    #[DataProvider('remotePaths')]
    public function testRemoteDrivesAreRefusedBeforeOpening(string $path): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Remote database drives are refused');
        DataConsistencyAudit::open($path);
    }

    /** @return iterable<string, array{string}> */
    public static function remotePaths(): iterable
    {
        foreach (['H', 'm'] as $drive) {
            yield $drive => [$drive . ':/example/tabularr.db'];
        }
    }
}

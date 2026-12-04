<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V90IdentitySchemaNames;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\MediaInfo\Parsing\ReleaseKindVocabulary;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;
use Tests\Support\MigrationV81Fixture;

/**
 * V90 renames the identity and MediaInfo tables on the real v81 floor shape, which no step
 * from V82 to V89 changes for these tables.
 *
 * Rows, ids and the AUTOINCREMENT high-water mark survive the `media_titles` rebuild, the
 * named unique index enforces `title_path`, the search triggers still fire, and every
 * surviving index keeps its planner statistics under its new name.
 */
final class V90IdentitySchemaNamesTest extends TestCase
{
    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        MigrationV81Fixture::load($this->db);
        $this->seed();
    }

    /** Failed statements leave every schema object and row at the previous version. */
    #[DataProvider('failureStatements')]
    public function testFailurePreservesThePreviousDatabase(string $operation, string $statement): void
    {

        $this->db->exec('PRAGMA user_version = 89');
        if ($operation === 'trigger') {
            $this->db->exec($statement);
        } else {
            $this->db->failNext($operation, $statement);
        }
        $before = MigrationDatabaseSnapshot::read($this->db);
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);

        $result = (new V90IdentitySchemaNames())->apply($this->db, new SchemaDdlOperations($library, $logger), $logger);

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertStringContainsString('migration_failure_probe', $result->getMessage());
        if ($statement !== 'BEGIN IMMEDIATE') {
            self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function failureStatements(): iterable
    {
        yield 'begin' => ['exec', 'BEGIN IMMEDIATE'];
        yield 'exec-1' => ['exec', 'ALTER TABLE media_titles_v90 RENAME'];
        yield 'prepare-2' => ['prepare', 'UPDATE sqlite_sequence SET'];
        yield 'commit' => ['exec', 'COMMIT'];
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testItTargetsNinety(): void
    {
        self::assertSame(90, (new V90IdentitySchemaNames())->targetVersion());
    }

    public function testTablesAndColumnsTakeTheirNewNamesAndKeepTheirRows(): void
    {
        $this->apply();

        foreach (V90IdentitySchemaNames::TABLE_RENAMES as $old => $new) {
            self::assertFalse($this->tableExists($old), $old . ' is gone.');
            self::assertTrue($this->tableExists($new), $new . ' exists.');
        }
        self::assertSame('{"x":1}', $this->scalar('SELECT extra_json FROM mediainfo_general_tracks WHERE media_file_id = 1'));
        self::assertSame('{"y":2}', $this->scalar('SELECT misc_json FROM mediainfo_audio_tracks WHERE media_file_id = 1'));
        self::assertSame('Main', $this->scalar('SELECT encoded_library_settings FROM mediainfo_video_track_settings WHERE mediainfo_video_track_id = 7'));
        self::assertSame('actor', $this->scalar('SELECT role_kind FROM media_title_people WHERE id = 1'));
        self::assertSame('expired', $this->scalar('SELECT deleted_reason FROM media_file_trash_entries WHERE media_file_id = 1'));
        self::assertSame('["Drama"]', $this->scalar('SELECT genres_json FROM media_titles WHERE id = 5'));
        self::assertSame(['genres_json' => null, 'release_kind' => null], $this->db->querySingle('SELECT genres_json, release_kind FROM media_titles WHERE id = 9', true));
        self::assertSame(3, $this->scalar('SELECT COUNT(*) FROM media_titles'));
        self::assertSame([], $this->columnsOf('people', ['tmdb_person_id', 'plex_person_guid', 'thumb_url']));
    }

    public function testReleaseKindsCloseToTheMusicBrainzTypes(): void
    {
        $this->apply();

        self::assertSame('Album', $this->scalar('SELECT release_kind FROM media_titles WHERE id = 5'));
        self::assertSame('Other', $this->scalar('SELECT release_kind FROM media_titles WHERE id = 6'));
        self::assertNull($this->scalar('SELECT release_kind FROM media_titles WHERE id = 9'));
        self::assertSame('Single', $this->scalar('SELECT release_type FROM mediainfo_music_tags WHERE media_file_id = 1'));
    }

    public function testTheStepCopyOfTheVocabularyAgreesWithTheLiveOne(): void
    {
        foreach ([...array_values(ReleaseKindVocabulary::CANONICAL), 'album / compilation', 'album; live', 'Single, Remixes', 'ELEAS', 'e', ''] as $value) {
            self::assertSame(ReleaseKindVocabulary::canonical($value), V90IdentitySchemaNames::canonicalReleaseKind($value), "value '{$value}'");
        }
    }

    public function testTitlePathUniquenessLivesInTheNamedIndex(): void
    {
        $this->apply();

        self::assertSame(1, $this->scalar("SELECT \"unique\" FROM pragma_index_list('media_titles') WHERE name = 'idx_media_titles_title_path'"));
        self::assertSame(0, $this->scalar("SELECT COUNT(*) FROM pragma_index_list('media_titles') WHERE origin = 'u'"));
        self::assertFalse($this->db->exec("INSERT INTO media_titles (title_path, created_at, updated_at) VALUES ('/m/A', 'x', 'x')"));
    }

    public function testTheRebuildKeepsIdsTheSequenceAndTheSearchTriggers(): void
    {
        $this->apply();

        self::assertSame(40, $this->scalar("SELECT seq FROM sqlite_sequence WHERE name = 'media_titles'"));
        self::assertTrue($this->db->exec("INSERT INTO media_titles (title_path, title_normalized, created_at, updated_at) VALUES ('/m/New', 'fresh title', 'x', 'x')"));
        self::assertSame(41, $this->scalar("SELECT id FROM media_titles WHERE title_path = '/m/New'"));
        self::assertSame(41, $this->scalar("SELECT rowid FROM fts5_search_titles WHERE fts5_search_titles MATCH 'fresh'"));
        self::assertSame(0, $this->scalar("SELECT COUNT(*) FROM pragma_foreign_key_check WHERE parent = 'media_titles'"));
    }

    public function testStatisticsFollowTheirIndexesAndTheDroppedIndexesGo(): void
    {
        $this->apply();

        self::assertSame('5 1', $this->scalar("SELECT stat FROM sqlite_stat1 WHERE tbl = 'mediainfo_audio_tracks' AND idx = 'idx_mediainfo_audio_tracks_format'"));
        self::assertSame('3 1', $this->scalar("SELECT stat FROM sqlite_stat1 WHERE tbl = 'media_titles' AND idx = 'idx_media_titles_title_path'"));
        self::assertSame(0, $this->scalar("SELECT COUNT(*) FROM sqlite_stat1 WHERE tbl = 'mediainfo_audio' OR idx IN ('idx_mediainfo_audio_format', 'sqlite_autoindex_media_titles_1')"));
        self::assertSame(0, $this->scalar("SELECT COUNT(*) FROM sqlite_master WHERE name = 'idx_mediainfo_audio_format'"));
        foreach ([...array_keys(V90IdentitySchemaNames::REDUNDANT_INDEXES), ...V90IdentitySchemaNames::UNUSED_INDEXES, 'idx_mediainfo_general_tracks_source', 'idx_people_tmdb', 'idx_people_plex_guid'] as $index) {
            self::assertSame(0, $this->scalar("SELECT COUNT(*) FROM sqlite_master WHERE name = '{$index}'"), $index);
            self::assertSame(0, $this->scalar("SELECT COUNT(*) FROM sqlite_stat1 WHERE idx = '{$index}'"), $index);
        }
    }

    public function testASecondRunChangesNothingAndForeignKeysStayOn(): void
    {
        $this->db->exec('PRAGMA foreign_keys = ON');
        $this->apply();
        $snapshot = MigrationDatabaseSnapshot::read($this->db);
        $schema = $this->scalar('SELECT group_concat(name || sql, char(10)) FROM (SELECT name, sql FROM sqlite_master ORDER BY name)');

        $this->apply();
        self::assertSame($snapshot, MigrationDatabaseSnapshot::read($this->db));

        self::assertSame($schema, $this->scalar('SELECT group_concat(name || sql, char(10)) FROM (SELECT name, sql FROM sqlite_master ORDER BY name)'));
        self::assertSame(1, $this->scalar('PRAGMA foreign_keys'));
    }

    private function seed(): void
    {
        $statements = [
            "INSERT INTO media_titles (id, title_path, title_normalized, genres, sub_type, kind, created_at, updated_at) VALUES
                (5, '/m/A', 'alpha', '[\"Drama\"]', 'album / compilation', 'album', 'x', 'x'),
                (6, '/m/B', 'beta', NULL, 'ELEAS', 'album', 'x', 'x'),
                (9, '/m/C', 'gamma', NULL, NULL, 'movie', 'x', 'x')",
            "UPDATE sqlite_sequence SET seq = 40 WHERE name = 'media_titles'",
            "INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (1, 5, 'x', 'x')",
            "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                VALUES (1, 1, '/m/A/a.flac', 'a.flac', 'flac', 1, 1, 'x')",
            "INSERT INTO mediainfo_general (media_file_id, source_mtime, source_size, extra, misc) VALUES (1, 1, 1, '{\"x\":1}', NULL)",
            "INSERT INTO mediainfo_audio (media_file_id, format, misc) VALUES (1, 'FLAC', '{\"y\":2}')",
            "INSERT INTO mediainfo_video (id, media_file_id) VALUES (7, 1)",
            "INSERT INTO mediainfo_video_settings (mediainfo_video_id, encoded_library_settings) VALUES (7, 'Main')",
            "INSERT INTO mediainfo_music (media_file_id, release_type) VALUES (1, 'single / soundtrack')",
            "INSERT INTO media_file_trash (media_file_id, trashed_path, removed_at, removed_reason) VALUES (1, '/trash/a.flac', 'x', 'expired')",
            "INSERT INTO people (id, name, created_at, updated_at) VALUES (1, 'Somebody', 'x', 'x')",
            "INSERT INTO media_title_people (id, media_title_id, person_id, role_type, created_at, updated_at) VALUES (1, 5, 1, 'actor', 'x', 'x')",
            'ANALYZE',
            'DELETE FROM sqlite_stat1',
            "INSERT INTO sqlite_stat1 (tbl, idx, stat) VALUES
                ('mediainfo_audio', 'idx_mediainfo_audio_format', '5 1'),
                ('mediainfo_audio', 'idx_mediainfo_audio_media_file_id', '5 1'),
                ('media_titles', 'idx_media_titles_title_path', '3 1'),
                ('media_titles', 'sqlite_autoindex_media_titles_1', '3 1'),
                ('media_entries', 'idx_media_entries_volume', '9 3'),
                ('people', 'idx_people_tmdb', '1 1')",
        ];
        foreach ($statements as $sql) {
            self::assertTrue($this->db->exec($sql), $sql . ': ' . $this->db->lastErrorMsg());
        }
    }

    private function apply(): void
    {
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);

        $result = (new V90IdentitySchemaNames())->apply($this->db, new SchemaDdlOperations($mainDatabase, $logger), $logger);

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    private function scalar(string $sql): mixed
    {
        return $this->db->querySingle($sql);
    }

    private function tableExists(string $table): bool
    {
        return $this->scalar("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = '{$table}'") === 1;
    }

    /**
     * @param list<string> $wanted
     * @return list<string> The columns of $table among $wanted.
     */
    private function columnsOf(string $table, array $wanted): array
    {
        $names = [];
        $result = $this->db->query("SELECT name FROM pragma_table_info('{$table}')");
        self::assertNotFalse($result);
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $name = RowCast::string($row['name'] ?? null);
            if (in_array($name, $wanted, true)) {
                $names[] = $name;
            }
        }
        $result->finalize();

        return $names;
    }
}

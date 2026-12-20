<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Core\Cache\CacheVersionRepository;
use App\Core\Cache\VersionedCache;
use App\Core\Database\DatabaseEpoch;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\MediaServer\Support\MediaServerColumnGroups;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MetadataProvider\Support\MetadataProviderColumnGroups;
use App\Web\Repositories\FieldPopulationRepository;
use PHPUnit\Framework\TestCase;

final class FieldPopulationRepositoryTest extends TestCase
{
    /**
     * Non-physical (derived/pseudo) catalog columns per group. Mirrors the
     * repository's derived-column overrides. The test seeds group tables
     * WITHOUT these so the physical-vs-derived split matches production, and the
     * coverage guard asserts every one of them is still resolved.
     *
     * @var array<string, string[]>
     */
    private const array DERIVED = [
        'file'       => ['folder_name', 'folder_path', 'root_dir'],
        'title'      => ['actors', 'directors', 'writers', 'producers'],
        'entry'      => ['volume_plus_entry'],
        'video'      => ['resolution'],
        'mediamanager_file' => ['custom_formats'],
        'people'     => ['actor', 'director', 'writer', 'producer', 'composer', 'performer', 'conductor', 'lyricist', 'arranger', 'mixer', 'remixer'],
    ];

    /**
     * `library_title` is derived on every media-server title/file group, not just
     * Plex's. It lives on mediaserver_libraries. Resolved per group rather than listed,
     * so a new service is covered without editing this fixture.
     *
     * @return string[]
     */
    private function derivedColumnsFor(string $group): array
    {
        $mediaServer = MediaServerColumnGroups::parse($group);
        if ($mediaServer !== null) {
            return in_array($mediaServer['grain'], ['title', 'file'], true) ? ['library_title'] : [];
        }

        return self::DERIVED[$group] ?? [];
    }

    private function createSchema(): SqliteConnection
    {
        $db = new SqliteConnection(':memory:');

        // Each group table gets its physical catalog columns (untyped affinity so
        // an inserted integer 0 keeps integer affinity. "0 is data").
        // Several groups share one table: the unified `mediaserver_*` group and every
        // per-service subgroup are views over the same physical satellite, and each
        // metadata provider's group lists only the fields its provider answers, so the
        // table holds every column any of its groups reads and is created once.
        $physicalByTable = [];
        $hasService = [];
        foreach (MediaColumnReferenceCatalog::groupTables() as $group => $table) {
            if ($group === 'people') {
                // Presence proxy. The real media_title_people shape is created below
                // (every people column is derived; none is physical on that table).
                continue;
            }
            $columns = array_values(array_diff(
                MediaColumnReferenceCatalog::groupColumns()[$group],
                $this->derivedColumnsFor($group),
            ));
            // `service` is a real physical column on the shared satellites that the
            // catalog deliberately does not expose as a filterable field. The per-service
            // population probes scope on it, so the fixture must carry it or every
            // media-server and metadata provider probe fails with "no such column".
            if (MediaServerColumnGroups::parse($group) !== null || MetadataProviderColumnGroups::parse($group) !== null) {
                $hasService[$table] = true;
            }
            // Two fields may read one column, as File Type reads the extension's.
            foreach ($columns as $column) {
                $physicalByTable[$table][MediaColumnReferenceCatalog::physicalColumn($group, $column)] = true;
            }
            $physicalByTable[$table] ??= [];
        }
        foreach ($physicalByTable as $table => $physical) {
            $defs = ['"id" INTEGER'];
            if (isset($hasService[$table])) {
                $defs[] = '"service" TEXT';
            }
            // A source's row counts only while its connection is on, so every row here belongs
            // to connection 1, which is, unless a test names another.
            if (preg_match('/\A(metadataprovider|mediaserver|mediamanager)_/', $table) === 1 && !isset($physical['connection_id'])) {
                $defs[] = '"connection_id" INTEGER DEFAULT 1';
            }
            foreach (array_keys($physical) as $column) {
                $defs[] = '"' . $column . '"';
            }
            $db->exec('CREATE TABLE "' . $table . '" (' . implode(', ', $defs) . ')');
        }

        // Auxiliary tables the derived-column probes read.
        $db->exec('CREATE TABLE "media_title_people" ("id" INTEGER, "media_title_id" INTEGER, "person_id" INTEGER, "role_kind" TEXT, "sort_order" INTEGER, "provider_connection_id" INTEGER, "server_connection_id" INTEGER)');
        $db->exec('CREATE TABLE "connections" ("id" INTEGER, "type" TEXT, "enabled" INTEGER, "deleted_at" TEXT)');
        // The rule that picks a title's main provider reads the source order and a title's chosen first source.
        $db->exec('CREATE TABLE "app_settings" ("setting_key" TEXT PRIMARY KEY, "setting_value" TEXT, "deleted_at" TEXT)');
        $db->exec('CREATE TABLE "media_title_metadata_choices" ("media_title_id" INTEGER PRIMARY KEY, "first_source" TEXT)');
        $db->exec('INSERT INTO "connections" ("id", "enabled", "deleted_at") VALUES (1, 1, NULL)');
        $db->exec('CREATE TABLE "media_entry_people" ("id" INTEGER, "media_entry_id" INTEGER, "person_id" INTEGER, "role_kind" TEXT, "sort_order" INTEGER)');
        $db->exec('CREATE TABLE "people" ("id" INTEGER, "name")');
        $db->exec('CREATE TABLE "mediaserver_libraries" ("connection_id" INTEGER, "service" TEXT, "remote_library_id" TEXT, "title")');
        $db->exec('CREATE TABLE "mediamanager_file_custom_formats" ("mediamanager_file_id" INTEGER, "mediamanager_custom_format_id" INTEGER, "position" INTEGER)');

        // The cache_versions table the VersionedCache reads/writes (CacheSchema::ensure),
        // on the same connection so the repository and the cache share one DB.
        $db->exec('CREATE TABLE IF NOT EXISTS cache_versions (
            namespace  TEXT PRIMARY KEY,
            version    INTEGER NOT NULL DEFAULT 0,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )');

        return $db;
    }

    private function createRepository(SqliteConnection $db): FieldPopulationRepository
    {
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($db);

        $logger = self::createStub(LoggerInterface::class);
        $resultHandler = self::createStub(ResultHandler::class);

        // A real VersionedCache bound to the same in-memory DB so the cache tests
        // below exercise real store-on-miss / invalidate-on-bump behavior.
        $versionRepo = new CacheVersionRepository($mainDatabase, $logger, new SqliteRunnerFactory());
        $cache = new VersionedCache($versionRepo, $logger, new DatabaseEpoch(sys_get_temp_dir() . '/versioned-cache-epoch-never-written'));

        return new FieldPopulationRepository($mainDatabase, $logger, $resultHandler, new SqliteRunnerFactory(), $cache);
    }

    /** @param array<string, mixed> $values */
    private function insert(SqliteConnection $db, string $table, array $values): void
    {
        $cols = array_keys($values);
        $placeholders = array_map(static fn(string $c): string => ':' . $c, $cols);
        $quoted = array_map(static fn(string $c): string => '"' . $c . '"', $cols);
        $sql = 'INSERT INTO "' . $table . '" (' . implode(', ', $quoted) . ') VALUES (' . implode(', ', $placeholders) . ')';
        $stmt = $db->prepare($sql);
        self::assertNotFalse($stmt);
        foreach ($values as $col => $value) {
            $type = match (true) {
                $value === null => SQLITE3_NULL,
                is_int($value)  => SQLITE3_INTEGER,
                default         => SQLITE3_TEXT,
            };
            $stmt->bindValue(':' . $col, $value, $type);
        }
        self::assertNotFalse($stmt->execute());
    }

    // groupFieldPopulation(): blank-aware physical columns

    /**
     * The empty-table case is the one the deleted tier-1 probe existed to shortcut:
     * it answered "this group has no rows, so mark every field empty and skip the
     * fetch". That shortcut bought nothing. The pass below already returns exactly
     * those verdicts, off a table SQLite can dismiss immediately. Keeping it proven
     * is what makes the deletion safe.
     */
    public function testEveryFieldOfAnEmptyGroupReadsAsEmptyWithoutAPresenceProbe(): void
    {
        $repo = $this->createRepository($this->createSchema());

        $result = $repo->groupFieldPopulation('general');
        self::assertTrue($result->isSuccess(), $result->getMessage());

        $map = $result->getValue();
        self::assertNotSame([], $map, 'an empty group still reports a verdict per catalog column');
        foreach ($map as $key => $populated) {
            self::assertFalse($populated, $key . ' must read as empty on an empty table');
        }
    }

    public function testBlankAwareVerdictsForPhysicalColumns(): void
    {
        $db = $this->createSchema();
        // format populated; format_version all-empty; codec_id NULL; is_streamable 0 (data).
        $this->insert($db, 'mediainfo_general_tracks', ['id' => 1, 'format' => 'Matroska', 'format_version' => '', 'codec_id' => null, 'is_streamable' => 0]);
        $this->insert($db, 'mediainfo_general_tracks', ['id' => 2, 'format' => 'MP4', 'format_version' => '', 'codec_id' => null, 'is_streamable' => 0]);

        $repo = $this->createRepository($db);
        $map = $repo->groupFieldPopulation('general')->getValue();

        self::assertTrue($map['general.format'], 'non-empty text is data');
        self::assertFalse($map['general.format_version'], 'all empty-string is not data');
        self::assertFalse($map['general.codec_id'], 'all NULL is not data');
        self::assertTrue($map['general.is_streamable'], '0 counts as data');
    }

    public function testEmptyBracketStringReadsAsEmpty(): void
    {
        $db = $this->createSchema();
        // The '[]' trap: mediaserver_titles.labels_json holds '[]' in every row but is empty.
        $this->insert($db, 'mediaserver_titles', ['id' => 1, 'service' => 'plex', 'labels_json' => '[]', 'guid' => 'plex://x']);

        $repo = $this->createRepository($db);
        $map = $repo->groupFieldPopulation('plex_title')->getValue();

        self::assertFalse($map['plex_title.labels'], "'[]' must read as empty");
        self::assertTrue($map['plex_title.guid'], 'a real guid is data');
    }

    /**
     * The same trap one grain over. The mediainfo `extra`/`misc` columns are written by
     * `json_encode()` over a PHP array ({@see \App\Core\Utils\RowCast::mapToJson()}), so a
     * track that carried no extra fields stores '[]'. Not NULL, not '', and NOT '{}'. That
     * is 57,800 of 136,000 `mediainfo_general_tracks` rows on the production library; without it in
     * the blank set the eight JSON columns would claim to be populated on any library at all,
     * and the builders' "has data" marking would be decoration rather than information.
     *
     * '{}' is carried in the blank set as defensive coverage only. No row in any of the
     * eight columns holds it. So it is asserted here beside the serialization that is real.
     */
    public function testEmptyJsonDocumentStringsReadAsEmpty(): void
    {
        $db = $this->createSchema();
        $this->insert($db, 'mediainfo_general_tracks', ['id' => 1, 'format' => 'Matroska', 'extra_json' => '[]', 'misc_json' => '{"ThanksTo":"producer"}']);
        $this->insert($db, 'mediainfo_general_tracks', ['id' => 2, 'format' => 'MP4', 'extra_json' => '[]', 'misc_json' => '[]']);

        $repo = $this->createRepository($db);
        $map = $repo->groupFieldPopulation('general')->getValue();

        self::assertFalse($map['general.extra'], "'[]' — what the parser actually writes — must read as empty");
        self::assertTrue($map['general.misc'], 'a real JSON document is data');
    }

    /** The defensive members of the blank set still hold, should a writer ever emit them. */
    public function testTheDefensiveEmptyDocumentSerializationsAlsoReadAsEmpty(): void
    {
        $db = $this->createSchema();
        $this->insert($db, 'mediainfo_general_tracks', ['id' => 1, 'format' => 'Matroska', 'extra_json' => '{}', 'misc_json' => 'null']);

        $repo = $this->createRepository($db);
        $map = $repo->groupFieldPopulation('general')->getValue();

        self::assertFalse($map['general.extra'], "'{}' must read as empty");
        self::assertFalse($map['general.misc'], "'null' must read as empty");
    }

    /**
     * The `mediaserver_*` tables are shared and discriminated by `service`, so a
     * per-service subgroup's population probe must not see another service's rows.
     *
     * Without the scope this is silently wrong rather than loud: the column builder
     * marks `plex_title.tagline` available, the user picks it, and every row renders
     * blank. The column is populated, just not for Plex.
     */
    public function testPerServicePopulationDoesNotLeakAcrossServices(): void
    {
        $db = $this->createSchema();
        $this->insert($db, 'mediaserver_titles', ['id' => 1, 'service' => 'plex', 'guid' => 'plex://x', 'tagline' => '']);
        $this->insert($db, 'mediaserver_titles', ['id' => 2, 'service' => 'jellyfin', 'guid' => 'jf://y', 'tagline' => 'Only Jellyfin has this']);

        $repo = $this->createRepository($db);

        $plex = $repo->groupFieldPopulation('plex_title')->getValue();
        self::assertFalse($plex['plex_title.tagline'], 'a Jellyfin-only value must not mark the Plex column populated');
        self::assertTrue($plex['plex_title.guid'], 'the Plex row still populates its own columns');

        $jellyfin = $repo->groupFieldPopulation('jellyfin_title')->getValue();
        self::assertTrue($jellyfin['jellyfin_title.tagline'], 'Jellyfin sees its own value');
    }

    // Derived-column overrides

    public function testTheExtensionAndTheFileTypeBothReadTheExtensionColumn(): void
    {
        $db = $this->createSchema();
        $this->insert($db, 'media_files', ['id' => 1, 'file_path' => '/Movies/Film.mkv', 'file_extension' => 'mkv']);

        $map = $this->createRepository($db)->groupFieldPopulation('file')->getValue();

        self::assertTrue($map['file.file_extension'] ?? null);
        self::assertTrue($map['file.file_type'] ?? null);
    }

    public function testDerivedFolderColumnsFollowFilePath(): void
    {
        $db = $this->createSchema();
        // file_path populated, filename empty.
        $this->insert($db, 'media_files', ['id' => 1, 'file_path' => '/Movies/Film.mkv', 'filename' => '']);

        $repo = $this->createRepository($db);
        $map = $repo->groupFieldPopulation('file')->getValue();

        self::assertTrue($map['file.folder_name']);
        self::assertTrue($map['file.folder_path']);
        self::assertTrue($map['file.root_dir']);
        self::assertFalse($map['file.filename'], 'empty filename is not data');
    }

    public function testUnifiedPeopleGroupCombinesTitleAndEntryCredits(): void
    {
        $db = $this->createSchema();
        $this->insert($db, 'media_title_people', ['id' => 1, 'media_title_id' => 1, 'person_id' => 1, 'role_kind' => 'composer']);
        // A role present ONLY at the per-track grain must still read as populated.
        $this->insert($db, 'media_entry_people', ['id' => 1, 'media_entry_id' => 1, 'person_id' => 2, 'role_kind' => 'lyricist']);

        $repo = $this->createRepository($db);
        $map = $repo->groupFieldPopulation('people')->getValue();

        self::assertTrue($map['people.composer']);
        self::assertTrue($map['people.lyricist'], 'entry-only credits count as populated');
        self::assertFalse($map['people.remixer'], 'a role with zero rows anywhere is empty');
    }

    public function testDerivedPeopleRoles(): void
    {
        $db = $this->createSchema();
        $this->insert($db, 'media_title_people', ['id' => 1, 'media_title_id' => 1, 'person_id' => 1, 'role_kind' => 'actor']);
        $this->insert($db, 'media_title_people', ['id' => 2, 'media_title_id' => 1, 'person_id' => 2, 'role_kind' => 'director']);
        // No writers, no producers.

        $repo = $this->createRepository($db);
        $map = $repo->groupFieldPopulation('title')->getValue();

        self::assertTrue($map['title.actors']);
        self::assertTrue($map['title.directors']);
        self::assertFalse($map['title.writers']);
        self::assertFalse($map['title.producers'], 'a role with zero rows is empty');
    }

    public function testDerivedVolumePlusEntryOrdinal(): void
    {
        $db = $this->createSchema();
        $this->insert($db, 'media_volumes', ['id' => 1, 'number' => 1]);
        $this->insert($db, 'media_entries', ['id' => 1, 'number' => 3, 'release_date' => '']);

        $repo = $this->createRepository($db);
        $map = $repo->groupFieldPopulation('entry')->getValue();

        self::assertTrue($map['entry.number']);
        self::assertTrue($map['entry.volume_plus_entry']);
        self::assertFalse($map['entry.release_date']);
    }

    public function testDerivedResolutionFromWidthOrHeight(): void
    {
        $db = $this->createSchema();
        $this->insert($db, 'mediainfo_video_tracks', ['id' => 1, 'width' => 1920, 'height' => null]);

        $repo = $this->createRepository($db);
        $map = $repo->groupFieldPopulation('video')->getValue();

        self::assertTrue($map['video.resolution'], 'width alone populates resolution');
        self::assertTrue($map['video.width']);
        self::assertFalse($map['video.height']);
    }

    public function testDerivedResolutionEmptyWhenNoDimensions(): void
    {
        $db = $this->createSchema();
        $this->insert($db, 'mediainfo_video_tracks', ['id' => 1, 'width' => null, 'height' => null, 'format' => 'AVC']);

        $repo = $this->createRepository($db);
        $map = $repo->groupFieldPopulation('video')->getValue();

        self::assertFalse($map['video.resolution']);
        self::assertTrue($map['video.format']);
    }

    /** A file's custom formats are rows of their own table, so any row populates the field. */
    public function testDerivedCustomFormatsFollowTheirJoinTable(): void
    {
        $db = $this->createSchema();
        $repo = $this->createRepository($db);
        self::assertFalse($repo->groupFieldPopulation('mediamanager_file')->getValue()['mediamanager_file.custom_formats']);

        $this->insert($db, 'mediamanager_files', ['id' => 1]);
        $this->insert($db, 'mediamanager_file_custom_formats', ['mediamanager_file_id' => 1, 'mediamanager_custom_format_id' => 1, 'position' => 1]);

        $fresh = $this->createRepository($db);
        self::assertTrue($fresh->groupFieldPopulation('mediamanager_file')->getValue()['mediamanager_file.custom_formats']);
    }

    public function testDerivedLibraryTitleFromMediaserverLibraries(): void
    {
        $db = $this->createSchema();
        $this->insert($db, 'mediaserver_libraries', ['connection_id' => 1, 'service' => 'plex', 'remote_library_id' => 1, 'title' => 'Movies']);
        $this->insert($db, 'mediaserver_titles', ['id' => 1, 'guid' => 'plex://x']);
        $this->insert($db, 'mediaserver_files', ['id' => 1, 'remote_id' => 5]);

        $repo = $this->createRepository($db);
        $titleMap = $repo->groupFieldPopulation('plex_title')->getValue();
        $fileMap = $repo->groupFieldPopulation('plex_file')->getValue();

        self::assertTrue($titleMap['plex_title.library_title']);
        self::assertTrue($fileMap['plex_file.library_title']);
    }

    /**
     * The libraries registry is service-discriminated too: a Plex-only install
     * must not report `jellyfin_title.library_title` populated off Plex's library rows,
     * while the unified group spans every service by design.
     */
    public function testDerivedLibraryTitleIsScopedPerService(): void
    {
        $db = $this->createSchema();
        $this->insert($db, 'mediaserver_libraries', ['connection_id' => 1, 'service' => 'plex', 'remote_library_id' => 1, 'title' => 'Movies']);

        $repo = $this->createRepository($db);

        self::assertTrue($repo->groupFieldPopulation('plex_title')->getValue()['plex_title.library_title']);
        self::assertFalse(
            $repo->groupFieldPopulation('jellyfin_title')->getValue()['jellyfin_title.library_title'],
            "a Plex library row must not mark Jellyfin's library_title populated",
        );
    }

    // Validation

    public function testUnknownGroupIsRejected(): void
    {
        $repo = $this->createRepository($this->createSchema());

        $result = $repo->groupFieldPopulation('not_a_group');
        self::assertTrue($result->isFailure());
        self::assertTrue($result->isInvalidArgumentFailure());
    }

    // Coverage guard (load-bearing)

    public function testEveryCatalogKeyIsProbedOrOverridden(): void
    {
        // Even on empty tables, every catalog key must appear in the map (as a
        // verdict), so a new catalog column can never silently go unmarked.
        $repo = $this->createRepository($this->createSchema());

        $groupColumns = MediaColumnReferenceCatalog::groupColumns();
        foreach (array_keys($groupColumns) as $group) {
            $result = $repo->groupFieldPopulation($group);
            self::assertTrue($result->isSuccess(), "group $group should resolve");
            $map = $result->getValue();

            $expected = [];
            foreach ($groupColumns[$group] as $column) {
                $expected[] = $group . '.' . $column;
            }
            sort($expected);
            $actual = array_keys($map);
            sort($actual);

            self::assertSame($expected, $actual, "group $group must cover every catalog key");
        }
    }

    /**
     * A shared string field is populated when a row holds a reference, so the builder marks
     * it as it marked the text column.
     */
    public function testASharedStringFieldIsPopulatedByItsReference(): void
    {
        $db = $this->createSchema();
        $repo = $this->createRepository($db);

        $result = $repo->groupFieldPopulation('video');
        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue()['video.encoded_library_settings'], 'No rows means empty.');

        $db->exec('INSERT INTO mediainfo_video_tracks ("id", "encoded_library_settings_id") VALUES (1, 7)');
        [$fresh] = $this->createRepositoryWithCache($db);

        $populated = $fresh->groupFieldPopulation('video');
        self::assertTrue($populated->isSuccess());
        self::assertTrue($populated->getValue()['video.encoded_library_settings']);
    }

    // Tier-2 VersionedCache

    /**
     * Builds a repository alongside its real VersionedCache so the cache tests
     * can drive store-on-miss and invalidate-on-bump end-to-end.
     *
     * @return array{FieldPopulationRepository, VersionedCache}
     */
    private function createRepositoryWithCache(SqliteConnection $db): array
    {
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($db);

        $logger = self::createStub(LoggerInterface::class);
        $resultHandler = self::createStub(ResultHandler::class);

        $versionRepo = new CacheVersionRepository($mainDatabase, $logger, new SqliteRunnerFactory());
        $cache = new VersionedCache($versionRepo, $logger, new DatabaseEpoch(sys_get_temp_dir() . '/versioned-cache-epoch-never-written'));

        return [
            new FieldPopulationRepository($mainDatabase, $logger, $resultHandler, new SqliteRunnerFactory(), $cache),
            $cache,
        ];
    }

    public function testSecondCallReturnsCachedValueWithoutRecomputing(): void
    {
        // The second call sees the cached verdict even after the underlying data
        // changed. Proving the cache served without re-querying.
        $db = $this->createSchema();
        [$repo, $cache] = $this->createRepositoryWithCache($db);

        // Empty table so file_path is empty.
        $first = $repo->groupFieldPopulation('file')->getValue();
        self::assertFalse($first['file.file_path']);

        // Mutate the underlying data AFTER the first call cached an empty verdict.
        $this->insert($db, 'media_files', ['id' => 1, 'file_path' => '/a/b.mkv']);

        // Second call: still empty. The cache served the stale (pre-insert) value.
        $second = $repo->groupFieldPopulation('file')->getValue();
        self::assertFalse($second['file.file_path'], 'second call must serve the cached verdict, not recompute');
    }

    public function testRecomputesAfterBumpingFieldPopulationNamespace(): void
    {
        $db = $this->createSchema();
        [$repo, $cache] = $this->createRepositoryWithCache($db);

        $first = $repo->groupFieldPopulation('file')->getValue();
        self::assertFalse($first['file.file_path']);

        $this->insert($db, 'media_files', ['id' => 1, 'file_path' => '/a/b.mkv']);

        // A write-side bump invalidates the cached entry; the next call recomputes.
        $cache->bump(\App\Core\Cache\CacheNamespace::FIELD_POPULATION)->log(
            self::createStub(\App\Core\Utils\ResultHandler::class),
            __METHOD__,
        );

        $after = $repo->groupFieldPopulation('file')->getValue();
        self::assertTrue($after['file.file_path'], 'after a bump the cache recomputes against the new data');
    }

    public function testUnknownGroupIsNotCached(): void
    {
        $db = $this->createSchema();
        [$repo] = $this->createRepositoryWithCache($db);

        // An unknown group is rejected before the cache is consulted.
        $result = $repo->groupFieldPopulation('not_a_group');
        self::assertTrue($result->isFailure());
        self::assertTrue($result->isInvalidArgumentFailure());
    }

    /**
     * A column the first rows of a table settle is not read again over the whole table, because
     * each later pass reads only the columns every earlier one found empty. The last pass still
     * reads every row, so a column that holds a value only in the table's last row reads as
     * populated. Over the video tracks of a large library this takes the pass from
     * 7.2 s to 0.3 s with the same verdicts.
     */
    public function testAColumnTheFirstRowsSettleIsNotReadAgainOverTheWholeTable(): void
    {
        $db = $this->createSchema();
        try {
            $rows = max(FieldPopulationRepository::SAMPLE_ROWS) + 1;
            self::assertTrue($db->exec("WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < {$rows})
                INSERT INTO mediainfo_general_tracks (id, format) SELECT i, 'Matroska' FROM n"));
            $this->insert($db, 'mediainfo_general_tracks', ['id' => $rows + 1, 'codec_id' => 'V_MPEG4']);
            // TRIM reads each value that is not NULL, so counting its calls counts the values read.
            $reads = 0;
            self::assertTrue($db->createFunction('trim', static function (mixed $value) use (&$reads): string {
                $reads++;

                return trim(is_scalar($value) ? (string) $value : '');
            }, 1));

            $map = $this->createRepository($db)->groupFieldPopulation('general')->getValue();

            self::assertTrue($map['general.format']);
            self::assertTrue($map['general.codec_id'], 'a value in the last row is found');
            self::assertFalse($map['general.format_version']);
            self::assertLessThan($rows, $reads, 'the format of every row was read, though the first rows settle it');
        } finally {
            $db->close();
        }
    }

    /** Height and entry ordinals each populate their derived field independently. */
    public function testIndependentDerivedInputs(): void
    {
        $db = $this->createSchema();
        try {
            $this->insert($db, 'mediainfo_video_tracks', ['id' => 1, 'width' => null, 'height' => 720]);
            $this->insert($db, 'media_entries', ['id' => 1, 'number' => 2]);
            $repo = $this->createRepository($db);
            $video = $repo->groupFieldPopulation('video');
            self::assertTrue($video->isSuccess());
            self::assertTrue($video->getValue()['video.resolution']);
            $entry = $repo->groupFieldPopulation('entry');
            self::assertTrue($entry->isSuccess());
            self::assertTrue($entry->getValue()['entry.volume_plus_entry']);
            self::assertTrue($db->exec('DELETE FROM media_entries'));
            $this->insert($db, 'media_volumes', ['id' => 1, 'number' => 1]);
            $entry = $this->createRepository($db)->groupFieldPopulation('entry');
            self::assertTrue($entry->isSuccess());
            self::assertTrue($entry->getValue()['entry.volume_plus_entry']);
        } finally {
            $db->close();
        }
    }

    /** Title tag fields share the stored association's population verdict. */
    public function testTitleTagPopulationForEmptyPresentAndFailedReads(): void
    {
        $db = $this->createSchema();
        try {
            self::assertTrue($db->exec('ALTER TABLE media_titles DROP COLUMN title_tags'));
            self::assertTrue($db->exec('ALTER TABLE media_titles DROP COLUMN tag_count'));
            self::assertTrue($db->exec('CREATE TABLE media_title_tags (media_title_id INTEGER, tag_id INTEGER)'));
            foreach ([false, true] as $present) {
                if ($present) {
                    self::assertTrue($db->exec('INSERT INTO media_title_tags VALUES (1, 2)'));
                }
                $result = $this->createRepository($db)->groupFieldPopulation('title');
                self::assertTrue($result->isSuccess());
                self::assertSame($present, $result->getValue()['title.title_tags']);
                self::assertSame($present, $result->getValue()['title.tag_count']);
            }
            self::assertTrue($db->exec('DROP TABLE media_title_tags'));
            $result = $this->createRepository($db)->groupFieldPopulation('title');
            self::assertTrue($result->isSuccess());
            self::assertFalse($result->getValue()['title.title_tags']);
            self::assertFalse($result->getValue()['title.tag_count']);
        } finally {
            $db->close();
        }
    }

}

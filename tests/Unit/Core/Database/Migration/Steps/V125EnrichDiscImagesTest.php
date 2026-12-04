<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V125EnrichDiscImages;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Library\Exclusions\ExtensionListParser;
use App\Library\Extensions\ExtensionGroupDefaults;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/**
 * V125 rewrites a stored enrichment only-list that holds the previous default, `@audio` and
 * `@video` alone, to the registered default that adds `@disc`. Every other value is kept.
 */
final class V125EnrichDiscImagesTest extends TestCase
{
    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $this->db->exec('CREATE TABLE app_settings (id INTEGER PRIMARY KEY, setting_key TEXT NOT NULL, setting_value TEXT, deleted_at TEXT)');
        $this->db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_extension TEXT, deleted_at TEXT)');
        $this->db->exec('CREATE TABLE mediaserver_libraries (connection_id INTEGER NOT NULL, service TEXT NOT NULL, remote_library_id TEXT NOT NULL, library_type TEXT, remote_saved_watermark INTEGER, walked_entry_total INTEGER)');
        $this->db->exec(<<<'SQL'
            INSERT INTO mediaserver_libraries VALUES
                (1, 'jellyfin', 'movies', 'movies', 1700000000, 12),
                (1, 'jellyfin', 'music', 'music', 1700000000, 900),
                (2, 'emby', 'shows', 'tvshows', 1700000000, 30),
                (3, 'plex', '8', 'movie', 1700000000, 12);
            SQL);
    }

    public function testItTargetsOneHundredTwentyFive(): void
    {
        self::assertSame(125, (new V125EnrichDiscImages())->targetVersion());
    }

    public function testTheRewrittenValueIsTheRegisteredDefault(): void
    {
        self::assertSame(
            SettingsRegistry::defaultFor(V125EnrichDiscImages::SETTING_KEY),
            V125EnrichDiscImages::ENRICHED_GROUPS,
        );
        self::assertSame(
            ['img', 'iso'],
            array_values(array_intersect(
                ExtensionListParser::parse(V125EnrichDiscImages::ENRICHED_GROUPS, ExtensionGroupDefaults::BUILT_IN_GROUPS),
                ['img', 'iso'],
            )),
        );
    }

    public function testOnlyThePreviousDefaultIsRewritten(): void
    {
        $this->db->exec(<<<'SQL'
            INSERT INTO app_settings (id, setting_key, setting_value) VALUES
                (1, 'library.enrich.only_extensions', '@audio, @video'),
                (2, 'library.index.only_extensions', '@audio, @video'),
                (3, 'library.enrich.only_extensions', '@video'),
                (4, 'library.enrich.only_extensions', '@video,@audio ; @VIDEO'),
                (5, 'library.enrich.only_extensions', '@audio, @video, iso'),
                (6, 'library.enrich.only_extensions', '');
            SQL);

        $this->apply();
        $this->apply();

        self::assertSame(
            [
                [1, '@audio, @video, @disc'],
                [2, '@audio, @video'],
                [3, '@video'],
                [4, '@audio, @video, @disc'],
                [5, '@audio, @video, iso'],
                [6, ''],
            ],
            $this->rows('SELECT id, setting_value FROM app_settings ORDER BY id'),
        );
    }

    /** A disc image indexed before v125 maps to a server item an incremental walk never returns. */
    public function testEnrichingDiscImagesWalksTheirMediaServerLibrariesInFull(): void
    {
        $this->db->exec("INSERT INTO app_settings (id, setting_key, setting_value) VALUES (1, 'library.enrich.only_extensions', '@audio, @video')");
        $this->db->exec("INSERT INTO media_files (id, file_extension, deleted_at) VALUES (1, 'mkv', NULL), (2, 'IMG', NULL)");

        $this->apply();

        self::assertSame(
            [
                ['emby', 'shows', null, null],
                ['jellyfin', 'movies', null, null],
                ['jellyfin', 'music', 1700000000, 900],
                ['plex', '8', 1700000000, 12],
            ],
            $this->baselines(),
        );
    }

    public function testTheRegistryDefaultEnrichesDiscImagesToo(): void
    {
        $this->db->exec("INSERT INTO app_settings (id, setting_key, setting_value, deleted_at) VALUES (1, 'library.enrich.only_extensions', '@video', '2026-10-01 00:00:00')");
        $this->db->exec("INSERT INTO media_files (id, file_extension, deleted_at) VALUES (1, 'iso', NULL)");

        $this->apply();

        self::assertSame(['jellyfin', 'movies', null, null], $this->baselines()[1]);
    }

    /** @return iterable<string, array{string|null, string, string|null}> */
    public static function walksKept(): iterable
    {
        yield 'the user stored their own list' => ['@video', 'img', null];
        yield 'the library holds no disc image' => ['@audio, @video', 'mkv', null];
        yield 'the disc image left' => ['@audio, @video', 'img', '2026-10-01 00:00:00'];
    }

    #[DataProvider('walksKept')]
    public function testWalksStayIncrementalWhereNoDiscImageBecomesEnriched(?string $stored, string $extension, ?string $deletedAt): void
    {
        if ($stored !== null) {
            $this->db->exec("INSERT INTO app_settings (id, setting_key, setting_value) VALUES (1, 'library.enrich.only_extensions', '" . $stored . "')");
        }
        $this->db->exec("INSERT INTO media_files (id, file_extension, deleted_at) VALUES (1, '" . $extension . "', " . ($deletedAt === null ? 'NULL' : "'" . $deletedAt . "'") . ')');

        $this->apply();

        self::assertSame(['jellyfin', 'movies', 1700000000, 12], $this->baselines()[1]);
    }

    /** Failed statements leave every row at the previous version. */
    #[DataProvider('failureStatements')]
    public function testFailurePreservesThePreviousDatabase(string $operation, string $statement): void
    {
        $this->db->exec("INSERT INTO app_settings (id, setting_key, setting_value) VALUES (1, 'library.enrich.only_extensions', '@audio, @video')");
        $this->db->exec("INSERT INTO media_files (id, file_extension, deleted_at) VALUES (1, 'img', NULL)");
        if ($operation === 'trigger') {
            $this->db->exec($statement);
        } else {
            $this->db->failNext($operation, $statement);
        }
        $before = MigrationDatabaseSnapshot::read($this->db);

        $result = $this->run125();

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
        yield 'read' => ['prepare', 'FROM app_settings WHERE setting_key'];
        yield 'rewrite' => ['prepare', 'UPDATE app_settings SET setting_value'];
        yield 'trigger' => ['trigger', 'CREATE TRIGGER reject_settings BEFORE UPDATE ON app_settings BEGIN SELECT RAISE(ABORT, \'migration_failure_probe\'); END'];
        yield 'restart' => ['exec', 'UPDATE mediaserver_libraries'];
        yield 'commit' => ['exec', 'COMMIT'];
    }

    public function testAMissingTableIsSkipped(): void
    {
        $this->db->exec('DROP TABLE app_settings');

        $this->apply();

        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'app_settings'"));
    }

    private function apply(): void
    {
        $result = $this->run125();

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return Result<null> */
    private function run125(): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);

        return (new V125EnrichDiscImages())->apply($this->db, new SchemaDdlOperations($library, $logger), $logger);
    }

    /** @return list<list<mixed>> */
    private function baselines(): array
    {
        return $this->rows('SELECT service, remote_library_id, remote_saved_watermark, walked_entry_total FROM mediaserver_libraries ORDER BY service, remote_library_id');
    }

    /** @return list<list<mixed>> */
    private function rows(string $sql): array
    {
        $rows = [];
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }
}

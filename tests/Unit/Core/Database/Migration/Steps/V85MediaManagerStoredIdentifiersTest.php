<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V85MediaManagerStoredIdentifiers;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Tasks\Batch\Results\MetadataChangeKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/**
 * V85 renames every stored Servarr identifier to its media manager spelling.
 *
 * Unrelated keys and values are untouched, a payload that only mentions an old key inside a
 * string keeps it, a settings key stored under both spellings keeps the old key's value,
 * and applying the step twice changes nothing.
 */
final class V85MediaManagerStoredIdentifiersTest extends TestCase
{
    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $this->db->exec('CREATE TABLE app_settings (id INTEGER PRIMARY KEY, setting_key TEXT NOT NULL UNIQUE, setting_value TEXT NOT NULL)');
        $this->db->exec('CREATE TABLE system_backups (id INTEGER PRIMARY KEY, config_settings_json TEXT)');
        $this->db->exec('CREATE TABLE task_presets (id INTEGER PRIMARY KEY, options_json TEXT NOT NULL)');
        $this->db->exec('CREATE TABLE schedules (id INTEGER PRIMARY KEY, options_json TEXT NOT NULL)');
        $this->db->exec('CREATE TABLE job_preset_snapshots (id INTEGER PRIMARY KEY, options_json TEXT NOT NULL)');
        $this->db->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY, options_json TEXT NOT NULL, plan_json TEXT)');
        $this->db->exec('CREATE TABLE media_file_events (id INTEGER PRIMARY KEY, event_type TEXT NOT NULL)');
        $this->db->exec('CREATE TABLE libraries (id INTEGER PRIMARY KEY, statistics TEXT)');
    }

    /** Failed statements leave every schema object and row at the previous version. */
    #[DataProvider('failureStatements')]
    public function testFailurePreservesThePreviousDatabase(string $operation, string $statement): void
    {
        $this->db->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('ui.servarr_update_on_file_ops', '1')");
        $this->db->exec("INSERT INTO media_file_events (id, event_type) VALUES (1, 'servarr_tag_added')");
        $this->db->exec(<<<'SQL'
            INSERT INTO task_presets (id, options_json) VALUES (1, '{"update_servarr":true}');
            SQL);
        $this->db->exec('PRAGMA user_version = 84');
        if ($operation === 'trigger') {
            $this->db->exec($statement);
        } else {
            $this->db->failNext($operation, $statement);
        }
        $before = MigrationDatabaseSnapshot::read($this->db);
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);

        $result = (new V85MediaManagerStoredIdentifiers())->apply($this->db, new SchemaDdlOperations($library, $logger), $logger);

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertStringContainsString('migration_failure_probe', $result->getMessage());
        if ($statement !== 'BEGIN IMMEDIATE' && $statement !== 'UPDATE OR REPLACE "app_settings"') {
            self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function failureStatements(): iterable
    {
        yield 'begin' => ['exec', 'BEGIN IMMEDIATE'];
        yield 'prepare-1' => ['prepare', 'UPDATE OR REPLACE "app_settings"'];
        yield 'trigger-2' => ['trigger', 'CREATE TRIGGER reject_events BEFORE UPDATE ON media_file_events BEGIN SELECT RAISE(ABORT, \'migration_failure_probe\'); END'];
        yield 'prepare-3' => ['prepare', 'UPDATE "task_presets"'];
        yield 'trigger-4' => ['trigger', 'CREATE TRIGGER reject_options BEFORE UPDATE ON task_presets BEGIN SELECT RAISE(ABORT, \'migration_failure_probe\'); END'];
        yield 'commit' => ['exec', 'COMMIT'];
    }

    public function testNullAndCaseVariantTokensKeepTheirValuesAcrossRepeatedRuns(): void
    {
        $this->db->exec(<<<'SQL'
            INSERT INTO task_presets (id, options_json) VALUES
                (1, '{"update_servarr":null,"Update_servarr":true,"text":"a \"update_servarr\" token"}');
            INSERT INTO system_backups (id, config_settings_json) VALUES (1, NULL);
            INSERT INTO media_file_events (id, event_type) VALUES
                (1, 'servarr_tag_added'), (2, 'servarr_tag_added'), (3, 'Servarr_tag_added');
            SQL);

        $this->apply();
        $snapshot = MigrationDatabaseSnapshot::read($this->db);
        $this->apply();
        self::assertSame($snapshot, MigrationDatabaseSnapshot::read($this->db));

        self::assertSame('{"update_media_manager":null,"Update_servarr":true,"text":"a \"update_servarr\" token"}', $this->db->querySingle('SELECT options_json FROM task_presets'));
        self::assertSame(['media_manager_tag_added', 'media_manager_tag_added', 'Servarr_tag_added'], $this->column('SELECT event_type FROM media_file_events ORDER BY id'));
        self::assertNull($this->db->querySingle('SELECT config_settings_json FROM system_backups'));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testItTargetsEightyFive(): void
    {
        self::assertSame(85, (new V85MediaManagerStoredIdentifiers())->targetVersion());
    }

    public function testRenamedSettingsAreRetiredByScanRequests(): void
    {
        self::assertCount(2, V85MediaManagerStoredIdentifiers::SETTING_KEYS);
        foreach (V85MediaManagerStoredIdentifiers::SETTING_KEYS as $new) {
            self::assertArrayNotHasKey($new, SettingsRegistry::SETTING_DEFAULTS);
        }
        foreach (V85MediaManagerStoredIdentifiers::EVENT_TYPES as $new) {
            self::assertNotNull(MetadataChangeKind::tryFrom($new), $new . ' is not a change kind');
        }
    }

    public function testSettingsKeysAreRenamed(): void
    {
        $this->db->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES
            ('ui.servarr_update_on_file_ops', '1'),
            ('tasks.default_update_servarr', '0'),
            ('tasks.default_notify_media_servers', '1')");
        $this->db->exec(<<<'SQL'
            INSERT INTO system_backups (id, config_settings_json) VALUES (1,
                '[{"key":"ui.servarr_update_on_file_ops","value":"1"},{"key":"ui.other","value":"x"}]')
            SQL);

        $this->apply();
        $this->apply();

        self::assertSame(
            [
                'tasks.default_notify_media_servers' => '1',
                'tasks.default_update_media_manager' => '0',
                'ui.media_manager_update_on_file_ops' => '1',
            ],
            $this->pairs('SELECT setting_key, setting_value FROM app_settings ORDER BY setting_key'),
        );
        self::assertSame(
            '[{"key":"ui.media_manager_update_on_file_ops","value":"1"},{"key":"ui.other","value":"x"}]',
            $this->db->querySingle('SELECT config_settings_json FROM system_backups'),
        );
    }

    public function testASettingStoredUnderBothSpellingsKeepsTheOldValue(): void
    {
        $this->db->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES
            ('ui.media_manager_update_on_file_ops', '0'),
            ('ui.servarr_update_on_file_ops', '1')");

        $this->apply();

        self::assertSame(
            ['ui.media_manager_update_on_file_ops' => '1'],
            $this->pairs('SELECT setting_key, setting_value FROM app_settings'),
        );
    }

    public function testTaskOptionKeysAreRenamedInEveryColumn(): void
    {
        $this->db->exec(<<<'SQL'
            INSERT INTO task_presets (id, options_json) VALUES (1, '{"update_servarr":true,"delay":5}');
            INSERT INTO schedules (id, options_json) VALUES (1, '{"remove_from_servarr":false}');
            INSERT INTO job_preset_snapshots (id, options_json) VALUES (1, '{"update_servarr":false}');
            INSERT INTO jobs (id, options_json, plan_json) VALUES
                (1, '{"remove_from_servarr":true,"add_list_exclusion":false}', NULL),
                (2, '{"check_file_use":true}', '{"version":1,"update_servarr":true,"entries":[{"path":"/tv/update_servarr \"update_servarr\".mkv"}]}');
            SQL);

        $this->apply();
        $this->apply();

        self::assertSame('{"update_media_manager":true,"delay":5}', $this->db->querySingle('SELECT options_json FROM task_presets'));
        self::assertSame('{"remove_from_media_manager":false}', $this->db->querySingle('SELECT options_json FROM schedules'));
        self::assertSame('{"update_media_manager":false}', $this->db->querySingle('SELECT options_json FROM job_preset_snapshots'));
        self::assertSame(
            '{"remove_from_media_manager":true,"add_list_exclusion":false}',
            $this->db->querySingle('SELECT options_json FROM jobs WHERE id = 1'),
        );
        self::assertSame('{"check_file_use":true}', $this->db->querySingle('SELECT options_json FROM jobs WHERE id = 2'));
        self::assertSame(
            '{"version":1,"update_media_manager":true,"entries":[{"path":"/tv/update_servarr \"update_servarr\".mkv"}]}',
            $this->db->querySingle('SELECT plan_json FROM jobs WHERE id = 2'),
        );
    }

    public function testChangeKindsAreRenamed(): void
    {
        $this->db->exec("INSERT INTO media_file_events (id, event_type) VALUES
            (1, 'servarr_tag_added'), (2, 'servarr_tag_removed'), (3, 'servarr_field_updated'), (4, 'sidecar_written')");

        $this->apply();

        self::assertSame(
            ['media_manager_tag_added', 'media_manager_tag_removed', 'media_manager_field_updated', 'sidecar_written'],
            $this->column('SELECT event_type FROM media_file_events ORDER BY id'),
        );
    }

    public function testStatisticsKeysAreRenamed(): void
    {
        $this->db->exec(<<<'SQL'
            INSERT INTO libraries (id, statistics) VALUES
                (1, '{"missing_servarr_title_count":3,"missing_plex_title_count":1,"servarr_coverage":{"sonarr":{"total":2,"linked":2}}}'),
                (2, NULL);
            SQL);

        $this->apply();

        self::assertSame(
            '{"missing_media_manager_title_count":3,"missing_plex_title_count":1,"media_manager_coverage":{"sonarr":{"total":2,"linked":2}}}',
            $this->db->querySingle('SELECT statistics FROM libraries WHERE id = 1'),
        );
        self::assertNull($this->db->querySingle('SELECT statistics FROM libraries WHERE id = 2'));
    }

    public function testAMissingTableIsSkipped(): void
    {
        $this->db->exec('DROP TABLE schedules');
        $this->db->exec('DROP TABLE libraries');

        $this->apply();

        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name IN ('schedules', 'libraries')"));
    }

    private function apply(): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);

        $result = (new V85MediaManagerStoredIdentifiers())->apply($this->db, new SchemaDdlOperations($library, $logger), $logger);

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return list<mixed> */
    private function column(string $sql): array
    {
        $rows = [];
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = $row[0];
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    private function pairs(string $sql): array
    {
        $pairs = [];
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $pairs[RowCast::string($row[0])] = $row[1];
        }

        return $pairs;
    }
}

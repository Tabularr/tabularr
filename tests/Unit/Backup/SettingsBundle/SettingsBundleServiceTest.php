<?php

declare(strict_types=1);

namespace Tests\Unit\Backup\SettingsBundle;

use App\Backup\SettingsBundle\ConfigBundleSection;
use App\Backup\SettingsBundle\SettingsBundleService;
use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Migration\LibraryMediaServersMigration;
use App\Config\Migration\LibraryProjection;
use App\Config\Model\MountMap;
use App\Config\SettingsStoreReader;
use App\Config\Writing\ConfigJsonStore;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V161VersionTagPrefix;
use App\Core\Database\Migration\Steps\V252PostersView;
use App\Core\Database\Migration\Steps\V254TaskCatalogNames;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Http\InputNulByteRefusals;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\State\TitleTagSends;
use App\Library\TitleTags\TitleTagIntegrationService;
use App\MediaTable\Presets\AdditionalFiles;
use App\MediaTable\Presets\MediaControlRegistry;
use App\MediaTable\Presets\PresetSelectionSettings;
use App\MediaTable\Presets\StylePresetRepository;
use App\MediaTable\Presets\UiPreset;
use App\MediaTable\Presets\UiPresetRepository;
use App\Scheduling\Models\Schedule;
use App\Scheduling\Models\ScheduleCadence;
use App\Scheduling\ScheduleIntervalFloor;
use App\Scheduling\ScheduleRepository;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\System\BackUpDatabaseSystemTask;
use App\Tasks\System\SyncTitleTagsSystemTask;
use App\Tasks\User\Check\CheckSubtitleLanguages;
use App\Tasks\User\Convert\EditTracks;
use App\Tasks\User\Manage\AskConnectionsToRescan;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use App\Web\Repositories\PathNavRepository;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\RemoteTagPushFixture;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TitleTagConfigurationTransferFixture;

/**
 * The settings bundle is the app's only "carry this installation to another one" path, and
 * before this class existed it had no tests at all. That is how it shipped for months
 * claiming to export schedules while never reading the `schedules` table, and how the JSON
 * API and the HTMX dialog came to spell the same group differently. A bundle produced by
 * one was silently half-ignored by the other.
 *
 * These tests therefore round-trip through real repositories on a real schema
 * ({@see CurrentSchema}, so the fixture cannot drift from the production shape) rather than
 * asserting against mocks. A mock would have happily agreed with every one of those bugs.
 */
#[AllowMockObjectsWithoutExpectations]
final class SettingsBundleServiceTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** The last format written before seven tasks turned their extra work off by default. */
    private const int BEFORE_TASK_DEFAULTS = 18;

    private SqliteConnection $db;
    private SettingsBundleService $service;
    private AppSettingsRepository $appSettingsRepository;
    private TaskPresetRepository $taskPresetRepository;
    private ScheduleRepository $scheduleRepository;
    private \App\Tasks\Triggers\TriggerRepository $triggerRepository;
    private \App\Auth\ApiTokenRepository $apiTokenRepository;
    private UiPresetRepository $uiPresetRepository;
    private StylePresetRepository $stylePresetRepository;
    private VersionedCache&\PHPUnit\Framework\MockObject\MockObject $versionedCache;
    private ConfigBundleSection&\PHPUnit\Framework\MockObject\MockObject $configBundleSection;
    private \App\Backup\SettingsBundle\SecretsBundleSection&\PHPUnit\Framework\MockObject\MockObject $secretsSection;
    private \App\Backup\SettingsBundle\MachineBundleSection&\PHPUnit\Framework\MockObject\MockObject $machineSection;
    private string $configPath;

    /** The shortest interval a schedule may be saved with, in minutes. */
    private int $minimumInterval = 0;

    /** @var list<Connection> the connections the media-server migration reads */
    private array $mediaServerConnections = [];

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');

        $logger = self::createStub(LoggerInterface::class);
        $resultHandler = new ResultHandler(self::createStub(LoggerInterface::class));
        $runnerFactory = new SqliteRunnerFactory();

        $ddl = new SchemaDdlOperations($mainDatabase, $logger);
        (new CurrentSchema($mainDatabase, $ddl))->create();

        $this->versionedCache = $this->createMock(VersionedCache::class);
        $this->versionedCache->method('bump')->willReturn(Result::success());

        $this->appSettingsRepository = new AppSettingsRepository(
            $mainDatabase,
            $logger,
            $runnerFactory,
            $this->versionedCache,
            $resultHandler,
        );
        $this->taskPresetRepository = new TaskPresetRepository($mainDatabase, $runnerFactory, $logger, resultHandler: new \App\Core\Utils\ResultHandler($logger), taskRegistry: new \App\Tasks\Execution\TaskRegistry());
        $this->scheduleRepository = new ScheduleRepository($mainDatabase, $runnerFactory, $logger, resultHandler: new \App\Core\Utils\ResultHandler($logger), );
        $this->uiPresetRepository = new UiPresetRepository($mainDatabase, $logger, $resultHandler, $runnerFactory);
        $this->stylePresetRepository = new StylePresetRepository(
            $this->uiPresetRepository,
            $this->versionedCache,
            $resultHandler,
        );

        // A real config.json so the file-backed guard resolves against a real document,
        // the way it does in production.
        $this->configPath = $this->createTemporaryDirectory('settings-bundle-test') . '/settings-bundle-test.json';
        file_put_contents($this->configPath, (string) json_encode([
            'global_config' => ['log_dir' => '/var/log/app', 'mercure_subscribe_url' => '/.well-known/mercure'],
        ]));
        $config = self::createStub(Config::class);
        $config->method('getConfigJsonPath')->willReturn($this->configPath);
        $config->method('getMountMap')->willReturn(new MountMap([]));
        $config->method('settingInt')->willReturnCallback(fn(string $key): int => $key === ScheduleIntervalFloor::SETTING ? $this->minimumInterval : 0);

        $this->apiTokenRepository = new \App\Auth\ApiTokenRepository($mainDatabase, $logger, $runnerFactory);
        $this->triggerRepository = new \App\Tasks\Triggers\TriggerRepository(
            $mainDatabase,
            $runnerFactory,
            $logger,
            $resultHandler,
            new \App\Tasks\Execution\TaskRegistry(),
            $this->taskPresetRepository,
            $this->apiTokenRepository,
            \Tests\Support\Connections\WebhookReadersFactory::create(),
            new \App\Tasks\Triggers\TriggerReceiptRepository($mainDatabase, $runnerFactory, $logger),
        );

        $titleTagTransaction = new MediaWriteTransaction($mainDatabase, $logger, $runnerFactory);
        $this->service = new SettingsBundleService(
            $this->appSettingsRepository,
            $this->taskPresetRepository,
            $this->scheduleRepository,
            $this->uiPresetRepository,
            $this->stylePresetRepository,
            TitleTagConfigurationTransferFixture::create($mainDatabase, $logger, $runnerFactory, $titleTagTransaction, new TitleTagIntegrationService(
                $mainDatabase,
                $logger,
                $runnerFactory,
                $titleTagTransaction,
                new TitleTagSends($mainDatabase, $logger, $runnerFactory),
                RemoteTagPushFixture::registry(),
            ), $config),
            new SettingsStoreReader(
                $this->appSettingsRepository,
                new ConfigDocumentLoader(),
                $config,
                $resultHandler,
            ),
            new PresetSelectionSettings($this->uiPresetRepository, $resultHandler),
            // The config.json half is doubled: it writes a real file through
            // LibraryConfigSyncService and has its own tests ({@see ConfigBundleSectionTest}).
            // What matters here is that this class asks for it and folds its summary in.
            $this->configBundleSection = $this->createMock(ConfigBundleSection::class),
            $resultHandler,
            $logger,
            $this->automaticInterval(),
            $this->libraryMediaServersMigration($mainDatabase, $config, $resultHandler),
            $this->triggerRepository,
            new \App\Tasks\Execution\TaskRegistry(),
            $this->notificationTargetsStub(),
            $this->secretsSection = $this->createMock(\App\Backup\SettingsBundle\SecretsBundleSection::class),
            $this->machineSection = $this->createMock(\App\Backup\SettingsBundle\MachineBundleSection::class),
            new \App\Backup\SettingsBundle\SettingsBundleCipher(),
            \Tests\Support\Clock\ZonedScheduleClock::in(),
            $config,
            new \App\MediaTable\Presets\PresetFileReader(new \App\Core\Database\Migration\PresetShapes([new \Tests\Support\Presets\MadeUpColumnShape()]), null),
            new \App\Library\References\ReferenceDirectory($mainDatabase, $logger, $runnerFactory),
            new \App\Tasks\Execution\TaskOptionReferences(new \App\Tasks\Execution\TaskRegistry()),
            new \App\Library\Merge\ScanOwedMergeRepository($mainDatabase, $logger, $runnerFactory, new \App\Library\Owed\OwedWorkLedger($mainDatabase, $logger, $runnerFactory)),
        );

        // CurrentSchema::create() also SEEDS. Demo task presets, default app_settings rows.
        // Those are a fresh install's own furniture, not bundle content, and leaving them in
        // would make every count assertion below read against a moving target. Each test
        // therefore starts from genuinely empty tables and puts back exactly what it means
        // to exercise.
        $this->resetDatabase();
    }

    /** @var Result<int>|null A replacement library count, such as a failure, for one test. */
    private ?Result $fileCount = null;

    /** The notification targets half, which `NotificationTargetBundleSectionTest` covers, holding none. */
    private function notificationTargetsStub(): \App\Backup\SettingsBundle\NotificationTargetBundleSection
    {
        $section = $this->createStub(\App\Backup\SettingsBundle\NotificationTargetBundleSection::class);
        $section->method('export')->willReturn(Result::successWithArray([]));
        $section->method('import')->willReturn(Result::successWithInt(0));

        return $section;
    }

    private function automaticInterval(): \App\Scheduling\AutomaticScheduleInterval
    {
        $jobs = self::createStub(\App\Tasks\Jobs\TaskJobRepository::class);
        $jobs->method('scheduleRuns')->willReturn(Result::successWithArray([]));
        $files = self::createStub(\App\Library\Files\LibraryFileCount::class);
        $files->method('count')->willReturnCallback(fn(): Result => $this->fileCount ?? Result::successWithInt(0));
        return new \App\Scheduling\AutomaticScheduleInterval($jobs, $files, self::createStub(ResultHandler::class));
    }

    public function testAutomaticScheduleRoundTripDerivesForTheReceivingLibrary(): void
    {
        $this->ok($this->scheduleRepository->insertSystemSchedule('scan-and-update', 'Scan & Update', TaskKeys::scan('scan-and-update'), [], new ScheduleCadence(1, 'days', '04:15'), '2026-01-01 04:15:00', 'automatic'));
        $this->ok($this->scheduleRepository->setEnabled($this->schedules()[0]->id, false));
        $bundle = $this->export([SettingsBundleService::GROUP_SCHEDULES]);
        self::assertSame('automatic', $this->rows($bundle, 'schedules')[0]['interval_mode'] ?? null);
        $this->ok($this->scheduleRepository->updateSystemCadence($this->schedules()[0]->id, new ScheduleCadence(1, 'days', '04:15'), true, '2026-01-01 04:15:00', 'fixed'));
        $this->import($bundle);
        $schedule = $this->schedules()[0];
        self::assertSame('automatic', $schedule->intervalMode);
        self::assertSame(7, $schedule->intervalValue);
        self::assertSame('days', $schedule->intervalUnit);
        self::assertSame('04:15', $schedule->anchorTime);
        self::assertFalse($schedule->enabled);
    }

    public function testAnUnresolvableAutomaticImportKeepsItsCadenceAndMode(): void
    {
        $this->ok($this->scheduleRepository->insertSystemSchedule('scan-and-update', 'Scan & Update', TaskKeys::scan('scan-and-update'), [], new ScheduleCadence(1, 'days', '03:00'), '2026-01-01 03:00:00'));
        $this->fileCount = Result::databaseFailure('Count unavailable.');
        $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'schedules' => [
            ['kind' => 'system', 'system_key' => 'scan-and-update', 'interval_mode' => 'automatic', 'interval_value' => 2, 'interval_unit' => 'days', 'anchor_time' => '04:15'],
        ]]);
        $schedule = $this->schedules()[0];
        self::assertSame('automatic', $schedule->intervalMode);
        self::assertSame(2, $schedule->intervalValue);
        self::assertSame('04:15', $schedule->anchorTime);
    }

    public function testIneligibleAutomaticImportKeepsFixedCadenceAndReportsWhy(): void
    {
        $this->ok($this->scheduleRepository->insertSystemSchedule('database-backup', 'Backups', TaskKeys::of(BackUpDatabaseSystemTask::class), [], new ScheduleCadence(3, 'days', '01:00'), '2026-01-01 01:00:00'));
        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'schedules' => [
            ['kind' => 'system', 'system_key' => 'database-backup', 'interval_mode' => 'automatic', 'interval_value' => 5, 'interval_unit' => 'days'],
            [...$this->scheduleRow('User automatic', 2), 'interval_mode' => 'automatic'],
        ]]);
        self::assertCount(2, $summary['skipped']);
        foreach ($this->schedules() as $schedule) {
            self::assertSame('fixed', $schedule->intervalMode);
            self::assertSame($schedule->isSystem() ? 5 : 2, $schedule->intervalValue);
        }
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    // Scope

    public function testAnEmptyScopeFallsBackToTheDefaultGroupsWithoutTags(): void
    {
        self::assertSame(SettingsBundleService::defaultGroups(), SettingsBundleService::normalizeGroups([]));
        // Title tags are opt-in: their import is add-only, unlike every other group.
        self::assertNotContains(SettingsBundleService::GROUP_TAGS, SettingsBundleService::defaultGroups());
    }

    public function testUnknownGroupNamesAreDiscardedRatherThanTrusted(): void
    {
        self::assertSame(
            [SettingsBundleService::GROUP_SETTINGS],
            SettingsBundleService::normalizeGroups(['settings', 'users', 'api_tokens', '; DROP TABLE']),
        );
    }

    public function testAGroupThatIsNotRequestedIsAbsentFromTheBundleEntirely(): void
    {
        $bundle = $this->export([SettingsBundleService::GROUP_SETTINGS]);

        self::assertArrayHasKey('settings', $bundle);
        self::assertArrayNotHasKey('schedules', $bundle);
        self::assertArrayNotHasKey('ui_presets', $bundle);
        // `groups` records the claim, so an importer can tell "not exported" from "exported
        // and empty".
        self::assertSame(['settings'], $bundle['groups'] ?? null);
    }

    // Settings

    public function testSettingsRoundTrip(): void
    {
        $this->ok($this->appSettingsRepository->upsertRaw('ui.bulk_rename_confirm_threshold', '50'));
        $bundle = $this->export([SettingsBundleService::GROUP_SETTINGS]);

        $this->ok($this->appSettingsRepository->upsertRaw('ui.bulk_rename_confirm_threshold', '999'));
        $summary = $this->import($bundle);

        self::assertSame(1, $summary['settings']);
        self::assertSame('50', $this->settingValue('ui.bulk_rename_confirm_threshold'));
    }

    /**
     * config.json owns the deployment's own paths and hub URLs. A bundle must not carry
     * them even as inert rows: uploading one installation's `db_dir` to another has broken
     * a live server before, so the filter runs on the way OUT as well as on the way in.
     */
    public function testDeploymentOwnedKeysAreFilteredOnExportAndRejectedOnImport(): void
    {
        // A pre-single-owner shadow row: the key belongs to config.json but a stale row
        // for it still sits in app_settings.
        $this->ok($this->appSettingsRepository->upsertRaw('log_dir', 'C:/local/logs'));
        $this->ok($this->appSettingsRepository->upsertRaw('ui.bulk_rename_confirm_threshold', '50'));

        $bundle = $this->export([SettingsBundleService::GROUP_SETTINGS]);

        $keys = array_column($this->rows($bundle, 'settings'), 'key');
        self::assertNotContains('log_dir', $keys, 'A deployment-owned key must never leave in a bundle.');
        self::assertContains('ui.bulk_rename_confirm_threshold', $keys);

        // And a bundle written before that filter existed is still refused on the way in.
        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'settings' => [
            ['key' => 'log_dir', 'value' => '/somewhere/else', 'value_type' => 'string', 'category' => 'general'],
            ['key' => 'ui.bulk_rename_confirm_threshold', 'value' => '25', 'value_type' => 'int', 'category' => 'media'],
        ]]);

        self::assertSame('C:/local/logs', $this->settingValue('log_dir'), 'log_dir must be untouched.');
        self::assertSame('25', $this->settingValue('ui.bulk_rename_confirm_threshold'));
        self::assertSame(1, $summary['settings'], 'Only the portable key counts as imported.');
        self::assertNotSame([], $summary['skipped'], 'The user must be told something was held back.');
    }

    /**
     * A `repair.*` / `migration.*` row is a DONE_KEY: the marker a one-shot backfill writes
     * when it finishes. Carrying one into a bundle means the receiving installation is told
     * work has already happened on data where it has not. And the backfill then never runs.
     * This is the only bundle content that can leave the target worse than it started.
     */
    public function testOneShotCompletionMarkersNeitherLeaveNorLand(): void
    {
        $this->ok($this->appSettingsRepository->upsertRaw('repair.people_credit_router_v1', '1'));
        $this->ok($this->appSettingsRepository->upsertRaw('migration.media_files.drop_junk_columns.v1', '1'));
        $this->ok($this->appSettingsRepository->upsertRaw('connections.migration.media_manager_scan_requests_v1', '1'));
        $this->ok($this->appSettingsRepository->upsertRaw('config_sync.config_json_hash', 'abc123'));
        $this->ok($this->appSettingsRepository->upsertRaw('ui.bulk_rename_confirm_threshold', '50'));

        $keys = array_column($this->rows($this->export([SettingsBundleService::GROUP_SETTINGS]), 'settings'), 'key');

        self::assertSame(['ui.bulk_rename_confirm_threshold'], $keys, 'Only the preference is configuration; the rest is run state.');

        // An older bundle still carries them, so the guard has to hold on the way in too.
        // The marker used here is deliberately one this installation has NOT written: that
        // is the case where importing it does real damage.
        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'settings' => [
            ['key' => 'repair.music_tag_identity_refiner_v1', 'value' => '1', 'value_type' => 'string', 'category' => 'general'],
            ['key' => 'ui.bulk_rename_confirm_threshold', 'value' => '25', 'value_type' => 'int', 'category' => 'media'],
        ]]);

        self::assertSame('', $this->settingValue('repair.music_tag_identity_refiner_v1'), 'The backfill must still be pending here.');
        self::assertSame(1, $summary['settings']);
        self::assertNotSame([], $summary['skipped']);
    }

    /**
     * The version an installation last started stays with it. Imported from another build,
     * the next start would record an update to the version it was already running.
     */
    public function testTheLastStartedVersionNeitherLeavesNorLands(): void
    {
        $this->ok($this->appSettingsRepository->upsertRaw('app.last_seen_version', '0.1.0.11562-beta'));
        $this->ok($this->appSettingsRepository->upsertRaw('ui.bulk_rename_confirm_threshold', '50'));

        $keys = array_column($this->rows($this->export([SettingsBundleService::GROUP_SETTINGS]), 'settings'), 'key');
        self::assertSame(['ui.bulk_rename_confirm_threshold'], $keys);

        $this->ok($this->appSettingsRepository->upsertRaw('app.last_seen_version', '0.1.0.11577-beta'));
        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'settings' => [
            ['key' => 'app.last_seen_version', 'value' => '0.1.0.11562-beta', 'value_type' => 'string', 'category' => 'general'],
            ['key' => 'ui.bulk_rename_confirm_threshold', 'value' => '25', 'value_type' => 'int', 'category' => 'media'],
        ]]);

        self::assertSame('0.1.0.11577-beta', $this->settingValue('app.last_seen_version'));
        self::assertSame(1, $summary['settings']);
        self::assertContains('1 run state marker was skipped, because each installation keeps its own.', $summary['skipped']);
    }

    /**
     * How far an installation upgraded its copies of the starter Auto Tagging rules stays with
     * it. Imported from an installation that upgraded less, the next start would upgrade again
     * and put a copy that a person set back to an earlier form by hand on the present form.
     */
    public function testTheStarterRuleCopiesVersionNeitherLeavesNorLands(): void
    {
        $this->ok($this->appSettingsRepository->upsertRaw('title_tags.starter_copies_version', '3'));
        $this->ok($this->appSettingsRepository->upsertRaw('ui.bulk_rename_confirm_threshold', '50'));

        $keys = array_column($this->rows($this->export([SettingsBundleService::GROUP_SETTINGS]), 'settings'), 'key');
        self::assertSame(['ui.bulk_rename_confirm_threshold'], $keys);

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'settings' => [
            ['key' => 'title_tags.starter_copies_version', 'value' => '1', 'value_type' => 'int', 'category' => 'ui'],
            ['key' => 'ui.bulk_rename_confirm_threshold', 'value' => '25', 'value_type' => 'int', 'category' => 'media'],
        ]]);

        self::assertSame('3', $this->settingValue('title_tags.starter_copies_version'));
        self::assertSame(1, $summary['settings']);
        self::assertContains('1 run state marker was skipped, because each installation keeps its own.', $summary['skipped']);
    }

    /**
     * The setup steps saved here stay here. Imported from another installation, a step would
     * show set on this one's shipped defaults, which nobody saved in its Setup.
     */
    public function testTheSavedSetupStepsNeitherLeaveNorLand(): void
    {
        $this->ok($this->appSettingsRepository->upsertRaw('setup.saved_steps', '["welcome"]'));
        $this->ok($this->appSettingsRepository->upsertRaw('ui.bulk_rename_confirm_threshold', '50'));

        $keys = array_column($this->rows($this->export([SettingsBundleService::GROUP_SETTINGS]), 'settings'), 'key');
        self::assertSame(['ui.bulk_rename_confirm_threshold'], $keys);

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'settings' => [
            ['key' => 'setup.saved_steps', 'value' => '["welcome","safety"]', 'value_type' => 'json', 'category' => 'ui'],
            ['key' => 'ui.bulk_rename_confirm_threshold', 'value' => '25', 'value_type' => 'int', 'category' => 'media'],
        ]]);

        self::assertSame(['welcome'], $this->appSettingsRepository->getByKey('setup.saved_steps')->getValue()['value'] ?? null);
        self::assertSame(1, $summary['settings']);
    }

    /**
     * The dead pre-`ui_presets`-table blobs. Nothing reads them any more, and each holds a
     * second copy of every preset with the *source* installation's row ids baked in. The
     * most confusing thing a "settings" file could carry.
     */
    public function testTheLegacyPresetBlobsAreNotCarried(): void
    {
        $this->ok($this->appSettingsRepository->upsertRaw('ui.column_presets', '{"presets":[]}'));
        $this->ok($this->appSettingsRepository->upsertRaw('ui.filter_presets', '{"presets":[]}'));

        $keys = array_column($this->rows($this->export([SettingsBundleService::GROUP_SETTINGS]), 'settings'), 'key');

        self::assertSame([], $keys);
    }

    /**
     * `media_table.last_column_preset_id` stores a `ui_presets` row id. Exported verbatim
     * it points at whatever happens to hold that id on the other machine, so the media table
     * opens on someone else's layout. Which reads exactly like "the import lost my presets".
     * It therefore travels as a name and is re-resolved locally.
     */
    public function testTheLastUsedPresetTravelsByNameNotByRowId(): void
    {
        $key = self::controlSettingKey('column_preset');
        $this->ok($this->uiPresetRepository->saveColumnPreset('Wide', [['key' => 'file.filename']]));
        $savedId = $this->presetId('Wide');
        $this->ok($this->appSettingsRepository->upsertRaw($key, $savedId));

        $rows = $this->rows($this->export([
            SettingsBundleService::GROUP_SETTINGS,
            SettingsBundleService::GROUP_UI_PRESETS,
        ]), 'settings');
        $exported = null;
        foreach ($rows as $row) {
            if (($row['key'] ?? '') === $key) {
                $exported = $row;
            }
        }

        self::assertNotNull($exported);
        self::assertSame(['Wide'], $exported['preset_names'] ?? null, 'The selection travels by name.');
        self::assertSame('', $exported['value'], 'The row id is neutralized, so an importer that ignores the names lands on the default.');

        // Re-import onto an installation whose ids are shifted: the same name must resolve
        // to the LOCAL row, not to the id the bundle came from.
        $this->resetDatabase();
        $this->ok($this->uiPresetRepository->saveColumnPreset('Decoy', [['key' => 'file.filename']]));
        $this->ok($this->uiPresetRepository->saveColumnPreset('Wide', [['key' => 'file.filename']]));
        $localId = $this->presetId('Wide');
        self::assertNotSame($savedId, $localId, 'The fixture must actually shift the id, or this proves nothing.');

        $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'settings' => [$exported]]);

        self::assertSame($localId, $this->settingValue($key));
    }

    /**
     * `__all__` ("every style preset") is not a row id and means the same thing anywhere, so
     * it must survive untranslated. Attaching an empty name list to it would make the
     * importer resolve nothing and quietly downgrade it to "no styles".
     */
    public function testASelectionSentinelTravelsUntouched(): void
    {
        $key = self::controlSettingKey('styles');
        $this->ok($this->appSettingsRepository->upsertRaw($key, '__all__'));

        $rows = $this->rows($this->export([SettingsBundleService::GROUP_SETTINGS]), 'settings');
        $exported = null;
        foreach ($rows as $row) {
            if (($row['key'] ?? '') === $key) {
                $exported = $row;
            }
        }

        self::assertNotNull($exported);
        self::assertSame('__all__', $exported['value']);
        self::assertArrayNotHasKey('preset_names', $exported);

        $this->resetDatabase();
        $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'settings' => [$exported]]);

        self::assertSame('__all__', $this->settingValue($key));
    }

    /**
     * A bundle written before selections traveled by name carries a bare row id. Honoring
     * it opens the media table on whichever preset happens to hold that id here. The silent
     * wrongness the translation exists to avoid, so an untranslated id is dropped too.
     */
    public function testABareRowIdFromAnOlderBundleIsNotHonored(): void
    {
        $key = self::controlSettingKey('column_preset');
        $this->ok($this->uiPresetRepository->saveColumnPreset('Not what they picked', [['key' => 'file.filename']]));
        $localId = $this->presetId('Not what they picked');

        $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'settings' => [
            ['key' => $key, 'value' => $localId, 'value_type' => 'string', 'category' => 'media_table'],
        ]]);

        self::assertSame('', $this->settingValue($key));
    }

    /**
     * A bundle written before V160 names the Media Table's state `media_browser.*`. Its
     * import lands on the current keys, a preset selection still resolved by name.
     */
    public function testABundleWrittenBeforeTheMediaTableRenameRestoresItsState(): void
    {
        $this->ok($this->uiPresetRepository->saveColumnPreset('Wide', [['key' => 'file.filename']]));

        $summary = $this->import(['version' => 7, 'settings' => [
            ['key' => 'media_browser.last_view', 'value' => 'folder', 'value_type' => 'string', 'category' => 'ui'],
            ['key' => 'media_browser.detail_shell_visible', 'value' => '1', 'value_type' => 'string', 'category' => 'ui'],
            ['key' => 'media_browser.last_column_preset_id', 'value' => '', 'preset_names' => ['Wide'], 'value_type' => 'string', 'category' => 'ui'],
        ]], [SettingsBundleService::GROUP_SETTINGS]);

        self::assertSame(3, $summary['settings']);
        self::assertSame([], $summary['skipped']);
        self::assertSame('folder', $this->settingValue(self::controlSettingKey('view')));
        self::assertSame('1', $this->settingValue(self::controlSettingKey('detail_visible')));
        self::assertSame($this->presetId('Wide'), $this->settingValue(self::controlSettingKey('column_preset')));
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM app_settings WHERE setting_key LIKE 'media\\_browser.%' ESCAPE '\\'"));
    }

    /**
     * A bundle written before V252 calls the Posters view Titles, in two keys and as the value
     * of two more, and the format number was not raised then, so the file is told by its content.
     * Its import lands on the keys and the value the view has now, because the old key is no
     * setting any more and the old value is no view, and both would be left out.
     */
    public function testABundleWrittenBeforeThePostersViewRenameKeepsItsChoices(): void
    {
        $this->ok($this->uiPresetRepository->saveColumnPreset('Wide', [['key' => 'file.filename']]));
        [$cardSize, $columnPreset] = array_keys(V252PostersView::RENAMED_KEYS);
        [$defaultView, $lastView] = [V252PostersView::VIEW_KEYS[1], V252PostersView::VIEW_KEYS[0]];
        self::assertSame(self::controlSettingKey('view'), $lastView);

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'settings' => [
            ['key' => $cardSize, 'value' => 'large', 'value_type' => 'string', 'category' => 'ui'],
            ['key' => $defaultView, 'value' => 'titles', 'value_type' => 'string', 'category' => 'ui'],
            ['key' => $lastView, 'value' => 'titles', 'value_type' => 'string', 'category' => 'ui'],
            ['key' => $columnPreset, 'value' => '', 'preset_names' => ['Wide'], 'value_type' => 'string', 'category' => 'ui'],
        ]], [SettingsBundleService::GROUP_SETTINGS]);

        self::assertSame(4, $summary['settings']);
        self::assertSame([], $summary['skipped']);
        self::assertSame('large', $this->settingValue(V252PostersView::RENAMED_KEYS[$cardSize]));
        self::assertSame('posters', $this->settingValue($defaultView));
        self::assertSame('posters', $this->settingValue($lastView));
        self::assertSame($this->presetId('Wide'), $this->settingValue(V252PostersView::RENAMED_KEYS[$columnPreset]));
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM app_settings WHERE setting_key LIKE '%titles%'"));
    }

    /**
     * A file written after the rename names the view Posters, and its rows pass as they are.
     */
    public function testABundleWrittenAfterThePostersViewRenameKeepsItsChoices(): void
    {
        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'settings' => [
            ['key' => 'ui.posters_card_size', 'value' => 'small', 'value_type' => 'string', 'category' => 'ui'],
            ['key' => 'ui.default_view_mode', 'value' => 'posters', 'value_type' => 'string', 'category' => 'ui'],
        ]], [SettingsBundleService::GROUP_SETTINGS]);

        self::assertSame(2, $summary['settings']);
        self::assertSame('small', $this->settingValue('ui.posters_card_size'));
        self::assertSame('posters', $this->settingValue('ui.default_view_mode'));
    }

    /**
     * A bundle older than format 8 comes from an install that tagged files MB by default. With
     * no prefix stored on either side, the import stores MB so those files keep matching.
     */
    public function testABundleFromBeforeTheTbDefaultKeepsTheMbPrefix(): void
    {
        $summary = $this->import(['version' => 7, 'settings' => [
            ['key' => self::controlSettingKey('view'), 'value' => 'folder'],
        ]]);

        self::assertSame(1, $summary['settings']);
        self::assertSame(V161VersionTagPrefix::KEPT_PREFIX, $this->settingValue(V161VersionTagPrefix::KEY));
    }

    public function testABundleFromBeforeTheTbDefaultStoringAnUnreadablePrefixKeepsTheMbPrefix(): void
    {
        $this->import(['version' => 7, 'settings' => [
            ['key' => V161VersionTagPrefix::KEY, 'value' => 'M-B'],
        ]]);

        self::assertSame(V161VersionTagPrefix::KEPT_PREFIX, $this->settingValue(V161VersionTagPrefix::KEY));
    }

    public function testABundleFromBeforeTheTbDefaultKeepsThePrefixItStores(): void
    {
        $this->import(['version' => 7, 'settings' => [
            ['key' => V161VersionTagPrefix::KEY, 'value' => 'XY'],
        ]]);

        self::assertSame('XY', $this->settingValue(V161VersionTagPrefix::KEY));
    }

    public function testABundleFromBeforeTheTbDefaultLeavesThePrefixThisInstallStores(): void
    {
        $this->ok($this->appSettingsRepository->upsertRaw(V161VersionTagPrefix::KEY, 'QQ'));

        $this->import(['version' => 7, 'settings' => []]);

        self::assertSame('QQ', $this->settingValue(V161VersionTagPrefix::KEY));
    }

    public function testABundleFromBeforeTheTbDefaultLeftOutOfTheImportStoresNoPrefix(): void
    {
        $this->import(['version' => 7, 'settings' => [], 'schedules' => []], [SettingsBundleService::GROUP_SCHEDULES]);

        $row = $this->appSettingsRepository->getByKey(V161VersionTagPrefix::KEY);
        self::assertTrue($row->isSuccess(), $row->getMessage());
        self::assertSame([], $row->getValue(), 'No prefix row is stored.');
    }

    public function testACurrentBundleWithNoPrefixStoresNone(): void
    {
        $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'settings' => [
            ['key' => self::controlSettingKey('view'), 'value' => 'folder'],
        ]]);

        $row = $this->appSettingsRepository->getByKey(V161VersionTagPrefix::KEY);
        self::assertTrue($row->isSuccess(), $row->getMessage());
        self::assertSame([], $row->getValue(), 'No prefix row is stored.');
    }

    public function testALastUsedPresetThatDoesNotExistHereFallsBackToTheDefault(): void
    {
        $key = self::controlSettingKey('filter_preset');

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'settings' => [[
            'key'          => $key,
            'value'        => '__none__',
            'value_type'   => 'string',
            'category'     => 'media_table',
            'preset_names' => ['Something I never had'],
        ]]]);

        self::assertSame('__none__', $this->settingValue($key));
        self::assertNotSame([], $summary['skipped'], 'A selection that could not be honored must be reported.');
    }

    /**
     * A bundle from before V207 can name the locked style preset, which held no styles. It lands
     * on no styles, and nothing is reported, because nothing is missing.
     */
    public function testALastUsedLockedStylePresetLandsOnNoStyles(): void
    {
        $key = self::controlSettingKey('styles');
        $settings = [['key' => $key, 'value' => '', 'preset_names' => ['Default']]];

        $locked = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'settings' => $settings, 'ui_presets' => []]);
        self::assertSame('', $this->settingValue($key));
        self::assertSame([], $locked['skipped']);

        $unknown = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'settings' => $settings]);
        self::assertNotSame([], $unknown['skipped'], 'A bundle without its presets does not say whose Default it names.');
    }

    /** A style preset of the user's own can be named Default, and a selection of it still resolves. */
    public function testALastUsedStylePresetNamedDefaultResolvesToTheUsersOwn(): void
    {
        $key = self::controlSettingKey('styles');
        $this->import(['version' => SettingsBundleService::BUNDLE_VERSION,
            'settings' => [['key' => $key, 'value' => '', 'preset_names' => ['Default']]],
            'ui_presets' => [['type' => 'style', 'name' => 'Default', 'config' => ['version' => 2, 'styles' => []]]],
        ]);

        self::assertMatchesRegularExpression('/^\d+$/', $this->settingValue($key));
    }

    /**
     * An export of one installation imported into another whose ids differ. Each default names
     * the same presets there, and the preset that has the old id there is never chosen.
     */
    public function testTheDefaultPresetsOfOneInstallationNameTheSamePresetsOnAnother(): void
    {
        $this->seedPresets(['Wide'], ['4K only'], ['Flags', 'Codecs']);
        $sourceIds = ['Wide' => $this->presetId('Wide'), '4K only' => $this->presetId('4K only'), 'Flags' => $this->presetId('Flags'), 'Codecs' => $this->presetId('Codecs')];
        $this->ok($this->appSettingsRepository->upsertRaw('ui.default_column_preset', $sourceIds['Wide']));
        $this->ok($this->appSettingsRepository->upsertRaw('ui.default_filter_preset', $sourceIds['4K only']));
        $this->ok($this->appSettingsRepository->upsertRaw('ui.default_style_presets', $sourceIds['Codecs'] . ',' . $sourceIds['Flags']));

        $bundle = $this->export([SettingsBundleService::GROUP_SETTINGS, SettingsBundleService::GROUP_UI_PRESETS]);
        $rows = array_column($this->rows($bundle, 'settings'), null, 'key');
        self::assertSame(['key' => 'ui.default_column_preset', 'value' => '__none__', 'preset_names' => ['Wide']], $rows['ui.default_column_preset'] ?? null);
        self::assertSame(['key' => 'ui.default_filter_preset', 'value' => '__none__', 'preset_names' => ['4K only']], $rows['ui.default_filter_preset'] ?? null);
        self::assertSame(['key' => 'ui.default_style_presets', 'value' => '__none__', 'preset_names' => ['Codecs', 'Flags']], $rows['ui.default_style_presets'] ?? null);

        // The other installation holds presets of its own under the ids the first one used.
        $this->resetDatabase();
        $this->db->exec("DELETE FROM sqlite_sequence WHERE name = 'ui_presets'");
        $this->seedPresets(['Own columns'], ['Own filter'], ['Own style A', 'Own style B']);
        self::assertSame(array_values($sourceIds), [$this->presetId('Own columns'), $this->presetId('Own filter'), $this->presetId('Own style A'), $this->presetId('Own style B')], 'The ids must collide, or this proves nothing.');

        $summary = $this->import($bundle);

        self::assertSame([], $summary['skipped']);
        self::assertSame(3, $summary['settings']);
        self::assertSame($this->presetId('Wide'), $this->settingValue('ui.default_column_preset'));
        self::assertSame($this->presetId('4K only'), $this->settingValue('ui.default_filter_preset'));
        self::assertSame($this->presetId('Codecs') . ',' . $this->presetId('Flags'), $this->settingValue('ui.default_style_presets'));
        self::assertNotContains($this->settingValue('ui.default_column_preset'), $sourceIds);
    }

    #[DataProvider('defaultPresetWords')]
    public function testADefaultPresetsWordTravelsUntouched(string $key, string $word): void
    {
        $this->ok($this->appSettingsRepository->upsertRaw($key, $word));
        $bundle = $this->export([SettingsBundleService::GROUP_SETTINGS]);
        self::assertSame([['key' => $key, 'value' => $word]], $this->rows($bundle, 'settings'));

        $this->resetDatabase();
        $this->seedPresets(['Own columns'], ['Own filter'], ['Own style']);
        $this->ok($this->appSettingsRepository->upsertRaw($key, '1'));
        $summary = $this->import($bundle);

        self::assertSame([], $summary['skipped']);
        self::assertSame(1, $summary['settings']);
        self::assertSame($word, $this->settingValue($key));
    }

    /** @return array<string, array{string, string}> */
    public static function defaultPresetWords(): array
    {
        return [
            'columns, Last Used' => ['ui.default_column_preset', 'last_used'],
            'columns, Default'   => ['ui.default_column_preset', '__none__'],
            'filter, Last Used'  => ['ui.default_filter_preset', 'last_used'],
            'filter, Show All'   => ['ui.default_filter_preset', '__none__'],
            'styles, Last Used'  => ['ui.default_style_presets', 'last_used'],
            'styles, None'       => ['ui.default_style_presets', '__none__'],
            'styles, All Styles' => ['ui.default_style_presets', '__all__'],
        ];
    }

    /** A file from before the names holds ids of the install that wrote it, so each default here stays and the report says so. */
    public function testAnIdInAnOlderFileLeavesTheDefaultsAsTheyAre(): void
    {
        $this->seedPresets(['Own columns'], ['Own filter'], ['Own style']);
        $this->ok($this->appSettingsRepository->upsertRaw('ui.default_column_preset', 'last_used'));
        $this->ok($this->appSettingsRepository->upsertRaw('ui.default_style_presets', $this->presetId('Own style')));

        $summary = $this->import(['version' => 13, 'settings' => [
            ['key' => 'ui.default_column_preset', 'value' => $this->presetId('Own columns')],
            ['key' => 'ui.default_filter_preset', 'value' => $this->presetId('Own filter')],
            ['key' => 'ui.default_style_presets', 'value' => $this->presetId('Own columns') . ', ' . $this->presetId('Own filter')],
        ]]);

        self::assertSame(0, $summary['settings']);
        self::assertSame('last_used', $this->settingValue('ui.default_column_preset'));
        self::assertSame('', $this->settingValue('ui.default_filter_preset'));
        self::assertSame($this->presetId('Own style'), $this->settingValue('ui.default_style_presets'));
        self::assertSame(
            ["Default Column Preset, Default Filter Preset, and Default Style Presets keep this installation's value, because an older version wrote the file and did not name the presets."],
            $summary['skipped'],
        );

        $one = $this->import(['version' => 13, 'settings' => [['key' => 'ui.default_filter_preset', 'value' => '7']]]);
        self::assertSame(
            ["Default Filter Preset keeps this installation's value, because an older version wrote the file and did not name the presets."],
            $one['skipped'],
        );
    }

    /** A value that is neither a word of the setting nor an id is not one the setting takes. */
    public function testADefaultThatIsNeitherAWordNorAnIdKeepsItsValue(): void
    {
        $this->ok($this->appSettingsRepository->upsertRaw('ui.default_column_preset', 'last_used'));

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'settings' => [
            ['key' => 'ui.default_column_preset', 'value' => '__all__'],
        ]]);

        self::assertSame('last_used', $this->settingValue('ui.default_column_preset'));
        self::assertSame(["1 setting keeps this installation's value, because the file's value is not one the setting takes."], $summary['skipped']);
    }

    public function testADefaultPresetThatIsNotHereIsLeftOutAndListed(): void
    {
        $this->seedPresets(['Own columns'], [], ['Flags']);
        $this->ok($this->appSettingsRepository->upsertRaw('ui.default_column_preset', $this->presetId('Own columns')));

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'settings' => [
            ['key' => 'ui.default_column_preset', 'value' => '__none__', 'preset_names' => ['Wide']],
            ['key' => 'ui.default_style_presets', 'value' => '__none__', 'preset_names' => ['Codecs', 'Flags', 'Neon']],
        ]]);

        self::assertSame(1, $summary['settings']);
        self::assertSame($this->presetId('Own columns'), $this->settingValue('ui.default_column_preset'));
        self::assertSame($this->presetId('Flags'), $this->settingValue('ui.default_style_presets'));
        self::assertSame([
            "Default Column Preset keeps this installation's value, because the preset “Wide” is not here.",
            'Default Style Presets was set without the presets “Codecs” and “Neon”, which are not here.',
        ], $summary['skipped']);
    }

    /** A default whose preset was deleted does nothing on the install that exports it, so it travels as that. */
    public function testADefaultWhosePresetIsGoneTravelsAsNone(): void
    {
        $this->ok($this->appSettingsRepository->upsertRaw('ui.default_style_presets', '99'));

        self::assertSame([['key' => 'ui.default_style_presets', 'value' => '__none__']], $this->rows($this->export([SettingsBundleService::GROUP_SETTINGS]), 'settings'));
    }

    /** A selection of several styles keeps those that are here, and the report lists the rest. */
    public function testLastUsedStylesThatAreNotHereAreListed(): void
    {
        $this->seedPresets([], [], ['Flags']);

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'settings' => [
            ['key' => self::controlSettingKey('styles'), 'value' => '', 'preset_names' => ['Flags', 'Neon']],
        ]]);

        self::assertSame($this->presetId('Flags'), $this->settingValue(self::controlSettingKey('styles')));
        self::assertSame(['These last-used presets were left out, because they are not here: Neon.'], $summary['skipped']);
    }

    /**
     * @param list<string> $columns
     * @param list<string> $filters
     * @param list<string> $styles
     */
    private function seedPresets(array $columns, array $filters, array $styles): void
    {
        foreach ($columns as $name) {
            $this->ok($this->uiPresetRepository->saveColumnPreset($name, [['key' => 'file.filename']]));
        }
        foreach ($filters as $name) {
            $this->ok($this->uiPresetRepository->saveFilterPreset($name, []));
        }
        foreach ($styles as $name) {
            $this->ok($this->uiPresetRepository->saveStylePreset($name, ['version' => 2, 'styles' => []]));
        }
    }

    // config.json group

    public function testTheConfigGroupIsOptInAndDelegatesToItsOwnSection(): void
    {
        self::assertNotContains(SettingsBundleService::GROUP_CONFIG, SettingsBundleService::defaultGroups());

        $this->configBundleSection->expects(self::once())->method('export')
            ->willReturn(Result::successWithArray(['libraries' => [], 'connections' => []]));

        $bundle = $this->export([SettingsBundleService::GROUP_CONFIG]);

        self::assertArrayHasKey('config', $bundle);
    }

    /**
     * A bundle written before `media_servers` reaches the library save with the key on every
     * path, because the save writes it on every path and an import restarts nothing.
     */
    public function testABundleFromBeforeMediaServersIsMigratedBeforeItsLibrariesAreSaved(): void
    {
        $this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex_main', 'Plex', 'plex')");
        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES (1, '/media/tv/Show/e1.mkv', 'e1.mkv', 'mkv', 1, 1, '2026-10-01 00:00:00')");
        $this->db->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at)
            VALUES (1, 1, 'plex', '1', '2026-10-01', '2026-10-01')");
        $this->mediaServerConnections = [new Connection('plex_main', 'Plex', 'plex', true, 'localhost', 1, false, '', 'key', '')];

        $forwarded = null;
        $this->configBundleSection->expects(self::once())->method('import')
            ->willReturnCallback(static function (array $section) use (&$forwarded): Result {
                $forwarded = $section['libraries'] ?? null;

                return Result::successWithArray(['libraries' => 1, 'connections' => 0, 'global' => 0]);
            });

        $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'config' => ['libraries' => [
            ['id' => 'tv', 'name' => 'TV', 'paths' => [
                ['path' => '/media/tv', 'media_type' => 'series'],
                ['path' => '/media/anime', 'media_type' => 'series', 'media_servers_disabled' => true],
            ]],
        ]]], [SettingsBundleService::GROUP_CONFIG]);

        self::assertSame([['id' => 'tv', 'name' => 'TV', 'paths' => [
            ['path' => '/media/tv', 'media_type' => 'series', 'media_servers' => ['plex_main']],
            ['path' => '/media/anime', 'media_type' => 'series', 'media_servers' => []],
        ]]], $forwarded);
    }

    /** The import adds the bundle's connections before its libraries, so a path naming one keeps it. */
    public function testABundlePathKeepsAServerTheBundleBringsWithIt(): void
    {
        $forwarded = null;
        $this->configBundleSection->expects(self::once())->method('import')
            ->willReturnCallback(static function (array $section) use (&$forwarded): Result {
                $forwarded = $section['libraries'] ?? null;

                return Result::successWithArray(['libraries' => 1, 'connections' => 1, 'global' => 0]);
            });

        $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'config' => [
            'connections' => [['id' => 'jellyfin_new', 'name' => 'Jellyfin', 'type' => 'jellyfin']],
            'libraries'   => [['id' => 'tv', 'name' => 'TV', 'paths' => [
                ['path' => '/media/tv', 'media_type' => 'series', 'media_server_connection_ids' => ['jellyfin_new']],
            ]]],
        ]], [SettingsBundleService::GROUP_CONFIG]);

        self::assertSame([['id' => 'tv', 'name' => 'TV', 'paths' => [
            ['path' => '/media/tv', 'media_type' => 'series', 'media_servers' => ['jellyfin_new']],
        ]]], $forwarded);
    }

    public function testAnImportedConfigSectionIsForwardedAndCounted(): void
    {
        $this->configBundleSection->expects(self::once())->method('import')
            ->willReturn(Result::successWithArray(['libraries' => 2, 'connections' => 3, 'global' => 4]));

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'config' => ['libraries' => [], 'connections' => []]]);

        self::assertSame(['libraries' => 2, 'connections' => 3, 'global' => 4], $summary['config']);
        self::assertStringContainsString('2 libraries', SettingsBundleService::describeSummary($summary));
        self::assertStringContainsString('3 connections', SettingsBundleService::describeSummary($summary));
    }

    // Task presets

    public function testTaskPresetsRoundTripWithTheirOptions(): void
    {
        $this->ok($this->taskPresetRepository->createPreset('Nightly subs', TaskKeys::of(CleanSubtitleFiles::class), 'desc', ['aggressive' => true]));

        $exported = $this->rows($this->export([SettingsBundleService::GROUP_TASK_PRESETS]), 'task_presets');

        self::assertCount(1, $exported);
        self::assertSame('Nightly subs', $exported[0]['preset_name'] ?? null);
        self::assertSame('desc', $exported[0]['description'] ?? null);
        self::assertSame(['aggressive' => true], $exported[0]['options'] ?? null);
    }

    public function testABuiltInPresetStaysOutOfTheBundle(): void
    {
        $this->ok($this->taskPresetRepository->createPreset('Nightly subs', TaskKeys::of(CleanSubtitleFiles::class), '', []));
        self::assertTrue($this->db->exec("INSERT INTO task_presets (preset_name, task_key, options_json, builtin_key) VALUES ('Standard Fix', 'subtitle-fixer', '{}', 'subtitle-fixer:standard')"));

        $exported = $this->rows($this->export([SettingsBundleService::GROUP_TASK_PRESETS]), 'task_presets');

        self::assertSame(['Nightly subs'], array_column($exported, 'preset_name'));
    }

    public function testAnOlderBundleLeavesTheCopiedTaskDescriptionsOut(): void
    {
        $editTracks = TaskKeys::of(EditTracks::class);
        $scan = TaskKeys::scan('scan');
        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'task_presets' => [
            ['preset_name' => 'Nightly scan', 'task_key' => $scan, 'description' => 'Scan every library for new files.'],
            ['preset_name' => 'English first', 'task_key' => $editTracks, 'description' => 'Moves English audio first.'],
        ]]);

        self::assertSame(2, $summary['task_presets']);
        $descriptions = array_map(static fn(TaskPreset $preset): array => [$preset->presetName, $preset->description], $this->presets());
        self::assertSame([['English first', 'Moves English audio first.'], ['Nightly scan', null]], $descriptions);
    }

    /**
     * A settings file written before seven tasks turned their extra work off by default ran that
     * work wherever it left the option out. Its presets arrive with the option on, and a schedule
     * or trigger of such a task with no preset arrives with the preset schema step V326 gives one,
     * which a second import finds and shares. A current file arrives as it is written.
     */
    public function testAnOlderBundleKeepsTheExtraWorkOfTheTasksWhoseDefaultsTurnedOff(): void
    {
        $check = TaskKeys::of(CheckSubtitleLanguages::class);
        $fix = TaskKeys::of(FixSubtitleFiles::class);
        $older = ['version' => self::BEFORE_TASK_DEFAULTS, 'task_presets' => [
            ['preset_name' => 'Spanish', 'task_key' => $check, 'options' => ['preview_lines' => 3]],
            ['preset_name' => 'No copies', 'task_key' => $check, 'options' => ['backup_to_trash' => false]],
        ], 'schedules' => [
            ['task_key' => $fix] + $this->scheduleRow('Nightly fix'),
            ['task_key' => $check, 'presets' => [['name' => 'No copies']]] + $this->scheduleRow('Nightly check'),
        ], 'triggers' => [
            ['name' => 'Sonarr: Check', 'source' => 'sonarr', 'task_key' => $check, 'presets' => []],
        ]];
        $this->import($older);
        $this->import($older);
        $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'task_presets' => [
            ['preset_name' => 'Current', 'task_key' => $check, 'options' => ['preview_lines' => 3]],
        ], 'schedules' => [
            ['task_key' => $fix] + $this->scheduleRow('Current fix'),
        ]]);

        $presets = [];
        foreach ($this->presets() as $preset) {
            if (in_array($preset->taskKey, [$check, $fix], true) && !$preset->isBuiltIn()) {
                $presets[$preset->presetName . ' / ' . $preset->taskKey] = [$preset->id, $preset->options];
            }
        }
        ksort($presets);
        self::assertSame([
            'Copy Flagged to Trash / ' . $check                => ['backup_to_trash' => true],
            'Current / ' . $check                              => ['preview_lines' => 3],
            'No copies / ' . $check                            => ['backup_to_trash' => false],
            'Spanish / ' . $check                              => ['preview_lines' => 3, 'backup_to_trash' => true],
            'Subtitle Cleaning and Advertisements / ' . $fix   => ['clean_first' => true, 'remove_advertisements' => true],
        ], array_map(static fn(array $preset): array => $preset[1], $presets));

        $schedules = [];
        foreach ($this->schedules() as $schedule) {
            $schedules[$schedule->scheduleName] = $schedule->presetIds;
        }
        self::assertSame([
            'Current fix'   => [],
            'Nightly check' => [$presets['No copies / ' . $check][0]],
            'Nightly fix'   => [$presets['Subtitle Cleaning and Advertisements / ' . $fix][0]],
        ], array_intersect_key($schedules, array_flip(['Current fix', 'Nightly check', 'Nightly fix'])));
        $triggers = $this->triggerRepository->listAll();
        self::assertTrue($triggers->isSuccess());
        self::assertSame(
            [['Sonarr: Check', [$presets['Copy Flagged to Trash / ' . $check][0]]]],
            array_map(static fn(\App\Tasks\Triggers\Trigger $trigger): array => [$trigger->name, $trigger->presetIds], $triggers->getValue()),
        );
    }

    /**
     * A settings file from before Write to Log File decided for a run holds the old default, off,
     * in the presets and schedules of fifteen tasks, and they arrive with it on. Another task's
     * choice and a current file arrive as they are written.
     */
    public function testAnOlderBundleKeepsTheLogFilesOfItsRuns(): void
    {
        $find = TaskKeys::of(\App\Tasks\User\Find\FindMixedResolution::class);
        $fix = TaskKeys::of(FixSubtitleFiles::class);
        $rows = static fn(string $prefix): array => array_map(
            static fn(string $name, string $task): array => ['preset_name' => $prefix . $name, 'task_key' => $task, 'options' => ['write_log_file' => false]],
            ['Find', 'Fix'],
            [$find, $fix],
        );
        $this->import(['version' => 19, 'task_presets' => $rows('Old '), 'schedules' => [['task_key' => $find, 'options' => ['write_log_file' => false]] + $this->scheduleRow('Old nightly')]]);
        $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'task_presets' => $rows('New ')]);

        $held = [];
        foreach ($this->presets() as $preset) {
            $held[$preset->presetName] = $preset->options['write_log_file'] ?? null;
        }
        self::assertSame(['New Find' => false, 'New Fix' => false, 'Old Find' => true, 'Old Fix' => false], array_intersect_key($held, array_flip(['New Find', 'New Fix', 'Old Find', 'Old Fix'])) + []);
        foreach ($this->schedules() as $schedule) {
            if ($schedule->scheduleName === 'Old nightly') {
                self::assertTrue($schedule->options['write_log_file'] ?? null);
            }
        }
    }

    /**
     * A name Tabularr made from a task's name arrives with the task's name here: one a file of
     * this version marks by its kind, and one an older file holds under the task's earlier name,
     * which the import recognizes by its shape. A name a person gave arrives as it is.
     */
    public function testAGeneratedNameArrivesWithTheTaskNameHere(): void
    {
        $split = TaskKeys::of(\App\Tasks\User\Manage\SplitMultiEpisodeFile::class);
        $label = (new \App\Tasks\Execution\TaskRegistry())->labelFor($split);
        $this->import(['version' => SettingsBundleService::BUNDLE_VERSION,
            'task_presets' => [
                ['preset_name' => 'Preset - Split Multi-Episode File - 20261201-080000', 'task_key' => $split, 'options' => []],
                ['preset_name' => 'Preset - An Old Name - 20261202-080000', 'task_key' => $split, 'options' => [], 'name_kind' => 'preset', 'name_prefix' => 'Preset - ', 'name_suffix' => ' - 20261202-080000'],
                ['preset_name' => 'Preset - Split Multi-Episode File - mine', 'task_key' => $split, 'options' => []],
            ],
            'triggers' => [
                ['name' => 'Sonarr: Split Multi-Episode File 2', 'source' => 'sonarr', 'task_key' => $split, 'presets' => []],
                ['name' => 'Sonarr: An Old Name', 'source' => 'sonarr', 'task_key' => $split, 'presets' => [], 'name_kind' => 'trigger', 'name_prefix' => 'Sonarr: ', 'name_suffix' => ''],
            ],
        ]);

        $names = array_map(static fn($preset): string => $preset->presetName . '|' . ($preset->generatedName?->kind->value ?? ''), $this->presets());
        sort($names);
        $expected = ['Preset - ' . $label . ' - 20261201-080000|preset', 'Preset - ' . $label . ' - 20261202-080000|preset', 'Preset - Split Multi-Episode File - mine|'];
        sort($expected);
        self::assertSame($expected, $names);
        $triggers = $this->triggerRepository->listAll();
        self::assertTrue($triggers->isSuccess(), $triggers->getMessage());
        $triggerNames = array_map(static fn($trigger): string => $trigger->name . '|' . ($trigger->generatedName?->kind->value ?? ''), $triggers->getValue());
        sort($triggerNames);
        $expectedTriggers = ['Sonarr: ' . $label . '|trigger', 'Sonarr: ' . $label . ' 2|trigger'];
        sort($expectedTriggers);
        self::assertSame($expectedTriggers, $triggerNames);

        $bundle = $this->export([SettingsBundleService::GROUP_TASK_PRESETS, SettingsBundleService::GROUP_TRIGGERS]);
        foreach ([...$this->rows($bundle, 'task_presets'), ...$this->rows($bundle, 'triggers')] as $row) {
            self::assertIsArray($row);
            self::assertSame(0, $row['options_version'] ?? null);
        }
    }

    /**
     * A settings file from before Finished Output holds the Auto-accept Output switch in its
     * setting, presets, and schedules, and each arrives as Finished Output, on as Install and off
     * as Always Wait.
     */
    public function testAnOlderBundleArrivesWithFinishedOutput(): void
    {
        $split = TaskKeys::of(\App\Tasks\User\Manage\SplitMultiEpisodeFile::class);
        $this->import(['version' => 20,
            'settings' => [['key' => 'tasks.default_auto_accept', 'value' => '0']],
            'task_presets' => [['preset_name' => 'Old Split', 'task_key' => $split, 'options' => ['auto_accept' => true]]],
            'schedules' => [['task_key' => $split, 'options' => ['auto_accept' => false]] + $this->scheduleRow('Old split')],
        ]);

        self::assertSame('always-wait', $this->settingValue('tasks.default_finished_output'));
        self::assertSame('', $this->settingValue('tasks.default_auto_accept'));
        $held = [];
        foreach ($this->presets() as $preset) {
            $held[$preset->presetName] = $preset->options;
        }
        self::assertSame(['finished_output' => 'install'], $held['Old Split'] ?? null);
        $found = false;
        foreach ($this->schedules() as $schedule) {
            if ($schedule->scheduleName === 'Old split') {
                $found = true;
                self::assertSame(['finished_output' => 'always-wait'], $schedule->options);
            }
        }
        self::assertTrue($found);
    }

    /** A bundle from before the rescan tasks and options were joined keeps what each row asked. */
    public function testAnOlderBundleArrivesWithOneRescanTaskAndOneRescanOption(): void
    {
        $rescan = TaskKeys::of(AskConnectionsToRescan::class);
        $editTracks = TaskKeys::of(EditTracks::class);
        $summary = $this->import(['version' => 12, 'task_presets' => [
            ['preset_name' => 'Servers', 'task_key' => '3cde026f', 'options' => ['delay' => 2]],
            ['preset_name' => 'Tracks', 'task_key' => $editTracks, 'options' => ['update_media_manager' => false, 'notify_media_servers' => true]],
        ], 'schedules' => [
            ['schedule_name' => 'Nightly rescan', 'task_key' => '3cde026f', 'options' => []] + $this->scheduleRow('Nightly rescan'),
        ]]);

        self::assertSame(2, $summary['task_presets']);
        $presets = array_map(static fn(TaskPreset $preset): array => [$preset->presetName, $preset->taskKey, $preset->options], $this->presets());
        self::assertSame([
            ['Servers', $rescan, ['delay_seconds' => 2, 'ask_media_managers' => false]],
            ['Tracks', $editTracks, ['ask_connections_to_rescan' => true]],
        ], $presets);
        $schedule = $this->schedules()[0];
        self::assertSame([$rescan, ['ask_media_managers' => false]], [$schedule->taskKey, $schedule->options]);
    }

    /** A bundle from before the option keys were renamed arrives with every option under its new key. */
    public function testAnOlderBundleArrivesWithTheNewOptionKeys(): void
    {
        $split = TaskKeys::of(\App\Tasks\User\Manage\SplitMultiEpisodeFile::class);
        $aac = TaskKeys::of(\App\Tasks\User\Audio\FixIncompatibleAac::class);
        $summary = $this->import(['version' => 16, 'task_presets' => [
            ['preset_name' => 'Unconfirmed', 'task_key' => $split, 'options' => ['force' => true, 'include_exts' => ['mkv'], 'rename' => false]],
            ['preset_name' => 'Loud', 'task_key' => $aac, 'options' => ['audio_bitrate' => '640k', 'force' => true]],
        ], 'schedules' => [
            ['options' => ['delay' => 4, 'logging' => false]] + $this->scheduleRow('Nightly scan'),
        ]]);

        self::assertSame(2, $summary['task_presets']);
        $presets = array_map(static fn(TaskPreset $preset): array => [$preset->presetName, $preset->options], $this->presets());
        self::assertSame([
            ['Loud', ['audio_bitrate_kbps' => 640]],
            ['Unconfirmed', ['allow_unconfirmed_cuts' => true, 'include_extensions' => ['mkv'], 'update_version_tag' => false]],
        ], $presets);
        self::assertSame(['delay_seconds' => 4, 'write_log_file' => false], $this->schedules()[0]->options);
    }

    public function testACurrentBundleKeepsTheDescriptionsAPersonWrote(): void
    {
        $this->ok($this->taskPresetRepository->createPreset('Nightly scan', TaskKeys::scan('scan'), 'Runs after the backup.', []));
        $bundle = $this->export([SettingsBundleService::GROUP_TASK_PRESETS]);
        $this->ok($this->taskPresetRepository->deletePreset($this->presets()[0]->id));

        $this->import($bundle);

        self::assertSame('Runs after the backup.', $this->presets()[0]->description);
    }

    /**
     * The defect that made this class necessary. Version 1 had two spellings for the task
     * presets. `presets` from the JSON API, `schedules` from the HTMX partial. And the
     * importer read only one of them, so half the bundles produced by this very app lost
     * every preset on import without a word.
     *
     */
    #[DataProvider('legacyPresetKeys')]
    public function testAVersion1BundleIsReadUnderEitherOfItsTwoSpellings(string $key): void
    {
        $summary = $this->import([
            'version' => 1,
            $key      => [
                ['preset_name' => 'Legacy preset', 'task_id' => 'fix-subtitle-files', 'options' => ['x' => 1]],
            ],
        ]);

        self::assertSame(1, $summary['task_presets']);
        self::assertSame(['Legacy preset'], $this->presetNames());
    }

    /** @return array<string, array{0: string}> */
    public static function legacyPresetKeys(): array
    {
        return ['JSON API spelling' => ['presets'], 'HTMX partial spelling' => ['schedules']];
    }

    /**
     * The flip side: in a version 2 bundle `schedules` means schedules. Reading it as task
     * presets would be the same bug wearing the other hat.
     */
    public function testAVersion2BundleDoesNotMistakeItsSchedulesForTaskPresets(): void
    {
        $summary = $this->import([
            'version'   => 2,
            'schedules' => [$this->versionTwoScheduleRow('Nightly scan', 'system-library-scan')],
        ]);

        self::assertSame(0, $summary['task_presets']);
        self::assertSame(1, $summary['schedules']);
        self::assertSame([], $this->presetNames());
    }

    /**
     * A version 2 bundle names tasks by id. Import reads each id as the key it became, a task
     * renamed since as its successor, and skips a row whose task is gone, saying so.
     */
    public function testAVersion2BundleNamesItsTasksByTheKeysTheirIdsBecame(): void
    {
        $summary = $this->import([
            'version'      => 2,
            'task_presets' => [
                ['preset_name' => 'Renamed', 'task_id' => 'clean-subtitles', 'options' => []],
                ['preset_name' => 'Gone', 'task_id' => 'no-such-task', 'options' => []],
            ],
            'schedules' => [
                $this->versionTwoScheduleRow('Nightly scan', 'system-library-scan'),
                $this->versionTwoScheduleRow('Nightly sync', 'system-plex-sync'),
                $this->versionTwoScheduleRow('Retired', 'system-task-prune'),
            ],
        ]);

        self::assertSame(['Renamed'], $this->presetNames());
        self::assertSame(TaskKeys::of(CleanSubtitleFiles::class), $this->presets()[0]->taskKey);
        self::assertSame(
            ['Nightly scan' => TaskKeys::scan('scan'), 'Nightly sync' => TaskKeys::sync('plex')],
            array_column(array_map(static fn(Schedule $schedule): array => [$schedule->scheduleName, $schedule->taskKey], $this->schedules()), 1, 0),
        );
        self::assertContains('Task preset "Gone" was skipped, because its task does not exist in this version.', $summary['skipped']);
        self::assertContains('Schedule "Retired" was skipped, because its task does not exist in this version.', $summary['skipped']);
    }

    /** A current bundle carries keys and never reads a leftover id field. */
    public function testACurrentBundleReadsItsTaskKeys(): void
    {
        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'schedules' => [
            $this->scheduleRow('Nightly scan') + ['task_id' => 'system-plex-sync'],
        ]]);

        self::assertSame(1, $summary['schedules']);
        self::assertSame(TaskKeys::scan('scan'), $this->schedules()[0]->taskKey);
    }

    public function testABundleFromANewerAppIsRefusedRatherThanPartiallyApplied(): void
    {
        $result = $this->service->importBundle(['version' => 99, 'settings' => [
            ['key' => 'ui.bulk_rename_confirm_threshold', 'value' => '10', 'value_type' => 'int', 'category' => 'media'],
        ]]);

        self::assertTrue($result->isFailure());
        self::assertSame('', $this->settingValue('ui.bulk_rename_confirm_threshold'), 'Nothing may be written from a format we cannot read.');
    }

    /** A downloaded API envelope keeps the older format's preset spelling. */
    public function testAnOlderApiEnvelopeImportsItsPresets(): void
    {
        $summary = $this->import(['ok' => true, 'data' => [
            'version' => 1,
            'presets' => [['preset_name' => 'Envelope preset', 'task_id' => 'fix-subtitle-files', 'options' => ['x' => 7]]],
        ]]);

        self::assertSame([1, ['Envelope preset']], [$summary['task_presets'], $this->presetNames()]);
    }

    /** A newer enveloped format cannot write its settings or config group. */
    public function testANewerApiEnvelopeLeavesBothStoresUntouched(): void
    {
        $before = file_get_contents($this->configPath);
        $this->configBundleSection->expects(self::never())->method('import');
        $result = $this->service->importBundle(['ok' => true, 'data' => [
            'version' => SettingsBundleService::BUNDLE_VERSION + 1,
            'settings' => [['key' => 'ui.show_advanced_settings', 'value' => '1']],
            'config' => ['global' => ['skip_hidden' => false]],
        ]]);

        self::assertSame([true, '', $before], [
            $result->isFailure(), $this->settingValue('ui.show_advanced_settings'), file_get_contents($this->configPath),
        ]);
    }

    /** A config failure stops preference writes and preserves its cause. */
    /** Every title's merged values follow these settings, so the next scan merges them, and only when one moved. */
    public function testAnImportThatMovesASettingTheMergeFollowsOwesAMerge(): void
    {
        $owed = function (string $key, string $value): int {
            $this->db->exec("DELETE FROM scan_owed_work_items WHERE reason = 'canonical-merge'");
            $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'settings' => [['key' => $key, 'value' => $value]]]);

            return (int) $this->db->querySingle("SELECT COUNT(*) FROM scan_owed_work_items WHERE reason = 'canonical-merge'");
        };

        self::assertSame(0, $owed('ui.show_advanced_settings', '1'));
        self::assertSame(1, $owed('metadata.use_original_title', '1'));
        self::assertSame(0, $owed('metadata.use_original_title', '1'));
        self::assertSame(1, $owed('metadata.source_precedence', '["plex","servarr"]'));
        self::assertSame(0, $owed('metadata.source_precedence', '["plex","servarr"]'));
    }

    public function testAConfigImportFailureStopsTheFollowingSettingsGroup(): void
    {
        $this->configBundleSection->expects(self::once())->method('import')
            ->willReturn(Result::fileSystemFailure('replacement config cannot be written'));
        $result = $this->service->importBundle([
            'version' => SettingsBundleService::BUNDLE_VERSION,
            'config' => ['global' => ['skip_hidden' => false]],
            'settings' => [['key' => 'ui.show_advanced_settings', 'value' => '1']],
        ]);

        self::assertSame([true, 'replacement config cannot be written. Nothing was applied before that. Libraries & Connections may be applied in part, and nothing after it was.', ''], [
            $result->isFailure(), $result->getMessage(), $this->settingValue('ui.show_advanced_settings'),
        ]);
    }

    /** A failed import names what it applied before it stopped, with the counts. */
    public function testAFailedImportSaysWhichPartsItApplied(): void
    {
        $this->db->exec('DROP TABLE schedules');
        $this->configBundleSection->method('import')->willReturn(Result::successWithArray([
            'libraries' => 2, 'connections' => 1, 'global' => 0, 'missing_paths' => [], 'keys_needed' => [],
        ]));

        $result = $this->service->importBundle([
            'version'   => SettingsBundleService::BUNDLE_VERSION,
            'config'    => ['libraries' => [], 'connections' => []],
            'settings'  => [['key' => 'ui.show_advanced_settings', 'value' => '1']],
            'schedules' => [$this->scheduleRow('Nightly scan')],
            'triggers'  => [],
        ]);

        self::assertTrue($result->isFailure());
        self::assertStringEndsWith(
            '. Applied before that: 1 setting, 2 libraries, and 1 connection. Schedules may be applied in part, and nothing after it was.',
            $result->getMessage(),
        );
        self::assertSame('1', $this->settingValue('ui.show_advanced_settings'));
    }

    /** A config.json part that fails partway names its own rows that landed. */
    public function testAFailedConfigPartNamesTheRowsThatLanded(): void
    {
        $this->configBundleSection->method('import')->willReturnCallback(static function (array $section, array &$skipped, ?array &$summary): Result {
            $summary = ['libraries' => 0, 'connections' => 3, 'global' => 0, 'missing_paths' => [], 'keys_needed' => []];

            return Result::invalidArgumentFailure('Libraries could not be saved: no name.');
        });

        $result = $this->service->importBundle(['version' => SettingsBundleService::BUNDLE_VERSION, 'config' => ['libraries' => []]]);

        self::assertTrue($result->isFailure());
        self::assertSame(
            'Libraries could not be saved: no name. Applied before that: 3 connections. Libraries & Connections may be applied in part, and nothing after it was.',
            $result->getMessage(),
        );
    }

    // Schedules

    /**
     * The headline bug: "Export Settings + Schedules" never read the `schedules` table.
     */
    public function testUserSchedulesRoundTripIncludingCadenceAndTargetPaths(): void
    {
        $this->ok($this->scheduleRepository->insertUserSchedule(
            'Nightly scan',
            TaskKeys::scan('scan'),
            [],
            ['scan_depth' => 4],
            ['/media/movies'],
            new ScheduleCadence(3, ScheduleCadence::UNIT_DAYS, '01:30'),
            true,
            '2026-01-01 01:30:00',
        ));

        $exported = $this->rows($this->export([SettingsBundleService::GROUP_SCHEDULES]), 'schedules');
        self::assertCount(1, $exported);

        self::assertSame('Nightly scan', $exported[0]['schedule_name'] ?? null);
        self::assertSame(3, $exported[0]['interval_value'] ?? null);
        self::assertSame('days', $exported[0]['interval_unit'] ?? null);
        self::assertSame(['scan_depth' => 4], $exported[0]['options'] ?? null);
        self::assertSame('01:30', $exported[0]['anchor_time'] ?? null);
        self::assertSame(['/media/movies'], $exported[0]['target_paths'] ?? null);

        // Run history belongs to the installation that ran it, not to the configuration.
        self::assertArrayNotHasKey('next_due_at', $exported[0]);
        self::assertArrayNotHasKey('last_run_at', $exported[0]);
        self::assertArrayNotHasKey('last_job_id', $exported[0]);
    }

    public function testImportingAScheduleTwiceUpdatesItByNameInsteadOfDuplicatingIt(): void
    {
        $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'schedules' => [$this->scheduleRow('Nightly scan', 3)]]);
        $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'schedules' => [$this->scheduleRow('Nightly scan', 7)]]);

        $schedules = $this->schedules();
        self::assertCount(1, $schedules, 'Name is the identity a schedule carries across installations.');
        self::assertSame(7, $schedules[0]->intervalValue);
    }

    /**
     * `schedule_task_presets` links by AUTOINCREMENT id, which means nothing on the machine
     * a bundle lands on. The portable id and the name are what survive the trip.
     */
    public function testSchedulePresetLinksTravelByReferenceAndAreRelinkedOnImport(): void
    {
        $this->ok($this->taskPresetRepository->createPreset('Fix subs', TaskKeys::of(CleanSubtitleFiles::class)));
        $presetId = $this->presets()[0]->id;
        $uid = $this->presets()[0]->uid;
        $this->ok($this->scheduleRepository->insertUserSchedule(
            'Nightly subs',
            TaskKeys::of(CleanSubtitleFiles::class),
            [$presetId],
            [],
            [],
            new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS, null),
            true,
            '2026-01-01 00:00:00',
        ));

        $bundle = $this->export([SettingsBundleService::GROUP_TASK_PRESETS, SettingsBundleService::GROUP_SCHEDULES]);
        self::assertSame([['uid' => $uid, 'name' => 'Fix subs']], $this->rows($bundle, 'schedules')[0]['presets'] ?? null);

        // Land it on an installation whose preset ids differ: two decoy presets take the
        // low ids, so a bundle that carried the raw id would link to the wrong task.
        $this->resetDatabase();
        $this->ok($this->taskPresetRepository->createPreset('Decoy A', TaskKeys::of(EditTracks::class)));
        $this->ok($this->taskPresetRepository->createPreset('Decoy B', TaskKeys::of(EditTracks::class)));
        $this->import($bundle);

        $schedules = $this->schedules();
        self::assertCount(1, $schedules);
        $relinked = $this->taskPresetRepository->getById($schedules[0]->presetIds[0] ?? 0);
        self::assertTrue($relinked->isSuccess(), 'The schedule must point at a preset that exists.');
        /** @var TaskPreset $preset */
        $preset = $relinked->getValue();
        self::assertSame('Fix subs', $preset->presetName, 'The link must follow the name, not the old row id.');
    }

    /** Without its preset it would run on the task's defaults, which can cover every library. */
    public function testAScheduleNamingAnUnknownPresetIsSkippedAndReported(): void
    {
        $row = $this->scheduleRow('Nightly subs');
        $row['presets'] = [['uid' => str_repeat('ab', 16), 'name' => 'Preset this install has never heard of']];

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'schedules' => [$row]]);

        self::assertSame([0, []], [$summary['schedules'], $this->schedules()]);
        self::assertSame(['Schedule "Nightly subs" was skipped. Its preset "Preset this install has never heard of" of Library Scan does not exist here.'], $summary['skipped']);
    }

    /**
     * A system schedule is created by the seeder, from code. A bundle may adjust the cadence
     * of one that exists here, and may not invent one that does not. A row pointing at a
     * task this installation does not register could never run.
     */
    public function testASystemScheduleTakesOnlyItsCadenceAndIsNeverCreatedByABundle(): void
    {
        $this->ok($this->scheduleRepository->insertSystemSchedule(
            'database-backup',
            'Back Up Database',
            TaskKeys::of(BackUpDatabaseSystemTask::class),
            [],
            new ScheduleCadence(3, ScheduleCadence::UNIT_DAYS, '01:00'),
            '2026-01-01 01:00:00',
        ));

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'schedules' => [
            [
                'schedule_name'  => 'Renamed by the other install',
                'kind'           => 'system',
                'system_key'     => 'database-backup',
                'task_key'        => 'ffffff01',
                'interval_value' => 9,
                'interval_unit'  => 'hours',
                'anchor_time'    => '04:00',
                'enabled'        => false,
            ],
            [
                'schedule_name'  => 'A built-in this install does not have',
                'kind'           => 'system',
                'system_key'     => 'not-seeded-here',
                'task_key'        => 'ffffff02',
                'interval_value' => 1,
                'interval_unit'  => 'days',
                'enabled'        => true,
            ],
        ]]);

        $schedules = $this->schedules();
        self::assertCount(1, $schedules, 'An unseeded system_key must not become a row.');

        $backup = $schedules[0];
        self::assertSame(9, $backup->intervalValue, 'Cadence is the users to carry…');
        self::assertSame('hours', $backup->intervalUnit);
        self::assertFalse($backup->enabled);
        // …and identity is not.
        self::assertSame('Back Up Database', $backup->scheduleName);
        self::assertSame(TaskKeys::of(BackUpDatabaseSystemTask::class), $backup->taskKey);
        self::assertSame(1, $summary['schedules']);
        self::assertNotSame([], $summary['skipped']);
    }

    /**
     * A connection's own tag sync schedule is keyed by this installation's connection id, so
     * it travels in the Title Tags group by the connection's config key instead. Here, key
     * `title-tag-sync:1` names whatever connection 1 is, which is another app elsewhere.
     */
    public function testAConnectionsTagSyncScheduleTravelsWithItsSyncSettingsNotHere(): void
    {
        $this->ok($this->scheduleRepository->insertSystemSchedule(
            'title-tag-sync:1',
            'Sync Title Tags: Sonarr Main',
            TaskKeys::of(SyncTitleTagsSystemTask::class),
            ['connection_ids' => [1]],
            new ScheduleCadence(6, ScheduleCadence::UNIT_HOURS),
            '2026-01-01 06:00:00',
        ));

        self::assertSame([], $this->rows($this->export([SettingsBundleService::GROUP_SCHEDULES]), 'schedules'));

        $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'schedules' => [[
            'schedule_name'  => 'Sync Title Tags: Radarr Elsewhere',
            'kind'           => 'system',
            'system_key'     => 'title-tag-sync:1',
            'task_key'        => TaskKeys::of(SyncTitleTagsSystemTask::class),
            'interval_value' => 15,
            'interval_unit'  => 'minutes',
            'enabled'        => false,
        ]]]);

        $kept = $this->schedules();
        self::assertCount(1, $kept);
        self::assertSame(6, $kept[0]->intervalValue);
        self::assertSame('hours', $kept[0]->intervalUnit);
        self::assertTrue($kept[0]->enabled);
    }

    public function testADatabaseErrorDuringSystemScheduleLookupFailsTheImportInsteadOfCountingAsUnknown(): void
    {
        // With the table gone, the schedules cannot be read at all. The same
        // shape as a locked or corrupt file. That is not "this install does not seed that
        // key", and it must not be reported as one: the import has to fail loudly rather
        // than succeed with a footnote saying the schedule was skipped.
        $this->db->exec('DROP TABLE schedules');

        $result = $this->service->importBundle(['version' => SettingsBundleService::BUNDLE_VERSION, 'schedules' => [
            [
                'schedule_name'  => 'Backups',
                'kind'           => 'system',
                'system_key'     => 'database-backup',
                'interval_value' => 1,
                'interval_unit'  => 'days',
                'enabled'        => true,
            ],
        ]]);

        self::assertTrue($result->isFailure(), 'A lookup error must fail the import, not masquerade as an unseeded key.');
        self::assertStringContainsString('Schedules could not be read', $result->getMessage());
    }

    public function testAnImportedScheduleGetsAFreshNextDueDateRatherThanAStaleOne(): void
    {
        $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'schedules' => [$this->scheduleRow('Nightly scan')]]);

        // A next_due_at copied from the source installation would be long past, making the
        // schedule fire the moment it lands.
        self::assertGreaterThan(gmdate('Y-m-d H:i:s'), $this->schedules()[0]->nextDueAt);
    }

    // UI presets

    public function testUserPresetsRoundTripAndSystemPresetsAreLeftAlone(): void
    {
        $this->uiPresetRepository->seedSystemPresetsIfMissing('column');
        $this->ok($this->uiPresetRepository->saveColumnPreset('My columns', [['key' => 'file.filename']]));

        $bundle = $this->export([SettingsBundleService::GROUP_UI_PRESETS]);

        self::assertSame(
            ['My columns'],
            array_column($this->rows($bundle, 'ui_presets'), 'name'),
            'A seeded built-in belongs to the receiving install, not the bundle.',
        );

        $this->resetDatabase();
        $this->uiPresetRepository->seedSystemPresetsIfMissing('column');
        $summary = $this->import($bundle);

        self::assertSame(1, $summary['ui_presets']);
        $imported = $this->columnPresetNamed('My columns');
        self::assertNotNull($imported);
        self::assertFalse($imported->isSystem);
        self::assertSame(['file.filename'], array_column($imported->config, 'key'));
    }

    /** A hidden preset was made by the user, so a bundle carries it, and it arrives hidden. */
    public function testAHiddenPresetTravelsAndArrivesHidden(): void
    {
        $this->ok($this->uiPresetRepository->saveColumnPreset('Shown columns', [['key' => 'file.filename']]));
        $this->ok($this->uiPresetRepository->saveColumnPreset('Hidden columns', [['key' => 'file.filename']]));
        $this->ok($this->uiPresetRepository->setColumnPresetHidden($this->presetId('Hidden columns'), true));
        $this->ok($this->uiPresetRepository->saveRenamePreset('Renamer', []));

        $bundle = $this->export([SettingsBundleService::GROUP_UI_PRESETS]);
        self::assertSame(
            ['Hidden columns' => true, 'Shown columns' => false, 'Renamer' => null],
            array_column(array_map(
                static fn(array $row): array => ['name' => Cast::toString($row['name'] ?? ''), 'hidden' => $row['hidden'] ?? null],
                $this->rows($bundle, 'ui_presets'),
            ), 'hidden', 'name'),
        );

        // The receiving install shows the one and hides the other, and the bundle decides both.
        $this->resetDatabase();
        $this->ok($this->uiPresetRepository->saveColumnPreset('Hidden columns', [['key' => 'file.filename']]));
        $this->ok($this->uiPresetRepository->saveColumnPreset('Shown columns', [['key' => 'file.filename']]));
        $this->ok($this->uiPresetRepository->setColumnPresetHidden($this->presetId('Shown columns'), true));
        $this->import($bundle);

        self::assertTrue($this->columnPresetNamed('Hidden columns')?->isHidden);
        self::assertFalse($this->columnPresetNamed('Shown columns')?->isHidden);
    }

    /** The table can be showing a hidden preset, so a remembered one travels by name like any other. */
    public function testARememberedHiddenPresetTravelsByName(): void
    {
        $key = self::controlSettingKey('column_preset');
        $this->ok($this->uiPresetRepository->saveColumnPreset('Wide', [['key' => 'file.filename']]));
        $this->ok($this->uiPresetRepository->setColumnPresetHidden($this->presetId('Wide'), true));
        $this->ok($this->appSettingsRepository->upsertRaw($key, $this->presetId('Wide')));
        $bundle = $this->export([SettingsBundleService::GROUP_SETTINGS, SettingsBundleService::GROUP_UI_PRESETS]);

        $this->resetDatabase();
        $this->ok($this->uiPresetRepository->saveColumnPreset('Decoy', [['key' => 'file.filename']]));
        $this->import($bundle);

        self::assertSame($this->presetId('Wide'), $this->settingValue($key));
        self::assertTrue($this->columnPresetNamed('Wide')?->isHidden);
    }

    public function testImportingTheSamePresetTwiceUpdatesItInPlace(): void
    {
        $this->ok($this->uiPresetRepository->saveColumnPreset('My columns', [['key' => 'file.filename']]));
        $bundle = $this->export([SettingsBundleService::GROUP_UI_PRESETS]);

        $this->import($bundle);
        $this->import($bundle);

        $named = array_filter($this->columnPresets(), static fn(UiPreset $p): bool => $p->name === 'My columns');
        self::assertCount(1, $named, 'Upsert by (type, name) — not a new row each time.');
    }

    /**
     * A settings import still replaces a saved preset of the same name, which a restore needs, and
     * its report names each preset it replaced, so a person who imports another person's file
     * sees which of their own presets changed. A preset the file adds is not named.
     */
    public function testTheReportNamesEachSavedPresetTheImportReplaced(): void
    {
        $this->ok($this->uiPresetRepository->saveColumnPreset('My columns', [['key' => 'file.filename']]));
        $this->ok($this->uiPresetRepository->saveFilterPreset('Big files', []));

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'ui_presets' => [
            ['type' => 'column', 'name' => 'my columns', 'config' => [['key' => 'file.file_size']]],
            ['type' => 'column', 'name' => 'New columns', 'config' => [['key' => 'file.filename']]],
            ['type' => 'filter', 'name' => 'Big files', 'config' => ['rules' => [], 'additional_files' => 'title']],
        ]]);

        self::assertSame(3, $summary['ui_presets']);
        $outcome = SettingsBundleService::outcomeOf($summary, []);
        self::assertSame(['Column preset "my columns"', 'Filter preset "Big files"'], $outcome->replacedPresets);
        self::assertTrue($outcome->needsAttention());
        $replaced = $this->columnPresetNamed('my columns')->config ?? [];
        self::assertSame('file.file_size', is_array($replaced[0] ?? null) ? $replaced[0]['key'] ?? null : null);
    }

    /**
     * A task preset the import replaced is named beside the saved presets, by its name here and
     * its task. One matched on the id it shares with the file keeps its own name, so the report
     * also says what the file calls it. A task preset the file adds is not named.
     */
    public function testTheReportNamesEachTaskPresetTheImportReplaced(): void
    {
        $scan = TaskKeys::scan('scan');
        $this->ok($this->taskPresetRepository->createPreset('Nightly', $scan, '', ['deep' => true]));
        $kept = $this->taskPresetRepository->createPreset('Deep first', $scan, '', ['deep' => true]);
        self::assertTrue($kept->isSuccess());
        $uid = $this->taskPresetRepository->getById((int) $kept->getValue())->getValue()->uid;

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'task_presets' => [
            ['preset_name' => 'NIGHTLY', 'task_key' => $scan, 'options' => ['deep' => false]],
            ['preset_name' => 'Shallow first', 'task_key' => $scan, 'uid' => $uid, 'options' => ['deep' => false]],
            ['preset_name' => 'Weekly', 'task_key' => $scan, 'options' => []],
        ]]);

        self::assertSame(3, $summary['task_presets']);
        $outcome = SettingsBundleService::outcomeOf($summary, []);
        self::assertSame([
            'Task preset "Nightly" of ' . (new \App\Tasks\Execution\TaskRegistry())->labelFor($scan),
            'Task preset "Deep first" of ' . (new \App\Tasks\Execution\TaskRegistry())->labelFor($scan) . ', which the file calls "Shallow first"',
        ], $outcome->replacedPresets);
        self::assertTrue($outcome->needsAttention());
    }

    /**
     * A person who imports their own export replaces each preset with a copy of itself, so
     * Import Complete names only a preset whose options, description, or saved settings the
     * file changes. A task preset the file only calls by another name keeps its name here and
     * changes nothing either.
     */
    public function testTheReportNamesOnlyThePresetsTheFileChanges(): void
    {
        $scan = TaskKeys::scan('scan');
        $editTracks = TaskKeys::of(EditTracks::class);
        $this->ok($this->taskPresetRepository->createPreset('Nightly', $scan, 'Every night', ['deep' => true]));
        $this->ok($this->taskPresetRepository->createPreset('Weekly', $scan, 'Every week', ['deep' => true]));
        $kept = $this->taskPresetRepository->createPreset('English first', $editTracks, '', []);
        self::assertTrue($kept->isSuccess());
        $uid = $this->taskPresetRepository->getById((int) $kept->getValue())->getValue()->uid;
        $this->ok($this->uiPresetRepository->saveColumnPreset('My columns', [['key' => 'file.filename']]));
        $this->ok($this->uiPresetRepository->saveColumnPreset('Wide columns', [['key' => 'file.filename']]));

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'preset_descriptions_written' => true, 'task_presets' => [
            ['preset_name' => 'Nightly', 'task_key' => $scan, 'description' => 'Every night', 'options' => ['deep' => true]],
            ['preset_name' => 'Weekly', 'task_key' => $scan, 'description' => 'Every Sunday', 'options' => ['deep' => true]],
            ['preset_name' => 'English audio first', 'task_key' => $editTracks, 'uid' => $uid, 'options' => []],
        ], 'ui_presets' => [
            ['type' => 'column', 'name' => 'My columns', 'config' => [['key' => 'file.filename']]],
            ['type' => 'column', 'name' => 'Wide columns', 'config' => [['key' => 'file.file_size']]],
        ]]);

        self::assertSame(3, $summary['task_presets']);
        self::assertSame([
            'Column preset "Wide columns"',
            'Task preset "Weekly" of ' . (new \App\Tasks\Execution\TaskRegistry())->labelFor($scan),
        ], SettingsBundleService::outcomeOf($summary, [])->replacedPresets);
    }

    /**
     * A saved preset whose only change is its description is named under Presets Replaced, as a
     * task preset is, because a person sees the description in every preset menu. A file that holds
     * the same description, or none at all, which keeps the stored one, changes nothing.
     */
    public function testASavedPresetWhoseDescriptionTheFileChangesIsNamed(): void
    {
        $this->ok($this->uiPresetRepository->saveColumnPreset('Described', [['key' => 'file.filename']], description: 'Names first.'));
        $this->ok($this->uiPresetRepository->saveColumnPreset('Same words', [['key' => 'file.filename']], description: 'Names first.'));
        $this->ok($this->uiPresetRepository->saveColumnPreset('No words in the file', [['key' => 'file.filename']], description: 'Names first.'));
        $this->ok($this->uiPresetRepository->saveRenamePreset('Dots', ['find' => '.', 'replace_with' => ' '], description: 'Dots to spaces.'));

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'ui_presets' => [
            ['type' => 'column', 'name' => 'Described', 'description' => 'Names, then sizes.', 'config' => [['key' => 'file.filename']]],
            ['type' => 'column', 'name' => 'Same words', 'description' => 'Names first.', 'config' => [['key' => 'file.filename']]],
            ['type' => 'column', 'name' => 'No words in the file', 'config' => [['key' => 'file.filename']]],
            ['type' => 'rename', 'name' => 'Dots', 'description' => 'Dots and underscores to spaces.', 'config' => ['mode' => 'current_name', 'template' => '', 'rules' => ['find' => '.', 'replace_with' => ' ']]],
        ]]);

        self::assertSame(
            ['Column preset "Described"', 'Rename preset "Dots"'],
            SettingsBundleService::outcomeOf($summary, [])->replacedPresets,
        );
    }

    /**
     * A style preset saved before a field had a default reads the same with that default, so a
     * copy of it that holds the default changes nothing a person sees and is not named either.
     */
    public function testAStylePresetThatOnlyGainsADefaultIsNotNamed(): void
    {
        $style = static fn(bool $withDefault): array => ['version' => 2, 'styles' => [[
            'id' => 'style_genres', 'enabled' => true, 'columns' => [['source' => 'title', 'field' => 'genres']], 'operator' => 'eq', 'values' => ['Action'], 'when' => [],
            'decoration' => ['icon' => '', 'iconColor' => '', 'borderColor' => 'style-red', 'fillColor' => '', 'textColor' => '', 'iconOnly' => false] + ($withDefault ? ['fillSoft' => false] : []),
        ]]];
        $this->db->exec("INSERT INTO ui_presets (kind, name, is_system, config_json) VALUES ('style', 'Genres', 0, '" . json_encode($style(false), JSON_THROW_ON_ERROR) . "')");

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'ui_presets' => [
            ['type' => 'style', 'name' => 'Genres', 'config' => $style(true)],
        ]]);

        self::assertSame(1, $summary['ui_presets']);
        self::assertSame([], SettingsBundleService::outcomeOf($summary, [])->replacedPresets);
    }

    /**
     * A file exported before Add Locking Tags became Add Release Group Tags and Add Streaming
     * Service Tags is split at import as schema step 254 splits the stored rows, so no list of
     * streaming services is lost, and Import Complete says what became of each preset, schedule,
     * and trigger. A preset whose Add Release Group Tags switch was off only removed duplicate
     * tags, so every schedule and trigger of Add Release Group Tags that uses it is turned off
     * with a sentence on its row, a row here that was on among them.
     */
    public function testAFileFromBeforeTheSplitOfAddLockingTagsIsSplitAtImport(): void
    {
        $groups = TaskKeys::of(\App\Tasks\User\Manage\AddReleaseGroupTags::class);
        $services = TaskKeys::of(\App\Tasks\User\Manage\AddStreamingServiceTags::class);
        $this->ok($this->taskPresetRepository->createPreset('Dedupe', $groups, '', ['release_groups' => ['-grp']]));
        $dedupeHere = $this->presets()[0];
        $this->ok($this->scheduleRepository->insertUserSchedule('Here nightly', $groups, [$dedupeHere->id], [], [], new ScheduleCadence(1, 'days', '02:00'), true, '2026-12-01 02:00:00'));
        $bothUid = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
        $tagRow = static fn(string $name, array $presets): array => [
            'schedule_name' => $name, 'kind' => 'user', 'task_key' => $groups, 'interval_value' => 1, 'interval_unit' => 'days',
            'anchor_time' => '01:00', 'enabled' => true, 'presets' => $presets, 'target_paths' => [],
        ];

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'task_presets' => [
            ['preset_name' => 'Both', 'task_key' => $groups, 'uid' => $bothUid, 'options' => [
                'release_groups' => ['-grp'], 'streaming_platforms' => ['nf'], 'opt_out_tag' => 'skip', 'add_release_group_tags' => true, 'add_platform_tags' => true,
            ]],
            ['preset_name' => 'Services', 'task_key' => $groups, 'options' => ['streaming_platforms' => ['amzn'], 'add_release_group_tags' => true]],
            ['preset_name' => 'Dedupe', 'task_key' => $groups, 'options' => ['release_groups' => ['-grp'], 'add_release_group_tags' => false]],
        ], 'schedules' => [
            $tagRow('Weekly tags', [['uid' => $bothUid, 'name' => 'Both']]),
            $tagRow('Dedupe weekly', [['name' => 'Dedupe']]),
        ], 'triggers' => [
            ['uid' => 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee', 'name' => 'Sonarr: Add Locking Tags', 'source' => 'sonarr', 'task_key' => $groups, 'presets' => [['uid' => $bothUid, 'name' => 'Both']]],
        ]]);

        $presets = array_map(static fn(\App\Tasks\Execution\Models\TaskPreset $preset): array => [$preset->presetName, $preset->taskKey, $preset->options], $this->presets());
        usort($presets, static fn(array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        $expected = [
            ['Both', $groups, ['release_groups' => ['-grp'], 'opt_out_tag' => 'skip']],
            ['Both', $services, ['streaming_services' => ['nf'], 'opt_out_tag' => 'skip']],
            ['Dedupe', $groups, ['release_groups' => ['-grp']]],
            ['Services', $services, ['streaming_services' => ['amzn']]],
        ];
        usort($expected, static fn(array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        self::assertSame($expected, $presets);

        $byName = [];
        foreach ($this->schedules() as $schedule) {
            $byName[$schedule->scheduleName] = $schedule;
        }
        $presetOf = function (Schedule $schedule): array {
            return array_map(fn(int $id): array => [$this->taskPresetRepository->getById($id)->getValue()->presetName, $this->taskPresetRepository->getById($id)->getValue()->taskKey], $schedule->presetIds);
        };
        self::assertSame([$groups, [['Both', $groups]]], [$byName['Weekly tags']->taskKey, $presetOf($byName['Weekly tags'])]);
        self::assertSame([$services, [['Both', $services]]], [$byName['Weekly tags (Streaming Services)']->taskKey, $presetOf($byName['Weekly tags (Streaming Services)'])]);
        $because = ' had the Add Release Group Tags switch off when this task was Add Locking Tags, and the task Add Release Group Tags always adds release group tags in Sonarr and Radarr.';
        self::assertSame([false, 'This stays off, because its preset "Dedupe"' . $because . ' Turn it on only if it should add them.'], [$byName['Dedupe weekly']->enabled, $byName['Dedupe weekly']->offReason]);
        self::assertSame([false, 'Tabularr turned this off when it imported a settings file, because its preset "Dedupe"' . $because . ' Turn it on again only if it should add them.'], [$byName['Here nightly']->enabled, $byName['Here nightly']->offReason]);

        $triggers = $this->triggerRepository->listAll();
        self::assertTrue($triggers->isSuccess());
        self::assertSame(
            [['Sonarr: Add Release Group Tags', $groups], ['Sonarr: Add Streaming Service Tags', $services]],
            array_map(static fn(\App\Tasks\Triggers\Trigger $trigger): array => [$trigger->name, $trigger->taskKey], $triggers->getValue()),
        );

        $outcome = SettingsBundleService::outcomeOf($summary, []);
        foreach ([
            'The task preset "Both" of Add Locking Tags came in as two presets, one of Add Release Group Tags and one of Add Streaming Service Tags, because Add Locking Tags is now these two tasks.',
            'The task preset "Services" of Add Locking Tags came in as a preset of Add Streaming Service Tags, because it added only streaming service tags.',
            'The task preset "Dedupe" of Add Locking Tags had the Add Release Group Tags switch off, so it only removed duplicate tags. It came in as a preset of Add Release Group Tags, which always adds release group tags in Sonarr and Radarr, so each schedule and trigger that uses it is off.',
            'The schedule "Weekly tags" of Add Locking Tags came in as two, "Weekly tags" of Add Release Group Tags and "Weekly tags (Streaming Services)" of Add Streaming Service Tags, because Add Locking Tags is now these two tasks.',
            'The trigger "Sonarr: Add Locking Tags" of Add Locking Tags came in as two, "Sonarr: Add Release Group Tags" of Add Release Group Tags and "Sonarr: Add Streaming Service Tags" of Add Streaming Service Tags, because Add Locking Tags is now these two tasks.'
                . ' The program that called "Sonarr: Add Locking Tags" does not call "Sonarr: Add Streaming Service Tags" yet, so add the URL of "Sonarr: Add Streaming Service Tags" there too, which ' . SettingsPath::Triggers->value . ' shows, when it should add streaming service tags.',
        ] as $line) {
            self::assertContains($line, $outcome->notes);
        }
        self::assertContains(['kind' => 'schedule', 'name' => 'Here nightly', 'reason' => 'adds_tags'], $summary['switched_off']);
        self::assertSame([], $summary['trigger_urls'], 'The twin trigger is new, so no program holds a URL of it that changed.');
    }

    public function testImportingStylePresetsInvalidatesTheMediaStyleCache(): void
    {
        $this->versionedCache->expects(self::once())
            ->method('bump')
            ->with(\App\Core\Cache\CacheNamespace::STYLE_PRESETS)
            ->willReturn(Result::success());

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'ui_presets' => [
            ['type' => 'style', 'name' => 'Imported style', 'config' => ['styles' => []]],
        ]]);

        self::assertSame(1, $summary['ui_presets']);
        self::assertSame(1, (int) $this->db->querySingle(
            "SELECT COUNT(*) FROM ui_presets WHERE kind = 'style' AND name = 'Imported style'",
        ));
    }

    /**
     * A bundle cannot retarget a built-in. `is_system` rows are the receiving installation's
     * own definition of a default, and an import that overwrote one would change behavior
     * the user never chose.
     *
     * The row is flipped to `is_system` by hand rather than seeded: column presets no
     * longer ship a built-in row (their built-in is the `__none__` sentinel), so the only
     * is_system column rows that exist anywhere are the ones long-lived databases still
     * carry from the retired seeding. Which is exactly the shape under test.
     */
    public function testABundleCannotOverwriteASystemPreset(): void
    {
        $this->ok($this->uiPresetRepository->saveColumnPreset('Legacy built-in', [['key' => 'file.filename']]));
        $this->db->exec("UPDATE ui_presets SET is_system = 1 WHERE kind = 'column' AND name = 'Legacy built-in'");

        $systemPresets = array_values(array_filter($this->columnPresets(), static fn(UiPreset $p): bool => $p->isSystem));
        self::assertCount(1, $systemPresets);

        $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'ui_presets' => [
            ['type' => 'column', 'name' => $systemPresets[0]->name, 'config' => [['key' => 'file.size']]],
        ]]);

        $after = array_values(array_filter($this->columnPresets(), static fn(UiPreset $p): bool => $p->isSystem));
        self::assertCount(1, $after);
        self::assertNotSame(['file.size'], array_column($after[0]->config, 'key'), 'The built-in must be untouched.');
    }

    /**
     * `tag_workspace` stores `column_preset_id` / `style_preset_ids` as this installation's
     * row ids. Carried across, those ids point at *different* presets. Silently wrong is
     * worse than absent, so the type does not travel at all.
     */
    public function testTagWorkspacesDoNotTravelBecauseTheirReferencesAreLocalRowIds(): void
    {
        $this->ok($this->uiPresetRepository->saveTagWorkspace('Anime', 'anime', null, [], 'flat'));

        $bundle = $this->export([SettingsBundleService::GROUP_UI_PRESETS]);

        self::assertSame([], array_column($this->rows($bundle, 'ui_presets'), 'type'));
    }

    /**
     * A filter preset keeps its uid through an import, so a script that names it reaches it on the
     * new installation. A uid another preset here holds stays with that one, and one of the same
     * name here keeps its own.
     */
    public function testAFilterPresetKeepsItsUidThroughAnImport(): void
    {
        $rule = ['source' => 'video', 'field' => 'height', 'operator' => 'lte', 'values' => ['480']];
        foreach (['SD', 'HD', 'Kept'] as $name) {
            $this->ok($this->uiPresetRepository->saveFilterPreset($name, [$rule]));
        }
        [$sd, $hd] = [$this->filterPresetNamed('SD')->uid, $this->filterPresetNamed('HD')->uid];
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $sd);
        $bundle = $this->export([SettingsBundleService::GROUP_UI_PRESETS]);
        self::assertContains($sd, array_column($this->rows($bundle, 'ui_presets'), 'uid'));

        $this->db->exec("DELETE FROM ui_presets WHERE kind = 'filter' AND name IN ('SD', 'HD')");
        $this->db->exec("UPDATE ui_presets SET uid = '" . str_repeat('0', 32) . "' WHERE name = 'Kept'");
        $this->ok($this->uiPresetRepository->saveFilterPreset('Squatter', [$rule]));
        $this->db->exec("UPDATE ui_presets SET uid = '" . $hd . "' WHERE name = 'Squatter'");
        $summary = $this->import($bundle);

        self::assertSame(3, $summary['ui_presets']);
        self::assertSame($sd, $this->filterPresetNamed('SD')->uid, 'A new preset takes the file\'s uid.');
        self::assertSame(str_repeat('0', 32), $this->filterPresetNamed('Kept')->uid, 'A preset of the same name keeps its own.');
        self::assertSame($hd, $this->filterPresetNamed('Squatter')->uid, 'A uid another preset holds stays with it.');
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $this->filterPresetNamed('HD')->uid);
        self::assertNotSame($hd, $this->filterPresetNamed('HD')->uid, 'A preset whose uid is taken here gets one of its own.');
    }

    /** A filter preset travels with its default Also Show mode. */
    public function testAFilterPresetRoundTripsWithItsDefaultAdditionalFiles(): void
    {
        $rule = ['source' => 'video', 'field' => 'height', 'operator' => 'lte', 'values' => ['480']];
        $this->ok($this->uiPresetRepository->saveFilterPreset('SD', [$rule], null, AdditionalFiles::WholeTitle));
        $bundle = $this->export([SettingsBundleService::GROUP_UI_PRESETS]);
        $this->db->exec("DELETE FROM ui_presets WHERE kind = 'filter'");

        $summary = $this->import($bundle);

        self::assertSame(1, $summary['ui_presets']);
        $preset = $this->filterPresetNamed('SD');
        self::assertSame(AdditionalFiles::WholeTitle, $preset->additionalFiles());
        self::assertSame(['height'], array_column($preset->filterRules(), 'field'));
    }

    /** A bundle written before format 4 stores a filter preset as its rule list, which opens in Matching files. */
    public function testAVersionThreeFilterPresetIsReadAsItsRules(): void
    {
        $summary = $this->import(['version' => 3, 'ui_presets' => [
            ['type' => 'filter', 'name' => 'Old SD', 'config' => [['source' => 'video', 'field' => 'height', 'operator' => 'lte', 'values' => ['480']]]],
        ]]);

        self::assertSame(1, $summary['ui_presets']);
        $preset = $this->filterPresetNamed('Old SD');
        self::assertSame(AdditionalFiles::MatchingFiles, $preset->additionalFiles());
        self::assertSame(['height'], array_column($preset->filterRules(), 'field'));
    }

    /**
     * Before format 5 two positive rules on any track of one source shared a track, so a
     * version 4 bundle's pair imports as Same rules and keeps its meaning.
     */
    public function testAVersionFourFilterPresetThatSharedATrackImportsAsSame(): void
    {
        $summary = $this->import(['version' => 4, 'ui_presets' => [
            ['type' => 'filter', 'name' => 'PGS Subs', 'config' => ['rules' => [
                ['source' => 'text', 'field' => 'format', 'operator' => 'eq', 'values' => ['PGS']],
                ['source' => 'text', 'field' => 'stream_kind_order', 'operator' => 'eq', 'values' => ['0']],
            ], 'additional_files' => '']],
        ]]);

        self::assertSame(1, $summary['ui_presets']);
        self::assertSame(['same', 'same'], array_column($this->filterPresetNamed('PGS Subs')->filterRules(), 'track'));
    }

    /** A version 5 bundle already says Same where it means it, so two rules on any track stay apart. */
    public function testAVersionFiveFilterPresetKeepsItsRulesOnAnyTrack(): void
    {
        $this->import(['version' => 5, 'ui_presets' => [
            ['type' => 'filter', 'name' => 'Both languages', 'config' => ['rules' => [
                ['source' => 'audio', 'field' => 'language_normalized', 'operator' => 'eq', 'values' => ['EN']],
                ['source' => 'audio', 'field' => 'language_normalized', 'operator' => 'eq', 'values' => ['JA']],
            ], 'additional_files' => '']],
        ]]);

        self::assertSame([], array_column($this->filterPresetNamed('Both languages')->filterRules(), 'track'));
    }

    /** Before format 12 a style named one column under `source` and `field`, which imports as its list. */
    public function testAVersionElevenStyleImportsWithItsColumnInAList(): void
    {
        $style = ['id' => 's', 'enabled' => true, 'source' => 'audio', 'field' => 'language', 'operator' => 'eq', 'values' => ['en'], 'decoration' => ['icon' => 'fa-star']];

        $summary = $this->import(['version' => 11, 'ui_presets' => [['type' => 'style', 'name' => 'Stars', 'config' => ['version' => 1, 'styles' => [$style]]]]]);

        self::assertSame(1, $summary['ui_presets']);
        self::assertSame('audio', $this->db->querySingle("SELECT json_extract(config_json, '$.styles[0].columns[0].source') FROM ui_presets WHERE kind = 'style' AND name = 'Stars'"));
        self::assertSame(1, $this->db->querySingle("SELECT json_array_length(config_json, '$.styles[0].columns') FROM ui_presets WHERE kind = 'style' AND name = 'Stars'"));
    }

    /** Before format 15 a track count of none was empty, so a rule on an empty one imports as a rule on 0. */
    public function testAnOlderBundlesRulesOnAnEmptyTrackCountCompareWithZero(): void
    {
        $rule = ['source' => 'general', 'field' => 'text_count', 'operator' => 'is_null', 'values' => []];
        $style = ['id' => 's', 'enabled' => true, 'columns' => [['source' => 'general', 'field' => 'text_count']], 'operator' => 'is_not_null', 'values' => [], 'when' => [$rule], 'decoration' => ['icon' => 'fa-star']];
        foreach ([13 => 'eq', SettingsBundleService::BUNDLE_VERSION => 'is_null'] as $version => $operator) {
            $this->import(['version' => $version, 'ui_presets' => [
                ['type' => 'filter', 'name' => "No subtitles {$version}", 'config' => ['rules' => [$rule], 'additional_files' => '']],
                ['type' => 'style', 'name' => "Subtitles {$version}", 'config' => ['version' => 2, 'styles' => [$style]]],
            ]]);

            self::assertSame($operator, array_column($this->filterPresetNamed("No subtitles {$version}")->filterRules(), 'operator')[0] ?? null);
            $read = fn(string $path): mixed => $this->db->querySingle("SELECT json_extract(config_json, '{$path}') FROM ui_presets WHERE name = 'Subtitles {$version}'");
            self::assertSame([$version === 13 ? 'gt' : 'is_not_null', $operator], [$read('$.styles[0].operator'), $read('$.styles[0].when[0].operator')]);
        }
    }

    /** A preset row carries the version of its shape, and an earlier one is converted. */
    public function testAPresetRowOfAnEarlierShapeIsConverted(): void
    {
        $this->ok($this->uiPresetRepository->saveColumnPreset('Mine', [['key' => 'file.filename']]));
        self::assertSame([1], array_column($this->rows($this->export([SettingsBundleService::GROUP_UI_PRESETS]), 'ui_presets'), 'version'));

        $row = ['type' => 'column', 'name' => 'Old', 'config' => [['made_up' => 'file.filename']]];
        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'ui_presets' => [
            $row, ['version' => 1, 'name' => 'Older'] + $row, ['version' => 3, 'name' => 'Later'] + $row,
        ]]);

        self::assertSame(2, $summary['ui_presets']);
        self::assertSame(['Column preset “Later” was left out. The preset is in format 3, and this version reads up to format 2.'], $summary['skipped']);
        self::assertSame(['file.filename'], array_column($this->columnPresetNamed('Old')->config ?? [], 'key'));
        self::assertSame(['file.filename'], array_column($this->columnPresetNamed('Older')->config ?? [], 'key'));
    }

    /** A filter with a part this version does not know is left out and named. */
    public function testAFilterPresetWithAnUnknownPartIsLeftOut(): void
    {
        $rule = ['source' => 'video', 'field' => 'height', 'operator' => 'lte', 'values' => ['480']];
        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'ui_presets' => [
            ['type' => 'filter', 'name' => 'Whole', 'config' => ['rules' => [$rule], 'additional_files' => 'season']],
            ['type' => 'filter', 'name' => 'Part', 'config' => ['rules' => [['glow' => 1] + $rule]]],
        ]]);

        self::assertSame(1, $summary['ui_presets']);
        self::assertSame([
            'Filter preset "Whole" was changed. “season” is not an Also Show choice this version knows. Also Show was set to Only Matching Files.',
            'Filter preset "Part" was left out. Rule 1: “glow” is not a part of a rule this version knows.',
        ], $summary['skipped']);
    }

    /** A current bundle whose filter preset is a bare rule list is malformed and skipped. */
    public function testACurrentBundleFilterPresetWithoutARulesListIsSkipped(): void
    {
        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'ui_presets' => [
            ['type' => 'filter', 'name' => 'Bare list', 'config' => [['source' => 'video', 'field' => 'height', 'operator' => 'lte', 'values' => ['480']]]],
        ]]);

        self::assertSame(0, $summary['ui_presets']);
        self::assertSame(0, (int) $this->db->querySingle("SELECT COUNT(*) FROM ui_presets WHERE kind = 'filter'"));
    }

    private function filterPresetNamed(string $name): UiPreset
    {
        $state = $this->uiPresetRepository->getFilterPresets();
        self::assertTrue($state->isSuccess(), $state->getMessage());
        $presets = $state->getValue()['presets'] ?? [];
        self::assertIsArray($presets);
        foreach ($presets as $preset) {
            if ($preset instanceof UiPreset && $preset->name === $name) {
                return $preset;
            }
        }
        self::fail('No filter preset named ' . $name . '.');
    }

    public function testAMalformedPresetIsSkippedWithoutCostingTheRestOfTheBundle(): void
    {
        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'ui_presets' => [
            ['type' => 'column', 'name' => 'Broken', 'config' => [['key' => 'not.a.real.column']]],
            ['type' => 'column', 'name' => 'Good', 'config' => [['key' => 'file.filename']]],
            ['type' => 'users', 'name' => 'Not a preset type', 'config' => []],
        ]]);

        self::assertSame(1, $summary['ui_presets']);
        self::assertNotNull($this->columnPresetNamed('Good'));
        self::assertNull($this->columnPresetNamed('Broken'));
    }

    // Everything at once

    public function testAFullBundleRestoresEveryGroupOntoAnEmptyInstallation(): void
    {
        $this->ok($this->appSettingsRepository->upsertRaw('ui.bulk_rename_confirm_threshold', '50'));
        $this->ok($this->taskPresetRepository->createPreset('Fix subs', TaskKeys::of(CleanSubtitleFiles::class), '', ['aggressive' => true]));
        $this->ok($this->scheduleRepository->insertUserSchedule(
            'Nightly subs',
            TaskKeys::of(CleanSubtitleFiles::class),
            [$this->presets()[0]->id],
            [],
            ['/media/tv'],
            new ScheduleCadence(2, ScheduleCadence::UNIT_DAYS, '02:00'),
            true,
            '2026-01-01 02:00:00',
        ));
        $this->ok($this->uiPresetRepository->saveColumnPreset('My columns', [['key' => 'file.filename']]));

        $bundle = $this->export(SettingsBundleService::defaultGroups());

        $this->resetDatabase();
        $summary = $this->import($bundle);

        self::assertSame(1, $summary['settings']);
        self::assertSame(1, $summary['task_presets']);
        self::assertSame(1, $summary['schedules']);
        self::assertSame(1, $summary['ui_presets']);
        self::assertSame('50', $this->settingValue('ui.bulk_rename_confirm_threshold'));

        $schedule = $this->schedules()[0];
        self::assertSame('Nightly subs', $schedule->scheduleName);
        self::assertSame(['/media/tv'], $schedule->targetPaths);
        self::assertCount(1, $schedule->presetIds, 'The preset link must survive the trip.');
    }

    // Selective import

    /**
     * The point of the feature: a bundle carries everything, and the user takes one thing
     * out of it. Everything else in that same file must be left exactly as it was locally.
     * which is the assertion that separates "narrowed the import" from "imported anyway and
     * counted differently".
     */
    public function testAnImportRestrictedToOneGroupLeavesTheOthersUntouched(): void
    {
        $this->ok($this->appSettingsRepository->upsertRaw('ui.bulk_rename_confirm_threshold', '50'));
        $this->ok($this->taskPresetRepository->createPreset('Fix subs', TaskKeys::of(CleanSubtitleFiles::class), '', ['aggressive' => true]));
        $this->ok($this->uiPresetRepository->saveColumnPreset('My columns', [['key' => 'file.filename']]));
        $bundle = $this->export(SettingsBundleService::defaultGroups());

        $this->resetDatabase();
        $summary = $this->import($bundle, [SettingsBundleService::GROUP_TASK_PRESETS]);

        self::assertSame(1, $summary['task_presets']);
        self::assertSame(0, $summary['settings']);
        self::assertSame(0, $summary['ui_presets']);
        self::assertSame('', $this->settingValue('ui.bulk_rename_confirm_threshold'), 'An unchecked group must not be written.');
        self::assertNull($this->columnPresetNamed('My columns'), 'An unchecked group must not be written.');
    }

    /** More than one group can be picked, and picking all of them is the same as picking none. */
    public function testSeveralGroupsCanBePickedAtOnce(): void
    {
        $this->ok($this->appSettingsRepository->upsertRaw('ui.bulk_rename_confirm_threshold', '50'));
        $this->ok($this->taskPresetRepository->createPreset('Fix subs', TaskKeys::of(CleanSubtitleFiles::class), '', []));
        $this->ok($this->uiPresetRepository->saveColumnPreset('My columns', [['key' => 'file.filename']]));
        $bundle = $this->export(SettingsBundleService::defaultGroups());

        $this->resetDatabase();
        $summary = $this->import($bundle, [
            SettingsBundleService::GROUP_SETTINGS,
            SettingsBundleService::GROUP_TASK_PRESETS,
        ]);

        self::assertSame(1, $summary['settings']);
        self::assertSame(1, $summary['task_presets']);
        self::assertSame(0, $summary['ui_presets']);
    }

    /**
     * The compatibility guarantee. The JSON API, a bookmarked POST and a browser with
     * JavaScript off all send no scope at all, and every one of them must keep importing
     * the whole file. This is the parameter's default, not an accident of the UI.
     */
    public function testNamingNoGroupsStillImportsEverythingTheBundleCarries(): void
    {
        $this->ok($this->appSettingsRepository->upsertRaw('ui.bulk_rename_confirm_threshold', '50'));
        $this->ok($this->taskPresetRepository->createPreset('Fix subs', TaskKeys::of(CleanSubtitleFiles::class), '', []));
        $bundle = $this->export(SettingsBundleService::defaultGroups());

        $this->resetDatabase();
        $summary = $this->import($bundle, []);

        self::assertSame(1, $summary['settings']);
        self::assertSame(1, $summary['task_presets']);
    }

    /**
     * A narrowed import that reported only "Imported 1 task preset." is indistinguishable
     * from a bundle that held nothing else. The note is what tells the two apart. And it
     * names groups the file actually had, never ones it never carried.
     */
    public function testWhatWasLeftOutIsReportedAndNamesOnlyGroupsTheBundleHad(): void
    {
        $this->ok($this->appSettingsRepository->upsertRaw('ui.bulk_rename_confirm_threshold', '50'));
        $this->ok($this->taskPresetRepository->createPreset('Fix subs', TaskKeys::of(CleanSubtitleFiles::class), '', []));
        $bundle = $this->export([
            SettingsBundleService::GROUP_SETTINGS,
            SettingsBundleService::GROUP_TASK_PRESETS,
        ]);

        $summary = $this->import($bundle, [SettingsBundleService::GROUP_SETTINGS]);

        $note = implode(' ', $summary['skipped']);
        self::assertStringContainsString('Left out at your request', $note);
        self::assertStringContainsString('Task Presets', $note);
        self::assertStringNotContainsString('Title Tags', $note, 'The bundle never carried tags.');
    }

    /**
     * Found on the first end-to-end run of the picker. A bundle exported with `ui_presets`
     * checked but no presets saved carries `"ui_presets": []`. Nothing. The dialog correctly
     * offers no checkbox for it, so the server must not then report it as something the user
     * chose to leave out: that describes a decision nobody made and a loss that did not
     * happen.
     */
    public function testAnEmptyGroupIsNotReportedAsSomethingTheUserLeftOut(): void
    {
        $this->ok($this->appSettingsRepository->upsertRaw('ui.bulk_rename_confirm_threshold', '50'));
        $bundle = $this->export([
            SettingsBundleService::GROUP_SETTINGS,
            SettingsBundleService::GROUP_UI_PRESETS,
        ]);
        self::assertSame([], $bundle['ui_presets'], 'Fixture: the bundle must carry an empty group.');

        $summary = $this->import($bundle, [SettingsBundleService::GROUP_SETTINGS]);

        self::assertStringNotContainsString('Saved Presets', implode(' ', $summary['skipped']));
    }

    /** Nothing left out means nothing to report. */
    public function testAFullImportSaysNothingAboutGroupsLeftOut(): void
    {
        $this->ok($this->appSettingsRepository->upsertRaw('ui.bulk_rename_confirm_threshold', '50'));
        $bundle = $this->export([SettingsBundleService::GROUP_SETTINGS]);

        $summary = $this->import($bundle);

        self::assertStringNotContainsString('Left out', implode(' ', $summary['skipped']));
    }

    /**
     * A version 1 bundle spells its task presets `schedules`. Checking "Task presets" must
     * therefore reach that key. And checking "Schedules" must reach nothing, because the
     * file has no schedules however full that key looks. Getting this backwards would
     * import presets under the name of a group the user did not ask for.
     */
    public function testAVersion1BundlesTaskPresetsAnswerToTaskPresetsNotToSchedules(): void
    {
        $bundle = [
            'version'   => 1,
            'schedules' => [['preset_name' => 'Legacy', 'task_id' => 'fix-subtitle-files', 'options' => []]],
        ];

        $viaSchedules = $this->import($bundle, [SettingsBundleService::GROUP_SCHEDULES]);
        self::assertSame(0, $viaSchedules['task_presets']);
        self::assertSame(0, $viaSchedules['schedules']);

        $viaTaskPresets = $this->import($bundle, [SettingsBundleService::GROUP_TASK_PRESETS]);
        self::assertSame(1, $viaTaskPresets['task_presets']);
    }

    /** The opt-in `config` group obeys the scope like every other group. */
    public function testTheConfigGroupCanBeLeftOutOfAnImportThatCarriesIt(): void
    {
        $this->configBundleSection->expects(self::never())->method('import');

        $summary = $this->import(
            ['version' => SettingsBundleService::BUNDLE_VERSION, 'config' => ['libraries' => [['id' => 'tv', 'name' => 'TV']]]],
            [SettingsBundleService::GROUP_SETTINGS],
        );

        self::assertSame(0, $summary['config']['libraries']);
    }

    public function testTheSummaryNamesWhatLandedInPlainLanguage(): void
    {
        self::assertSame(
            'Imported 3 settings, 1 schedule.',
            SettingsBundleService::describeSummary([
                'settings' => 3, 'task_presets' => 0, 'schedules' => 1, 'ui_presets' => 0, 'tags' => '',
            ]),
        );
        self::assertStringContainsString(
            'Nothing was imported',
            SettingsBundleService::describeSummary([
                'settings' => 0, 'task_presets' => 0, 'schedules' => 0, 'ui_presets' => 0, 'tags' => '',
            ]),
        );
    }

    /**
     * The post-import report. Every row is present even at zero: "0 schedules" is the answer
     * a reader comes for as often as a number is, and an omitted row answers the question
     * with silence. Which is what the report exists to stop.
     */
    public function testTheReportCountsEveryGroupIncludingTheOnesThatLandedNothing(): void
    {
        $outcome = SettingsBundleService::outcomeOf(
            [
                'settings'     => 65,
                'task_presets' => 0,
                'schedules'    => 2,
                'ui_presets'   => 0,
                'tags'         => 'Imported 3 tag(s), 1 rule/policy(ies) and 0 mapping(s).',
                'config'       => [
                    'libraries'     => 4,
                    'connections'   => 2,
                    'global'        => 7,
                    'missing_paths' => ['/srv/library/Series/ANIME', '/srv/library/Music'],
                    'keys_needed'   => ['Sonarr Main'],
                ],
                'skipped'      => ['Left out at your request: Saved presets.'],
            ],
            ['version' => SettingsBundleService::BUNDLE_VERSION, 'exported_at' => '2026-08-14T09:00:00+00:00'],
        );

        $counts = [];
        foreach ($outcome->counts as $row) {
            $counts[$row['label']] = $row['count'];
        }
        self::assertSame(
            ['Settings', 'Favorites & Recent Paths', 'Task Presets', 'Schedules', 'Triggers', 'Notifications', 'Saved Presets', 'Libraries', 'Connections', 'Tabularr Preferences'],
            array_keys($counts),
        );
        self::assertSame(65, $counts['Settings']);
        self::assertSame(0, $counts['Task Presets']);
        self::assertSame(7, $counts['Tabularr Preferences']);

        // The two lists the log used to be the only home for.
        self::assertSame(['/srv/library/Series/ANIME', '/srv/library/Music'], $outcome->missingPaths);
        self::assertSame(['Sonarr Main'], $outcome->keysNeeded);
        self::assertSame(['Left out at your request: Saved presets.'], $outcome->notes);
        self::assertSame('2026-08-14T09:00:00+00:00', $outcome->exportedAt);
        self::assertTrue($outcome->landedSomething());
        self::assertTrue($outcome->needsAttention());
    }

    /**
     * The same array is handed to JSON API clients, and a bundle written before the config
     * group existed produces a summary without one. A report that fatals on the shape it was
     * given would take a successful import down with it.
     */
    public function testTheReportSurvivesASummaryWithNoConfigSection(): void
    {
        $outcome = SettingsBundleService::outcomeOf(
            ['settings' => 0, 'task_presets' => 0, 'schedules' => 0, 'ui_presets' => 0, 'tags' => ''],
            [],
        );

        self::assertCount(10, $outcome->counts);
        self::assertSame([], $outcome->missingPaths);
        self::assertSame('', $outcome->exportedAt);
        self::assertFalse($outcome->landedSomething());
        self::assertFalse($outcome->needsAttention());
        self::assertStringContainsString('Nothing was imported', $outcome->headline);
    }

    // The notes an import writes

    /**
     * Every note an import adds is the only account a user gets of something that did
     * NOT happen, so each is asserted whole. Including its plural.
     *
     * A deployment-owned key is refused on the way in as well as filtered on the way out,
     * and the count is per key, not per bundle: one such row says "setting", two say
     * "settings". The wording carries the reason ("kept as configured on this machine"),
     * which is what stops the note reading as data loss.
     */
    #[DataProvider('deploymentOwnedKeyCounts')]
    public function testDeploymentOwnedKeysAreCountedAndNamedInTheImportNotes(int $rowCount, string $expected): void
    {
        // Two keys that really are file-backed on the fixture config.json above.
        $keys = ['log_dir', 'mercure_subscribe_url'];
        $rows = [];
        for ($i = 0; $i < $rowCount; $i++) {
            $rows[] = ['key' => $keys[$i], 'value' => '/somewhere/else', 'value_type' => 'string', 'category' => 'general'];
        }

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'settings' => $rows]);

        self::assertSame(0, $summary['settings'], 'none of them may land');
        self::assertContains($expected, $summary['skipped']);
    }

    /** @return array<string, array{int, string}> */
    public static function deploymentOwnedKeyCounts(): array
    {
        return [
            'one reads singular' => [1, "1 setting keeps this installation's value, because each installation sets its own folders and hub address."],
            'two read plural'    => [2, "2 settings keep this installation's value, because each installation sets its own folders and hub address."],
        ];
    }

    /** No such row, no note. An import that skipped nothing must not say it skipped none. */
    public function testAnImportThatSkippedNothingWritesNoNote(): void
    {
        $summary = $this->import([
            'version'  => SettingsBundleService::BUNDLE_VERSION,
            'settings' => [['key' => 'general.theme', 'value' => 'dark', 'value_type' => 'string', 'category' => 'general']],
        ]);

        self::assertSame(1, $summary['settings']);
        self::assertSame([], $summary['skipped']);
    }

    /**
     * Run-state markers get their OWN note, counted separately from the deployment-owned
     * ones. The two say different things and a reader acts on them differently.
     */
    #[DataProvider('runStateMarkerCounts')]
    public function testRunStateMarkersAreCountedAndNamedSeparately(int $rowCount, string $expected): void
    {
        $keys = ['connections.migration.media_manager_scan_requests_v1', 'repair.people_credit_router_v1'];
        $rows = [];
        for ($i = 0; $i < $rowCount; $i++) {
            $rows[] = ['key' => $keys[$i], 'value' => '1', 'value_type' => 'string', 'category' => 'general'];
        }

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'settings' => $rows]);

        self::assertSame(0, $summary['settings']);
        self::assertContains($expected, $summary['skipped']);
    }

    /** @return array<string, array{int, string}> */
    public static function runStateMarkerCounts(): array
    {
        return [
            'one reads singular' => [1, '1 run state marker was skipped, because each installation keeps its own.'],
            'two read plural'    => [2, '2 run state markers were skipped, because each installation keeps its own.'],
        ];
    }

    /** A key this version does not register is ignored under its own note. */
    public function testAnUnrecognizedKeyIsIgnoredUnderItsOwnNote(): void
    {
        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'settings' => [
            ['key' => 'ui.retired_preference', 'value' => '1'],
            ['key' => 'general.theme', 'value' => 'dark'],
        ]]);

        self::assertSame(1, $summary['settings']);
        self::assertSame(['1 setting was skipped, because this version does not have it.'], $summary['skipped']);
    }

    /** The two families are counted apart, so a bundle carrying both gets both notes. */
    public function testABundleCarryingBothFamiliesGetsBothNotesWithTheirOwnCounts(): void
    {
        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'settings' => [
            ['key' => 'log_dir', 'value' => '/x', 'value_type' => 'string', 'category' => 'general'],
            ['key' => 'connections.migration.media_manager_scan_requests_v1', 'value' => '1', 'value_type' => 'string', 'category' => 'general'],
            ['key' => 'repair.people_credit_router_v1', 'value' => '1', 'value_type' => 'string', 'category' => 'general'],
            ['key' => 'general.theme', 'value' => 'dark', 'value_type' => 'string', 'category' => 'general'],
        ]]);

        self::assertSame(1, $summary['settings'], 'only the portable row lands');
        self::assertContains("1 setting keeps this installation's value, because each installation sets its own folders and hub address.", $summary['skipped']);
        self::assertContains('2 run state markers were skipped, because each installation keeps its own.', $summary['skipped']);
    }

    /**
     * A row with no key, a blank key or a non-array shape is passed over silently. It is
     * not a skip a user chose and there is nothing to name in a note.
     */
    public function testAStructurallyEmptyRowIsPassedOverWithoutANote(): void
    {
        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'settings' => [
            'not an array',
            ['value' => 'no key at all'],
            ['key' => '   ', 'value' => 'blank'],
            ['key' => 'general.theme', 'value' => 'dark'],
        ]]);

        self::assertSame(1, $summary['settings']);
        self::assertSame([], $summary['skipped']);
    }

    /**
     * A setting row that omits its type and category still lands. The registry supplies
     * both facts from the key, so hand-edited key/value bundles remain readable.
     */
    public function testASettingRowWithNoTypeOrCategoryLandsOnTheDefaults(): void
    {
        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'settings' => [['key' => 'general.theme', 'value' => 'dark']]]);

        self::assertSame(1, $summary['settings']);

        $statement = $this->db->prepare('SELECT setting_value FROM app_settings WHERE setting_key = :k');
        self::assertNotFalse($statement);
        $statement->bindValue(':k', 'general.theme', SQLITE3_TEXT);
        $result = $statement->execute();
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($row);
        self::assertSame('dark', $row['setting_value']);
    }

    /**
     * The preset selections are written after the ui_presets group, and their count is
     * ADDED to the settings figure rather than replacing it. Assignment there would report
     * an import of 40 settings as an import of 1, which reads as a failed restore.
     */
    public function testPresetSelectionsAddToTheSettingsCountRatherThanReplacingIt(): void
    {
        $this->ok($this->uiPresetRepository->saveFilterPreset('Local filter', []));

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'settings' => [
            ['key' => 'general.theme', 'value' => 'dark', 'value_type' => 'string', 'category' => 'general'],
            ['key' => 'general.date_format', 'value' => 'compact', 'value_type' => 'string', 'category' => 'general'],
            ['key' => self::controlSettingKey('filter_preset'), 'value' => '', 'preset_names' => ['Local filter']],
        ]]);

        // Two ordinary settings, plus the one deferred selection written afterwards.
        self::assertSame(3, $summary['settings']);
    }

    /**
     * A named preset that does not exist here is reported by name, with its own plural, and
     * the note says what happens instead. The browser opening on a default is otherwise
     * indistinguishable from the import having ignored the whole group.
     */
    #[DataProvider('unresolvedPresetCounts')]
    public function testAnUnresolvedLastUsedPresetIsNamedInTheNotes(int $count, string $expected): void
    {
        $names = ['Missing filter A', 'Missing filter B'];

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'settings' => [
            ['key' => self::controlSettingKey('filter_preset'), 'value' => '', 'preset_names' => array_slice($names, 0, $count)],
        ]]);

        self::assertContains($expected, $summary['skipped']);
    }

    /** @return array<string, array{int, string}> */
    public static function unresolvedPresetCounts(): array
    {
        return [
            'one reads singular' => [
                1,
                'The Media Table opens on its default presets, because these last-used presets are not here: Missing filter A.',
            ],
            'two read plural, both named' => [
                2,
                'The Media Table opens on its default presets, because these last-used presets are not here: '
                . 'Missing filter A, Missing filter B.',
            ],
        ];
    }

    /** A name another task holds here is no clash, so the bundle's preset lands beside it. */
    public function testAPresetNameOfAnotherTaskImportsBesideIt(): void
    {
        $key = TaskKeys::of(EditTracks::class);
        $created = $this->taskPresetRepository->createPreset('Nightly', $key, 'Keep', ['dry_run' => true]);
        $this->ok($created);
        self::assertTrue($created->isSuccess());
        $id = $created->getValue();
        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'task_presets' => [
            ['preset_name' => 'NIGHTLY', 'task_key' => TaskKeys::scan('scan'), 'options' => ['dry_run' => false]],
            ['preset_name' => 'New scan', 'task_key' => TaskKeys::scan('scan')],
        ]]);
        self::assertSame(2, $summary['task_presets']);
        self::assertSame([], $summary['skipped']);
        self::assertEqualsCanonicalizing(['NIGHTLY', 'Nightly', 'New scan'], $this->presetNames());
        $loaded = $this->taskPresetRepository->getById($id);
        $this->ok($loaded);
        self::assertTrue($loaded->isSuccess());
        $preset = $loaded->getValue();
        self::assertSame([$key, 'Keep', ['dry_run' => true]], [$preset->taskKey, $preset->description, $preset->options]);
    }

    public function testImportedSchedulesFindPresetsByNameOnlyInTheirTaskIgnoringCase(): void
    {
        $scanKey = TaskKeys::scan('scan');
        $this->ok($this->taskPresetRepository->createPreset('Nightly', TaskKeys::of(EditTracks::class)));
        $known = $this->taskPresetRepository->createPreset('Known Scan', $scanKey);
        $this->ok($known);
        self::assertTrue($known->isSuccess());
        $knownId = $known->getValue();
        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION,
            'task_presets' => [
                ['preset_name' => 'Nightly', 'task_key' => $scanKey],
                ['preset_name' => 'KNOWN SCAN', 'task_key' => $scanKey],
            ],
            'schedules' => [
                ['schedule_name' => 'Collision', 'task_key' => $scanKey, 'presets' => [['name' => 'Nightly']]],
                ['schedule_name' => 'Matching case', 'task_key' => $scanKey, 'presets' => [['name' => 'known scan']]],
            ],
        ]);
        self::assertSame(2, $summary['task_presets']);
        self::assertSame(2, $summary['schedules']);
        self::assertSame([], $summary['skipped']);
        $schedules = $this->schedules();
        $scanNightly = array_values(array_filter($this->presets(), static fn(TaskPreset $preset): bool => $preset->taskKey === $scanKey && $preset->presetName === 'Nightly'));
        self::assertCount(1, $scanNightly);
        self::assertSame([$scanNightly[0]->id], $schedules[0]->presetIds);
        self::assertSame([$knownId], $schedules[1]->presetIds);
    }

    /** One name in two tasks survives a round trip, and each schedule keeps its own task's preset. */
    public function testABundleRoundTripWithOneNameInTwoTasksBindsEachScheduleToItsOwnTask(): void
    {
        $tasks = [TaskKeys::of(CleanSubtitleFiles::class), TaskKeys::of(EditTracks::class)];
        foreach ($tasks as $index => $task) {
            $preset = $this->taskPresetRepository->createPreset('Standard', $task, '', ['n' => $index]);
            self::assertTrue($preset->isSuccess(), $preset->getMessage());
            $this->ok($this->scheduleRepository->insertUserSchedule('Nightly ' . $index, $task, [$preset->getValue()], [], [], new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS, null), true, '2026-01-01 00:00:00'));
        }
        $bundle = $this->export([SettingsBundleService::GROUP_TASK_PRESETS, SettingsBundleService::GROUP_SCHEDULES]);

        $this->resetDatabase();
        $summary = $this->import($bundle);

        self::assertSame([2, 2], [$summary['task_presets'], $summary['schedules']], implode(' ', $summary['skipped']));
        foreach ($this->schedules() as $schedule) {
            $bound = $this->taskPresetRepository->getById($schedule->presetIds[0] ?? 0);
            self::assertTrue($bound->isSuccess(), $bound->getMessage());
            self::assertSame([$schedule->taskKey, 'Standard'], [$bound->getValue()->taskKey, $bound->getValue()->presetName]);
        }
    }

    public function testScheduleImportSkipsMalformedRowsAndResolvesLaterPresetNames(): void
    {
        $this->ok($this->taskPresetRepository->createPreset('Known preset', TaskKeys::scan('scan')));
        $presetId = $this->presets()[0]->id;
        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'schedules' => [
            false,
            ['schedule_name' => '   ', 'task_key' => TaskKeys::scan('scan')],
            ['schedule_name' => 'Missing task', 'task_key' => '   '],
            ['kind' => 'system', 'system_key' => ''],
            ['kind' => 'system', 'system_key' => 'unknown-system'],
            [
                'schedule_name' => '  Imported scan  ',
                'task_key' => '  ' . TaskKeys::scan('scan') . '  ',
                'interval_value' => 0,
                'presets' => [['name' => '  Known preset  ']],
                'target_paths' => ['  ', '  /media/movies  '],
            ],
            [
                'schedule_name' => 'Unreadable preset',
                'task_key' => TaskKeys::scan('scan'),
                'presets' => ['Not a reference', ['name' => '  '], ['name' => '  Known preset  ']],
            ],
        ]]);

        self::assertSame(1, $summary['schedules']);
        $schedules = $this->schedules();
        self::assertCount(1, $schedules);
        self::assertSame('Imported scan', $schedules[0]->scheduleName);
        self::assertSame(TaskKeys::scan('scan'), $schedules[0]->taskKey);
        self::assertSame(1, $schedules[0]->intervalValue);
        self::assertSame('days', $schedules[0]->intervalUnit);
        self::assertFalse($schedules[0]->enabled);
        self::assertSame([$presetId], $schedules[0]->presetIds);
        self::assertSame(['/media/movies'], $schedules[0]->targetPaths);
        self::assertCount(2, $summary['skipped']);
        self::assertContains('Schedule "Unreadable preset" was skipped. Its list of presets cannot be read.', $summary['skipped']);
    }

    public function testAnImportedScheduleWithoutAnIntervalUsesOneDay(): void
    {
        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'schedules' => [[
            'schedule_name' => 'Default cadence', 'task_key' => TaskKeys::scan('scan'),
        ]]]);

        self::assertSame(1, $summary['schedules']);
        self::assertSame(1, $this->schedules()[0]->intervalValue);
    }

    public function testAnOmittedScheduleGroupIsNamedWithoutImportingItsRows(): void
    {
        $summary = $this->import([
            'version' => SettingsBundleService::BUNDLE_VERSION,
            'schedules' => [$this->scheduleRow('Not requested')],
        ], [SettingsBundleService::GROUP_SETTINGS]);

        self::assertSame(0, $summary['schedules']);
        self::assertSame([], $this->schedules());
        self::assertSame(['Left out at your request: Schedules.'], $summary['skipped']);
        self::assertSame([
            'libraries' => 0, 'connections' => 0, 'global' => 0,
            'missing_paths' => [], 'keys_needed' => [],
        ], $summary['config']);
    }

    public function testAColumnPresetImportDoesNotInvalidateTheStyleCache(): void
    {
        $this->versionedCache->expects(self::never())->method('bump');
        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'ui_presets' => [[
            'type' => 'column', 'name' => 'Imported columns', 'config' => [['key' => 'file.filename']],
        ]]]);

        self::assertSame(1, $summary['ui_presets']);
    }

    public function testOutcomeKeepsTagResultsAndTrimsActionLists(): void
    {
        $outcome = SettingsBundleService::outcomeOf([
            'tags' => 'Imported two title tags',
            'skipped' => ['  Review settings  ', ' '],
            'config' => ['missing_paths' => ['  /media/movies  ', ' '], 'keys_needed' => ['  Sonarr  ']],
        ], []);

        self::assertSame('Imported two title tags', $outcome->tags);
        self::assertSame(['Review settings'], $outcome->notes);
        self::assertSame(['/media/movies'], $outcome->missingPaths);
        self::assertSame(['Sonarr'], $outcome->keysNeeded);
    }

    public function testConnectionOwnedSchedulesDoNotStopLaterUserSchedulesOnEitherPath(): void
    {
        $this->ok($this->scheduleRepository->insertSystemSchedule(
            'title-tag-sync:1',
            'Connection sync',
            'system-title-tag-sync',
            [],
            new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS),
            '2026-01-01 01:00:00',
        ));
        $this->ok($this->scheduleRepository->insertUserSchedule(
            'Portable scan',
            TaskKeys::scan('scan'),
            [],
            [],
            [],
            new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS),
            true,
            '2026-01-01 01:00:00',
        ));
        $rows = $this->rows($this->export([SettingsBundleService::GROUP_SCHEDULES]), 'schedules');
        self::assertSame(['Portable scan'], array_column($rows, 'schedule_name'));

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'schedules' => [
            ['kind' => 'system', 'system_key' => 'title-tag-sync:9'],
            $this->scheduleRow('Imported portable scan'),
        ]]);
        self::assertSame(1, $summary['schedules']);
        self::assertSame([], $summary['skipped']);
        self::assertContains('Imported portable scan', array_column($this->schedules(), 'scheduleName'));
    }

    public function testSystemScheduleKeysAreTrimmedBeforeCadenceIsApplied(): void
    {
        $this->ok($this->scheduleRepository->insertSystemSchedule(
            'database-backup',
            'Back Up Database',
            TaskKeys::of(BackUpDatabaseSystemTask::class),
            [],
            new ScheduleCadence(3, ScheduleCadence::UNIT_DAYS),
            '2026-01-01 01:00:00',
        ));
        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'schedules' => [[
            'kind' => 'system', 'system_key' => '  database-backup  ', 'interval_value' => 7,
        ]]]);

        self::assertSame(1, $summary['schedules']);
        self::assertSame(7, $this->schedules()[0]->intervalValue);
        self::assertSame([], $summary['skipped']);
    }

    /**
     * Triggers travel by name with their source, task and preset references, and never with
     * their token. A new one arrives disabled with no token, so it fires nothing until a
     * token is chosen on the receiving installation.
     */
    public function testTriggersRoundTripByNameWithoutTheirToken(): void
    {
        $task = TaskKeys::of(CleanSubtitleFiles::class);
        $preset = $this->taskPresetRepository->createPreset('Anime cleanup', $task);
        self::assertTrue($preset->isSuccess(), $preset->getMessage());
        $uid = $this->presets()[0]->uid;
        self::assertNotNull($uid);
        $token = $this->apiTokenRepository->create('Bazarr', 'tbr_bundle_trigger', ['triggers:fire'], [], null);
        self::assertTrue($token->isSuccess(), $token->getMessage());
        $created = $this->triggerRepository->create('Bazarr cleans', 'bazarr', $task, [$preset->getValue()], $token->getValue(), true);
        self::assertTrue($created->isSuccess(), $created->getMessage());

        $bundle = $this->export([SettingsBundleService::GROUP_TASK_PRESETS, SettingsBundleService::GROUP_TRIGGERS]);
        self::assertSame(SettingsBundleService::BUNDLE_VERSION, $bundle['version']);
        $createdUid = $this->triggerRepository->getById($created->getValue())->getValue()->uid;
        self::assertSame([[
            'uid'          => $createdUid,
            'name'         => 'Bazarr cleans',
            'source'       => 'bazarr',
            'task_key'     => $task,
            'presets'      => [['uid' => $uid, 'name' => 'Anime cleanup']],
            'connection'   => null,
            'options_version' => 0,
        ]], $this->rows($bundle, 'triggers'));
        self::assertStringNotContainsString('tbr_bundle_trigger', (string) json_encode($bundle));

        $this->resetDatabase();
        $summary = $this->import($bundle);

        self::assertSame(1, $summary['triggers']);
        $triggers = $this->triggerRepository->listAll();
        self::assertTrue($triggers->isSuccess(), $triggers->getMessage());
        self::assertCount(1, $triggers->getValue());
        $imported = $triggers->getValue()[0];
        self::assertSame([$createdUid, 'Bazarr cleans', 'bazarr', $task], [$imported->uid, $imported->name, $imported->source, $imported->taskKey]);
        self::assertSame([], $summary['trigger_urls']);
        self::assertNull($imported->retiredHookPath);
        self::assertFalse($imported->isEnabled);
        self::assertNull($imported->tokenId);
        $presets = $this->taskPresetRepository->listAll();
        self::assertTrue($presets->isSuccess(), $presets->getMessage());
        self::assertSame([$presets->getValue()[0]->id], $imported->presetIds);
    }

    /**
     * A file from before the tasks were renamed brings in each trigger that has the name Tabularr
     * gave it, its source and its task numbered from 2, under the task's name now. A name a
     * person wrote, a name of another source, and the old name of another task stay as they are.
     */
    public function testATriggerNamedAfterTheOldNameOfItsTaskTakesTheNewName(): void
    {
        $convert = '5ae46524';
        $retime = 'e4fe9391';
        self::assertSame(['Convert ASS to SRT', 'Convert Embedded ASS to SRT'], V254TaskCatalogNames::LABELS[$convert]);
        self::assertSame(['Sync Subtitle Files', 'Retime Subtitle Files'], V254TaskCatalogNames::LABELS[$retime]);

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'triggers' => [
            ['name' => 'Sonarr: Convert ASS to SRT', 'source' => 'sonarr', 'task_key' => $convert, 'presets' => []],
            ['name' => 'Sonarr: Convert ASS to SRT 2', 'source' => 'sonarr', 'task_key' => $convert, 'presets' => []],
            ['name' => 'Script: Sync Subtitle Files', 'source' => 'script', 'task_key' => $retime, 'presets' => []],
            ['name' => 'Radarr: Sync Subtitle Files', 'source' => 'sonarr', 'task_key' => $retime, 'presets' => []],
            ['name' => 'Bazarr: Convert ASS to SRT', 'source' => 'bazarr', 'task_key' => $retime, 'presets' => []],
            ['name' => 'Convert ASS to SRT on grab', 'source' => 'radarr', 'task_key' => $convert, 'presets' => []],
            ['name' => 'Radarr: Convert ASS to SRT 2b', 'source' => 'radarr', 'task_key' => $convert, 'presets' => []],
        ]]);

        self::assertSame(7, $summary['triggers']);
        $names = array_keys($this->triggerConnections());
        sort($names);
        self::assertSame([
            'Bazarr: Convert ASS to SRT',
            'Convert ASS to SRT on grab',
            'Radarr: Convert ASS to SRT 2b',
            'Radarr: Sync Subtitle Files',
            'Script: Retime Subtitle Files',
            'Sonarr: Convert Embedded ASS to SRT',
            'Sonarr: Convert Embedded ASS to SRT 2',
        ], $names);
    }

    /** A trigger of the lock task from before either rename takes the name the task has now. */
    public function testATriggerOfTheLockTaskTakesItsNameThroughEveryRename(): void
    {
        $lock = '20c92dd9';

        $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'triggers' => [
            ['name' => 'Sonarr: Lock Metadata in Plex', 'source' => 'sonarr', 'task_key' => $lock, 'presets' => []],
            ['name' => 'Sonarr: Lock Episode Titles and Summaries in Plex 2', 'source' => 'sonarr', 'task_key' => $lock, 'presets' => []],
            ['name' => 'Sonarr: Lock Titles and Summaries in Plex 3', 'source' => 'sonarr', 'task_key' => $lock, 'presets' => []],
        ]]);

        $names = array_keys($this->triggerConnections());
        sort($names);
        self::assertSame(['Sonarr: Lock Titles and Summaries in Media Servers', 'Sonarr: Lock Titles and Summaries in Media Servers 2', 'Sonarr: Lock Titles and Summaries in Media Servers 3'], $names);
    }

    /**
     * A file written before Shorten Long Filenames was Shorten Long Paths for Windows names its
     * trigger after the new label, and its preset and schedule lose the options that counted words,
     * so each takes the default in characters.
     */
    public function testAFileFromBeforeShortenLongPathsForWindowsFollowsTheRename(): void
    {
        $shorten = '180674e4';

        $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'task_presets' => [
            ['preset_name' => 'Short', 'task_key' => $shorten, 'options' => ['fewest_title_words' => 2, 'fewest_show_title_words' => 1, 'shorten_show_title' => true]],
        ], 'schedules' => [
            ['schedule_name' => 'Nightly shortening', 'task_key' => $shorten, 'options' => ['fewest_title_words' => 2, 'dry_run' => true]] + $this->scheduleRow('Nightly shortening'),
        ], 'triggers' => [
            ['name' => 'Sonarr: Shorten Long Filenames', 'source' => 'sonarr', 'task_key' => $shorten, 'presets' => []],
        ]]);

        self::assertSame([['Short', ['shorten_show_title' => true]]], array_map(static fn(TaskPreset $preset): array => [$preset->presetName, $preset->options], $this->presets()));
        self::assertSame(['dry_run' => true], $this->schedules()[0]->options);
        self::assertSame(['Sonarr: Shorten Long Paths for Windows'], array_keys($this->triggerConnections()));
    }

    /** Setup finds its trigger by its connection after an import, unless one here is already its own. */
    public function testATriggersConnectionTravelsUnlessAnotherTriggerHereHoldsIt(): void
    {
        $task = TaskKeys::of(CleanSubtitleFiles::class);
        $this->ok($this->triggerRepository->create('Shows', 'sonarr', $task, [], null, true, connectionKey: 'sonarr'));
        $bundle = $this->export([SettingsBundleService::GROUP_TRIGGERS]);
        self::assertSame('sonarr', $this->rows($bundle, 'triggers')[0]['connection'] ?? null);

        $this->resetDatabase();
        $this->import($bundle);
        self::assertSame(['Shows' => 'sonarr'], $this->triggerConnections());

        $this->resetDatabase();
        $this->ok($this->triggerRepository->create('Shows', 'sonarr', $task, [], null, true));
        $this->import($bundle);
        self::assertSame(['Shows' => 'sonarr'], $this->triggerConnections(), 'a trigger of the name takes the connection it lacks');

        $this->resetDatabase();
        $this->ok($this->triggerRepository->create('Sonarr: Library Scan', 'sonarr', $task, [], null, true, connectionKey: 'sonarr'));
        $this->import($bundle);
        self::assertSame(['Shows' => null, 'Sonarr: Library Scan' => 'sonarr'], $this->triggerConnections());
    }

    /** @return array<string, string|null> */
    private function triggerConnections(): array
    {
        $keys = [];
        foreach ($this->triggerRepository->listAll()->getValue() as $trigger) {
            $keys[$trigger->name] = $trigger->connectionKey;
        }

        return $keys;
    }

    /** An existing trigger of the same name keeps its token, and its enabled state while the file changes nothing it does. */
    public function testAnImportedTriggerUpdatesTheOneOfTheSameNameAndKeepsItsToken(): void
    {
        $task = TaskKeys::of(CleanSubtitleFiles::class);
        $token = $this->apiTokenRepository->create('Bazarr', 'tbr_bundle_kept', ['triggers:fire'], [], null);
        self::assertTrue($token->isSuccess(), $token->getMessage());
        $created = $this->triggerRepository->create('bazarr CLEANS', 'bazarr', $task, [], $token->getValue(), true);
        self::assertTrue($created->isSuccess(), $created->getMessage());

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'triggers' => [
            ['name' => 'Bazarr cleans', 'source' => 'bazarr', 'task_key' => $task, 'presets' => []],
        ]]);

        self::assertSame(1, $summary['triggers']);
        self::assertSame([], $summary['switched_off']);
        $trigger = $this->triggerRepository->getById($created->getValue());
        self::assertTrue($trigger->isSuccess(), $trigger->getMessage());
        self::assertSame(['Bazarr cleans', 'bazarr', $token->getValue(), true], [
            $trigger->getValue()->name, $trigger->getValue()->source, $trigger->getValue()->tokenId, $trigger->getValue()->isEnabled,
        ]);
    }

    /** A trigger whose task, preset or source this installation lacks is skipped and named in the report. */
    public function testATriggerThisInstallationCannotRunIsSkippedAndNamed(): void
    {
        $this->ok($this->taskPresetRepository->createPreset('Tagging', TaskKeys::of(\App\Tasks\User\Manage\AddReleaseGroupTags::class)));
        $taggingUid = (string) $this->presets()[0]->uid;
        $task = TaskKeys::of(CleanSubtitleFiles::class);

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'triggers' => [
            ['name' => 'Gone task', 'source' => 'sonarr', 'task_key' => 'ffffffff', 'presets' => []],
            ['name' => 'Gone preset', 'source' => 'bazarr', 'task_key' => $task, 'presets' => [['name' => 'Missing']]],
            ['name' => 'Wrong preset', 'source' => 'bazarr', 'task_key' => $task, 'presets' => [['uid' => $taggingUid, 'name' => 'Tagging']]],
            ['name' => 'Name elsewhere', 'source' => 'bazarr', 'task_key' => $task, 'presets' => [['name' => 'Tagging']]],
            ['name' => 'Gone source', 'source' => 'plex', 'task_key' => $task, 'presets' => []],
            ['name' => 'Fine', 'source' => 'script', 'task_key' => $task, 'presets' => []],
        ]]);

        self::assertSame(1, $summary['triggers']);
        self::assertContains('Trigger "Gone task" was skipped. The task ffffffff does not exist.', $summary['skipped']);
        self::assertContains('Trigger "Gone preset" was skipped. Its preset "Missing" of Clean Subtitle Files does not exist here.', $summary['skipped']);
        self::assertContains('Trigger "Wrong preset" was skipped. Its preset "Tagging" belongs to another task.', $summary['skipped']);
        self::assertContains('Trigger "Name elsewhere" was skipped. Its preset "Tagging" of Clean Subtitle Files does not exist here.', $summary['skipped']);
        self::assertContains('Trigger "Gone source" was skipped. Unknown trigger source "plex". Supported: radarr, sonarr, lidarr, bazarr, script.', $summary['skipped']);
    }

    /**
     * The uid is part of the webhook URL another app holds, so a new trigger keeps the file's,
     * and the report names no URL to change.
     */
    public function testANewTriggerKeepsTheFilesUid(): void
    {
        $task = TaskKeys::of(CleanSubtitleFiles::class);
        $uid = str_repeat('a1', 16);

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'triggers' => [
            ['uid' => $uid, 'name' => 'Bazarr: Clean Subtitle Files', 'source' => 'bazarr', 'task_key' => $task, 'presets' => []],
        ]]);

        self::assertSame([1, []], [$summary['triggers'], $summary['trigger_urls']]);
        self::assertSame(['Bazarr: Clean Subtitle Files' => $uid], $this->triggerUids());
        self::assertNull($this->triggerRepository->getByUid($uid)->getValue()->retiredHookPath);
    }

    /**
     * A uid another trigger holds here is not taken from it. The arriving trigger gets one of its
     * own, the report names the old and new URL, and Settings, Triggers shows the old one.
     */
    public function testATakenUidGivesANewOneAndTheReportNamesBoth(): void
    {
        $task = TaskKeys::of(CleanSubtitleFiles::class);
        $uid = str_repeat('b2', 16);
        $this->ok($this->triggerRepository->create('Local hook', 'script', $task, [], null, true, $uid));

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'triggers' => [
            ['uid' => $uid, 'name' => 'Arrived', 'source' => 'bazarr', 'task_key' => $task, 'presets' => []],
        ]]);

        $uids = $this->triggerUids();
        self::assertSame($uid, $uids['Local hook']);
        self::assertNotSame($uid, $uids['Arrived']);
        self::assertSame([[
            'name' => 'Arrived', 'old_path' => '/hooks/triggers/' . $uid . '/arrived', 'new_path' => '/hooks/triggers/' . $uids['Arrived'] . '/arrived',
        ]], $summary['trigger_urls']);
        self::assertSame('/hooks/triggers/' . $uid, $this->triggerRepository->getByUid($uids['Arrived'])->getValue()->retiredHookPath);

        $outcome = SettingsBundleService::outcomeOf($summary, ['version' => SettingsBundleService::BUNDLE_VERSION]);
        self::assertSame([[
            'name' => 'Arrived', 'oldPath' => '/hooks/triggers/' . $uid . '/arrived', 'newPath' => '/hooks/triggers/' . $uids['Arrived'] . '/arrived',
        ]], $outcome->changedTriggerUrls);
        self::assertTrue($outcome->needsAttention());
    }

    /**
     * A trigger this installation has by name keeps its own uid, because an app here may call
     * it. The report names the file's URL beside it.
     */
    public function testATriggerOfTheSameNameKeepsItsUidAndTheReportNamesTheFilesOne(): void
    {
        $task = TaskKeys::of(CleanSubtitleFiles::class);
        $local = $this->triggerRepository->create('Bazarr cleans', 'bazarr', $task, [], null, true);
        self::assertTrue($local->isSuccess(), $local->getMessage());
        $kept = $this->triggerRepository->getById($local->getValue())->getValue()->uid;
        $fileUid = str_repeat('c3', 16);

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'triggers' => [
            ['uid' => $fileUid, 'name' => 'BAZARR CLEANS', 'source' => 'bazarr', 'task_key' => $task, 'presets' => []],
        ]]);

        self::assertSame($kept, $this->triggerUids()['BAZARR CLEANS']);
        self::assertSame([[
            'name' => 'BAZARR CLEANS', 'old_path' => '/hooks/triggers/' . $fileUid . '/bazarr-cleans', 'new_path' => '/hooks/triggers/' . $kept . '/bazarr-cleans',
        ]], $summary['trigger_urls']);
    }

    /**
     * The import dialog counts lists alone, so a section in another shape, or under another
     * key of the config group, applies nothing it did not show.
     */
    public function testASectionThatIsNotAListIsNotImported(): void
    {
        $task = TaskKeys::of(CleanSubtitleFiles::class);
        $summary = $this->import([
            'version'      => SettingsBundleService::BUNDLE_VERSION,
            'settings'     => ['a' => ['key' => 'general.theme', 'value' => 'dark']],
            'task_presets' => ['a' => ['preset_name' => 'Hidden', 'task_key' => $task, 'options' => []]],
            'triggers'     => ['a' => ['name' => 'Hidden', 'source' => 'script', 'task_key' => $task, 'presets' => []]],
            'schedules'    => ['a' => $this->scheduleRow('Hidden')],
            'ui_presets'   => ['a' => ['type' => 'filter', 'name' => 'Hidden', 'config' => []]],
        ]);

        self::assertSame([0, 0, 0, 0, 0], [$summary['settings'], $summary['task_presets'], $summary['triggers'], $summary['schedules'], $summary['ui_presets']]);
        self::assertNotContains('Hidden', $this->presetNames());
    }

    public function testAValueTheSettingDoesNotTakeKeepsThisInstallationsAndIsCounted(): void
    {
        $this->ok($this->appSettingsRepository->upsertRaw('logging.max_log_file_mb', '7'));

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'settings' => [
            ['key' => 'logging.max_log_file_mb', 'value' => '99999999999999999999'],
            ['key' => 'extensions.groups', 'value' => '{"a":'],
            ['key' => 'general.theme', 'value' => 'dark'],
        ]]);

        self::assertSame(1, $summary['settings']);
        self::assertSame('7', $this->settingValue('logging.max_log_file_mb'));
        self::assertContains("2 settings keep this installation's value, because the file's value is not one the setting takes.", $summary['skipped']);
    }

    /**
     * A file from before uids names a trigger by the number its URL held. Every arriving trigger
     * gets a uid, the report names the old URL where the file gave one, and a trigger here by
     * name that the file names no URL for is not reported.
     */
    public function testAFileWithoutUidsReportsEachNewTriggersUrl(): void
    {
        $task = TaskKeys::of(CleanSubtitleFiles::class);
        $this->ok($this->triggerRepository->create('Existing', 'script', $task, [], null, true));

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'triggers' => [
            ['name' => 'Existing', 'source' => 'script', 'task_key' => $task, 'presets' => []],
            ['name' => 'Arrived', 'source' => 'script', 'task_key' => $task, 'presets' => []],
            ['id' => 12, 'name' => 'Numbered', 'source' => 'script', 'task_key' => $task, 'presets' => []],
        ]]);

        $uids = $this->triggerUids();
        self::assertSame(3, $summary['triggers']);
        self::assertSame([
            ['name' => 'Arrived', 'old_path' => '', 'new_path' => '/hooks/triggers/' . $uids['Arrived'] . '/arrived'],
            ['name' => 'Numbered', 'old_path' => '/hooks/triggers/12/numbered', 'new_path' => '/hooks/triggers/' . $uids['Numbered'] . '/numbered'],
        ], $summary['trigger_urls']);
        self::assertSame('/hooks/triggers/12', $this->triggerRepository->getByUid($uids['Numbered'])->getValue()->retiredHookPath);
    }

    /** A file from before triggers carries none, so the group is read only from the version that writes it. */
    public function testAnOlderBundleCarriesNoTriggers(): void
    {
        $summary = $this->import(['version' => 5, 'triggers' => [
            ['name' => 'Early', 'source' => 'script', 'task_key' => TaskKeys::of(CleanSubtitleFiles::class), 'preset_names' => []],
        ]]);

        self::assertSame(0, $summary['triggers']);
        $triggers = $this->triggerRepository->listAll();
        self::assertTrue($triggers->isSuccess(), $triggers->getMessage());
        self::assertSame([], $triggers->getValue());
    }

    /** A preset renamed here after the export takes the bundle's options and keeps the name it has here. */
    public function testAPresetRenamedAfterExportIsUpdatedRatherThanCopied(): void
    {
        $task = TaskKeys::of(CleanSubtitleFiles::class);
        $created = $this->taskPresetRepository->createPreset('Anime cleanup', $task, '', ['dry_run' => true]);
        self::assertTrue($created->isSuccess(), $created->getMessage());
        $bundle = $this->export([SettingsBundleService::GROUP_TASK_PRESETS]);
        $uid = $this->presets()[0]->uid;
        self::assertSame($uid, $this->rows($bundle, 'task_presets')[0]['uid'] ?? null);
        $this->ok($this->taskPresetRepository->updatePreset($created->getValue(), ['preset_name' => 'Anime', 'task_key' => $task, 'options' => []]));

        $summary = $this->import($bundle);

        self::assertSame(1, $summary['task_presets']);
        $presets = $this->presets();
        self::assertCount(1, $presets);
        self::assertSame(['Anime', $uid, ['dry_run' => true]], [$presets[0]->presetName, $presets[0]->uid, $presets[0]->options]);
    }

    /** A preset new to this installation keeps the bundle's portable id, so the next import matches it. */
    public function testAnImportedPresetKeepsTheBundlesIdAndAPresetMatchedByNameKeepsItsOwn(): void
    {
        $task = TaskKeys::of(CleanSubtitleFiles::class);
        $this->ok($this->taskPresetRepository->createPreset('Local', $task));
        $localUid = $this->presets()[0]->uid;
        $newUid = str_repeat('0f', 16);

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'task_presets' => [
            ['uid' => $newUid, 'preset_name' => 'Arrived', 'task_key' => $task],
            ['uid' => str_repeat('1e', 16), 'preset_name' => 'LOCAL', 'task_key' => $task],
            ['uid' => 'not-a-uid', 'preset_name' => 'Shapeless', 'task_key' => $task],
        ]]);

        self::assertSame(3, $summary['task_presets']);
        $uids = [];
        foreach ($this->presets() as $preset) {
            $uids[$preset->presetName] = $preset->uid;
        }
        self::assertSame(['Arrived', 'Local', 'Shapeless'], array_keys($uids));
        self::assertSame([$newUid, $localUid], [$uids['Arrived'], $uids['Local']]);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string) $uids['Shapeless']);
    }

    /** A schedule and a trigger find a user preset by its uid and a built-in by its key, whatever either is called now. */
    public function testScheduleAndTriggerBindARenamedUserPresetAndARenamedBuiltIn(): void
    {
        $task = TaskKeys::of(CleanSubtitleFiles::class);
        self::assertTrue($this->db->exec("INSERT INTO task_presets (preset_name, task_key, builtin_key, uid) VALUES ('Standard Clean', '" . $task . "', '" . $task . ":standard', '" . str_repeat('2d', 16) . "')"));
        $builtInId = $this->presets()[0]->id;
        $user = $this->taskPresetRepository->createPreset('Anime cleanup', $task);
        self::assertTrue($user->isSuccess(), $user->getMessage());
        $userUid = $this->taskPresetRepository->getById($user->getValue())->getValue()->uid;
        $presetIds = [$builtInId, $user->getValue()];
        $this->ok($this->scheduleRepository->insertUserSchedule('Nightly clean', $task, $presetIds, [], [], new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS, null), true, '2026-01-01 00:00:00'));
        $this->ok($this->triggerRepository->create('Bazarr cleans', 'bazarr', $task, [$builtInId], null, false));
        $this->ok($this->triggerRepository->create('Script cleans', 'script', $task, [$user->getValue()], null, false));

        $bundle = $this->export([SettingsBundleService::GROUP_SCHEDULES, SettingsBundleService::GROUP_TRIGGERS]);
        $references = [['builtin_key' => $task . ':standard', 'name' => 'Standard Clean'], ['uid' => $userUid, 'name' => 'Anime cleanup']];
        self::assertSame($references, $this->rows($bundle, 'schedules')[0]['presets'] ?? null);
        self::assertSame([[$references[0]], [$references[1]]], array_column($this->rows($bundle, 'triggers'), 'presets'));

        foreach (['schedule_task_presets', 'schedules', 'trigger_task_presets', 'triggers'] as $table) {
            self::assertTrue($this->db->exec('DELETE FROM ' . $table));
        }
        self::assertTrue($this->db->exec("UPDATE task_presets SET preset_name = 'Standard' WHERE id = " . $builtInId));
        $this->ok($this->taskPresetRepository->updatePreset($user->getValue(), ['preset_name' => 'Anime', 'task_key' => $task]));

        $summary = $this->import($bundle);

        self::assertSame([1, 2], [$summary['schedules'], $summary['triggers']], implode(' ', $summary['skipped']));
        self::assertSame($presetIds, $this->schedules()[0]->presetIds);
        $triggers = $this->triggerRepository->listAll();
        self::assertTrue($triggers->isSuccess(), $triggers->getMessage());
        self::assertSame([[$builtInId], [$user->getValue()]], array_map(static fn($trigger): array => $trigger->presetIds, $triggers->getValue()));
    }

    /** A version 6 bundle names its presets, and its schedules and triggers still link by those names. */
    public function testAVersionSixBundleStillLinksPresetsByName(): void
    {
        $task = TaskKeys::of(CleanSubtitleFiles::class);
        $created = $this->taskPresetRepository->createPreset('Anime cleanup', $task);
        self::assertTrue($created->isSuccess(), $created->getMessage());

        $summary = $this->import(['version' => 6,
            'task_presets' => [['preset_name' => 'ANIME CLEANUP', 'task_key' => $task, 'options' => ['dry_run' => true]]],
            'schedules'    => [['schedule_name' => 'Nightly clean', 'task_key' => $task, 'preset_names' => ['anime cleanup']]],
            'triggers'     => [['name' => 'Bazarr cleans', 'source' => 'bazarr', 'task_key' => $task, 'preset_names' => ['Anime cleanup']]],
        ]);

        self::assertSame([1, 1, 1], [$summary['task_presets'], $summary['schedules'], $summary['triggers']], implode(' ', $summary['skipped']));
        self::assertCount(1, $this->presets());
        self::assertSame([$created->getValue()], $this->schedules()[0]->presetIds);
        $triggers = $this->triggerRepository->listAll();
        self::assertTrue($triggers->isSuccess(), $triggers->getMessage());
        self::assertSame([$created->getValue()], $triggers->getValue()[0]->presetIds);
    }

    /** A portable id that names a preset of another task here is not followed, and the report says so. */
    public function testAPortableIdOfAnotherTaskIsSkippedAndReported(): void
    {
        $this->ok($this->taskPresetRepository->createPreset('Tracks', TaskKeys::of(EditTracks::class)));
        $uid = (string) $this->presets()[0]->uid;
        $task = TaskKeys::of(CleanSubtitleFiles::class);

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION,
            'task_presets' => [['uid' => $uid, 'preset_name' => 'Cleanup', 'task_key' => $task]],
            'schedules'    => [['schedule_name' => 'Nightly clean', 'task_key' => $task, 'presets' => [['uid' => $uid, 'name' => 'Cleanup']]]],
        ]);

        self::assertSame([0, 0], [$summary['task_presets'], $summary['schedules']]);
        self::assertSame(['Tracks'], $this->presetNames());
        self::assertContains('The preset "Cleanup" was skipped, because its ID belongs to a preset of Edit Tracks here.', $summary['skipped']);
        self::assertContains('Schedule "Nightly clean" was skipped. Its preset "Cleanup" belongs to another task.', $summary['skipped']);
    }

    // Helpers

    /**
     * Favorites and recent paths travel as their own group, decoded so the file reads as
     * lists, and the settings group leaves them to it.
     */
    public function testFavoritesAndRecentPathsTravelAsTheirOwnGroup(): void
    {
        $this->ok($this->appSettingsRepository->upsertRaw('path_nav_favorites', '[{"id":"f1","path":"/media/tv","label":"TV"}]'));
        $this->ok($this->appSettingsRepository->upsertRaw('path_nav_recent_paths', '["/media/movies","/media/tv"]'));
        $this->ok($this->appSettingsRepository->upsertRaw('ui.bulk_rename_confirm_threshold', '50'));

        $bundle = $this->export([SettingsBundleService::GROUP_SETTINGS, SettingsBundleService::GROUP_PATHS]);

        self::assertSame(SettingsBundleService::BUNDLE_VERSION, $bundle['version']);
        self::assertSame(['ui.bulk_rename_confirm_threshold'], array_column($this->rows($bundle, 'settings'), 'key'));
        self::assertSame([
            'favorites' => [['id' => 'f1', 'path' => '/media/tv', 'label' => 'TV']],
            'recent'    => ['/media/movies', '/media/tv'],
        ], $bundle['paths']);

        $this->resetDatabase();
        $summary = $this->import($bundle);

        self::assertSame(3, $summary['paths']);
        self::assertSame(1, $summary['settings']);
        self::assertSame(['/media/movies', '/media/tv'], $this->settingList('path_nav_recent_paths'));
        self::assertSame([['id' => 'f1', 'path' => '/media/tv', 'label' => 'TV']], $this->settingList('path_nav_favorites'));
    }

    /** Unchecking Favorites & Recent Paths keeps this installation's lists. */
    public function testAnImportWithoutThePathsGroupKeepsTheLocalLists(): void
    {
        $this->ok($this->appSettingsRepository->upsertRaw('path_nav_recent_paths', '["/local"]'));

        $summary = $this->import([
            'version' => SettingsBundleService::BUNDLE_VERSION,
            'paths'   => ['favorites' => [], 'recent' => ['/elsewhere']],
            'settings' => [['key' => 'ui.bulk_rename_confirm_threshold', 'value' => '25']],
        ], [SettingsBundleService::GROUP_SETTINGS]);

        self::assertSame(['/local'], $this->settingList('path_nav_recent_paths'));
        self::assertContains('Left out at your request: Favorites & Recent Paths.', $summary['skipped']);
    }

    /**
     * A file older than format 11 holds the lists as settings rows. They import with the
     * paths group, so unchecking Settings still brings them and unchecking the paths group
     * leaves them out.
     */
    public function testAnOlderFileCarriesItsPathsInTheSettingsRows(): void
    {
        $older = [
            'version'  => 10,
            'settings' => [
                ['key' => 'path_nav_recent_paths', 'value' => '["/old"]'],
                ['key' => 'ui.bulk_rename_confirm_threshold', 'value' => '25'],
            ],
        ];

        $summary = $this->import($older, [SettingsBundleService::GROUP_PATHS]);
        self::assertSame(1, $summary['paths']);
        self::assertSame(0, $summary['settings']);
        self::assertSame(['/old'], $this->settingList('path_nav_recent_paths'));

        $this->ok($this->appSettingsRepository->upsertRaw('path_nav_recent_paths', '["/local"]'));
        $summary = $this->import($older, [SettingsBundleService::GROUP_SETTINGS]);
        self::assertSame(1, $summary['settings']);
        self::assertSame(['/local'], $this->settingList('path_nav_recent_paths'));
    }

    /** A file in a newer format is refused with a sentence the user can act on. */
    public function testANewerFormatAsksForAnUpgrade(): void
    {
        $result = $this->service->importBundle(['version' => SettingsBundleService::BUNDLE_VERSION + 1]);

        self::assertTrue($result->isFailure());
        self::assertSame('This file was written by a newer version of Tabularr. Upgrade before importing it.', $result->getMessage());
    }

    /**
     * Left Out of This File names what each encrypted part adds, so checking a part drops
     * its group and leaves the groups no file carries.
     */
    public function testTheLeftOutListLosesWhatEachEncryptedPartCarries(): void
    {
        self::assertSame(['Secrets adds these', "This Machine's Settings adds these", 'Every installation keeps its own'], self::leftOutHeadings([]));
        self::assertSame(["This Machine's Settings adds these", 'Every installation keeps its own'], self::leftOutHeadings([SettingsBundleService::GROUP_SECRETS]));
        self::assertSame(['Secrets adds these', 'Every installation keeps its own'], self::leftOutHeadings([SettingsBundleService::GROUP_MACHINE]));
        self::assertSame(['Every installation keeps its own'], self::leftOutHeadings(SettingsBundleService::SEALED_GROUPS));
    }

    /**
     * @param list<string> $sealed
     * @return list<string>
     */
    private static function leftOutHeadings(array $sealed): array
    {
        return array_column(SettingsBundleService::leftOut($sealed), 'heading');
    }

    /** The keys the paths group carries are the ones the path navigation stores its lists under. */
    public function testThePathKeysAreThePathNavigationLists(): void
    {
        self::assertSame(
            [PathNavRepository::FAVORITES_KEY, PathNavRepository::RECENT_PATHS_KEY],
            array_keys(SettingsBundleService::PATH_KEYS),
        );
    }

    /**
     * Fixture setup must succeed, or the test that follows proves nothing.
     *
     * @param Result<mixed> $result
     */
    private function ok(Result $result): void
    {
        self::assertFalse($result->isFailure(), 'Fixture setup failed: ' . $result->getMessage());
    }

    public function testAPlainExportCannotNameASealedGroup(): void
    {
        $this->secretsSection->expects(self::never())->method('export');
        $this->machineSection->expects(self::never())->method('export');

        $bundle = $this->export([SettingsBundleService::GROUP_SECRETS, SettingsBundleService::GROUP_MACHINE]);

        self::assertArrayNotHasKey(SettingsBundleService::GROUP_SECRETS, $bundle);
        self::assertArrayNotHasKey(SettingsBundleService::GROUP_MACHINE, $bundle);
        self::assertSame(SettingsBundleService::defaultGroups(), $bundle['groups']);
    }

    public function testASealedExportNeedsASealedGroupAndAPassword(): void
    {
        self::assertTrue($this->service->exportSealedBundle([SettingsBundleService::GROUP_SETTINGS], [], 'long enough password')->isFailure());
        $this->secretsSection->method('export')->willReturn(Result::successWithArray(['connections' => []]));
        $short = $this->service->exportSealedBundle([], [SettingsBundleService::GROUP_SECRETS], 'short');
        self::assertTrue($short->isFailure());
        self::assertStringContainsString('at least 12 characters', $short->getMessage());
    }

    public function testASealedFileCarriesNoPlaintextAndRoundTripsItsSecrets(): void
    {
        $secrets = ['connections' => [['id' => 'sonarr', 'name' => 'Sonarr', 'api_key' => 'plaintext-api-key-1234', 'enabled' => true]]];
        $this->secretsSection->method('export')->willReturn(Result::successWithArray($secrets));
        $this->machineSection->method('export')->willReturn(Result::successWithArray(['global' => ['server.port' => 8000]]));
        $sealed = $this->service->exportSealedBundle([SettingsBundleService::GROUP_SETTINGS], SettingsBundleService::SEALED_GROUPS, 'correct horse battery');
        self::assertTrue($sealed->isSuccess(), $sealed->getMessage());
        $file = json_encode($sealed->getValue(), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('plaintext-api-key-1234', $file);
        self::assertStringNotContainsString('server.port', $file);
        self::assertSame(SettingsBundleService::SEALED_VERSION, $sealed->getValue()['version']);

        $this->secretsSection->expects(self::once())->method('import')
            ->with(self::equalTo($secrets))
            ->willReturn(Result::successWithArray(['connections' => 1, 'notifications' => 0, 'account' => 0, 'api_tokens' => 0, 'triggers' => 0, 'keyed' => ['Sonarr']]));
        $this->machineSection->expects(self::once())->method('import')
            ->with(self::equalTo(['global' => ['server.port' => 8000]]))
            ->willReturn(Result::successWithInt(1));

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($file, true, 512, JSON_THROW_ON_ERROR);
        $result = $this->service->importBundle($decoded, [], 'correct horse battery');
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($result->getValue()['sealed']);
        self::assertSame(1, $result->getValue()['secrets']);
        self::assertSame(1, $result->getValue()['machine']);
        // The report's date is the one the tag vouches for, not one beside the header.
        self::assertIsArray($decoded['encryption']);
        $outcome = SettingsBundleService::outcomeOf($result->getValue(), ['exported_at' => '1999-01-01T00:00:00+00:00'] + $decoded);
        self::assertSame($decoded['encryption']['exported_at'], $outcome->exportedAt);
    }

    public function testASealedFileRefusesAWrongOrMissingPasswordAndImportsNothing(): void
    {
        $this->secretsSection->method('export')->willReturn(Result::successWithArray(['connections' => []]));
        $sealed = $this->service->exportSealedBundle([], [SettingsBundleService::GROUP_SECRETS], 'correct horse battery');
        self::assertTrue($sealed->isSuccess(), $sealed->getMessage());
        $this->secretsSection->expects(self::never())->method('import');

        $wrong = $this->service->importBundle($sealed->getValue(), [], 'wrong horse battery');
        self::assertTrue($wrong->isFailure());
        self::assertSame('The password is wrong. Nothing was imported.', $wrong->getMessage());
        $missing = $this->service->importBundle($sealed->getValue());
        self::assertTrue($missing->isFailure());
        self::assertStringContainsString('Enter the password', $missing->getMessage());
    }

    /**
     * The encrypted part of a file is JSON of its own, read only once the password opens it, so a
     * text with a NUL byte inside it is left out there, as one in the file's open part is.
     */
    public function testASealedFileLeavesOutATextWithANulByteInsideIt(): void
    {
        InputNulByteRefusals::take();
        $this->secretsSection->method('export')->willReturn(Result::successWithArray(['connections' => [['id' => 'sonarr', 'name' => "Sonarr\0", 'enabled' => true]]]));
        $sealed = $this->service->exportSealedBundle([], [SettingsBundleService::GROUP_SECRETS], 'correct horse battery');
        self::assertTrue($sealed->isSuccess(), $sealed->getMessage());

        $contents = $this->service->sealedContents($sealed->getValue(), 'correct horse battery');

        self::assertTrue($contents->isSuccess(), $contents->getMessage());
        $taken = InputNulByteRefusals::take();
        self::assertCount(1, $taken);
        self::assertStringContainsString('at `secrets[connections][0][name]`, Sonarr\0, holds a NUL byte', $taken[0]->getMessage());
    }

    /** The import dialog's picker learns only how much of each part the file carries. */
    public function testASealedFileTellsItsPartCountsOnlyToItsPassword(): void
    {
        $secrets = [
            'connections'   => [['id' => 'sonarr', 'name' => 'Sonarr', 'api_key' => 'plaintext-api-key-1234', 'enabled' => true]],
            'notifications' => [],
            'account'       => ['username' => 'admin', 'password_hash' => '$2y$10$abc'],
            'api_tokens'    => [['label' => 'A', 'token' => 'tbr_secret'], ['label' => 'B', 'token' => 'tbr_other']],
            'triggers'      => [],
        ];
        $this->secretsSection->method('export')->willReturn(Result::successWithArray($secrets));
        $sealed = $this->service->exportSealedBundle([SettingsBundleService::GROUP_TASK_PRESETS], [SettingsBundleService::GROUP_SECRETS], 'correct horse battery');
        self::assertTrue($sealed->isSuccess(), $sealed->getMessage());

        $contents = $this->service->sealedContents($sealed->getValue(), 'correct horse battery');

        self::assertTrue($contents->isSuccess(), $contents->getMessage());
        self::assertSame(
            [SettingsBundleService::GROUP_SECRETS => ['connections' => 1, 'notifications' => 0, 'account' => 1, 'api_tokens' => 2, 'triggers' => 0]],
            array_diff_key($contents->getValue(), [SettingsBundleService::GROUP_TASK_PRESETS => true]),
        );
        $answer = json_encode($contents->getValue(), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('plaintext-api-key-1234', $answer);
        self::assertStringNotContainsString('admin', $answer);

        $wrong = $this->service->sealedContents($sealed->getValue(), 'wrong horse battery');
        self::assertTrue($wrong->isFailure());
        self::assertSame('The password is wrong. Nothing was imported.', $wrong->getMessage());
        self::assertTrue($this->service->sealedContents(['version' => SettingsBundleService::BUNDLE_VERSION], 'correct horse battery')->isFailure());
    }

    /** Unchecking Secrets on an encrypted file keeps this installation's own. */
    public function testASealedImportLeavesAnUncheckedSealedPartAlone(): void
    {
        $this->secretsSection->method('export')->willReturn(Result::successWithArray(['account' => ['username' => 'admin', 'password_hash' => '$2y$10$abc']]));
        $this->machineSection->method('export')->willReturn(Result::successWithArray(['global' => ['server.port' => 8000]]));
        $sealed = $this->service->exportSealedBundle([], SettingsBundleService::SEALED_GROUPS, 'correct horse battery');
        self::assertTrue($sealed->isSuccess(), $sealed->getMessage());
        $this->secretsSection->expects(self::never())->method('import');
        $this->machineSection->expects(self::once())->method('import')->willReturn(Result::successWithInt(1));

        $result = $this->service->importBundle($sealed->getValue(), [SettingsBundleService::GROUP_MACHINE], 'correct horse battery');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertContains('Left out at your request: Secrets.', $result->getValue()['skipped']);
    }

    public function testAPlainFileCarryingSecretsAppliesNoneOfThem(): void
    {
        $this->secretsSection->expects(self::never())->method('import');
        $this->machineSection->expects(self::never())->method('import');

        $summary = $this->import([
            'version' => SettingsBundleService::BUNDLE_VERSION,
            SettingsBundleService::GROUP_SECRETS => ['account' => ['username' => 'intruder', 'password_hash' => '$2y$10$abc']],
            SettingsBundleService::GROUP_MACHINE => ['global' => ['security_authentication_method' => 'none']],
        ]);

        self::assertContains('This file carries secrets or machine settings without encryption, so they were not applied.', $summary['skipped']);
    }

    /**
     * @param list<string> $groups
     * @return array<string, mixed>
     */
    private function export(array $groups): array
    {
        $result = $this->service->exportBundle($groups);
        self::assertTrue($result->isSuccess(), 'Export failed: ' . $result->getMessage());

        // Every bundle must survive a JSON round trip. It is written to a file and read
        // back on another machine, never handed over as a live PHP array.
        $encoded = json_encode($result->getValue(), JSON_THROW_ON_ERROR);
        $decoded = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param array<string, mixed> $bundle
     * @return list<array<string, mixed>>
     */
    private function rows(array $bundle, string $group): array
    {
        self::assertArrayHasKey($group, $bundle, 'The bundle does not carry the "' . $group . '" group.');
        self::assertIsArray($bundle[$group]);

        $rows = [];
        foreach ($bundle[$group] as $row) {
            self::assertIsArray($row);
            /** @var array<string, mixed> $row */
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $bundle
     * @param list<string> $groups empty = every group the bundle carries
     * @return array{settings:int, paths:int, task_presets:int, schedules:int, triggers:int, trigger_urls:list<array{name:string, old_id:int, new_id:int}>, switched_off:list<array{kind:string, name:string, reason:string}>, ui_presets:int, tags:string, config:array{libraries:int, connections:int, global:int, missing_paths:list<string>, keys_needed:list<string>}, skipped:list<string>}
     */
    private function import(array $bundle, array $groups = []): array
    {
        $result = $this->service->importBundle($bundle, $groups);
        self::assertTrue($result->isSuccess(), 'Import failed: ' . $result->getMessage());

        /** @var array{settings:int, paths:int, task_presets:int, schedules:int, triggers:int, trigger_urls:list<array{name:string, old_id:int, new_id:int}>, switched_off:list<array{kind:string, name:string, reason:string}>, ui_presets:int, tags:string, config:array{libraries:int, connections:int, global:int, missing_paths:list<string>, keys_needed:list<string>}, skipped:list<string>} $summary */
        $summary = $result->getValue();

        return $summary;
    }

    private function libraryMediaServersMigration(MainDatabase $mainDatabase, Config $config, ResultHandler $resultHandler): LibraryMediaServersMigration
    {
        $versionedCache = self::createStub(VersionedCache::class);
        $versionedCache->method('bump')->willReturn(Result::success());
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnections')->willReturnCallback(fn(): array => $this->mediaServerConnections);

        return new LibraryMediaServersMigration(
            new ConfigJsonStore(new ConfigDocumentLoader(), new ConfigNormalizer(), $versionedCache, $resultHandler),
            new ConfigDocumentLoader(),
            $config,
            $registry,
            $mainDatabase,
            new SqliteRunnerFactory(),
            $versionedCache,
            self::createStub(LibraryProjection::class),
            self::createStub(LoggerInterface::class),
            $resultHandler,
        );
    }

    /**
     * A schedule row as a version 2 bundle carries it, naming its task by id.
     *
     * @return array<string, mixed>
     */
    private function versionTwoScheduleRow(string $name, string $taskId): array
    {
        $row = $this->scheduleRow($name);
        unset($row['task_key']);

        return $row + ['task_id' => $taskId];
    }

    /** @return array<string, mixed> */
    private function scheduleRow(string $name, int $intervalValue = 1): array
    {
        return [
            'schedule_name'  => $name,
            'kind'           => 'user',
            'task_key'        => TaskKeys::scan('scan'),
            'interval_value' => $intervalValue,
            'interval_unit'  => 'days',
            'anchor_time'    => '01:00',
            'enabled'        => true,
            'presets'        => [],
            'target_paths'   => [],
        ];
    }

    /** @return list<Schedule> */
    private function schedules(): array
    {
        $result = $this->scheduleRepository->listAll();
        self::assertTrue($result->isSuccess(), $result->getMessage());

        $schedules = [];
        foreach ($result->getValue() as $schedule) {
            self::assertInstanceOf(Schedule::class, $schedule);
            $schedules[] = $schedule;
        }

        return $schedules;
    }

    /** @return list<TaskPreset> */
    private function presets(): array
    {
        $result = $this->taskPresetRepository->listAll();
        self::assertTrue($result->isSuccess(), $result->getMessage());

        $presets = [];
        foreach ($result->getValue() as $preset) {
            self::assertInstanceOf(TaskPreset::class, $preset);
            $presets[] = $preset;
        }

        return $presets;
    }

    /** @return list<string> */
    private function presetNames(): array
    {
        return array_map(static fn(TaskPreset $preset): string => $preset->presetName, $this->presets());
    }

    /** @return list<UiPreset> */
    private function columnPresets(): array
    {
        $result = $this->uiPresetRepository->getColumnPresets();
        self::assertTrue($result->isSuccess(), $result->getMessage());

        $state = $result->getValue();
        self::assertIsArray($state);
        self::assertIsArray($state['presets'] ?? null);

        $presets = [];
        foreach ($state['presets'] as $preset) {
            self::assertInstanceOf(UiPreset::class, $preset);
            $presets[] = $preset;
        }

        return $presets;
    }

    private function columnPresetNamed(string $name): ?UiPreset
    {
        foreach ($this->columnPresets() as $preset) {
            if ($preset->name === $name) {
                return $preset;
            }
        }

        return null;
    }

    private function settingValue(string $key): string
    {
        $result = $this->appSettingsRepository->getByKey($key);
        if ($result->isFailure()) {
            return '';
        }
        $row = $result->getValue();
        $value = is_array($row) ? ($row['value'] ?? null) : null;

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * A JSON setting as the repository decodes it.
     *
     * @return array<mixed>
     */
    private function settingList(string $key): array
    {
        $row = $this->appSettingsRepository->getByKey($key)->getValue();
        $value = is_array($row) ? ($row['value'] ?? null) : null;

        return is_array($value) ? $value : [];
    }

    /** Empty every table the bundle touches, standing in for a fresh installation. */
    /**
     * A Media Table control's setting key, read from its owner rather than written out:
     * MediaControlRegistry names every `media_table.*` key and a PHPStan rule keeps it
     * that way, tests included.
     */
    private static function controlSettingKey(string $control): string
    {
        $settingKey = MediaControlRegistry::descriptor($control)['settingKey'] ?? null;
        self::assertNotNull($settingKey, 'Unknown Media Table control: ' . $control);

        return $settingKey;
    }

    private function presetId(string $name): string
    {
        $statement = $this->db->prepare('SELECT id FROM ui_presets WHERE name = :name');
        self::assertNotFalse($statement);
        $statement->bindValue(':name', $name, SQLITE3_TEXT);
        $result = $statement->execute();
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($row);
        self::assertIsInt($row['id']);

        return (string) $row['id'];
    }

    /** @return array<string, string> each trigger's uid by its name */
    private function triggerUids(): array
    {
        $triggers = $this->triggerRepository->listAll();
        self::assertTrue($triggers->isSuccess(), $triggers->getMessage());
        $ids = [];
        foreach ($triggers->getValue() as $trigger) {
            $ids[$trigger->name] = $trigger->uid;
        }

        return $ids;
    }

    // What a plain file may switch on

    public function testANewScheduleAndTriggerArriveOffAndAreListed(): void
    {
        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'schedules' => [
            $this->scheduleRow('Nightly scan'),
            [...$this->scheduleRow('Off in the file'), 'enabled' => false],
        ], 'triggers' => [
            ['name' => 'Bazarr cleans', 'source' => 'bazarr', 'task_key' => TaskKeys::of(CleanSubtitleFiles::class), 'presets' => []],
        ]]);

        self::assertSame([false, false], array_map(static fn(Schedule $schedule): bool => $schedule->enabled, $this->schedules()));
        self::assertSame([
            ['kind' => 'schedule', 'name' => 'Nightly scan', 'reason' => 'new'],
            ['kind' => 'trigger', 'name' => 'Bazarr cleans', 'reason' => 'new'],
        ], $summary['switched_off']);
        $outcome = SettingsBundleService::outcomeOf($summary, []);
        self::assertSame(['Nightly scan: new schedule', 'Bazarr cleans: new trigger'], $outcome->switchedOff);
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('changedScheduleParts')]
    public function testAScheduleTheFileChangesArrivesOff(array $change): void
    {
        $this->ok($this->taskPresetRepository->createPreset('Known preset', TaskKeys::scan('scan')));
        $this->seedUserSchedule('Nightly scan', true);

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'schedules' => [[...$this->scheduleRow('NIGHTLY scan'), ...$change]]]);

        self::assertCount(1, $this->schedules());
        self::assertFalse($this->schedules()[0]->enabled);
        self::assertSame([['kind' => 'schedule', 'name' => 'NIGHTLY scan', 'reason' => 'changed']], $summary['switched_off']);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function changedScheduleParts(): iterable
    {
        yield 'task' => [['task_key' => TaskKeys::of(CleanSubtitleFiles::class)]];
        yield 'presets' => [['presets' => [['name' => 'Known preset']]]];
        yield 'options' => [['options' => ['scan_depth' => 4]]];
        yield 'paths' => [['target_paths' => ['/etc']]];
        yield 'interval' => [['interval_value' => 2]];
        yield 'unit' => [['interval_unit' => 'hours']];
        yield 'anchor' => [['anchor_time' => '02:00']];
    }

    #[DataProvider('bothStates')]
    public function testAScheduleTheFileDoesNotChangeKeepsItsState(bool $here): void
    {
        $this->seedUserSchedule('Nightly scan', $here);

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'schedules' => [$this->scheduleRow('Nightly scan')]]);

        self::assertSame(1, $summary['schedules']);
        self::assertSame([], $summary['switched_off']);
        self::assertSame([$here, '2026-01-01 01:00:00'], [$this->schedules()[0]->enabled, $this->schedules()[0]->nextDueAt]);
    }

    /** @return iterable<string, array{bool}> */
    public static function bothStates(): iterable
    {
        yield 'on' => [true];
        yield 'off' => [false];
    }

    public function testTheFileMayTurnAScheduleOff(): void
    {
        $this->seedUserSchedule('Nightly scan', true);
        $this->ok($this->scheduleRepository->insertSystemSchedule('database-backup', 'Backups', TaskKeys::of(BackUpDatabaseSystemTask::class), [], new ScheduleCadence(3, 'days', '01:00'), '2026-01-01 01:00:00'));

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'schedules' => [
            [...$this->scheduleRow('Nightly scan'), 'enabled' => false],
            ['kind' => 'system', 'system_key' => 'database-backup', 'interval_value' => 3, 'interval_unit' => 'days', 'anchor_time' => '01:00', 'enabled' => false],
        ]]);

        self::assertSame([false, false], array_map(static fn(Schedule $schedule): bool => $schedule->enabled, $this->schedules()));
        self::assertSame(['Nightly scan: schedule the file turns off', 'Backups: schedule the file turns off'], SettingsBundleService::outcomeOf($summary, [])->switchedOff);
    }

    /** Two schedules of one name each take their own row of the file. */
    public function testSchedulesOfOneNameAreMatchedToWhatTheyDo(): void
    {
        $this->seedUserSchedule('Nightly scan', true, '01:00');
        $this->seedUserSchedule('Nightly scan', true, '05:00');
        $bundle = $this->export([SettingsBundleService::GROUP_SCHEDULES]);
        $bundle['schedules'] = array_reverse($this->rows($bundle, 'schedules'));

        $summary = $this->import($bundle);

        self::assertSame([], $summary['switched_off']);
        self::assertSame(['01:00', '05:00'], array_map(static fn(Schedule $schedule): ?string => $schedule->anchorTime, $this->schedules()));
        self::assertSame([true, true], array_map(static fn(Schedule $schedule): bool => $schedule->enabled, $this->schedules()));
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('builtInChanges')]
    public function testABuiltInScheduleTheFileChangesIsLeftOff(array $change, bool $stays): void
    {
        $this->ok($this->scheduleRepository->insertSystemSchedule('scan-and-update', 'Scan & Update', TaskKeys::scan('scan-and-update'), [], new ScheduleCadence(3, 'days', '01:00'), '2026-01-01 01:00:00'));

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'schedules' => [
            [...['kind' => 'system', 'system_key' => 'scan-and-update', 'interval_mode' => 'fixed', 'interval_value' => 3, 'interval_unit' => 'days', 'anchor_time' => '01:00', 'enabled' => true], ...$change],
        ]]);

        self::assertSame(1, $summary['schedules']);
        self::assertSame($stays, $this->schedules()[0]->enabled);
        self::assertSame($stays ? [] : [['kind' => 'schedule', 'name' => 'Scan & Update', 'reason' => 'changed']], $summary['switched_off']);
    }

    /** @return iterable<string, array{array<string, mixed>, bool}> */
    public static function builtInChanges(): iterable
    {
        yield 'nothing' => [[], true];
        yield 'interval' => [['interval_value' => 2], false];
        yield 'unit' => [['interval_unit' => 'hours'], false];
        yield 'anchor' => [['anchor_time' => '02:00'], false];
        yield 'mode' => [['interval_mode' => 'automatic'], false];
    }

    public function testABuiltInScheduleThatIsOffHereStaysOff(): void
    {
        $this->ok($this->scheduleRepository->insertSystemSchedule('database-backup', 'Backups', TaskKeys::of(BackUpDatabaseSystemTask::class), [], new ScheduleCadence(3, 'days', '01:00'), '2026-01-01 01:00:00'));
        $this->ok($this->scheduleRepository->setEnabled($this->schedules()[0]->id, false));

        $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'schedules' => [
            ['kind' => 'system', 'system_key' => 'database-backup', 'interval_value' => 3, 'interval_unit' => 'days', 'anchor_time' => '01:00', 'enabled' => true],
        ]]);

        self::assertFalse($this->schedules()[0]->enabled);
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('changedTriggerParts')]
    public function testATriggerTheFileChangesArrivesOffAndKeepsItsToken(array $change): void
    {
        $task = TaskKeys::of(CleanSubtitleFiles::class);
        $this->ok($this->taskPresetRepository->createPreset('Cleanup', $task));
        $token = $this->apiTokenRepository->create('Bazarr', 'tbr_bundle_off', ['triggers:fire'], [], null);
        self::assertTrue($token->isSuccess(), $token->getMessage());
        $created = $this->triggerRepository->create('Bazarr cleans', 'bazarr', $task, [], $token->getValue(), true);
        self::assertTrue($created->isSuccess(), $created->getMessage());

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'triggers' => [
            [...['name' => 'Bazarr cleans', 'source' => 'bazarr', 'task_key' => $task, 'presets' => []], ...$change],
        ]]);

        $trigger = $this->triggerRepository->getById($created->getValue())->getValue();
        self::assertSame([false, $token->getValue()], [$trigger->isEnabled, $trigger->tokenId]);
        self::assertSame([['kind' => 'trigger', 'name' => 'Bazarr cleans', 'reason' => 'changed']], $summary['switched_off']);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function changedTriggerParts(): iterable
    {
        yield 'source' => [['source' => 'script']];
        yield 'task' => [['task_key' => TaskKeys::of(EditTracks::class)]];
        yield 'presets' => [['presets' => [['name' => 'Cleanup']]]];
    }

    /** A trigger the file would change but may not store keeps its switch. */
    public function testARefusedTriggerKeepsItsSwitch(): void
    {
        $created = $this->triggerRepository->create('Bazarr cleans', 'bazarr', TaskKeys::of(CleanSubtitleFiles::class), [], null, true);
        self::assertTrue($created->isSuccess(), $created->getMessage());

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'triggers' => [
            ['name' => 'Bazarr cleans', 'source' => 'nowhere', 'task_key' => TaskKeys::of(CleanSubtitleFiles::class), 'presets' => []],
        ]]);

        self::assertTrue($this->triggerRepository->getById($created->getValue())->getValue()->isEnabled);
        self::assertSame([], $summary['switched_off']);
        self::assertCount(1, $summary['skipped']);
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('presetRows')]
    public function testWhatUsesAPresetTheFileChangesArrivesOff(array $change, bool $byUid, bool $stays): void
    {
        $task = TaskKeys::of(CleanSubtitleFiles::class);
        $this->ok($this->taskPresetRepository->createPreset('Cleanup', $task, 'Mine', ['a' => 1, 'b' => ['x' => 'y', 'z' => 2]]));
        $this->ok($this->taskPresetRepository->createPreset('Other', $task));
        $presets = array_column($this->presets(), 'id', 'presetName');
        foreach (['Cleans' => 'Cleanup', 'Others' => 'Other'] as $name => $preset) {
            $this->ok($this->scheduleRepository->insertUserSchedule($name, $task, [$presets[$preset]], [], [], new ScheduleCadence(1, 'days'), true, '2026-01-01 01:00:00'));
            $this->ok($this->triggerRepository->create($name, 'bazarr', $task, [$presets[$preset]], null, true));
        }
        $this->seedUserSchedule('No preset', true);
        $uid = array_column($this->presets(), 'uid', 'presetName')['Cleanup'];

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'preset_descriptions_written' => true, 'task_presets' => [
            [...['preset_name' => $byUid ? 'Renamed there' : 'CLEANUP', 'uid' => $byUid ? $uid : '', 'task_key' => $task, 'options' => ['b' => ['z' => 2, 'x' => 'y'], 'a' => 1]], ...$change],
            ['preset_name' => 'Brand new', 'task_key' => $task, 'options' => ['a' => 5]],
        ]]);

        self::assertSame(2, $summary['task_presets']);
        self::assertSame(
            ['Cleans' => $stays, 'No preset' => true, 'Others' => true],
            array_column(array_map(static fn(Schedule $schedule): array => ['name' => $schedule->scheduleName, 'on' => $schedule->enabled], $this->schedules()), 'on', 'name'),
        );
        self::assertSame(
            ['Cleans' => $stays, 'Others' => true],
            array_column(array_map(static fn(\App\Tasks\Triggers\Trigger $trigger): array => ['name' => $trigger->name, 'on' => $trigger->isEnabled], $this->triggerRepository->listAll()->getValue()), 'on', 'name'),
        );
        self::assertSame(
            $stays ? [] : ['Cleans: schedule whose preset the file changes', 'Cleans: trigger whose preset the file changes'],
            SettingsBundleService::outcomeOf($summary, [])->switchedOff,
        );
    }

    /** @return iterable<string, array{array<string, mixed>, bool, bool}> */
    public static function presetRows(): iterable
    {
        yield 'changed, by name' => [['options' => ['a' => 2]], false, false];
        yield 'changed, by id' => [['options' => ['a' => 2]], true, false];
        yield 'changed, no options' => [['options' => []], true, false];
        yield 'the same options in another order' => [[], false, true];
        yield 'another description alone' => [['description' => 'Theirs'], true, true];
    }

    /** A schedule the presets switched off stays off and is listed once when the file holds it too. */
    public function testAScheduleOfAChangedPresetIsListedOnce(): void
    {
        $task = TaskKeys::of(CleanSubtitleFiles::class);
        $this->ok($this->taskPresetRepository->createPreset('Cleanup', $task, '', ['a' => 1]));
        $this->ok($this->scheduleRepository->insertUserSchedule('Cleans', $task, [$this->presets()[0]->id], [], [], new ScheduleCadence(1, 'days'), true, '2026-01-01 01:00:00'));
        $bundle = $this->export([SettingsBundleService::GROUP_TASK_PRESETS, SettingsBundleService::GROUP_SCHEDULES]);
        $bundle['task_presets'] = [[...$this->rows($bundle, 'task_presets')[0], 'options' => ['a' => 2]]];

        $summary = $this->import($bundle);

        self::assertFalse($this->schedules()[0]->enabled);
        self::assertSame([['kind' => 'schedule', 'name' => 'Cleans', 'reason' => 'preset']], $summary['switched_off']);
    }

    public function testAScheduleOfAnUnknownTaskOrUnderTheShortestIntervalIsRefusedByName(): void
    {
        $this->minimumInterval = 15;
        $this->ok($this->scheduleRepository->insertSystemSchedule('database-backup', 'Backups', TaskKeys::of(BackUpDatabaseSystemTask::class), [], new ScheduleCadence(3, 'days', '01:00'), '2026-01-01 01:00:00'));
        $this->seedUserSchedule('Here', true);

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'schedules' => [
            [...$this->scheduleRow('Unknown'), 'task_key' => 'ffffffff'],
            [...$this->scheduleRow('Every minute'), 'interval_unit' => 'minutes'],
            [...$this->scheduleRow('Here', 14), 'interval_unit' => 'minutes'],
            [...$this->scheduleRow('Every quarter', 15), 'interval_unit' => 'minutes'],
            ['kind' => 'system', 'system_key' => 'database-backup', 'interval_value' => 5, 'interval_unit' => 'minutes'],
        ]]);

        self::assertSame(1, $summary['schedules']);
        self::assertSame(['Backups' => [true, 3], 'Every quarter' => [false, 15], 'Here' => [true, 1]], array_column(array_map(
            static fn(Schedule $schedule): array => ['name' => $schedule->scheduleName, 'is' => [$schedule->enabled, $schedule->intervalValue]],
            $this->schedules(),
        ), 'is', 'name'));
        self::assertCount(4, $summary['skipped']);
        self::assertSame('Schedule "Unknown" was skipped, because its task does not exist here.', $summary['skipped'][0]);
        foreach (['Every minute', 'Here', 'Backups'] as $index => $name) {
            self::assertStringStartsWith('Schedule "' . $name . '" was skipped. A schedule runs no more often than every 15 minutes.', $summary['skipped'][$index + 1]);
        }
        self::assertSame([['kind' => 'schedule', 'name' => 'Every quarter', 'reason' => 'new']], $summary['switched_off']);
    }

    /** A schedule of a task that can no longer run on one is imported and stays off, with the reason. */
    public function testAScheduleOfATaskThatCannotRunOnOneIsImportedTurnedOff(): void
    {
        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'schedules' => [
            [...$this->scheduleRow('Nightly Remux'), 'task_key' => TaskKeys::of(\App\Tasks\User\Convert\Remux::class)],
        ]]);

        self::assertSame(1, $summary['schedules']);
        self::assertFalse($this->schedules()[0]->enabled);
        self::assertSame(
            ['Schedule "Nightly Remux" was imported turned off. Remux cannot run on a schedule, because it does the same work on every file at each run, so each run would change the files the last run already changed.'],
            $summary['skipped'],
        );
    }

    /**
     * A schedule whose preset sets an option its task refuses on a schedule is imported, and the
     * report says it will not run, while a preset the task allows is imported without a word.
     */
    public function testAScheduleOfARefusedPresetIsImportedWithTheReason(): void
    {
        $task = TaskKeys::of(\App\Tasks\User\Convert\ConvertToMkv::class);
        $this->ok($this->taskPresetRepository->createPreset('MKV again', $task, '', ['include_extensions' => ['mkv']]));
        $this->ok($this->taskPresetRepository->createPreset('AVI files', $task, '', ['include_extensions' => ['avi']]));
        $ids = array_column(array_map(static fn(TaskPreset $preset): array => ['name' => $preset->presetName, 'id' => $preset->id], $this->presets()), 'id', 'name');
        $this->ok($this->scheduleRepository->insertUserSchedule('Every MKV', $task, [$ids['MKV again']], [], [], new ScheduleCadence(1, 'days'), true, '2026-01-01 01:00:00'));
        $this->ok($this->scheduleRepository->insertUserSchedule('Every AVI', $task, [$ids['AVI files']], [], [], new ScheduleCadence(1, 'days'), true, '2026-01-01 01:00:00'));
        $bundle = $this->export([SettingsBundleService::GROUP_TASK_PRESETS, SettingsBundleService::GROUP_SCHEDULES]);

        $summary = $this->import($bundle);

        self::assertSame(2, $summary['schedules']);
        self::assertSame(
            ['Schedule "Every MKV" was imported, but it does not run until its preset changes. Convert to MKV cannot run on a schedule with mkv in Required Extensions, because each run converts every MKV file to MKV again.'],
            $summary['skipped'],
        );
    }

    /**
     * A settings file may give a schedule options of its own, which a launch reads over its
     * preset. The Schedules page shows none of them, so a person could not see or change one
     * the task refuses on a schedule, and the import leaves that option out, keeps the others,
     * and says so, so the schedule runs with its preset or the task's defaults.
     */
    public function testAScheduleWhoseOwnOptionsAreRefusedIsImportedWithoutThem(): void
    {
        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'schedules' => [
            [...$this->scheduleRow('Nightly extract'), 'task_key' => TaskKeys::of(\App\Tasks\User\Subtitles\ExtractSubtitles::class), 'options' => ['overwrite_existing' => true, 'track_numbers' => true]],
        ]]);

        self::assertSame(1, $summary['schedules']);
        self::assertSame(['track_numbers' => true], $this->schedules()[0]->options);
        self::assertSame(
            ['Schedule "Nightly extract" was imported without the option Replace Existing Output Files that the file gave it, so it takes that option from its preset or from the task\'s defaults and runs. Extract Subtitles cannot run on a schedule with Replace Existing Output Files on, because each run extracts every subtitle again and moves the last copy to the trash.'],
            $summary['skipped'],
        );
    }

    /** A sealed file sets every switch, and nothing it changes is listed as off. */
    public function testASealedFileKeepsItsSwitches(): void
    {
        $task = TaskKeys::of(CleanSubtitleFiles::class);
        $this->minimumInterval = 15;
        $this->ok($this->taskPresetRepository->createPreset('Cleanup', $task, '', ['a' => 1]));
        $this->ok($this->scheduleRepository->insertUserSchedule('Cleans', $task, [$this->presets()[0]->id], [], [], new ScheduleCadence(1, 'days'), true, '2026-01-01 01:00:00'));
        $this->seedUserSchedule('Off here', false);
        $this->ok($this->triggerRepository->create('Bazarr cleans', 'bazarr', $task, [], null, true));

        $sealed = (new \App\Backup\SettingsBundle\SettingsBundleCipher())->seal((string) json_encode(['version' => SettingsBundleService::BUNDLE_VERSION,
            'task_presets' => [['preset_name' => 'Cleanup', 'task_key' => $task, 'options' => ['a' => 2]]],
            'schedules' => [$this->scheduleRow('Off here', 2), $this->scheduleRow('New'), [...$this->scheduleRow('Every minute'), 'interval_unit' => 'minutes'], [...$this->scheduleRow('Unknown'), 'task_key' => 'ffffffff']],
            'triggers' => [['name' => 'Bazarr cleans', 'source' => 'script', 'task_key' => $task, 'presets' => []]],
        ]), 'correct horse', SettingsBundleService::SEALED_VERSION);
        self::assertTrue($sealed->isSuccess(), $sealed->getMessage());
        $import = $this->service->importBundle($sealed->getValue(), [], 'correct horse');

        self::assertTrue($import->isSuccess(), $import->getMessage());
        self::assertSame([], $import->getValue()['switched_off']);
        self::assertSame(
            ['Cleans' => true, 'Every minute' => true, 'New' => true, 'Off here' => true, 'Unknown' => true],
            array_column(array_map(static fn(Schedule $schedule): array => ['name' => $schedule->scheduleName, 'on' => $schedule->enabled], $this->schedules()), 'on', 'name'),
        );
        self::assertTrue($this->triggerRepository->listAll()->getValue()[0]->isEnabled);
    }

    /**
     * A trigger of a task that a trigger can no longer start is imported, because a person made
     * it, but turned off with the reason, from a sealed file too, which turns every other one on.
     */
    public function testATriggerOfATaskATriggerCannotStartIsImportedTurnedOff(): void
    {
        $sealed = (new \App\Backup\SettingsBundle\SettingsBundleCipher())->seal((string) json_encode(['version' => SettingsBundleService::BUNDLE_VERSION,
            'triggers' => [['name' => 'Retimes', 'source' => 'script', 'task_key' => 'e4fe9391', 'presets' => []]],
        ]), 'correct horse', SettingsBundleService::SEALED_VERSION);
        self::assertTrue($sealed->isSuccess(), $sealed->getMessage());

        $import = $this->service->importBundle($sealed->getValue(), [], 'correct horse');

        self::assertTrue($import->isSuccess(), $import->getMessage());
        self::assertSame(1, $import->getValue()['triggers']);
        self::assertFalse($this->triggerRepository->listAll()->getValue()[0]->isEnabled);
        self::assertSame(
            ['Trigger "Retimes" was imported turned off. A trigger cannot start Retime Subtitle Files, because it changes each file by a judgment a person makes about that file, such as how far to move its subtitles or where to split it.'],
            $import->getValue()['skipped'],
        );
    }

    /** A failed import still says what it left off before it stopped. */
    public function testAFailedImportNamesWhatItSwitchedOff(): void
    {
        $task = TaskKeys::of(CleanSubtitleFiles::class);
        $this->ok($this->taskPresetRepository->createPreset('Cleanup', $task, '', ['a' => 1]));
        $this->ok($this->scheduleRepository->insertUserSchedule('Cleans', $task, [$this->presets()[0]->id], [], [], new ScheduleCadence(1, 'days'), true, '2026-01-01 01:00:00'));
        $this->db->exec("CREATE TRIGGER no_new_schedule BEFORE INSERT ON schedules BEGIN SELECT RAISE(ABORT, 'no'); END");

        $result = $this->service->importBundle(['version' => SettingsBundleService::BUNDLE_VERSION,
            'task_presets' => [['preset_name' => 'Cleanup', 'task_key' => $task, 'options' => ['a' => 2]]],
            'schedules' => [$this->scheduleRow('New')],
        ]);

        self::assertTrue($result->isFailure());
        self::assertStringEndsWith('Switched off here: "Cleans".', $result->getMessage());
        self::assertFalse($this->schedules()[0]->enabled);
    }

    /** A connection's own tag sync schedule is a schedule too. */
    public function testAConnectionsOwnSyncScheduleArrivesOffAndIsListed(): void
    {
        $this->ok($this->scheduleRepository->insertUserSchedule('Seed', TaskKeys::scan('scan'), [], [], [], new ScheduleCadence(1, 'days'), true, '2026-01-01 01:00:00'));
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type, enabled) VALUES (3, 'sonarr_main', 'Sonarr Main', 'sonarr', 1)"));

        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION, 'tags' => [
            'version' => \App\Library\TitleTags\TitleTagConfigurationTransfer::FORMAT_VERSION, 'tags' => [],
            'tag_sync_connections' => [['connection_key' => 'sonarr_main', 'connection_type' => 'sonarr', 'sync_kind' => 'automatic',
                'direction_kind' => 'pull', 'schedule_kind' => 'own', 'interval_minutes' => 90, 'filters_json' => '[]']],
        ]], [SettingsBundleService::GROUP_TAGS]);

        self::assertSame(['Sync Title Tags: Sonarr Main: new schedule'], SettingsBundleService::outcomeOf($summary, [])->switchedOff, implode(' ', $summary['skipped']));
    }

    /** A tag rule is work, so a plain file's arrives off and is listed, and a failed import names it too. */
    public function testATagRuleArrivesOffAndIsListed(): void
    {
        $bundle = self::tagRuleBundle();
        $this->insertRule('Here', 1, '{"mine":true}');

        $summary = $this->import($bundle, [SettingsBundleService::GROUP_TAGS]);

        $outcome = SettingsBundleService::outcomeOf($summary, []);
        self::assertSame(['Anime: new tag rule'], $outcome->switchedOff, implode(' ', $summary['skipped']));
        self::assertTrue($outcome->needsAttention());
        self::assertSame(['Anime:0', 'Guard:1', 'Here:1', 'Idle:0'], $this->definitionSwitches());
        self::assertSame('{"mine":true}', $this->db->querySingle("SELECT config_json FROM tag_definitions WHERE name = 'Here'"));
    }

    public function testASealedFilesTagRuleKeepsItsSwitch(): void
    {
        $sealed = (new \App\Backup\SettingsBundle\SettingsBundleCipher())->seal((string) json_encode(self::tagRuleBundle()), 'correct horse', SettingsBundleService::SEALED_VERSION);
        self::assertTrue($sealed->isSuccess(), $sealed->getMessage());
        $import = $this->service->importBundle($sealed->getValue(), [], 'correct horse');

        self::assertTrue($import->isSuccess(), $import->getMessage());
        self::assertSame([], $import->getValue()['switched_off']);
        self::assertSame(['Anime:1', 'Guard:1', 'Here:0', 'Idle:0'], $this->definitionSwitches());
    }

    /** @return array<string, mixed> */
    private static function tagRuleBundle(): array
    {
        $config = '{"assignment_mode":"maintain","file_match_mode":"any_file","conditions":[{"source":"title","field":"kind","operator":"eq","values":["movie"],"connector":"and","enabled":true}]}';

        return ['version' => SettingsBundleService::BUNDLE_VERSION, 'tags' => [
            'version' => \App\Library\TitleTags\TitleTagConfigurationTransfer::FORMAT_VERSION, 'tags' => [],
            'tag_definitions' => [
                ['id' => 1, 'kind' => 'rule', 'name' => 'Anime', 'enabled' => 1, 'config_json' => $config],
                ['id' => 2, 'kind' => 'rule', 'name' => 'HERE', 'enabled' => 0, 'config_json' => $config],
                ['id' => 3, 'kind' => 'rule', 'name' => 'Idle', 'enabled' => 0, 'config_json' => $config],
                ['id' => 4, 'kind' => 'policy', 'name' => 'Guard', 'enabled' => 1, 'config_json' => '{"policy_type":"block_mutation"}'],
            ],
        ]];
    }

    private function insertRule(string $name, int $enabled, string $config): void
    {
        self::assertTrue($this->db->exec("INSERT INTO tag_definitions (kind, name, name_normalized, enabled, config_json, created_at, updated_at)
            VALUES ('rule', '{$name}', '" . strtolower($name) . "', {$enabled}, '{$config}', '2026-01-01', '2026-01-01')"));
    }

    /** @return list<string> */
    private function definitionSwitches(): array
    {
        $switches = [];
        $rows = $this->db->query('SELECT name, enabled FROM tag_definitions ORDER BY lower(name)');
        self::assertNotFalse($rows);
        while (is_array($row = $rows->fetchArray(SQLITE3_ASSOC))) {
            $switches[] = ucfirst(strtolower(\App\Core\Utils\Cast::toString($row['name']))) . ':' . \App\Core\Utils\Cast::toInt($row['enabled']);
        }

        return $switches;
    }

    private function seedUserSchedule(string $name, bool $enabled, string $anchor = '01:00'): void
    {
        $this->ok($this->scheduleRepository->insertUserSchedule($name, TaskKeys::scan('scan'), [], [], [], new ScheduleCadence(1, 'days', $anchor), $enabled, '2026-01-01 01:00:00'));
    }

    private function resetDatabase(): void
    {
        foreach (['app_settings', 'schedule_task_presets', 'schedules', 'trigger_task_presets', 'triggers', 'task_presets', 'ui_presets'] as $table) {
            $this->db->exec('DELETE FROM ' . $table);
        }
    }
}

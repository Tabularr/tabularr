<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Backup\BackupService;
use App\Backup\SystemBackup;
use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\Writing\ConfigJsonStore;
use App\Core\AppVersion;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\SqliteConnection;
use App\Core\Diagnostics\DirectorySizeReport;
use App\Core\Health\SystemHealthService;
use App\Core\Logging\BootErrorLog;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Platform\HostSystem;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercureSettings;
use App\Scheduling\Models\Schedule;
use App\Scheduling\ScheduleRepository;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\InstallUpdateSystemTask;
use App\Tasks\System\MeasureFolderSizesSystemTask;
use App\Tasks\System\UpdateCheckSystemTask;
use App\Tools\Provisioning\HostDistribution;
use App\Tools\Provisioning\HostPackageManager;
use App\Updates\UpdateAvailability;
use App\Updates\UpdateFeedVerifier;
use App\Updates\UpdateService;
use App\Updates\UpdateSettings;
use App\Updates\UpdateSigningKeys;
use App\Updates\UpdateStateRepository;
use App\Web\Controllers\SettingsStatusController;
use App\Web\Http\Request;
use App\Web\Security\CsrfService;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\InMemoryNoticeRepository;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Pins status-page facts and feedback from queued maintenance tasks. */
final class SettingsStatusControllerTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private string|false $previousDataDir;
    private string|false $previousInstallShape;
    private string $root;
    /** @var list<array{string, array<mixed>}> */
    private array $rendered = [];
    private ?ScheduleRepository $schedules = null;

    protected function setUp(): void
    {
        $this->previousDataDir = getenv(AppDataRoot::ENV_VAR);
        $this->previousInstallShape = getenv('APP_INSTALL_SHAPE');
        putenv('APP_INSTALL_SHAPE=service');
        $this->root = $this->createTemporaryDirectory('settings-status');
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        AppDataRoot::resetForTests();
    }

    protected function tearDown(): void
    {
        putenv($this->previousDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataDir);
        putenv($this->previousInstallShape === false ? 'APP_INSTALL_SHAPE' : 'APP_INSTALL_SHAPE=' . $this->previousInstallShape);
        AppDataRoot::resetForTests();
    }

    /** @return iterable<string, array{bool}> */
    public static function backups(): iterable
    {
        yield 'backup exists' => [true];
        yield 'backup lookup fails' => [false];
    }

    #[DataProvider('backups')]
    public function testIndexCarriesRuntimeAndStorageFacts(bool $backupExists): void
    {
        $dbPath = $this->root . '/library.db';
        file_put_contents($dbPath, str_repeat('x', 2048));
        $report = new DirectorySizeReport();
        self::assertSucceeded($report->write([
            ['key' => 'logs', 'label' => 'Logs', 'path' => $this->root . '/logs', 'bytes' => 2048, 'files' => 1200, 'complete' => false],
            ['key' => 'temp', 'label' => 'Temp', 'path' => $this->root . '/temp', 'bytes' => 512, 'files' => 1, 'complete' => true],
        ], 123));
        $controller = $this->controller($dbPath, $backupExists);
        $response = $controller->index(new Request('GET', '/settings/status'));
        $expected = [
            'appVersion' => AppVersion::display(), 'appChannel' => AppVersion::CHANNEL,
            'appBuild' => AppVersion::build(), 'appCommit' => AppVersion::commit(), 'appWithoutProviderKeys' => false,
            'dbSchemaVersion' => 27, 'expectedSchemaVersion' => SchemaMigrator::SCHEMA_VERSION,
            'configSchemaVersion' => ConfigJsonStore::SCHEMA_VERSION, 'phpVersion' => PHP_VERSION, 'phpSapi' => PHP_SAPI,
            'sqliteVersion' => \SQLite3::version()['versionString'],
            'os' => HostSystem::label(), 'osName' => HostSystem::name(),
            'dataRoot' => $this->root, 'visitorRelay' => '', 'dbPath' => $dbPath, 'dbSizeLabel' => '2.00 KB', 'backupDir' => $this->root . '/backups',
            'latestBackupName' => $backupExists ? 'latest.zip' : '', 'latestBackupAt' => $backupExists ? '2026-10-01' : '',
            'directorySizes' => ['measured_at' => 123, 'directories' => [
                ['key' => 'logs', 'label' => 'Logs', 'path' => $this->root . '/logs', 'sizeLabel' => 'at least 2.00 KB', 'filesLabel' => '1,200 files', 'share' => 100],
                ['key' => 'temp', 'label' => 'Temp', 'path' => $this->root . '/temp', 'sizeLabel' => '512 B', 'filesLabel' => '1 file', 'share' => 25],
            ]],
            'directorySizesUnread' => false,
            'healthSectionHtml' => 'partials/settings/status/health.php', 'updateCardHtml' => 'partials/settings/status/update-card.php',
        ];
        self::assertSame([
            ['pages/settings/status.php', $expected],
            ['layout.php', ['pageTitle' => 'Status', 'activeNav' => 'status', 'contentHtml' => 'pages/settings/status.php',
                'csrfToken' => 'status-token', 'mercureUrl' => '/.well-known/mercure?match=%2Ftasks&match=%2Fmem&match=%2Fsetup%2Fwebhooks']],
            200, 'layout.php',
        ], [$this->rendered[2], $this->rendered[3], $response->getStatusCode(), $response->getBody()]);
    }

    public function testIndexShowsMissingMeasurementsAndAnEmptyDatabaseSize(): void
    {
        $controller = $this->controller();
        $controller->index(new Request('GET', '/settings/status'));
        self::assertSame([null, '0 B', '', ''], [
            $this->rendered[2][1]['directorySizes'], $this->rendered[2][1]['dbSizeLabel'],
            $this->rendered[2][1]['latestBackupName'], $this->rendered[2][1]['latestBackupAt'],
        ]);
    }

    /** A folder size report that is there but does not read is not a measurement still to come, and the page is told so. */
    public function testAReportThatDoesNotReadIsNotAMeasurementToCome(): void
    {
        self::assertTrue(is_dir(dirname(DirectorySizeReport::path())) || mkdir(dirname(DirectorySizeReport::path()), 0o777, true));
        self::assertNotFalse(file_put_contents(DirectorySizeReport::path(), '{not json'));
        $this->controller()->index(new Request('GET', '/settings/status'));
        self::assertSame([null, true], [$this->rendered[2][1]['directorySizes'], $this->rendered[2][1]['directorySizesUnread']]);

        unlink(DirectorySizeReport::path());
        $page = count($this->rendered) + 2;
        $this->controller()->index(new Request('GET', '/settings/status'));
        self::assertSame([null, false], [$this->rendered[$page][1]['directorySizes'], $this->rendered[$page][1]['directorySizesUnread']], 'A report never written is a measurement still to come.');
    }

    public function testAnEmptyMeasuredDirectoryHasZeroShare(): void
    {
        self::assertSucceeded((new DirectorySizeReport())->write([
            ['key' => 'logs', 'label' => 'Logs', 'path' => '/logs', 'bytes' => 0, 'files' => 0, 'complete' => true],
        ], 456));
        $this->controller()->index(new Request('GET', '/settings/status'));
        self::assertSame(['measured_at' => 456, 'directories' => [
            ['key' => 'logs', 'label' => 'Logs', 'path' => '/logs', 'sizeLabel' => '0 B', 'filesLabel' => '0 files', 'share' => 0],
        ]], $this->rendered[2][1]['directorySizes']);
    }

    /** @return iterable<string, array{UpdateAvailability, bool}> */
    public static function updateStates(): iterable
    {
        yield 'available' => [UpdateAvailability::Available, true];
        yield 'unconfigured' => [UpdateAvailability::NotConfigured, false];
    }

    #[DataProvider('updateStates')]
    public function testUpdatePartialCarriesStoredStatusAndTheChannelPin(UpdateAvailability $state, bool $configured): void
    {
        $response = $this->controller(state: $state)->updatePartial(new Request('GET', '/partials/settings/update'));
        self::assertEquals(new HostPackageManager(HostDistribution::Debian, 'Debian GNU/Linux 13 (trixie)')->appUpdate($configured ? 'https://example.test/Tabularr-setup.exe' : ''), $this->rendered[0][1]['manualUpdate'] ?? null);
        unset($this->rendered[0][1]['manualUpdate']);
        self::assertSame([
            ['partials/settings/status/update-card.php', [
                'state' => $state->value, 'currentVersion' => AppVersion::full(), 'latestVersion' => $configured ? '99.0.0' : '', 'channel' => AppVersion::channelKey(),
                'checkedAt' => $configured ? 'yesterday' : '', 'notesUrl' => $configured ? '/notes' : AppVersion::CHANGELOG_URL, 'error' => '', 'refusal' => '', 'canApply' => $configured,
                'byHandOff' => false, 'configured' => $configured, 'turnedOff' => false, 'feedHost' => $configured ? 'updates.invalid' : '', 'channelPin' => '',
                'dailyCheck' => null,
                'csrfToken' => 'status-token',
            ]], 200, 'partials/settings/status/update-card.php',
        ], [$this->rendered[0], $response->getStatusCode(), $response->getBody()]);
    }

    /** A schedule store that holds no update check, as one that cannot be read answers. */
    private function noSchedules(): ScheduleRepository
    {
        $schedules = self::createStub(ScheduleRepository::class);
        $schedules->method('getBySystemKey')->willReturn(Result::fileNotFoundFailure('System schedule not found: update-check', \App\Core\Models\LogLevel::Warning));

        return $schedules;
    }

    /** The Scheduled Check row describes the system schedule that checks for updates, read by its key. */
    public function testUpdatePartialCarriesTheDailyCheckSchedule(): void
    {
        $schedule = new Schedule(7, 'Check for Updates', Schedule::KIND_SYSTEM, 'update-check', 'abcd1234', [], [], [], 1, 'days', '06:00', true, '2026-12-04 06:00:00', null, null, '2026-12-01', '2026-12-01');
        $schedules = $this->createMock(ScheduleRepository::class);
        $schedules->expects(self::once())->method('getBySystemKey')->with('update-check')->willReturn(Result::successWithObject($schedule));
        $this->schedules = $schedules;

        $this->controller(state: UpdateAvailability::Available)->updatePartial(new Request('GET', '/partials/settings/update'));

        self::assertSame($schedule, $this->rendered[0][1]['dailyCheck'] ?? null);
    }

    /** @return iterable<string, array{string, bool, string, string, int}> */
    public static function launches(): iterable
    {
        yield 'check queued' => ['checkUpdate', true, 'queued', 'The update check is queued.', 51];
        yield 'check running' => ['checkUpdate', true, 'running', 'Checking for updates…', 51];
        yield 'apply queued' => ['applyUpdate', true, 'queued', 'The update is queued.', 51];
        yield 'apply running' => ['applyUpdate', true, 'running', 'Downloading and verifying the update…', 51];
        yield 'check failed' => ['checkUpdate', false, 'error', 'The update check could not be queued: Busy', 0];
        yield 'apply failed' => ['applyUpdate', false, 'error', 'The update could not be queued: Busy', 0];
    }

    #[DataProvider('launches')]
    public function testUpdateLaunchReturnsTheMatchingBanner(string $action, bool $ok, string $state, string $message, int $job): void
    {
        $task = $this->createMock(TaskHandler::class);
        $task->expects(self::once())->method('launch')->with([
            'task_key' => $action === 'checkUpdate' ? TaskKeys::of(UpdateCheckSystemTask::class) : TaskKeys::of(InstallUpdateSystemTask::class),
            'trigger_source' => 'manual', 'options' => [],
        ])->willReturn($ok ? Result::successWithArray(['job_id' => '51', 'status' => $state]) : Result::commandFailure('Busy'));
        $controller = $this->controller(task: $task);
        $response = $action === 'checkUpdate' ? $controller->checkUpdate(new Request('POST', '/update'))
            : $controller->applyUpdate(new Request('POST', '/update'));
        self::assertSame([
            ['partials/settings-tools-status.php', ['message' => $message, 'isError' => !$ok, 'state' => $state,
                'targetId' => 'update-status', 'action' => 'update', 'jobId' => $job]],
            200, 'partials/settings-tools-status.php',
        ], [$this->rendered[0], $response->getStatusCode(), $response->getBody()]);
    }

    public function testFailedMeasurementReturnsEscapedFeedback(): void
    {
        $task = self::createStub(TaskHandler::class);
        $task->method('launch')->willReturn(Result::commandFailure('<Busy>'));
        $response = $this->controller(task: $task)->measureFolderSizes(new Request('POST', '/measure'));
        self::assertSame('<span class="dir-status--error"><i class="' . \App\Web\Config\Icon::StatusNegative->classes()
            . '"></i> The measurement could not be queued: &lt;Busy&gt;</span>', $response->getBody());
    }

    public function testMeasurementReturnsTheQueuedJob(): void
    {
        $task = $this->createMock(TaskHandler::class);
        $task->expects(self::once())->method('launch')->with([
            'task_key' => TaskKeys::of(MeasureFolderSizesSystemTask::class), 'trigger_source' => 'manual',
        ])->willReturn(Result::successWithArray(['job_id' => '91']));
        $response = $this->controller(task: $task)->measureFolderSizes(new Request('POST', '/measure'));
        self::assertSame([
            ['partials/settings/directory-measure-status.php', ['jobId' => 91]],
            200, 'partials/settings/directory-measure-status.php',
        ], [$this->rendered[0], $response->getStatusCode(), $response->getBody()]);
    }

    /**
     * Update Webhooks waits up to 40 seconds for each app, so the session is released before it asks
     * them, or every other request from the same browser, a reload of the page included, waits for
     * the session file until the move ends.
     */
    public function testUpdateWebhooksReleasesTheSessionBeforeAskingTheApps(): void
    {
        $previousId = session_id() ?: '';
        ini_set('session.use_cookies', '0');
        ini_set('session.cache_limiter', '');
        session_save_path($this->createTemporaryDirectory('webhook-move-session'));
        session_id('webhookmovetest');
        self::assertTrue(session_start());
        $statusDuringMove = null;
        $move = self::createStub(\App\Web\Setup\SetupWebhookPortMove::class);
        $move->method('move')->willReturnCallback(static function () use (&$statusDuringMove): Result {
            $statusDuringMove = session_status();

            return Result::successWithArray([], 'Moved.');
        });

        try {
            $response = $this->controller(move: $move)->updateSetupWebhooks(new Request('POST', '/settings/status/update-setup-webhooks'));
        } finally {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            session_id($previousId);
        }

        self::assertSame(PHP_SESSION_NONE, $statusDuringMove);
        self::assertSame(200, $response->getStatusCode());
    }

    private function config(): Config&\PHPUnit\Framework\MockObject\Stub
    {
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturn('');
        return $config;
    }

    /** Builds status handlers with stored update state and isolated storage. */
    private function controller(
        string $dbPath = ':memory:',
        bool $backupExists = false,
        ?TaskHandler $task = null,
        UpdateAvailability $state = UpdateAvailability::Available,
        ?\App\Web\Setup\SetupWebhookPortMove $move = null,
    ): SettingsStatusController {
        $logger = self::createStub(LoggerInterface::class);
        $handler = new ResultHandler($logger);
        $db = self::createStub(SqliteConnection::class);
        $db->method('querySingle')->willReturn(27);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $main->method('getDatabasePath')->willReturn($dbPath);
        $backup = self::createStub(BackupService::class);
        $backup->method('getBackupDir')->willReturn($this->root . '/backups');
        $backup->method('latestRestorable')->willReturn($backupExists ? Result::successWithNullableObject(
            self::assertSucceeded(SystemBackup::fromRow(['backup_name' => 'latest.zip', 'created_at' => '2026-10-01', 'status' => 'created'])),
            SystemBackup::class,
        ) : Result::databaseFailure('Offline'));
        $renderer = self::createStub(ViewRenderer::class);
        $renderer->method('render')->willReturnCallback(/** @param array<string, mixed> $data */ function (string $template, array $data = []): string {
            $this->rendered[] = [$template, $data];
            return $template;
        });
        $csrf = self::createStub(CsrfService::class);
        $csrf->method('ensureSessionToken')->willReturn('status-token');
        $dismissals = new InMemoryNoticeRepository();
        $config = $this->config();
        $config->method('fileSettingString')->willReturn($state === UpdateAvailability::NotConfigured ? '' : 'https://updates.invalid/feed');
        $settings = new UpdateSettings($config);
        $http = self::createStub(\App\Core\Http\HttpClient::class);
        $repository = self::createStub(\App\Config\AppSettingsRepository::class);
        $repository->method('getByKey')->willReturnCallback(static fn(string $key): Result => Result::successWithArray(['value' => match ($key) {
            'updates.state.last_checked_at' => 'yesterday', 'updates.state.latest_version' => '99.0.0',
            'updates.state.notes_url' => '/notes', 'updates.state.file_url' => 'https://example.test/Tabularr-setup.exe', default => '',
        }]));
        $installer = self::createStub(\App\Updates\UpdateInstaller::class);
        $installer->method('isSupportedOnThisPlatform')->willReturn(true);
        $updates = new UpdateService(
            new \App\Updates\UpdateFeed($http, new \App\Updates\UpdateManifestParser(), new UpdateFeedVerifier(new UpdateSigningKeys([])), new UpdateStateRepository($repository, $handler), $settings, $logger, $handler),
            new UpdateStateRepository($repository, $handler),
            $settings,
            $installer,
            $logger,
            $handler,
            new \App\Notifications\NotificationOutbox(self::createStub(\App\Notifications\NotificationTargetRepository::class)),
            new HostPackageManager(HostDistribution::Debian, 'Debian GNU/Linux 13 (trixie)'),
        );
        return new SettingsStatusController(
            $main,
            $backup,
            $renderer,
            $csrf,
            new MercureSettings('', null, null, false),
            $handler,
            new ByteFormatter(),
            new DirectorySizeReport(),
            new SystemHealthService([], $dismissals, $handler),
            $dismissals,
            new BootErrorLog(),
            $updates,
            $settings,
            $task ?? self::createStub(TaskHandler::class),
            new HostPackageManager(HostDistribution::Debian, 'Debian GNU/Linux 13 (trixie)'),
            new \App\Tasks\Execution\FailedTaskAlertRuns(
                self::createStub(\App\Tasks\Jobs\TaskJobRepository::class),
                $dismissals,
                $this->config(),
                $repository,
            ),
            new TaskRegistry(),
            self::createStub(\App\Backup\WaitingRestore::class),
            self::createStub(\App\Web\Services\HeldLibrariesAnswers::class),
            $move ?? self::createStub(\App\Web\Setup\SetupWebhookPortMove::class),
            self::createStub(\App\Core\Logging\LoggerInterface::class),
            $this->schedules ?? $this->noSchedules(),
        );
    }
}

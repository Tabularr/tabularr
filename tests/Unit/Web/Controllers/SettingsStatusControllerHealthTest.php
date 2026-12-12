<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Backup\BackupService;
use App\Backup\RestoreLock;
use App\Backup\WaitingRestore;
use App\Backup\WaitingRestoreHealthCheck;
use App\Config\AppDataRoot;
use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteFileSwap;
use App\Core\Diagnostics\DirectorySizeReport;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Health\SystemHealthService;
use App\Core\Http\HttpClient;
use App\Core\Logging\BootErrorLog;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Notices\NoticeKind;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\HeldRemoval;
use App\Library\Health\BulkDeletionGuardHealthCheck;
use App\Realtime\Mercure\MercureSettings;
use App\Tasks\Execution\FailedTaskAlertRuns;
use App\Tasks\Execution\FailedTaskHealthCheck;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\ReviewSource;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\System\MeasureFolderSizesSystemTask;
use App\Tools\Provisioning\HostDistribution;
use App\Tools\Provisioning\HostPackageManager;
use App\Updates\UpdateFeed;
use App\Updates\UpdateFeedVerifier;
use App\Updates\UpdateInstaller;
use App\Updates\UpdateManifestParser;
use App\Updates\UpdateService;
use App\Updates\UpdateSettings;
use App\Updates\UpdateSigningKeys;
use App\Updates\UpdateStateRepository;
use App\Web\Controllers\SettingsStatusController;
use App\Web\Http\Request;
use App\Web\Presenters\HeldLibrariesPanel;
use App\Web\Security\CsrfService;
use App\Web\Services\HeldLibrariesAnswers;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryNoticeRepository;
use Tests\Support\StubHealthCheck;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Dismiss and Clear on Settings to Status: CSRF, no-op writes, and the OOB
 * badge that keeps the topbar count in step with the section.
 */
final class SettingsStatusControllerHealthTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string|false $previousDataDir;
    private CsrfService&Stub $csrf;
    private InMemoryNoticeRepository $dismissals;
    private StubHealthCheck $healthCheck;

    protected function setUp(): void
    {
        $this->previousDataDir = getenv(AppDataRoot::ENV_VAR);
        putenv(AppDataRoot::ENV_VAR . '=' . $this->createTemporaryDirectory('settings-health'));
        AppDataRoot::resetForTests();
        $this->csrf = self::createStub(CsrfService::class);
        $this->csrf->method('ensureSessionToken')->willReturn('tok');
        $this->dismissals = new InMemoryNoticeRepository();
        $this->healthCheck = new StubHealthCheck();
    }

    protected function tearDown(): void
    {
        putenv($this->previousDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataDir);
        AppDataRoot::resetForTests();
    }

    public function testDismissHappyPathWritesTheLiveFingerprintAndIncludesTheOobBadge(): void
    {
        $this->healthCheck->issues = [$this->taskIssue()];

        $response = $this->controller()->dismissHealth($this->request(['key' => 'task.failures']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['task.failures' => '101'], $this->dismissals->fingerprints(NoticeKind::Health));
        self::assertStringContainsString('id="health"', $response->getBody());
        // The dismissed item is still there, so the section says it is hidden rather than that no
        // problem was detected.
        self::assertStringNotContainsString('No problems detected', $response->getBody());
        self::assertStringContainsString('No problems are listed, because the 1 item you dismissed is hidden.', $response->getBody());
        self::assertStringContainsString('id="topbar-health"', $response->getBody());
        self::assertStringContainsString('hx-swap-oob="true"', $response->getBody());
        self::assertStringContainsString('hidden', $response->getBody());
    }

    public function testDismissOfANonDismissableKeyIsANoOpWrite(): void
    {
        $this->healthCheck->issues = [
            new HealthIssue('tool.ffmpeg', HealthSeverity::Warning, 'FFmpeg missing', 'msg'),
        ];

        $response = $this->controller()->dismissHealth($this->request(['key' => 'tool.ffmpeg']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], $this->dismissals->fingerprints(NoticeKind::Health));
        self::assertStringContainsString('id="health"', $response->getBody());
    }

    public function testDismissOfAMissingKeyIsANoOpWrite(): void
    {

        $response = $this->controller()->dismissHealth($this->request(['key' => 'task.failures']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], $this->dismissals->fingerprints(NoticeKind::Health));
    }

    public function testClearBootErrorsIncludesTheOobBadge(): void
    {

        $response = $this->controller()->clearBootErrors($this->request());

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('hx-swap-oob="true"', $response->getBody());
        self::assertStringContainsString('id="topbar-health"', $response->getBody());
    }

    /**
     * A run that fails while a page stays open raises the warning there. The partial is the
     * badge alone, never an OOB copy, and asks to be fetched again on the next change.
     */
    public function testTheTopbarPartialShowsAFailureAndRefetchesItself(): void
    {
        $this->healthCheck->issues = [$this->taskIssue()];

        $body = $this->controller()->topbarHealthPartial(new Request('GET', '/partials/topbar-health'))->getBody();

        self::assertStringContainsString('<a id="topbar-health"', $body);
        self::assertStringContainsString('A task failed', $body);
        self::assertStringContainsString('hx-trigger="health-may-have-changed from:body delay:500ms, live-updates-opened from:body"', $body);
        self::assertStringNotContainsString('hx-swap-oob', $body);
    }

    /** A healthy app still answers with the hidden node, so the next swap has a target. */
    public function testTheTopbarPartialOfAHealthyAppIsTheHiddenNode(): void
    {
        $body = $this->controller()->topbarHealthPartial(new Request('GET', '/partials/topbar-health'))->getBody();

        self::assertMatchesRegularExpression('/<span id="topbar-health" hidden[^>]*hx-get="\/partials\/topbar-health"[^>]*>/', $body);
    }

    public function testMeasurementResponseCarriesTheJobForLiveCompletion(): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launch')
            ->with(['task_key' => TaskKeys::of(MeasureFolderSizesSystemTask::class), 'trigger_source' => 'manual'])
            ->willReturn(Result::successWithArray(['job_id' => 91]));

        $response = $this->controller($handler)->measureFolderSizes(new Request('POST', '/settings/task-config/measure-folder-sizes'));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('data-on-mount="storage.watch-measurement"', $response->getBody());
        self::assertStringContainsString('data-job-id="91"', $response->getBody());
    }

    /** Mark reviewed in the dialog reviews the runs up to the rendered fingerprint, then dismisses at the live one. */
    public function testTheDialogsMarkReviewedReviewsTheRenderedRunsAndRemembersTheChoice(): void
    {
        $this->healthCheck->issues = [$this->taskIssue()];
        $this->dismissals->seed(NoticeKind::Health, 'task.failures', '12');
        $jobs = $this->createMock(TaskJobRepository::class);
        $jobs->expects(self::once())->method('alertedFailureIds')->with(12, 90, null)
            ->willReturn(Result::successWithArray([20, 30], 'ids', LogLevel::Debug));
        $jobs->expects(self::once())->method('setReviewed')->with([20, 30], true, ReviewSource::Health)
            ->willReturn(Result::successWithInt(2, 'marked', LogLevel::Debug));
        $settings = $this->createMock(AppSettingsRepository::class);
        $settings->expects(self::once())->method('upsertRaw')->with('tasks.health_dismiss_review', 'review')
            ->willReturn(Result::successWithBool(true, 'saved', LogLevel::Debug));

        $response = $this->controller(jobs: $jobs, alertSettings: $settings)->dismissHealth($this->request([
            'key' => 'task.failures', 'fingerprint' => '90', 'choice' => 'review', 'remember' => '1',
        ]));

        self::assertSame(['task.failures' => '101'], $this->dismissals->fingerprints(NoticeKind::Health));
        self::assertStringContainsString('2 runs marked reviewed.', $response->getBody());
        self::assertStringNotContainsString('status-health-result-hint', $response->getBody());
    }

    /** A fingerprint above the live one is clamped, so a forged request reviews no future run. */
    public function testThePostedFingerprintNeverReachesPastTheLiveOne(): void
    {
        $this->healthCheck->issues = [$this->taskIssue()];
        $jobs = $this->createMock(TaskJobRepository::class);
        $jobs->expects(self::once())->method('alertedFailureIds')->with(0, 101, null)
            ->willReturn(Result::successWithArray([], 'ids', LogLevel::Debug));
        $jobs->method('setReviewed')->willReturn(Result::successWithInt(0, 'none', LogLevel::Debug));

        $this->controller(jobs: $jobs)->dismissHealth($this->request([
            'key' => 'task.failures', 'fingerprint' => '5000', 'choice' => 'review',
        ]));
    }

    /** Dismiss only keeps every run unreviewed, stores nothing without the box, and counts what stayed. */
    public function testTheDialogsDismissOnlyKeepsTheRunsUnreviewed(): void
    {
        $this->healthCheck->issues = [$this->taskIssue()];
        $jobs = $this->createMock(TaskJobRepository::class);
        $jobs->expects(self::once())->method('alertedFailureIds')->with(0, 101, null)
            ->willReturn(Result::successWithArray([20, 30], 'ids', LogLevel::Debug));
        $jobs->expects(self::never())->method('setReviewed');
        $settings = $this->createMock(AppSettingsRepository::class);
        $settings->expects(self::never())->method('upsertRaw');

        $response = $this->controller(jobs: $jobs, alertSettings: $settings)->dismissHealth($this->request([
            'key' => 'task.failures', 'fingerprint' => '101', 'choice' => 'keep',
        ]));

        self::assertSame(['task.failures' => '101'], $this->dismissals->fingerprints(NoticeKind::Health));
        self::assertStringContainsString('Alert dismissed, and its 2 runs stay unreviewed.', $response->getBody());
    }

    /** A stored Mark Reviewed answers a button that posts no choice, and the line says where the choice lives. */
    public function testARememberedMarkReviewedActsWithoutADialogAndSaysSo(): void
    {
        $this->healthCheck->issues = [$this->taskIssue()];
        $jobs = $this->createMock(TaskJobRepository::class);
        $jobs->method('alertedFailureIds')->willReturn(Result::successWithArray([20, 30, 40, 50], 'ids', LogLevel::Debug));
        $jobs->expects(self::once())->method('setReviewed')->with([20, 30, 40, 50], true, ReviewSource::Health)
            ->willReturn(Result::successWithInt(4, 'marked', LogLevel::Debug));

        $response = $this->controller(jobs: $jobs, storedChoice: 'review')->dismissHealth($this->request([
            'key' => 'task.failures', 'fingerprint' => '101',
        ]));

        self::assertSame(['task.failures' => '101'], $this->dismissals->fingerprints(NoticeKind::Health));
        self::assertStringContainsString('4 runs marked reviewed.', $response->getBody());
        self::assertStringContainsString('status-health-result-hint', $response->getBody());
        self::assertStringContainsString('/settings/tasks?setting=tasks.health_dismiss_review#health-alerts', $response->getBody());
    }

    /** A button that posts no choice while Ask is stored, from a page rendered before the change, reviews nothing. */
    public function testNoChoiceWithAskStoredKeepsTheRuns(): void
    {
        $this->healthCheck->issues = [$this->taskIssue()];
        $jobs = $this->createMock(TaskJobRepository::class);
        $jobs->method('alertedFailureIds')->willReturn(Result::successWithArray([20], 'ids', LogLevel::Debug));
        $jobs->expects(self::never())->method('setReviewed');

        $response = $this->controller(jobs: $jobs)->dismissHealth($this->request(['key' => 'task.failures', 'fingerprint' => '101']));

        self::assertStringContainsString('Alert dismissed, and its run stays unreviewed.', $response->getBody());
        self::assertStringNotContainsString('status-health-result-hint', $response->getBody());
    }

    /** A review that fails leaves the item standing, so a second click can try again. */
    public function testAFailedReviewLeavesTheAlertUndismissed(): void
    {
        $this->healthCheck->issues = [$this->taskIssue()];
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('alertedFailureIds')->willReturn(Result::successWithArray([20], 'ids', LogLevel::Debug));
        $jobs->method('setReviewed')->willReturn(Result::databaseFailure('database is locked'));

        $response = $this->controller(jobs: $jobs, storedChoice: 'review')->dismissHealth($this->request(['key' => 'task.failures', 'fingerprint' => '101']));

        self::assertSame([], $this->dismissals->fingerprints(NoticeKind::Health));
        self::assertStringContainsString('The runs could not be marked reviewed, so the alert stays.', $response->getBody());
    }

    /** With Ask stored the section renders the dialog with the count the item covers. */
    public function testTheSectionCarriesTheDialogWhileAskIsStored(): void
    {
        $this->healthCheck->issues = [$this->taskIssue(), new HealthIssue('tool.ffmpeg', HealthSeverity::Warning, 'FFmpeg missing', 'msg', '', '', true, '7')];

        $body = $this->controller(jobs: $this->jobsWithRuns([20, 30, 40]))->dismissHealth($this->request(['key' => 'tool.ffmpeg']))->getBody();

        self::assertStringContainsString('id="health-dismiss-task-failures"', $body);
        self::assertStringContainsString('The 3 runs this alert counts', $body);

        $remembered = $this->controller(jobs: $this->jobsWithRuns([20, 30, 40]), storedChoice: 'keep')->dismissHealth($this->request(['key' => 'nothing']))->getBody();
        self::assertStringNotContainsString('health-dismiss-task-failures', $remembered);
    }

    /** Cancel answers with the section, which says what became of the restore, and without its row. */
    public function testCancelRestoreRemovesTheWaitingRestoreAndSaysSo(): void
    {
        $database = AppDataRoot::resolve() . '/tabularr.db';
        file_put_contents($database, 'current');
        file_put_contents(SqliteFileSwap::pendingPath($database), 'restored');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn(AppDataRoot::resolve());
        $waiting = new WaitingRestore($config, RestoreLock::in(AppDataRoot::runtimeDir()));
        $this->healthCheck->issues = (new WaitingRestoreHealthCheck($waiting))->issues();
        $body = $this->controller(waitingRestore: $waiting)->cancelRestore($this->request(['restore' => 'another']))->getBody();
        self::assertStringContainsString('Another restore waits now, so it was not canceled.', $body);
        self::assertStringContainsString('hx-post="/settings/status/cancel-restore"', $body);
        self::assertStringContainsString('&quot;restore&quot;:&quot;' . $waiting->id(), $body);
        self::assertFileExists(SqliteFileSwap::pendingPath($database));

        $parkedId = $waiting->id();
        $this->healthCheck->issues = [];
        $body = $this->controller(waitingRestore: $waiting)->cancelRestore($this->request(['restore' => $parkedId]))->getBody();

        self::assertStringContainsString('The restore that waited for the next start was canceled.', $body);
        self::assertStringContainsString('id="topbar-health"', $body);
        self::assertFileDoesNotExist(SqliteFileSwap::pendingPath($database));
        self::assertSame('current', file_get_contents($database));
    }

    /** The row of a held removal names the libraries and offers both answers, each for the state it shows. */
    public function testAHeldRemovalOffersBothAnswersAndRedrawsTheSection(): void
    {
        $library = static fn(string $id, string $name): Library => new Library($id, $name, '', [new LibraryPath('/media/' . $id, 'movie', 1, null, false)]);
        $removal = new HeldRemoval([$library('films', 'Films')], [$library('kids', 'Kids')], 3, ['mtime' => 1, 'hash' => 'x']);
        $held = self::createStub(HeldLibrariesAnswers::class);
        $held->method('panel')->willReturn(new HeldLibrariesPanel($removal));
        $held->method('answer')->willReturn(Result::invalidArgumentFailure('It changed.'));
        $this->healthCheck->issues = [new HealthIssue(BulkDeletionGuardHealthCheck::KEY, HealthSeverity::Warning, 'On hold', 'msg', '/settings/status#health', 'Settle the Hold')];

        $body = $this->controller(heldLibraries: $held)->settleHeldLibraries($this->request(['answer' => 'remove', 'hold' => 'old']))->getBody();

        self::assertStringContainsString('It changed.', $body);
        self::assertStringContainsString('On hold: Films, with 3', $body);
        self::assertSame(2, substr_count($body, 'hx-post="/settings/status/held-libraries"'));
        self::assertSame(2, substr_count($body, $removal->fingerprint));
        self::assertStringNotContainsString('Settle the Hold', $body, 'The row is where the link leads.');
        self::assertStringContainsString('id="topbar-health"', $body);

        $this->healthCheck->issues = [];
        self::assertStringNotContainsString('held-libraries', $this->controller(heldLibraries: $held)->clearBootErrors($this->request())->getBody());
    }

    /** @param array<string, mixed> $body */
    private function request(array $body = []): Request
    {
        return new Request('POST', '/settings/status/dismiss-health', [], [], $body);
    }

    private function taskIssue(): HealthIssue
    {
        return new HealthIssue(
            key: 'task.failures',
            severity: HealthSeverity::Warning,
            title: 'A task failed',
            message: 'msg',
            actionUrl: FailedTaskHealthCheck::DASHBOARD_PATH,
            actionLabel: 'Show Errors',
            dismissable: true,
            fingerprint: '101',
        );
    }

    private function controller(
        ?TaskHandler $taskHandler = null,
        ?TaskJobRepository $jobs = null,
        string $storedChoice = 'ask',
        ?AppSettingsRepository $alertSettings = null,
        ?WaitingRestore $waitingRestore = null,
        ?HeldLibrariesAnswers $heldLibraries = null,
    ): SettingsStatusController {
        $logger = self::createStub(LoggerInterface::class);
        $resultHandler = new ResultHandler($logger);
        $config = self::createStub(Config::class);
        $config->method('fileSettingString')->willReturn('');
        $config->method('settingString')->willReturn('');
        $updateSettings = new UpdateSettings($config);
        $choiceConfig = self::createStub(Config::class);
        $choiceConfig->method('settingString')->willReturnCallback(
            static fn(string $key): string => $key === FailedTaskAlertRuns::SETTING_KEY ? $storedChoice : '',
        );
        $http = self::createStub(HttpClient::class);
        $appSettings = self::createStub(AppSettingsRepository::class);
        $appSettings->method('getByKey')->willReturn(Result::success('', LogLevel::Debug));

        $sqlite = self::createStub(SqliteConnection::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($sqlite);
        $library->method('getDatabasePath')->willReturn(':memory:');

        return new SettingsStatusController(
            $library,
            self::createStub(BackupService::class),
            new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'),
            $this->csrf,
            new MercureSettings('', null, null, false),
            $resultHandler,
            new ByteFormatter(),
            new DirectorySizeReport(),
            new SystemHealthService([$this->healthCheck], $this->dismissals, $resultHandler),
            $this->dismissals,
            new BootErrorLog(),
            new UpdateService(
                new UpdateFeed($http, new UpdateManifestParser(), new UpdateFeedVerifier(new UpdateSigningKeys([])), new UpdateStateRepository($appSettings, $resultHandler), $updateSettings, $logger, $resultHandler),
                new UpdateStateRepository($appSettings, $resultHandler),
                $updateSettings,
                new UpdateInstaller($http, $logger, new HostPackageManager(HostDistribution::Debian, 'Debian GNU/Linux 13 (trixie)'), new \App\Core\Lifecycle\AdministratorToken(static fn(): ?bool => null)),
                $logger,
                $resultHandler,
                new \App\Notifications\NotificationOutbox(self::createStub(\App\Notifications\NotificationTargetRepository::class)),
                new HostPackageManager(HostDistribution::Debian, 'Debian GNU/Linux 13 (trixie)'),
            ),
            $updateSettings,
            $taskHandler ?? self::createStub(TaskHandler::class),
            new HostPackageManager(HostDistribution::Debian, 'Debian GNU/Linux 13 (trixie)'),
            new FailedTaskAlertRuns(
                $jobs ?? $this->jobsWithRuns([]),
                $this->dismissals,
                $choiceConfig,
                $alertSettings ?? self::createStub(AppSettingsRepository::class),
            ),
            new TaskRegistry(),
            $waitingRestore ?? self::createStub(WaitingRestore::class),
            $heldLibraries ?? self::createStub(HeldLibrariesAnswers::class),
            self::createStub(\App\Web\Setup\SetupWebhookPortMove::class),
            $logger,
            $this->noSchedules(),
        );
    }

    /**
     * A repository whose task failure item counts `$ids`, and which never reviews a run.
     *
     * @param list<int> $ids
     */
    private function jobsWithRuns(array $ids): TaskJobRepository
    {
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('alertedFailureIds')->willReturn(Result::successWithArray($ids, 'ids', LogLevel::Debug));

        return $jobs;
    }

    /** A schedule store that holds no update check, as one that cannot be read answers. */
    private function noSchedules(): \App\Scheduling\ScheduleRepository
    {
        $schedules = self::createStub(\App\Scheduling\ScheduleRepository::class);
        $schedules->method('getBySystemKey')->willReturn(\App\Core\Models\Result::fileNotFoundFailure('System schedule not found: update-check', \App\Core\Models\LogLevel::Warning));

        return $schedules;
    }
}

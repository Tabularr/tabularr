<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Auth\LoginAttemptRepository;
use App\Auth\User;
use App\Auth\UserRepository;
use App\Backup\BackupService;
use App\Backup\LibraryList\LibraryListArchive;
use App\Backup\LibraryList\LibraryListFolder;
use App\Backup\RestoreReportService;
use App\Backup\SettingsBundle\ImportOutcome;
use App\Backup\SettingsBundle\SettingsBundleCipher;
use App\Backup\SettingsBundle\SettingsBundleService;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\BackUpDatabaseSystemTask;
use App\Tasks\System\CreateSupportExportSystemTask;
use App\Tasks\System\DatabaseOptimizeSystemTask;
use App\Tasks\System\LibraryListExportSystemTask;
use App\Tasks\System\SupportLogsExportSystemTask;
use App\Web\Controllers\SettingsBackupController;
use App\Web\Http\Request;
use App\Web\Models\DatabaseFileUsage;
use App\Web\Presenters\HeldLibrariesPanel;
use App\Web\Security\AuthPolicyFactory;
use App\Web\Security\CommonPasswords;
use App\Web\Security\CurrentPasswordCheck;
use App\Web\Security\LoginRateLimiter;
use App\Web\Security\PasswordHasher;
use App\Web\Services\DatabaseStorageService;
use App\Web\Services\HeldLibrariesAnswers;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\LibraryPathGuardFactory;
use Tests\Support\Tasks\TaskKeys;

#[AllowMockObjectsWithoutExpectations]
final class SettingsBackupControllerTest extends TestCase
{
    use \Tests\Support\AssertsResults;
    use \Tests\Support\Temp\CreatesTemporaryDirectories;

    /** @var \App\Core\Events\EventRecorder&\PHPUnit\Framework\MockObject\Stub */
    private \App\Core\Events\EventRecorder $eventRecorder;
    private SettingsBackupController $controller;

    /** @var MockObject&ViewRenderer */
    private ViewRenderer $viewRenderer;
    /** @var Stub&ResultHandler */
    private ResultHandler $resultHandler;
    /** @var MockObject&BackupService */
    private BackupService $backupService;
    /** @var MockObject&TaskHandler */
    private TaskHandler $taskHandler;
    /** @var MockObject&MercurePublisher */
    private MercurePublisher $mercurePublisher;
    /** @var MockObject&LoggerInterface */
    private LoggerInterface $logger;
    /** @var MockObject&SettingsBundleService */
    private SettingsBundleService $settingsBundleService;
    /** @var MockObject&DatabaseStorageService */
    private DatabaseStorageService $databaseStorageService;
    /** @var MockObject&RestoreReportService */
    private RestoreReportService $restoreReportService;
    private HeldLibrariesAnswers&\PHPUnit\Framework\MockObject\Stub $heldLibraries;
    /** @var MockObject&LibraryListArchive */
    private LibraryListArchive $libraryListArchive;

    /** The stored sign-in method the current-password check reads. */
    private string $signInMethod = 'none';

    /** The support folder the controller's support export files are read from. */
    private string $supportFolder = '';

    /** Whether the newest run of a support export task failed, which hides that kind's files. */
    private bool $supportRunFailed = false;

    /** The account the current-password check asks about, or null for none. */
    private ?User $account = null;

    private string $knownBrowserKey;
    private \App\Web\Security\KnownBrowser $knownBrowser;

    /** @var list<?string> the browser of each cookie set after an account changed */
    private array $reissued = [];

    protected function setUp(): void
    {
        $this->viewRenderer = $this->createMock(ViewRenderer::class);
        $this->resultHandler = self::createStub(ResultHandler::class);
        $this->backupService = $this->createMock(BackupService::class);
        $this->taskHandler = $this->createMock(TaskHandler::class);
        $this->mercurePublisher = $this->createMock(MercurePublisher::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->settingsBundleService = $this->createMock(SettingsBundleService::class);
        $this->databaseStorageService = $this->createMock(DatabaseStorageService::class);
        $this->restoreReportService = $this->createMock(RestoreReportService::class);
        $this->libraryListArchive = $this->createMock(LibraryListArchive::class);
        $config = self::createStub(\App\Config\Config::class);
        $config->method('getSecurityAuthenticationMethod')->willReturnCallback(fn(): string => $this->signInMethod);
        $users = self::createStub(UserRepository::class);
        $users->method('findFirst')->willReturnCallback(
            fn(): Result => $this->account === null ? Result::success() : Result::successWithObject($this->account),
        );
        $attempts = self::createStub(LoginAttemptRepository::class);
        $attempts->method('countRecentFailures')->willReturn(Result::successWithInt(0));
        $attempts->method('countRecentFailuresOutside')->willReturn(Result::successWithInt(0));
        $attempts->method('record')->willReturn(Result::successWithInt(1));
        $this->knownBrowserKey = \Tests\Support\UnusedTempPath::with('known-browser-', '.key');
        $reissued = function (?string $id): void {
            $this->reissued[] = $id;
        };
        $knownBrowser = $this->knownBrowser = new class ($this->knownBrowserKey, $users, $this->resultHandler, $reissued) extends \App\Web\Security\KnownBrowser {
            /** @param \Closure(?string): void $reissued */
            public function __construct(string $keyPath, UserRepository $users, ResultHandler $resultHandler, private readonly \Closure $reissued)
            {
                parent::__construct($keyPath, $users, $resultHandler);
            }

            public function reissueAfterCredentialChange(?string $id, bool $https, \App\Web\Security\AuthMethod $method): void
            {
                ($this->reissued)($id);
            }
        };

        $this->controller = new SettingsBackupController(
            $this->viewRenderer,
            $this->resultHandler,
            $this->backupService,
            $this->taskHandler,
            $this->mercurePublisher,
            $this->logger,
            $this->settingsBundleService,
            $this->databaseStorageService,
            new ByteFormatter(),
            $this->restoreReportService,
            $this->eventRecorder = self::createStub(\App\Core\Events\EventRecorder::class),
            new TaskRegistry(),
            // The service is a double here, so the guard is never asked.
            (new \ReflectionClass(\App\Web\Security\NetworkAccessGuard::class))->newInstanceWithoutConstructor(),
            $this->libraryListArchive,
            new LibraryListFolder(self::createStub(\App\Config\Config::class), LibraryPathGuardFactory::empty()),
            new \App\Web\Security\PlainHttpVisitor(new \App\Web\Security\AuthPolicyFactory($config), $config),
            new CurrentPasswordCheck(
                $users,
                new PasswordHasher(new CommonPasswords()),
                new LoginRateLimiter($attempts, $this->resultHandler, self::createStub(LoggerInterface::class)),
                new AuthPolicyFactory($config),
                $this->resultHandler,
                $knownBrowser,
            ),
            $knownBrowser,
            $users,
            new AuthPolicyFactory($config),
            $this->heldLibraries = self::createStub(HeldLibrariesAnswers::class),
            new \App\Web\Security\DownloadTicket(\Tests\Support\UnusedTempPath::with('download-ticket-', '.key')),
            $supportFiles = new \App\Backup\SupportExport\SupportExportFiles($this->supportFolder = $this->createTemporaryDirectory('support-download')),
            new \App\Web\Services\SupportExportListing($supportFiles, $this->supportRuns(), new TaskRegistry(), $this->resultHandler),
        );
    }

    /** Signs in with a form, under an account whose password is stored-password. */
    private function signInIsOn(): void
    {
        $this->signInMethod = 'forms';
        $this->account = new User(1, 'owner', password_hash('stored-password', PASSWORD_DEFAULT), 1, null, '', '');
    }

    /**
     * While sign-in is on, an encrypted export carries the account, so it needs the current
     * password, and nothing is written without the right one.
     */
    public function testAnEncryptedExportNeedsTheCurrentPasswordWhileSignInIsOn(): void
    {
        $this->signInIsOn();
        $body = ['password' => 'correct horse battery', 'password_confirm' => 'correct horse battery', 'sealed' => ['secrets']];
        $this->settingsBundleService->expects($this->once())->method('exportSealedBundle')
            ->willReturn(Result::successWithArray(['version' => 11, 'ciphertext' => 'AAAA']));

        $missing = $this->controller->exportSealed(new Request('POST', '/ui/settings/export', body: $body));
        $wrong = $this->controller->exportSealed(new Request('POST', '/ui/settings/export', body: $body + ['current_password' => 'not-it']));
        $right = $this->controller->exportSealed(new Request('POST', '/ui/settings/export', body: $body + ['current_password' => 'stored-password']));

        $this->assertSame(403, $missing->getStatusCode());
        $this->assertStringContainsString('Type the current password', $missing->getBody());
        $this->assertSame(403, $wrong->getStatusCode());
        $this->assertStringContainsString('The current password is wrong', $wrong->getBody());
        $this->assertSame(200, $right->getStatusCode());
    }

    /**
     * An encrypted file can replace the account and the sign-in rules, so importing its
     * encrypted parts needs the current password. Its shareable parts alone do not.
     */
    public function testAnEncryptedImportOfItsEncryptedPartsNeedsTheCurrentPassword(): void
    {
        $this->signInIsOn();
        $sealedFile = Json::encodeValue(['version' => 3, SettingsBundleCipher::ENVELOPE_KEY => ['kdf' => 'x'], 'ciphertext' => 'AAAA']);
        $this->settingsBundleService->expects($this->exactly(2))->method('importBundle')
            ->willReturn(Result::logicFailure('stop here'));

        $this->viewRenderer->expects($this->once())->method('render')
            ->with('partials/settings-tools-status.php', $this->callback(
                static fn(array $vars): bool => str_contains(Cast::toString($vars['message'] ?? ''), 'Type the current password to import'),
            ))
            ->willReturn('');

        $refused = $this->controller->import(new Request('POST', '/ui/settings/import', body: ['bundle_json' => $sealedFile]));
        $this->controller->importPartial(new Request('POST', '/partials/settings/import', body: ['bundle_json' => $sealedFile, 'groups' => ['settings', 'secrets']]));
        $this->controller->import(new Request('POST', '/ui/settings/import', body: ['bundle_json' => $sealedFile, 'groups' => ['settings']]));
        $this->controller->import(new Request('POST', '/ui/settings/import', body: ['bundle_json' => $sealedFile, 'current_password' => 'stored-password']));

        $this->assertSame(403, $refused->getStatusCode());
        $this->assertStringContainsString('Type the current password to import', $refused->getBody());
    }

    /** A plain settings file carries no encrypted part, so it needs no current password. */
    public function testAPlainImportNeedsNoCurrentPassword(): void
    {
        $this->signInIsOn();
        $this->settingsBundleService->expects($this->once())->method('importBundle')
            ->willReturn(Result::logicFailure('stop here'));

        $this->controller->import(new Request('POST', '/ui/settings/import', body: ['bundle_json' => '{"version":3,"settings":[]}']));
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTPS']);
        \Tests\Support\UnusedTempPath::sweep($this->knownBrowserKey);
    }

    /**
     * A settings file that replaces the sign-in account forgets the browsers that knew the old
     * one, as a password change on the Security page does.
     */
    public function testAnImportThatReplacesTheAccountForgetsTheKnownBrowsers(): void
    {
        $this->signInIsOn();
        $cookie = $this->knownBrowserCookie();
        $this->settingsBundleService->method('importBundle')->willReturnCallback(function (): Result {
            $this->account = new User(1, 'imported', password_hash('other-password', PASSWORD_DEFAULT), 2, null, '', '');

            return Result::successWithArray(['settings' => 0]);
        });

        $this->controller->import(new Request('POST', '/ui/settings/import', body: ['bundle_json' => '{"version":3,"settings":[]}']));

        self::assertNull($this->knownBrowser->idFrom($cookie));
    }

    /** An import that replaced the account and then failed keeps the browser that ran it known. */
    public function testAnImportThatFailsAfterTheAccountKeepsThisBrowserKnown(): void
    {
        $this->signInIsOn();
        $cookie = $this->knownBrowserCookie();
        $id = $this->knownBrowser->idFrom($cookie);
        self::assertNotNull($id);
        $this->settingsBundleService->method('importBundle')->willReturnCallback(function (): Result {
            $this->account = new User(1, 'imported', password_hash('other-password', PASSWORD_DEFAULT), 2, null, '', '');

            return Result::databaseFailure('A token could not be stored.');
        });

        $this->controller->import(new Request('POST', '/ui/settings/import', headers: ['Cookie' => (string) $cookie->getHeader('Cookie')], body: ['bundle_json' => '{"version":3,"settings":[]}']));

        self::assertNull($this->knownBrowser->idFrom($cookie), 'the cookie signed for the replaced account');
        self::assertSame([$id], $this->reissued);
    }

    /** A settings file that keeps the account forgets nobody. */
    public function testAnImportThatKeepsTheAccountKeepsTheKnownBrowsers(): void
    {
        $this->signInIsOn();
        $cookie = $this->knownBrowserCookie();
        $this->settingsBundleService->method('importBundle')->willReturn(Result::successWithArray(['settings' => 0]));

        $this->controller->import(new Request('POST', '/ui/settings/import', body: ['bundle_json' => '{"version":3,"settings":[]}']));

        self::assertNotNull($this->knownBrowser->idFrom($cookie));
    }

    /** A request carrying a cookie this install signed for a browser that signed in before. */
    private function knownBrowserCookie(): Request
    {
        $value = (string) $this->knownBrowser->value(null);

        return new Request('GET', '/', [], ['Cookie' => \App\Web\Security\KnownBrowser::COOKIE . '=' . $value]);
    }

    /** The importer learns whether the import arrived over plain HTTP, so Anywhere can stay local. */
    public function testTheImportSaysWhetherItArrivedOverPlainHttp(): void
    {
        $seen = [];
        $this->settingsBundleService->method('importBundle')->willReturnCallback(
            static function (array $payload, array $groups, string $password, ?\Closure $refusal, bool $overPlainHttp) use (&$seen): Result {
                $seen[] = $overPlainHttp;
                return Result::logicFailure('stop here');
            },
        );

        unset($_SERVER['HTTPS']);
        $this->controller->import(new Request('POST', '/', body: ['bundle_json' => '{"version":2}']));
        $_SERVER['HTTPS'] = 'on';
        $this->controller->importPartial(new Request('POST', '/', body: ['bundle_json' => '{"version":2}']));

        self::assertSame([true, false], $seen);
    }

    /**
     * The `message` a status partial was rendered with. The view data is `array<string, mixed>`,
     * so the assertions above go through here rather than casting at each call site.
     *
     * @param array<mixed> $data
     */
    private static function messageOf(array $data): string
    {
        return is_scalar($data['message'] ?? null) ? (string) $data['message'] : '';
    }

    public function testBackupRestoreRejectsMissingBackupId(): void
    {
        $request = self::createStub(Request::class);
        $request->method('getIntInput')->willReturn(0);
        $this->logger->expects($this->once())->method('notice');

        $response = $this->controller->backupRestore($request);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringContainsString('backup_id is required', $response->getBody());
    }

    public function testBackupListReturnsItems(): void
    {
        $request = self::createStub(Request::class);
        $request->method('getIntQuery')->willReturn(50);
        $this->backupService->method('listBackups')
            ->willReturn(Result::successWithArray(['a', 'b']));

        $response = $this->controller->backupList($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('items', $response->getBody());
    }

    public function testBackupCreatePartialLaunchesTaskAndReturnsCorrelatedRunningStatus(): void
    {
        $request = self::createStub(Request::class);
        $this->backupService->expects($this->never())->method('createBackup');
        $this->taskHandler->expects($this->once())->method('launch')
            ->with(['task_key' => TaskKeys::of(BackUpDatabaseSystemTask::class), 'trigger_source' => 'manual'])
            ->willReturn(Result::successWithArray([
                'job_id' => 42,
                'status' => 'starting',
            ]));
        $this->viewRenderer->expects($this->once())->method('render')
            ->with('partials/settings-tools-status.php', $this->callback(
                static fn(array $data): bool => $data['action'] === 'backup'
                    && $data['state'] === 'running'
                    && $data['jobId'] === 42,
            ))
            ->willReturn('<div>The backup is starting.</div>');

        $response = $this->controller->backupCreatePartial($request);

        $this->assertStringContainsString('The backup is starting.', $response->getBody());
    }

    public function testSupportLogsPartialLaunchesTheDedicatedTask(): void
    {
        $request = self::createStub(Request::class);
        $this->taskHandler->expects($this->once())->method('launch')
            ->with(['task_key' => TaskKeys::of(SupportLogsExportSystemTask::class), 'trigger_source' => 'manual'])
            ->willReturn(Result::successWithArray(['job_id' => 77, 'status' => 'queued']));
        $this->viewRenderer->expects($this->once())->method('render')
            ->with('partials/settings-tools-status.php', $this->callback(
                static fn(array $data): bool => $data['action'] === 'support-logs-export'
                    && $data['state'] === 'queued'
                    && $data['jobId'] === 77
                    && $data['targetId'] === 'support-logs-export-status',
            ))
            ->willReturn('<div>The support log export is queued.</div>');

        $response = $this->controller->supportLogsExportPartial($request);

        self::assertStringContainsString('The support log export is queued.', $response->getBody());
    }

    public function testLibraryListExportLaunchesTheTaskWithTheDayAndTheFiles(): void
    {
        $request = self::createStub(Request::class);
        $request->method('getStringInput')->willReturnCallback(static fn(string $key): string => match ($key) {
            'date' => ' 2026-09-15 ',
            'files' => 'removed',
            default => '',
        });
        $this->taskHandler->expects($this->once())->method('launch')
            ->with([
                'task_key' => TaskKeys::of(LibraryListExportSystemTask::class),
                'trigger_source' => 'manual',
                'options' => ['date' => '2026-09-15', 'removed_only' => true],
            ])
            ->willReturn(Result::successWithArray(['job_id' => 81, 'status' => 'queued']));
        $this->viewRenderer->expects($this->once())->method('render')
            ->with('partials/settings-tools-status.php', $this->callback(
                static fn(array $data): bool => $data['action'] === 'library-list'
                    && $data['state'] === 'queued'
                    && $data['jobId'] === 81
                    && $data['targetId'] === 'backup-actions-status',
            ))
            ->willReturn('<div>queued</div>');

        $this->controller->libraryListExportPartial($request);
    }

    public function testALibraryListFileTheManifestDoesNotNameIsNotFound(): void
    {
        $request = self::createStub(Request::class);
        $request->method('getStringRoute')->willReturnCallback(static fn(string $key): string => $key === 'folder' ? 'library-list-20261115-120000' : 'export.json');
        $this->libraryListArchive->expects($this->once())->method('downloadPath')
            ->with('library-list-20261115-120000', 'export.json')->willReturn(null);

        $response = $this->controller->libraryListDownload($request);

        self::assertSame(404, $response->getStatusCode());
    }

    public function testALibraryListFileDownloadsAsAnUncachedAttachment(): void
    {
        $path = $this->createTemporaryFile('library-list-download', 'tabularr-titles-2026-11-15.csv');
        file_put_contents($path, "Status\r\n");
        $request = self::createStub(Request::class);
        $request->method('getStringRoute')->willReturnCallback(static fn(string $key): string => $key === 'folder' ? 'library-list-20261115-120000' : 'tabularr-titles-2026-11-15.csv');
        $this->libraryListArchive->method('downloadPath')->willReturn($path);

        $response = $this->controller->libraryListDownload($request);

        self::assertSame(200, $response->getStatusCode());
        $headers = $response->getHeaders();
        self::assertSame('attachment; filename="tabularr-titles-2026-11-15.csv"', $headers['Content-Disposition'] ?? null);
        self::assertSame('no-store', $headers['Cache-Control'] ?? null);
        self::assertSame('text/csv; charset=UTF-8', $headers['Content-Type'] ?? null);
    }

    /**
     * While sign-in is on, a backup holds the account and the whole database, so asking for its
     * download needs the current password, and the answer is the address of the file, which a ticket
     * signs for that one backup.
     */
    public function testABackupDownloadNeedsTheCurrentPasswordWhileSignInIsOn(): void
    {
        $this->signInIsOn();
        $path = $this->downloadableBackup(5, 'backup_v0.1.0_20261201_101500.db');

        $missing = $this->controller->backupDownloadTicket($this->routed('POST', 5));
        $wrong = $this->controller->backupDownloadTicket($this->routed('POST', 5, ['current_password' => 'not-it']));
        $right = $this->controller->backupDownloadTicket($this->routed('POST', 5, ['current_password' => 'stored-password']));

        self::assertSame(403, $missing->getStatusCode());
        self::assertStringContainsString('Type the current password to download a backup.', $missing->getBody());
        self::assertSame(403, $wrong->getStatusCode());
        self::assertStringContainsString('The current password is wrong', $wrong->getBody());
        self::assertSame(200, $right->getStatusCode(), $right->getBody());
        $url = self::downloadUrl($right->getBody());
        self::assertStringStartsWith('/ui/system/backups/5/download?ticket=', $url);

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $file = $this->controller->backupDownload($this->routed('GET', 5, [], Cast::toStringKeyedArray($query)));

        self::assertSame(200, $file->getStatusCode());
        $headers = $file->getHeaders();
        self::assertSame('attachment; filename="backup_v0.1.0_20261201_101500.db"', $headers['Content-Disposition'] ?? null);
        self::assertSame('no-store', $headers['Cache-Control'] ?? null);
        self::assertSame('application/vnd.sqlite3', $headers['Content-Type'] ?? null);
        self::assertFileExists($path);
    }

    /** With sign-in off nothing is asked, as for every guarded change. */
    public function testABackupDownloadNeedsNoPasswordWhileSignInIsOff(): void
    {
        $this->downloadableBackup(5, 'backup_v0.1.0_20261201_101500.db.gz');

        $answer = $this->controller->backupDownloadTicket($this->routed('POST', 5));

        self::assertSame(200, $answer->getStatusCode(), $answer->getBody());
        parse_str((string) parse_url(self::downloadUrl($answer->getBody()), PHP_URL_QUERY), $query);
        $file = $this->controller->backupDownload($this->routed('GET', 5, [], Cast::toStringKeyedArray($query)));
        self::assertSame('application/gzip', $file->getHeaders()['Content-Type'] ?? null);
    }

    /** A download without its ticket, or with the ticket of another backup, hands out nothing. */
    public function testABackupDownloadWithoutItsOwnTicketIsRefused(): void
    {
        $this->downloadableBackup(5, 'backup_v0.1.0_20261201_101500.db');
        parse_str((string) parse_url(self::downloadUrl($this->controller->backupDownloadTicket($this->routed('POST', 5))->getBody()), PHP_URL_QUERY), $query);

        self::assertSame(403, $this->controller->backupDownload($this->routed('GET', 5))->getStatusCode());
        self::assertSame(403, $this->controller->backupDownload($this->routed('GET', 6, [], Cast::toStringKeyedArray($query)))->getStatusCode());
        self::assertSame(403, $this->controller->backupDownload($this->routed('GET', 5, [], ['ticket' => 'forged']))->getStatusCode());
    }

    /**
     * Reported on 2026-12-05: Internet Download Manager could not save a backup, because the
     * browser's request used the ticket and the manager's own requests for the same file, a
     * moment later and several at once by byte ranges, were refused. A ticket serves every request
     * for its one backup from its own session while it lasts, ranges included, so a download
     * manager and a resumed download work, and the address it rode on downloads nothing in
     * another session or for another backup.
     */
    public function testABackupTicketServesEveryRangedRequestOfItsOwnSession(): void
    {
        $path = $this->downloadableBackup(5, 'backup_v0.1.0_20261201_101500.db');
        file_put_contents($path, str_pad('SQLite format 3', 100, 'x'));
        $previous = session_id() ?: '';
        try {
            session_id('backup-download-a');
            parse_str((string) parse_url(self::downloadUrl($this->controller->backupDownloadTicket($this->routed('POST', 5))->getBody()), PHP_URL_QUERY), $query);
            $ticket = Cast::toStringKeyedArray($query);

            $head = $this->controller->backupDownload($this->routed('HEAD', 5, [], $ticket));
            self::assertSame(200, $head->getStatusCode());
            self::assertSame('attachment; filename="backup_v0.1.0_20261201_101500.db"', $head->getHeaders()['Content-Disposition'] ?? '');
            self::assertSame(200, $this->controller->backupDownload($this->routed('GET', 5, [], $ticket))->getStatusCode(), 'the download in the browser');
            foreach (['bytes=0-49', 'bytes=50-99', 'bytes=50-'] as $range) {
                $part = $this->controller->backupDownload($this->routed('GET', 5, [], $ticket, ['range' => $range]));
                self::assertSame(206, $part->getStatusCode(), 'a part a download manager asks for, ' . $range);
            }
            self::assertSame(403, $this->controller->backupDownload($this->routed('GET', 6, [], $ticket))->getStatusCode(), 'another backup');

            session_id('backup-download-b');
            self::assertSame(403, $this->controller->backupDownload($this->routed('GET', 5, [], $ticket))->getStatusCode(), 'another session');
            self::assertSame(403, $this->controller->backupDownload($this->routed('HEAD', 5, [], $ticket))->getStatusCode(), 'a HEAD from another session');
        } finally {
            session_id($previous);
        }
    }

    /** A backup that cannot be handed out is named as such and gets no ticket. */
    public function testABackupThatCannotBeDownloadedGetsNoTicket(): void
    {
        $this->backupService->method('downloadableBackup')->willReturn(Result::fileNotFoundFailure('Backup not found.'));

        $answer = $this->controller->backupDownloadTicket($this->routed('POST', 9));

        self::assertSame(404, $answer->getStatusCode());
        self::assertStringNotContainsString('ticket', $answer->getBody());
    }

    /**
     * A support export has its keys removed but holds the paths and titles of the library, so its
     * download is guarded as a backup's is: the current password while sign-in is on, and a ticket
     * for that one file and this session.
     */
    public function testASupportExportDownloadNeedsTheCurrentPasswordAndItsOwnTicket(): void
    {
        $this->signInIsOn();
        $name = 'support-logs_0.1.0_20261205_101700.log.gz';
        file_put_contents($this->supportFolder . '/' . $name, 'logs');
        file_put_contents($this->supportFolder . '/support-export_0.1.0_20261205_101500.db.gz', 'library');

        $missing = $this->controller->supportExportDownloadTicket($this->supportRouted('POST', $name));
        $right = $this->controller->supportExportDownloadTicket($this->supportRouted('POST', $name, ['current_password' => 'stored-password']));

        self::assertSame(403, $missing->getStatusCode());
        self::assertStringContainsString('Type the current password to download a support export.', $missing->getBody());
        self::assertSame(200, $right->getStatusCode(), $right->getBody());
        $url = self::downloadUrl($right->getBody());
        self::assertStringStartsWith('/ui/system/support-exports/' . $name . '/download?ticket=', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $ticket = Cast::toStringKeyedArray($query);

        $file = $this->controller->supportExportDownload($this->supportRouted('GET', $name, [], $ticket));
        self::assertSame(200, $file->getStatusCode());
        self::assertSame('attachment; filename="' . $name . '"', $file->getHeaders()['Content-Disposition'] ?? null);
        self::assertSame('no-store', $file->getHeaders()['Cache-Control'] ?? null);
        self::assertSame('application/gzip', $file->getHeaders()['Content-Type'] ?? null);

        self::assertSame(403, $this->controller->supportExportDownload($this->supportRouted('GET', $name))->getStatusCode(), 'no ticket');
        self::assertSame(403, $this->controller->supportExportDownload($this->supportRouted('GET', 'support-export_0.1.0_20261205_101500.db.gz', [], $ticket))->getStatusCode(), 'the ticket of another file');
    }

    /** Only a file of a support export is handed out, so a name reaches nothing else in or outside the folder. */
    public function testASupportExportDownloadRefusesANameThatIsNotAnExportFile(): void
    {
        file_put_contents($this->supportFolder . '/notes.txt', 'private');

        foreach (['notes.txt', '../config.json', 'support-logs_0.1.0_20261205_101700.log.gz'] as $name) {
            $answer = $this->controller->supportExportDownloadTicket($this->supportRouted('POST', $name));
            self::assertSame(404, $answer->getStatusCode(), $name);
            self::assertStringNotContainsString('ticket', $answer->getBody(), $name);
        }
    }

    /** The Support section's list of one kind, which the Logs page asks for again after an export. */
    public function testTheSupportFilesPartialListsTheFilesOfItsKind(): void
    {
        file_put_contents($this->supportFolder . '/support-logs_0.1.0_20261205_101700.log.gz', 'logs');
        $this->viewRenderer->expects($this->once())->method('render')
            ->with('partials/settings/logs/support-export-files.php', [
                'supportKind' => 'logs',
                'supportFiles' => [['name' => 'support-logs_0.1.0_20261205_101700.log.gz', 'button' => 'Download Logs', 'size_bytes' => 4]],
            ])->willReturn('<div></div>');

        $request = (new Request('GET', '/partials/settings/support-exports/logs'))->withRouteParams(['kind' => 'logs']);

        self::assertSame(200, $this->controller->supportExportFilesPartial($request)->getStatusCode());
    }

    /**
     * After a failed export the list offers no file of its kind, because the file left in the
     * folder is an earlier export's and a Download button beside the failed run would read as its.
     */
    public function testTheSupportFilesPartialListsNoFileAfterAFailedExport(): void
    {
        file_put_contents($this->supportFolder . '/support-logs_0.1.0_20261205_101700.log.gz', 'logs');
        $this->supportRunFailed = true;
        $this->viewRenderer->expects($this->once())->method('render')
            ->with('partials/settings/logs/support-export-files.php', ['supportKind' => 'logs', 'supportFiles' => []])
            ->willReturn('<div></div>');

        $request = (new Request('GET', '/partials/settings/support-exports/logs'))->withRouteParams(['kind' => 'logs']);

        self::assertSame(200, $this->controller->supportExportFilesPartial($request)->getStatusCode());
    }

    /** A file that is gone says so, and names the button that writes a new one. */
    public function testADownloadOfAGoneSupportFileSaysToRunTheExportAgain(): void
    {
        $logs = $this->controller->supportExportDownloadTicket($this->supportRouted('POST', 'support-logs_0.1.0_20261205_101700.log.gz'));
        $library = $this->controller->supportExportDownloadTicket($this->supportRouted('POST', 'support-export_0.1.0_20261205_101500.db.gz'));

        self::assertSame(404, $logs->getStatusCode());
        self::assertStringContainsString('That support file is gone from the support folder. Choose Create Log Export in the Support section of the Logs page in Settings to write a new one.', $logs->getBody());
        self::assertStringContainsString('That support file is gone from the support folder. Choose Create Export in the Support section of the Logs page in Settings to write a new one.', $library->getBody());
    }

    /** The jobs the support listing asks whether the newest run of an export failed. */
    private function supportRuns(): \App\Tasks\Jobs\TaskJobRepository
    {
        $jobs = self::createStub(\App\Tasks\Jobs\TaskJobRepository::class);
        $jobs->method('lastEndedRunFailed')->willReturnCallback(fn(): Result => Result::successWithBool($this->supportRunFailed));

        return $jobs;
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $query
     */
    private function supportRouted(string $method, string $name, array $body = [], array $query = []): Request
    {
        return (new Request($method, '/ui/system/support-exports/' . rawurlencode($name) . '/download', $query, [], $body))->withRouteParams(['file' => $name]);
    }

    /** A backup file in a temporary folder, which the service double hands out for `$id`. */
    private function downloadableBackup(int $id, string $fileName): string
    {
        $path = $this->createTemporaryFile('backup-download', $fileName);
        file_put_contents($path, 'SQLite format 3' . "\0");
        $backup = new \App\Backup\SystemBackup($id, basename($fileName, '.db'), $path, 16, 'created', [], null, null, [], '2026-12-01 10:15:00');
        $this->backupService->method('downloadableBackup')->willReturnCallback(
            static fn(int $asked): Result => $asked === $id ? Result::successWithObject($backup) : Result::fileNotFoundFailure('Backup not found.'),
        );

        return $path;
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $query
     * @param array<string, string> $headers
     */
    private function routed(string $method, int $id, array $body = [], array $query = [], array $headers = []): Request
    {
        return (new Request($method, '/ui/system/backups/' . $id . '/download', $query, $headers, $body))->withRouteParams(['id' => (string) $id]);
    }

    private static function downloadUrl(string $body): string
    {
        $data = Json::decodeArrayOrEmpty($body);
        $data = is_array($data['data'] ?? null) ? $data['data'] : $data;

        return Cast::toString($data['url'] ?? '');
    }

    public function testExportServesTheBundleInlineWithoutAnApiEnvelope(): void
    {
        $request = $this->createMock(Request::class);
        // getInputParam(), not getQueryParam(): the scope is read from the body as well as
        // the query, because the import dialog posts its picker while the export dialog
        // puts it in the URL.
        $request->method('getInputParam')->willReturn('settings,schedules');
        $request->expects($this->atLeastOnce())->method('getBoolQuery')->with('download')->willReturn(false);
        $this->settingsBundleService->expects($this->once())->method('exportBundle')
            ->with(['settings', 'schedules'])
            ->willReturn(Result::successWithArray(['version' => 2, 'settings' => []]));

        $response = $this->controller->export($request);

        $this->assertSame(200, $response->getStatusCode());
        // The body IS the import payload: an {ok, data} wrapper would make a downloaded
        // file fail to round-trip back through the importer.
        $this->assertStringNotContainsString('"ok"', $response->getBody());
        $this->assertStringContainsString('"version":2', $response->getBody());
        $this->assertArrayNotHasKey('Content-Disposition', $response->getHeaders());
    }

    public function testExportWithDownloadFlagAsksTheBrowserToSaveAFile(): void
    {
        $request = $this->createMock(Request::class);
        $request->method('getInputParam')->willReturn([]);
        $request->expects($this->atLeastOnce())->method('getBoolQuery')->with('download')->willReturn(true);
        $this->settingsBundleService->method('exportBundle')
            ->willReturn(Result::successWithArray(['version' => 2]));

        $response = $this->controller->export($request);

        $this->assertStringContainsString(
            'attachment; filename="tabularr-settings-',
            $response->getHeaders()['Content-Disposition'] ?? '',
        );
    }

    /** The encrypted file is a download no cache keeps, and the passwords reach the service. */
    public function testASealedExportIsAnUncachedDownload(): void
    {
        $request = self::createStub(Request::class);
        $request->method('getStringInput')->willReturnMap([
            ['password', '', 'correct horse battery'],
            ['password_confirm', '', 'correct horse battery'],
        ]);
        $request->method('getInputParam')->willReturnMap([
            ['groups', [], ['settings']],
            ['sealed', [], ['secrets']],
        ]);
        $this->settingsBundleService->expects($this->once())->method('exportSealedBundle')
            ->with(['settings'], ['secrets'], 'correct horse battery')
            ->willReturn(Result::successWithArray(['version' => 11, 'ciphertext' => 'AAAA']));

        $response = $this->controller->exportSealed($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? '');
        $this->assertStringContainsString('-encrypted.json"', $response->getHeaders()['Content-Disposition'] ?? '');
    }

    /** Opening an encrypted file answers its part counts, and a wrong password its refusal. */
    public function testImportContentsAnswersCountsOrTheRefusal(): void
    {
        $request = self::createStub(Request::class);
        $request->method('getStringInput')->willReturnMap([
            ['bundle_json', '', '{"version":12,"encryption":{},"ciphertext":"AAAA"}'],
            ['bundle_password', '', 'correct horse battery'],
        ]);
        $this->settingsBundleService->method('sealedContents')->willReturnOnConsecutiveCalls(
            Result::successWithArray(['settings' => 4]),
            Result::invalidArgumentFailure('The password is wrong. Nothing was imported.'),
        );

        $opened = $this->controller->importContents($request);
        $refused = $this->controller->importContents($request);

        $this->assertSame(200, $opened->getStatusCode());
        $this->assertSame('no-store', $opened->getHeaders()['Cache-Control'] ?? '');
        $this->assertStringContainsString('"groups":{"settings":4}', $opened->getBody());
        $this->assertSame(422, $refused->getStatusCode());
        $this->assertStringContainsString('The password is wrong', $refused->getBody());
    }

    public function testImportPartialReportsUnparseableJsonWithoutReloading(): void
    {
        $request = self::createStub(Request::class);
        $request->method('getStringInput')->willReturn('{not json');
        $this->settingsBundleService->expects($this->never())->method('importBundle');
        $this->viewRenderer->expects($this->once())->method('render')
            ->with('partials/settings-tools-status.php', $this->callback(
                static fn(array $data): bool => $data['isError'] === true
                    && str_contains(self::messageOf($data), 'its text is not valid JSON'),
            ))
            ->willReturn('<div>bad json</div>');

        $response = $this->controller->importPartial($request);

        $this->assertArrayNotHasKey('HX-Refresh', $response->getHeaders());
    }

    /**
     * No `HX-Refresh`. It used to answer one, which destroyed the banner reporting what the
     * import had held back before anybody could read it. The reason the report exists. The
     * reload now belongs to the report's Done button (settings-bundle.js).
     */
    public function testImportPartialAnswersWithAReportInsteadOfReloadingOverIt(): void
    {
        $request = self::createStub(Request::class);
        $request->method('getStringInput')->willReturn('{"version":2,"exported_at":"2026-08-14T09:00:00+00:00","settings":[]}');
        $this->settingsBundleService->method('importBundle')->willReturn(Result::successWithArray([
            'settings'     => 3,
            'task_presets' => 0,
            'schedules'    => 2,
            'ui_presets'   => 0,
            'tags'         => '',
            'config'       => [
                'libraries'     => 1,
                'connections'   => 0,
                'global'        => 0,
                'missing_paths' => ['/srv/library/Series/ANIME'],
                'keys_needed'   => [],
            ],
            'skipped'      => ['1 deployment-specific setting kept as configured on this machine.'],
        ]));

        /** @var array<string, mixed> $reported */
        $reported = [];
        $this->viewRenderer->method('render')->willReturnCallback(
            function (string $template, array $data) use (&$reported): string {
                if ($template === 'partials/settings-tools-status.php') {
                    $this->assertFalse($data['isError']);
                    $this->assertStringContainsString('3 settings, 2 schedules', self::messageOf($data));
                    return '<div id="settings-import-status">Imported.</div>';
                }
                $this->assertSame('partials/import-report-modal.php', $template);
                $reported = $data;
                return '<div id="import-report-modal"></div>';
            },
        );

        $response = $this->controller->importPartial($request);

        $this->assertArrayNotHasKey('HX-Refresh', $response->getHeaders());
        // Both halves travel in the one response: the banner that stays on the page behind
        // the dialog, and the dialog itself.
        $this->assertStringContainsString('id="settings-import-status"', $response->getBody());
        $this->assertStringContainsString('id="import-report-modal"', $response->getBody());

        $outcome = $reported['outcome'] ?? null;
        $this->assertInstanceOf(ImportOutcome::class, $outcome);
        // The path that would otherwise only ever surface as `[Config] Library path does not
        // exist` in the task-worker log, hours later.
        $this->assertSame(['/srv/library/Series/ANIME'], $outcome->missingPaths);
        $this->assertNotSame([], $outcome->notes);
        $this->assertSame('2026-08-14T09:00:00+00:00', $outcome->exportedAt);
    }

    public function testBackupRestorePartialPublishesRequestCorrelatedCompletion(): void
    {
        $request = $this->createMock(Request::class);
        $request->expects($this->atLeastOnce())->method('getStringInput')->with('request_id')->willReturn('restore-123');
        $request->expects($this->atLeastOnce())->method('getIntRoute')->with('id', 0)->willReturn(7);
        $this->backupService->expects($this->atLeastOnce())->method('restoreBackup')->with(7)
            ->willReturn(Result::successWithArray(['restored_backup_id' => 7]));

        $this->mercurePublisher->expects($this->once())->method('publishEvent')
            ->with(MercureTopics::tasks(), $this->callback(static function (MercureEvent $event): bool {
                $payload = $event->toArray();
                return $payload['status'] === 'completed'
                    && $payload['request_id'] === 'restore-123';
            }))
            ->willReturn(Result::success('published.', LogLevel::Debug)->withCategory('test'));
        $this->viewRenderer->method('render')->willReturn('<div>Restore complete.</div>');

        $response = $this->controller->backupRestorePartial($request);

        // Safe to reload immediately: BackupService reopens this worker's connection
        // before returning, so the reload is served from the restored database and the
        // app is not going anywhere. See respondToRestore().
        $this->assertSame('true', $response->getHeaders()['HX-Refresh'] ?? null);
    }

    /**
     * Restoring a backup older than the running build leaves the schema behind, so the
     * service hands the upgrade to a detached runner and the reload lands on the
     * migration page. Still a success, and still a reload. The user is told which of the
     * two is happening rather than being shown a bare "Reloading page...".
     */
    public function testBackupRestorePartialSaysSoWhenTheRestoredSchemaIsBeingMigrated(): void
    {
        $request = $this->createMock(Request::class);
        $request->expects($this->atLeastOnce())->method('getStringInput')->with('request_id')->willReturn('restore-456');
        $request->expects($this->atLeastOnce())->method('getIntRoute')->with('id', 0)->willReturn(7);
        $this->backupService->expects($this->atLeastOnce())->method('restoreBackup')->with(7)
            ->willReturn(Result::successWithArray(['restored_backup_id' => 7, 'migrating' => true]));

        $this->mercurePublisher->method('publishEvent')
            ->willReturn(Result::success('published.', LogLevel::Debug)->withCategory('test'));

        $renderedIsError = null;
        $renderedMessage = '';
        $this->viewRenderer->method('render')->willReturnCallback(
            static function (string $template, array $data) use (&$renderedIsError, &$renderedMessage): string {
                $renderedIsError = $data['isError'] ?? null;
                $renderedMessage = Cast::toString($data['message'] ?? '');
                return '<div>status</div>';
            },
        );

        $response = $this->controller->backupRestorePartial($request);

        $this->assertSame('true', $response->getHeaders()['HX-Refresh'] ?? null);
        $this->assertFalse($renderedIsError);
        $this->assertStringContainsString('current schema', $renderedMessage);
    }

    public function testDatabaseSizePartialFormatsEachFileAndTheTotal(): void
    {
        $request = self::createStub(Request::class);
        $usage = [
            new DatabaseFileUsage('Library', '/db/tabularr.db', true, 2147483648, 1048576),
            new DatabaseFileUsage('Task history', '/db/tasks.db', false, 0, 0),
        ];
        $this->databaseStorageService->method('usage')->willReturn($usage);
        $this->databaseStorageService->expects($this->once())->method('fileHistory')->willReturn(
            new \App\Library\Files\FileHistoryStorage(704342, 16182, 5770140, 3367564),
        );
        $this->databaseStorageService->expects($this->once())->method('mediaInfoHistory')->willReturn(
            new \App\MediaInfo\History\MediaInfoSnapshotStorage(6154, 4_900_000, '2026-08-11 06:30:00'),
        );
        $this->databaseStorageService->method('mediaInfoHistoryDays')->willReturn(90);
        $this->databaseStorageService->expects($this->atLeastOnce())->method('totalBytes')->with($usage)->willReturn(2148532224);

        $this->viewRenderer->expects($this->once())->method('render')
            ->with('partials/settings-database-size.php', $this->callback(
                static function (array $data): bool {
                    /** @var list<array{label: string, exists: bool, size: string, wal: string}> $rows */
                    $rows = $data['rows'];
                    return $rows[0]['size'] === '2.00 GB'
                        && $rows[0]['wal'] === '1.00 MB'
                        // A checkpointed (or absent) log says nothing rather than "0 B",
                        // which would read as a measurement instead of as no measurement.
                        && $rows[1]['exists'] === false
                        && $rows[1]['wal'] === ''
                        && $data['total'] === '2.00 GB'
                        && $data['history'] === [
                            'versions' => 16182,
                            'count' => '16,182 earlier versions',
                            'share' => '2.3%',
                            'size' => '11.42 MB',
                        ]
                        // The estimate adds each snapshot's row and index overhead.
                        && $data['mediaInfoHistory'] === [
                            'files'  => 6154,
                            'count'  => '6,154 replaced files',
                            'size'   => '4.86 MB',
                            'oldest' => '2026-08-11 06:30:00',
                        ]
                        && $data['mediaInfoHistoryDays'] === 90;
                },
            ))
            ->willReturn('<div>sizes</div>');

        $response = $this->controller->databaseSizePartial($request);

        $this->assertSame(200, $response->getStatusCode());
    }

    /**
     * The freelist is what an upgrade that rebuilt a table left inside the file, and it is
     * the difference between a growing database and a leaking one.
     *
     * Empty string on both a database that could not be asked and one that is already
     * compact, for the reason the write-ahead log is empty when it is checkpointed. "0 B" of
     * reclaimable space is the state a user is trying to reach, and printing it reads as a
     * finding rather than as nothing to do.
     */
    public function testDatabaseSizePartialShowsReclaimableSpaceOnlyWhenThereIsSome(): void
    {
        $request = self::createStub(Request::class);
        $usage = [
            new DatabaseFileUsage('Library', '/db/tabularr.db', true, 7434162176, 0, 1456793600),
            new DatabaseFileUsage('Runtime', '/db/runtime.db', true, 1048576, 0, 0),
            new DatabaseFileUsage('Task history', '/db/tasks.db', false, 0, 0),
        ];
        $this->databaseStorageService->method('usage')->willReturn($usage);
        $this->databaseStorageService->method('totalBytes')->willReturn(7435210752);

        $this->viewRenderer->expects($this->once())->method('render')
            ->with('partials/settings-database-size.php', $this->callback(
                static function (array $data): bool {
                    /** @var list<array{reclaimable: string}> $rows */
                    $rows = $data['rows'];
                    return $rows[0]['reclaimable'] === '1.36 GB'
                        && $rows[1]['reclaimable'] === ''
                        && $rows[2]['reclaimable'] === '';
                },
            ))
            ->willReturn('<div>sizes</div>');

        $this->controller->databaseSizePartial($request);
    }

    /** A share that rounds to 0.0% is not none, so it reads as less than 0.1%. */
    public function testATinyFileHistoryShareReadsAsLessThanATenthOfAPercent(): void
    {
        $request = self::createStub(Request::class);
        $this->databaseStorageService->method('usage')->willReturn([]);
        $this->databaseStorageService->method('fileHistory')->willReturn(
            new \App\Library\Files\FileHistoryStorage(690000, 64, 30000, 20000),
        );

        $this->viewRenderer->expects($this->once())->method('render')
            ->with('partials/settings-database-size.php', $this->callback(
                static fn(array $data): bool => is_array($data['history'])
                    && ($data['history']['versions'] ?? null) === 64
                    && ($data['history']['share'] ?? null) === 'less than 0.1%',
            ))
            ->willReturn('<div>sizes</div>');

        $this->controller->databaseSizePartial($request);
    }

    /**
     * A share that rounds to 100.0% is not all of them while one current file is listed, so it
     * reads as more than 99.9%. A share of every row is still 100%.
     */
    #[DataProvider('nearlyEveryFileShares')]
    public function testANearlyWholeFileHistoryShareNeverReadsAsAll(int $total, int $versions, string $expected): void
    {
        $request = self::createStub(Request::class);
        $this->databaseStorageService->method('usage')->willReturn([]);
        $this->databaseStorageService->method('fileHistory')->willReturn(
            new \App\Library\Files\FileHistoryStorage($total, $versions, 30000, 20000),
        );

        $this->viewRenderer->expects($this->once())->method('render')
            ->with('partials/settings-database-size.php', $this->callback(
                static fn(array $data): bool => is_array($data['history'])
                    && ($data['history']['share'] ?? null) === $expected,
            ))
            ->willReturn('<div>sizes</div>');

        $this->controller->databaseSizePartial($request);
    }

    /** @return array<string, array{int, int, string}> */
    public static function nearlyEveryFileShares(): array
    {
        return [
            'one current file among 2,000 rows' => [2000, 1999, 'more than 99.9%'],
            'every row an earlier version' => [2000, 2000, '100.0%'],
            'just under the line' => [1000, 999, '99.9%'],
        ];
    }
    // What a restore tells the user it did

    /**
     * "Restore complete" and "Restore complete, including 4 libraries and 5 connections"
     * are different outcomes, and the difference is the whole point of the operation: a
     * restore that brought the database back and left the libraries behind looks identical
     * otherwise. Every piece of that sentence escaped a mutation baseline. Both counts'
     * `?? 0`, the `&&` that decides whether to say anything at all, and both plurals.
     *
     * @param array<string, mixed> $restored
     */
    #[DataProvider('restoreSummaries')]
    public function testTheRestoreMessageNamesWhatCameBackWithIt(array $restored, string $expected): void
    {
        $message = $this->messageFromRestore($restored);

        self::assertStringContainsString($expected, $message);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function restoreSummaries(): array
    {
        return [
            'nothing but the database' => [[], 'Restore complete. Reloading'],
            'one library alone'        => [['libraries' => 1], 'including 1 library.'],
            'several libraries'        => [['libraries' => 4], 'including 4 libraries.'],
            'one connection alone'     => [['connections' => 1], 'including 1 connection.'],
            'several connections'      => [['connections' => 5], 'including 5 connections.'],
            'both, joined'             => [['libraries' => 4, 'connections' => 5], 'including 4 libraries and 5 connections.'],
            'one of each'              => [['libraries' => 1, 'connections' => 1], 'including 1 library and 1 connection.'],
            'zeros say nothing'        => [['libraries' => 0, 'connections' => 0], 'Restore complete. Reloading'],
        ];
    }

    /**
     * Whatever the restore could not put back verbatim is said HERE or not at all. The
     * page reloads immediately afterwards, so a note dropped from this sentence is a note
     * the user never sees. Blank entries are dropped rather than becoming double spaces.
     */
    public function testEveryRestoreNoteIsSaidBeforeThePageReloads(): void
    {
        $message = $this->messageFromRestore([
            'notes' => ['A library path is missing here.', '   ', 'A connection arrived without its key.'],
        ]);

        self::assertStringContainsString('A library path is missing here.', $message);
        self::assertStringContainsString('A connection arrived without its key.', $message);
        self::assertStringNotContainsString('  ', $message, 'a blank note must not leave a gap');
    }

    /**
     * A staged restore has not happened yet, so it must NOT render as a finished job.
     * The pair of flags decides three different screens, and getting the `isError` wrong
     * on the middle one shows a green tick over a library that has not changed.
     *
     * @param array<string, mixed> $restored
     */
    #[DataProvider('deferredRestoreShapes')]
    public function testAStagedRestoreIsNotReportedAsAFinishedOne(
        array  $restored,
        bool   $isError,
        string $expectedText,
        ?string $trigger,
    ): void {
        $rendered = $this->renderRestore($restored);

        self::assertSame($isError, $rendered['isError']);
        self::assertStringContainsString($expectedText, $rendered['message']);
        self::assertSame($trigger, $rendered['headers']['HX-Trigger'] ?? null);
    }

    /** @return array<string, array{array<string, mixed>, bool, string, string|null}> */
    public static function deferredRestoreShapes(): array
    {
        return [
            'staged, and Tabularr is restarting to apply it' => [
                ['deferred' => true, 'restarting' => true],
                false,
                'Tabularr is restarting now to apply it',
                '{"app-restarting":null}',
            ],
            'staged, and it lands on the next start' => [
                ['deferred' => true, 'restarting' => false],
                true,
                'applied the next time Tabularr starts, and until then the Cancel Restore button on the ' . SettingsPath::Status->value . ' page cancels it',
                null,
            ],
            'applied now' => [
                [],
                false,
                'Reloading page',
                null,
            ],
        ];
    }

    /** Both ways in record a staged restore as staged, because it has replaced nothing yet. */
    public function testAStagedRestoreIsRecordedAsStaged(): void
    {
        $this->backupService->method('restoreBackup')->willReturn(Result::successWithArray(['deferred' => true, 'restarting' => false]));
        $this->mercurePublisher->method('publishEvent')->willReturn(Result::success('published.', LogLevel::Debug));
        $this->viewRenderer->method('render')->willReturn('');
        $recorded = [];
        $this->eventRecorder->method('record')->willReturnCallback(static function (\App\Core\Events\EventType $type, string $message) use (&$recorded): void {
            $recorded[] = $message;
        });

        $this->controller->backupRestore(new Request('POST', '/', body: ['backup_id' => 7]));
        $this->controller->backupRestorePartial($this->restoreRequest());

        self::assertSame([
            'A restore waits. It replaces the database the next time Tabularr starts.',
            'A restore waits. It replaces the database the next time Tabularr starts.',
        ], $recorded);
    }

    /** A restore that failed says so as an error, and never reloads over it. */
    public function testAFailedRestoreIsAnErrorAndDoesNotReload(): void
    {
        $this->backupService->method('restoreBackup')->willReturn(Result::databaseFailure('the archive is corrupt'));
        $this->mercurePublisher->method('publishEvent')
            ->willReturn(Result::success('published.', LogLevel::Debug)->withCategory('test'));

        $rendered = [];
        $this->viewRenderer->method('render')->willReturnCallback(
            static function (string $template, array $data) use (&$rendered): string {
                $rendered = $data;

                return '<div>status</div>';
            },
        );

        $response = $this->controller->backupRestorePartial($this->restoreRequest());

        self::assertTrue($rendered['isError'] ?? null);
        self::assertStringContainsString(ReaderMessage::DATABASE_ERROR, Cast::toString($rendered['message'] ?? ''));
        self::assertArrayNotHasKey('HX-Refresh', $response->getHeaders(), 'a failed restore must not reload the page');
    }

    /**
     * The backup id arrives from the URL and `< 1` is the only check on it. `<= 1` there
     * refuses backup 1. The first backup every install takes.
     */
    #[DataProvider('backupIdsAndWhetherTheyAreRefused')]
    public function testTheBackupIdGuardRefusesEverythingBelowOne(int $routeId, bool $refused): void
    {
        $this->backupService->method('restoreBackup')->willReturn(Result::successWithArray(['restored_backup_id' => $routeId]));
        $this->mercurePublisher->method('publishEvent')
            ->willReturn(Result::success('published.', LogLevel::Debug)->withCategory('test'));
        $this->viewRenderer->method('render')->willReturn('<div>status</div>');

        $request = $this->createMock(Request::class);
        $request->method('getStringInput')->willReturn('req-1');
        $request->method('getIntRoute')->willReturn($routeId);

        $response = $this->controller->backupRestorePartial($request);

        if ($refused) {
            self::assertArrayNotHasKey('HX-Refresh', $response->getHeaders(), 'route id ' . $routeId);

            return;
        }
        self::assertSame('true', $response->getHeaders()['HX-Refresh'] ?? null, 'route id ' . $routeId);
    }

    /** @return array<string, array{int, bool}> */
    public static function backupIdsAndWhetherTheyAreRefused(): array
    {
        return [
            'zero'               => [0, true],
            'a negative id'      => [-1, true],
            'the first backup'   => [1, false],
            'an ordinary backup' => [7, false],
        ];
    }

    /** API backup limits clamp to one before reaching the service. */
    #[DataProvider('backupLimits')]
    public function testApiBackupLimitValidation(int $limit, int $expected): void
    {
        $seen = [];
        $this->backupService->method('listBackups')->willReturnCallback(static function (int $value) use (&$seen): Result {
            $seen[] = $value;
            return Result::successWithArray([]);
        });
        $this->controller->backupList(new Request('GET', '/', query: ['limit' => $limit]));
        self::assertSame([$expected], $seen);
    }

    /** @return array<string, array{int, int}> */
    public static function backupLimits(): array
    {
        return ['negative' => [-3, 1], 'zero' => [0, 1], 'positive' => [4, 4]];
    }

    /** API failures retain the service message and the action-specific error code. */
    #[DataProvider('apiFailures')]
    public function testApiFailureResponses(string $action, string $serviceMethod, int $status, string $code): void
    {
        $service = in_array($action, ['export', 'import'], true) ? $this->settingsBundleService : $this->backupService;
        $service->method($serviceMethod)->willReturn(Result::runtimeFailure('Storage unavailable.'));
        $request = new Request('POST', '/', body: ['backup_id' => 7, 'bundle_json' => '{"version":2}']);

        $response = match ($action) {
            'export' => $this->controller->export($request),
            'import' => $this->controller->import($request),
            'backupList' => $this->controller->backupList($request),
            'backupCreate' => $this->controller->backupCreate($request),
            default => $this->controller->backupRestore($request),
        };

        self::assertSame([$status, ['ok' => false, 'error' => [
            'code' => $code, 'message' => 'Storage unavailable.', 'meta' => [],
        ]]], [$response->getStatusCode(), json_decode($response->getBody(), true)]);
    }

    /** @return array<string, array{string, string, int, string}> */
    public static function apiFailures(): array
    {
        return [
            'export' => ['export', 'exportBundle', 500, 'settings_export_failed'],
            'import' => ['import', 'importBundle', 422, 'settings_import_failed'],
            'list' => ['backupList', 'listBackups', 500, 'backup_list_failed'],
            'create' => ['backupCreate', 'createBackup', 500, 'backup_create_failed'],
            'restore' => ['backupRestore', 'restoreBackup', 500, 'backup_restore_failed'],
        ];
    }

    /** Invalid JSON never reaches the bundle importer. */
    #[DataProvider('invalidBundleJson')]
    public function testApiImportRejectsInvalidJson(string $raw): void
    {
        $this->settingsBundleService->expects($this->never())->method('importBundle');
        $response = $this->controller->import(new Request('POST', '/', body: ['bundle_json' => $raw]));
        self::assertSame([400, ['ok' => false, 'error' => [
            'code' => 'validation_error', 'message' => 'Import JSON is invalid and could not be parsed.', 'meta' => [],
        ]]], [$response->getStatusCode(), json_decode($response->getBody(), true)]);
    }

    /** @return array<string, array{string}> */
    public static function invalidBundleJson(): array
    {
        return [
            'null' => ['null'],
            'truncated settings' => ['{"version":2,"settings":[{"key":"skip_hidden","value":'],
            'tampered separator' => ['{"version":2;"config":{"global":{"skip_hidden":false}}}'],
        ];
    }

    /**
     * Both import request shapes preserve the selected groups and the summary.
     * @param array<string, mixed> $body
     */
    #[DataProvider('importBodies')]
    public function testApiImportAcceptsBothPayloadShapes(array $body): void
    {
        $seen = [];
        $this->settingsBundleService->method('importBundle')->willReturnCallback(
            static function (array $payload, array $groups) use (&$seen): Result {
                $seen = [$payload, $groups];
                return Result::successWithArray(['settings' => 3]);
            },
        );
        $response = $this->controller->import(new Request('POST', '/', query: ['groups' => [' settings ', '', 'schedules']], body: $body));
        self::assertSame([[['version' => 2], ['settings', 'schedules']], 200, [
            'ok' => true, 'data' => ['status' => 'imported', 'summary' => ['settings' => 3]], 'error' => null,
        ]], [$seen, $response->getStatusCode(), json_decode($response->getBody(), true)]);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function importBodies(): array
    {
        return ['JSON body' => [['version' => 2]], 'form body' => [['bundle_json' => ' {"version":2} ']]];
    }

    /**
     * Create and restore APIs return the service payload without replacing its fields.
     * @param array<string, mixed> $body
     */
    #[DataProvider('backupApiActions')]
    public function testBackupApiSuccess(string $action, string $method, array $body, mixed $argument): void
    {
        $seen = [];
        $this->backupService->method($method)->willReturnCallback(static function (mixed $value) use (&$seen): Result {
            $seen[] = $value;
            return Result::successWithArray(['backup_id' => 7, 'compressed' => true]);
        });
        $request = new Request('POST', '/', body: $body);
        $response = $action === 'backupCreate' ? $this->controller->backupCreate($request) : $this->controller->backupRestore($request);
        self::assertSame(
            [[$argument], 200, ['ok' => true, 'data' => ['backup_id' => 7, 'compressed' => true], 'error' => null]],
            [$seen, $response->getStatusCode(), json_decode($response->getBody(), true)],
        );
    }

    /** @return array<string, array{string, string, array<string, mixed>, mixed}> */
    public static function backupApiActions(): array
    {
        return [
            'named' => ['backupCreate', 'createBackup', ['name' => ' nightly '], 'nightly'],
            'automatic' => ['backupCreate', 'createBackup', ['name' => '  '], null],
            'restore' => ['backupRestore', 'restoreBackup', ['backup_id' => 7], 7],
        ];
    }

    /** Task launch responses preserve the action, target, state, and failure message. */
    #[DataProvider('launchActions')]
    public function testLaunchActionResponses(string $action, string $task, string $target, string $name, string $label, bool $failed, string $status): void
    {
        $seen = [];
        $this->taskHandler->method('launch')->willReturnCallback(static function (array $input) use (&$seen, $failed, $status): Result {
            $seen['input'] = $input;
            return $failed ? Result::runtimeFailure('Queue unavailable.') : Result::successWithArray(['job_id' => 91, 'status' => $status]);
        });
        $this->viewRenderer->method('render')->willReturnCallback(static function (string $template, array $data) use (&$seen): string {
            $seen['render'] = [$template, $data];
            return '<status>task</status>';
        });
        $request = new Request('POST', '/');
        $response = match ($action) {
            'backupCreatePartial' => $this->controller->backupCreatePartial($request),
            'supportExportPartial' => $this->controller->supportExportPartial($request),
            'supportLogsExportPartial' => $this->controller->supportLogsExportPartial($request),
            default => $this->controller->databaseOptimizePartial($request),
        };
        $state = $failed ? 'error' : ($status === 'queued' ? 'queued' : 'running');
        self::assertSame([
            'input' => ['task_key' => $task, 'trigger_source' => 'manual'],
            'render' => ['partials/settings-tools-status.php', [
                'message' => $label . ($failed ? ' could not be queued: Queue unavailable.' : ($state === 'queued' ? ' is queued.' : ' is starting.')),
                'isError' => $failed, 'targetId' => $target, 'action' => $name, 'state' => $state,
                'jobId' => $failed ? 0 : 91, 'requestId' => '', 'reload' => false,
            ]],
            'response' => [200, '<status>task</status>', false],
        ], $seen + ['response' => [$response->getStatusCode(), $response->getBody(), isset($response->getHeaders()['HX-Refresh'])]]);
    }

    /** @return array<string, array{string, string, string, string, string, bool, string}> */
    public static function launchActions(): array
    {
        $rows = [];
        foreach ([
            ['backupCreatePartial', TaskKeys::of(BackUpDatabaseSystemTask::class), 'backup-actions-status', 'backup', 'The backup'],
            ['supportExportPartial', TaskKeys::of(CreateSupportExportSystemTask::class), 'support-export-status', 'support-export', 'The support export'],
            ['supportLogsExportPartial', TaskKeys::of(SupportLogsExportSystemTask::class), 'support-logs-export-status', 'support-logs-export', 'The support log export'],
            ['databaseOptimizePartial', TaskKeys::of(DatabaseOptimizeSystemTask::class), 'maintenance-actions-status', 'optimize', 'Optimize Databases'],
        ] as $action) {
            foreach (['failed', 'queued', 'starting'] as $state) {
                $rows[$action[0] . ':' . $state] = [...$action, $state === 'failed', $state];
            }
        }
        return $rows;
    }

    /** Import validation and service errors render in the import status slot. */
    #[DataProvider('partialImportFailures')]
    public function testPartialImportFailureResponses(string $raw, string $message): void
    {
        $this->settingsBundleService->method('importBundle')->willReturn(Result::runtimeFailure('Unknown bundle version.'));
        $seen = [];
        $this->viewRenderer->method('render')->willReturnCallback(static function (string $template, array $data) use (&$seen): string {
            $seen = [$template, $data];
            return '<status>import</status>';
        });
        $response = $this->controller->importPartial(new Request('POST', '/', body: ['bundle_json' => $raw]));
        self::assertSame([['partials/settings-tools-status.php', [
            'message' => $message, 'isError' => true, 'targetId' => 'settings-import-status', 'reload' => false,
        ]], '<status>import</status>'], [$seen, $response->getBody()]);
    }

    /** @return array<string, array{string, string}> */
    public static function partialImportFailures(): array
    {
        return [
            'empty' => ['', 'No settings file to import. Load one or paste it first.'],
            'malformed' => ['null', 'This is not a settings file, because its text is not valid JSON.'],
            'refused' => ['{"version":999}', 'Import failed: Unknown bundle version.'],
        ];
    }

    /** Backup list failures render their error without exposing stale items. */
    #[DataProvider('listOutcomes')]
    public function testBackupListPartialResponses(bool $failed): void
    {
        $seen = [];
        $this->backupService->method('listBackups')->willReturnCallback(static function (int $limit) use (&$seen, $failed): Result {
            $seen['limit'] = $limit;
            return $failed ? Result::runtimeFailure('Index unavailable.') : Result::successWithArray(['backup']);
        });
        $this->viewRenderer->method('render')->willReturnCallback(static function (string $template, array $data) use (&$seen): string {
            $seen['render'] = [$template, $data];
            return '<table>backups</table>';
        });
        $response = $this->controller->backupListPartial(new Request('GET', '/'));
        self::assertSame(['limit' => 100, 'render' => ['partials/backup-list-table.php', [
            'items' => $failed ? [] : ['backup'], 'limit' => 100, 'error' => $failed ? 'Index unavailable.' : '',
        ]], 'body' => '<table>backups</table>'], $seen + ['body' => $response->getBody()]);
    }

    /** @return array<string, array{bool}> */
    public static function listOutcomes(): array
    {
        return ['success' => [false], 'failure' => [true]];
    }

    /** Latest restore refuses a failed list, an empty list, and an invalid indexed ID. */
    #[DataProvider('latestRestoreOutcomes')]
    public function testLatestRestoreResponses(string $outcome): void
    {
        $seen = [];
        $items = $outcome === 'empty' ? [] : [self::assertSucceeded(\App\Backup\SystemBackup::fromRow(['id' => $outcome === 'invalid' ? 0 : 7]))];
        $this->backupService->method('latestRestorable')->willReturnCallback(static function () use ($outcome, $items): Result {
            return $outcome === 'list failure'
                ? Result::runtimeFailure('Index unavailable.')
                : Result::successWithNullableObject($items[0] ?? null, \App\Backup\SystemBackup::class);
        });
        $this->backupService->method('restoreBackup')->willReturnCallback(static function (int $id) use (&$seen, $outcome): Result {
            $seen['id'] = $id;
            return $outcome === 'restore failure' ? Result::runtimeFailure('Archive damaged.') : Result::successWithArray([]);
        });
        $this->mercurePublisher->method('publishEvent')->willReturn(Result::success('published'));
        $this->viewRenderer->method('render')->willReturnCallback(static function (string $template, array $data) use (&$seen): string {
            $seen['message'] = $data['message'];
            $seen['isError'] = $data['isError'];
            $seen['requestId'] = $data['requestId'];
            return '<status>restore</status>';
        });
        $response = $this->controller->backupRestoreLatestPartial(new Request('POST', '/', body: ['request_id' => ' req-7 ']));
        $message = match ($outcome) {
            'list failure' => 'Could not load backup list: Index unavailable.',
            'empty', 'invalid' => 'No backups available to restore.',
            'restore failure' => 'Restore failed: Archive damaged.',
            default => 'Restore complete. Reloading page...',
        };
        $expected = [];
        if (in_array($outcome, ['success', 'restore failure'], true)) {
            $expected['id'] = 7;
        }
        self::assertSame(
            $expected + ['message' => $message, 'isError' => $outcome !== 'success', 'requestId' => 'req-7',
                'response' => ['<status>restore</status>', $outcome === 'success' ? 'true' : null]],
            $seen + ['response' => [$response->getBody(), $response->getHeaders()['HX-Refresh'] ?? null]],
        );
    }

    /** @return array<string, array{string}> */
    public static function latestRestoreOutcomes(): array
    {
        return array_combine(
            ['list failure', 'empty', 'invalid', 'restore failure', 'success'],
            array_map(static fn(string $value): array => [$value], ['list failure', 'empty', 'invalid', 'restore failure', 'success']),
        );
    }

    /** An answer to a held removal says what became of it, shows the hold as it is now, and refreshes the badge. */
    public function testAnAnswerToAHeldRemovalRedrawsItsSection(): void
    {
        $this->heldLibraries->method('answer')->willReturn(Result::invalidArgumentFailure('It changed.'));
        $this->heldLibraries->method('panel')->willReturn($held = new HeldLibrariesPanel(null, 'It could not be read.'));
        $seen = [];
        $this->viewRenderer->method('render')->willReturnCallback(static function (string $template, array $data) use (&$seen): string {
            $seen = [$template, $data];
            return '<div></div>';
        });

        $response = $this->controller->restoreReportHeldPartial(new Request('POST', '/', body: ['answer' => 'remove', 'hold' => 'x']));

        self::assertSame(['partials/restore-report-held.php', ['heldPanel' => $held, 'heldNote' => 'It changed.', 'heldFailed' => true]], $seen);
        self::assertSame('{"health-may-have-changed":true}', $response->getHeaders()['HX-Trigger'] ?? '');
    }

    /** Dismissal clears the stored report and removes the modal markup. */
    public function testRestoreReportDismissal(): void
    {
        $this->restoreReportService->expects($this->once())->method('dismiss');
        self::assertSame('', $this->controller->restoreReportDismissPartial(new Request('POST', '/'))->getBody());
    }

    /**
     * Drive one restore and return what the status partial was handed plus the response
     * headers.
     *
     * @param  array<string, mixed> $restored
     * @return array{isError: mixed, message: string, headers: array<string, string>}
     */
    private function renderRestore(array $restored): array
    {
        $this->backupService->method('restoreBackup')
            ->willReturn(Result::successWithArray($restored + ['restored_backup_id' => 7]));
        $this->mercurePublisher->method('publishEvent')
            ->willReturn(Result::success('published.', LogLevel::Debug)->withCategory('test'));

        $seen = [];
        $this->viewRenderer->method('render')->willReturnCallback(
            static function (string $template, array $data) use (&$seen): string {
                $seen = $data;

                return '<div>status</div>';
            },
        );

        $response = $this->controller->backupRestorePartial($this->restoreRequest());

        return [
            'isError' => $seen['isError'] ?? null,
            'message' => Cast::toString($seen['message'] ?? ''),
            'headers' => $response->getHeaders(),
        ];
    }

    /** @param array<string, mixed> $restored */
    private function messageFromRestore(array $restored): string
    {
        return $this->renderRestore($restored)['message'];
    }

    private function restoreRequest(): Request
    {
        $request = $this->createMock(Request::class);
        $request->method('getStringInput')->willReturn('restore-req');
        $request->method('getIntRoute')->willReturn(7);

        return $request;
    }
}

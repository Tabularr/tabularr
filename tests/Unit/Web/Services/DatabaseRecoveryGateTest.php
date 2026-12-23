<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Auth\RecoveryAccount;
use App\Backup\BackupFileProbe;
use App\Backup\BackupStaging;
use App\Backup\Recovery\BackgroundRestore;
use App\Backup\Recovery\BackgroundRestoreKind;
use App\Backup\Recovery\DatabaseRecovery;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Config\Writing\LibrariesAndConnectionsCopy;
use App\Core\AppAddress;
use App\Core\Database\DatabaseDamageMarker;
use App\Core\Database\DatabaseFileInspection;
use App\Core\Database\DatabaseFileInspector;
use App\Core\Database\DatabaseFileState;
use App\Core\Database\DatabaseRecoveryLock;
use App\Core\Database\DatabaseUnavailable;
use App\Core\Database\MainDatabase;
use App\Core\Database\NewDatabaseConsent;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\BootError;
use App\Core\Net\ThisMachineNames;
use App\Core\Utils\ResultHandler;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Routing\HookRoutes;
use App\Web\Security\AppHostNames;
use App\Web\Security\AuthPolicyFactory;
use App\Web\Security\CommonPasswords;
use App\Web\Security\HostNameGuard;
use App\Web\Security\LoopbackRelay;
use App\Web\Security\LoopbackRelaySighting;
use App\Web\Security\NetworkAccessGuard;
use App\Web\Security\PasswordHasher;
use App\Web\Security\PlainHttpVisitorSighting;
use App\Web\Security\PublicRouteRegistry;
use App\Web\Security\UntrustedProxySighting;
use App\Web\Services\BackgroundRestorePage;
use App\Web\Services\BackgroundRestoreRun;
use App\Web\Services\DatabaseRecoveryCodes;
use App\Web\Services\DatabaseRecoveryGate;
use PHPUnit\Framework\TestCase;
use Tests\Support\Backup\InlineRestoreLauncher;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Database\DatabaseFileFixtures;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * What every request gets while the start is held at a database that cannot be used, and
 * what a posted choice must prove before it changes a file.
 */
final class DatabaseRecoveryGateTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir;
    private string $databasePath;
    private string $backupDir;
    private DatabaseRecoveryCodes $codes;
    private NewDatabaseConsent $consent;
    private RecoveryAccount $account;

    private ?InlineRestoreLauncher $launcher = null;
    private ?string $savedRemoteAddr = null;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('recovery-gate');
        $this->databasePath = DatabaseFileFixtures::schemaDamaged($this->dir . '/tabularr.db');
        $this->backupDir = $this->dir . '/backups';
        mkdir($this->backupDir);
        mkdir($this->dir . '/runtime');
        $this->writeBackup('backup_good.db');
        $this->codes = new DatabaseRecoveryCodes($this->dir . '/runtime');
        $this->consent = NewDatabaseConsent::in($this->dir . '/runtime');
        $this->account = RecoveryAccount::in($this->dir . '/runtime');
        putenv(MainDatabase::PATH_ENVIRONMENT_VARIABLE . '=' . $this->databasePath);
        $remote = $_SERVER['REMOTE_ADDR'] ?? null;
        $this->savedRemoteAddr = is_string($remote) ? $remote : null;
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    }

    protected function tearDown(): void
    {
        putenv(MainDatabase::PATH_ENVIRONMENT_VARIABLE);
        if ($this->savedRemoteAddr === null) {
            unset($_SERVER['REMOTE_ADDR']);
        } else {
            $_SERVER['REMOTE_ADDR'] = $this->savedRemoteAddr;
        }
    }

    public function testHealthAnswersDatabaseUnavailable(): void
    {
        $response = $this->gate()->response(new Request('GET', '/api/health'), $this->damaged(), 'nonce');

        self::assertSame(503, $response->getStatusCode());
        self::assertStringContainsString('database_unavailable', $response->getBody());
    }

    public function testAnApiClientGetsTheFactsAsJson(): void
    {
        $response = $this->gate()->response(new Request('GET', '/api/v1/tasks'), $this->damaged(), 'nonce');

        self::assertSame(503, $response->getStatusCode());
        $body = json_decode($response->getBody(), true);
        self::assertIsArray($body);
        self::assertSame('database_unavailable', $body['code']);
        self::assertSame('damaged', $body['state']);
    }

    public function testABrowserGetsThePageWithTheBackupsAndAFormToken(): void
    {
        $response = $this->gate()->response(new Request('GET', '/media'), $this->damaged(), 'nonce');
        $html = $response->getBody();

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        self::assertStringContainsString('The database is damaged', $html);
        self::assertStringContainsString('backup_good.db', $html);
        self::assertStringContainsString('value="' . $this->codes->formToken() . '"', $html);
        self::assertStringContainsString('Restore Backup', $html);
        self::assertStringNotContainsString('Recovery Code', $html);
    }

    public function testThePageNamesTheFileANewDatabaseTakesTheLibrariesAndConnectionsFrom(): void
    {
        $html = $this->gate()->response(new Request('GET', '/media'), $this->damaged(), 'nonce')->getBody();

        self::assertStringContainsString('takes them from the copy in <code>' . LibrariesAndConnectionsCopy::FILE_NAME . '</code>', $html);
        self::assertStringNotContainsString('saved in <code>config.json', (string) preg_replace('/\s+/', ' ', $html));
    }

    public function testAFileThatMayBeFineOffersNoChoices(): void
    {
        $unavailable = new DatabaseUnavailable(
            new DatabaseFileInspection($this->databasePath, DatabaseFileState::Unopenable, 'unable to open database file'),
            offersChoices: false,
        );

        $html = $this->gate()->response(new Request('GET', '/'), $unavailable, 'nonce')->getBody();

        self::assertStringContainsString('The database cannot be opened', $html);
        self::assertStringNotContainsString('<form', $html);
        self::assertStringContainsString('What to Do', $html);
    }

    public function testAChoiceWithoutTheFormTokenChangesNothing(): void
    {
        $before = (string) file_get_contents($this->databasePath);

        $response = $this->post(['action' => 'new', 'form_token' => 'forged']);

        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('The page was out of date. Choose again.', $response->getBody());
        self::assertSame($before, file_get_contents($this->databasePath));
    }

    public function testWithSignInOffTheFormTokenIsEnoughToStartANewDatabase(): void
    {
        $response = $this->post(['action' => 'new', 'form_token' => $this->codes->formToken()]);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/', $response->getHeaders()['Location'] ?? null);
        self::assertFileDoesNotExist($this->databasePath);
        self::assertTrue($this->consent->granted());
    }

    public function testWithSignInOnTheCodeFromTheServerIsRequired(): void
    {
        $page = $this->gate('forms')->response(new Request('GET', '/'), $this->damaged(), 'nonce')->getBody();
        self::assertStringContainsString('Recovery Code', $page);
        self::assertStringNotContainsString($this->codes->code(), $page);
        $before = (string) file_get_contents($this->databasePath);

        $wrong = $this->post(['action' => 'restore', 'backup' => 'backup_good.db', 'form_token' => $this->codes->formToken(), 'recovery_code' => 'WRONG'], 'forms');
        self::assertSame(403, $wrong->getStatusCode());
        self::assertSame($before, file_get_contents($this->databasePath));

        $typed = strtolower(substr($this->codes->code(), 0, 5) . '-' . substr($this->codes->code(), 5));
        $right = $this->post(['action' => 'restore', 'backup' => 'backup_good.db', 'form_token' => $this->codes->formToken(), 'recovery_code' => $typed], 'forms');
        self::assertSame(303, $right->getStatusCode(), $right->getBody());

        $db = new SqliteConnection($this->databasePath, SQLITE3_OPEN_READONLY);
        self::assertSame('restored', $db->querySingle("SELECT value FROM app_settings WHERE key = 'marker'"));
        $db->close();
        self::assertFileDoesNotExist($this->codes->codePath());
    }

    public function testWrongCodesUpToTheCapReplaceTheCode(): void
    {
        $first = $this->codes->code();
        $choice = ['action' => 'new', 'form_token' => $this->codes->formToken(), 'recovery_code' => 'WRONG'];

        for ($i = 1; $i < SettingsRegistry::DATABASE_RECOVERY_CODE_ATTEMPTS; $i++) {
            self::assertStringContainsString('does not match the one in the file named below.', $this->post($choice, 'forms')->getBody());
        }
        $last = $this->post($choice, 'forms');

        self::assertSame(403, $last->getStatusCode());
        self::assertStringContainsString('the code was replaced, so read the new one from the file named below.', $last->getBody());
        self::assertFalse($this->codes->acceptsCode($first));
        self::assertFileExists($this->databasePath);
    }

    public function testWithSignInOnTheNewDatabaseAsksForAnAccount(): void
    {
        $page = $this->gate('forms')->response(new Request('GET', '/'), $this->damaged(), 'nonce')->getBody();
        self::assertStringContainsString('name="username"', $page);
        self::assertStringContainsString('name="password_confirmation"', $page);

        $base = ['action' => 'new', 'form_token' => $this->codes->formToken(), 'recovery_code' => $this->codes->code()];
        $noName = $this->post($base + ['password' => 'a long password', 'password_confirmation' => 'a long password'], 'forms');
        self::assertSame(422, $noName->getStatusCode());
        self::assertStringContainsString('Enter a username for the new sign-in account.', $noName->getBody());

        $mismatch = $this->post($base + ['username' => 'owner', 'password' => 'a long password', 'password_confirmation' => 'another one'], 'forms');
        self::assertStringContainsString('The passwords do not match.', $mismatch->getBody());

        $short = $this->post($base + ['username' => 'owner', 'password' => 'short', 'password_confirmation' => 'short'], 'forms');
        self::assertStringContainsString('Password must be at least', $short->getBody());

        $common = $this->post($base + ['username' => 'owner', 'password' => 'password1', 'password_confirmation' => 'password1'], 'forms');
        self::assertStringContainsString('on a list of common passwords that attackers try first', $common->getBody());
        self::assertFileExists($this->databasePath);
        self::assertFalse($this->account->exists());

        $done = $this->post($base + ['username' => 'owner', 'password' => 'a long password', 'password_confirmation' => 'a long password'], 'forms');

        self::assertSame(303, $done->getStatusCode(), $done->getBody());
        self::assertFileDoesNotExist($this->databasePath);
        $saved = $this->account->read();
        self::assertNotNull($saved);
        self::assertSame('owner', $saved['username']);
        self::assertTrue(password_verify('a long password', $saved['passwordHash']));
    }

    public function testARestoreDiscardsAWaitingAccount(): void
    {
        $this->account->store('owner', 'hash');

        $response = $this->post(['action' => 'restore', 'backup' => 'backup_good.db', 'form_token' => $this->codes->formToken()]);

        self::assertSame(303, $response->getStatusCode(), $response->getBody());
        self::assertFalse($this->account->exists());
    }

    /**
     * While a restore runs in the background, the page shows its progress to every browser, and a
     * second choice of Restore Backup starts no second restore. The test records a running restore
     * and holds the lock its process would hold.
     */
    public function testARunningRestoreShowsItsProgressAndAPressStartsNoOther(): void
    {
        $gate = $this->gate();
        $record = BackgroundRestore::in($this->dir . '/runtime');
        self::assertTrue($record->claim(BackgroundRestoreKind::Recovery, 'backup_good.db', 1000));
        $held = $record->holdForRun();
        self::assertIsResource($held);
        $before = (string) file_get_contents($this->databasePath);

        $page = $gate->response(new Request('GET', '/'), $this->damaged(), 'nonce');
        self::assertSame(503, $page->getStatusCode());
        $text = (string) preg_replace('/\s+/', ' ', strip_tags((string) preg_replace('#<script\b.*?</script>#s', '', $page->getBody())));
        self::assertStringContainsString('Restoring the Backup Tabularr is restoring backup_good.db', $text);
        self::assertStringContainsString('Copying the backup Checking the copy Setting the database that does not open aside Bringing the backup up to date', $text);

        $again = $this->post(['action' => 'restore', 'backup' => 'backup_good.db', 'form_token' => $this->codes->formToken()]);
        self::assertSame(303, $again->getStatusCode());
        self::assertSame([], $this->launcher?->started, 'A second choice starts no second restore.');
        self::assertSame($before, file_get_contents($this->databasePath));
        flock($held, LOCK_UN);
        fclose($held);
    }

    /** The reason ends as a sentence before the page says how to go on. */
    public function testABackupThatCannotBeUnpackedReadsAsWholeSentences(): void
    {
        $name = 'backup_cut_short.db.gz';
        // The last four bytes of a gzip file give the size it unpacks to, which the disk must have
        // room for, so they are given here rather than left to the cut.
        file_put_contents($this->backupDir . '/' . $name, substr((string) gzencode(str_repeat('tabularr', 4000)), 0, 36) . pack('V', 32000));
        $gate = $this->gate();
        $gate->response(
            new Request('POST', DatabaseRecoveryGate::ACTION_PATH, [], [], ['action' => 'restore', 'backup' => $name, 'form_token' => $this->codes->formToken()]),
            $this->damaged(),
            'nonce',
            static fn(): bool => true,
        );
        $page = $gate->response(new Request('GET', '/'), $this->damaged(), 'nonce', static fn(): bool => true)->getBody();

        self::assertStringContainsString(
            $name . ' was not restored, because it could not be unpacked. The file may be damaged or incomplete. Nothing was changed. To try again, choose a backup and then Restore Backup.',
            strip_tags($page),
        );
    }

    public function testAFailedChoiceShowsWhyOnThePage(): void
    {
        $gate = $this->gate();
        $started = $gate->response(
            new Request('POST', DatabaseRecoveryGate::ACTION_PATH, [], [], ['action' => 'restore', 'backup' => 'backup_gone.db', 'form_token' => $this->codes->formToken()]),
            $this->damaged(),
            'nonce',
            static fn(): bool => true,
        );
        self::assertSame(303, $started->getStatusCode(), 'The restore starts in the background, and the page shows how it went.');
        $response = $gate->response(new Request('GET', '/'), $this->damaged(), 'nonce', static fn(): bool => true);

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('The last choice did not finish', $response->getBody());
        self::assertStringContainsString('No backup named backup_gone.db', $response->getBody());
        // The page lists every backup, so a backup that is damaged is no reason to press again
        // on the same one.
        // Restore Backup is the page's button, so the sentence draws it as a name.
        self::assertStringContainsString('To try again, choose a backup and then <span class="option-name">Restore Backup</span>.', $response->getBody());
    }

    /**
     * The page and the JSON answers name the database file, the backup folder, the log, the
     * recovery code's file, and SQLite's own words only to a visitor who may read them, as the
     * update gate decides with {@see \App\Web\Security\MigrationGateVisitor}. Anyone else still
     * gets the choices, which the form token and the recovery code guard, and the names of the
     * backups, which a restore needs.
     */
    public function testAVisitorWhoMayNotReadTheDetailsGetsNoPathAndNoSqliteDetail(): void
    {
        $hidden = static fn(): bool => false;
        $page = $this->gate('forms')->response(new Request('GET', '/'), $this->damaged(), 'nonce', $hidden);
        $json = $this->gate('forms')->response(new Request('GET', '/ui/tasks', [], ['Accept' => 'application/json']), $this->damaged(), 'nonce', $hidden);
        $gate = $this->gate();
        $gate->response(
            new Request('POST', DatabaseRecoveryGate::ACTION_PATH, [], [], ['action' => 'restore', 'backup' => 'backup_gone.db', 'form_token' => $this->codes->formToken()]),
            $this->damaged(),
            'nonce',
            $hidden,
        );
        $failed = $gate->response(new Request('GET', '/'), $this->damaged(), 'nonce', $hidden);

        foreach (['page' => $page, 'json' => $json, 'failed choice' => $failed] as $what => $response) {
            $body = str_replace(['\\\\', '\\'], '/', $response->getBody());
            self::assertStringNotContainsString(str_replace('\\', '/', $this->dir), $body, $what . ' names no folder of the server.');
            self::assertStringNotContainsString('malformed', $body, $what . ' carries no SQLite detail.');
            self::assertStringNotContainsString(str_replace('\\', '/', BootError::mainLogPath('index')), $body, $what . ' names no log folder.');
        }
        self::assertStringContainsString('backup_good.db', $page->getBody());
        self::assertStringContainsString('value="' . $this->codes->formToken() . '"', $page->getBody());
        self::assertStringContainsString(DatabaseRecoveryCodes::CODE_FILE_NAME, $page->getBody(), 'The code file is named without its folder.');
        self::assertStringContainsString('before the database stopped opening, or in a browser on that computer', $page->getBody());
        self::assertStringNotContainsString('No backup named', $failed->getBody());
        self::assertStringContainsString('The last choice did not finish', $failed->getBody());
        $answer = json_decode($json->getBody(), true);
        self::assertIsArray($answer);
        self::assertSame('damaged', $answer['state']);
    }

    /** Without a way to ask about the visitor, nobody reads the details, as at the update gate. */
    public function testWithoutAVisitorCheckNobodyReadsTheDetails(): void
    {
        $page = $this->gate()->response(new Request('GET', '/'), $this->damaged(), 'nonce')->getBody();

        self::assertStringNotContainsString(str_replace('\\', '/', $this->dir), str_replace(['\\\\', '\\'], '/', $page));
        self::assertStringNotContainsString('malformed', $page);
    }

    public function testAVisitorWhoMayReadTheDetailsGetsThePathsAndSqliteDetail(): void
    {
        $shown = static fn(): bool => true;
        $page = $this->gate('forms')->response(new Request('GET', '/'), $this->damaged(), 'nonce', $shown);
        $json = $this->gate('forms')->response(new Request('GET', '/ui/tasks', [], ['Accept' => 'application/json']), $this->damaged(), 'nonce', $shown);

        // The page isolates each folder name of a path, which this check of the paths it shows reads past.
        $body = str_replace(['\\\\', '\\', '<bdi>', '</bdi>'], ['/', '/', '', ''], $page->getBody());
        self::assertStringContainsString(str_replace('\\', '/', $this->databasePath), $body);
        self::assertStringContainsString(str_replace('\\', '/', $this->codes->codePath()), $body);
        self::assertStringContainsString('database disk image is malformed', $body);
        self::assertStringContainsString(str_replace('\\', '/', BootError::mainLogPath('index')), $body);
        self::assertStringContainsString('malformed', $json->getBody());
    }

    /** The visitor is asked once a request, and never on a path that carries its own token or on the health check. */
    public function testTheVisitorIsAskedOnlyWhereThereAreDetails(): void
    {
        $asked = 0;
        $ask = static function () use (&$asked): bool {
            $asked++;

            return false;
        };

        $this->gate()->response(new Request('GET', '/api/health'), $this->damaged(), 'nonce', $ask);
        $this->gate()->response(new Request('GET', HookRoutes::PREFIX . 'sonarr'), $this->damaged(), 'nonce', $ask);
        self::assertSame(0, $asked);

        $this->gate('forms')->response(new Request('GET', '/'), $this->damaged(), 'nonce', $ask);
        self::assertSame(1, $asked);
    }

    public function testAChoiceForAFileThatMayBeFineIsRefused(): void
    {
        $unavailable = new DatabaseUnavailable(
            new DatabaseFileInspection($this->databasePath, DatabaseFileState::Unopenable),
            offersChoices: false,
        );
        $request = new Request('POST', DatabaseRecoveryGate::ACTION_PATH, [], [], ['action' => 'new', 'form_token' => $this->codes->formToken()]);

        $response = $this->gate()->response($request, $unavailable, 'nonce');

        self::assertSame(409, $response->getStatusCode());
        self::assertFileExists($this->databasePath);
    }

    public function testTheNetworkRuleAppliesFirst(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';

        $response = $this->gate('none', 'local_only')->response(new Request('GET', '/'), $this->damaged(), 'nonce');

        self::assertSame(403, $response->getStatusCode());
        self::assertStringNotContainsString('backup_good.db', $response->getBody());
    }

    /**
     * With Network Access set to Anywhere and no password, the network rule lets a remote
     * client through only on a path that carries its own token. Such a path gets the short
     * answer, never the page with the server's paths and the form token.
     */
    public function testAPathThatCarriesItsOwnTokenGetsNoPage(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';

        $response = $this->gate('none', 'anywhere')->response(new Request('GET', HookRoutes::PREFIX . 'sonarr'), $this->damaged(), 'nonce');

        self::assertSame(503, $response->getStatusCode());
        self::assertStringNotContainsString('form_token', $response->getBody());
        self::assertStringNotContainsString('backup_good.db', $response->getBody());
        self::assertStringNotContainsString(str_replace('\\', '/', $this->dir), str_replace(['\\\\', '\\'], '/', $response->getBody()));
    }

    /**
     * A page under a name that resolves to the app gets the plain refusal, with no form token, no
     * backup and no server path, so it cannot read the page or make a choice.
     */
    public function testABorrowedNameGetsNoPageAndNoChoice(): void
    {
        $page = $this->gate()->response(new Request('GET', '/', [], ['Host' => 'app.sa.test:7676']), $this->damaged(), 'nonce');
        $choice = $this->gate()->response(
            new Request('POST', DatabaseRecoveryGate::ACTION_PATH, [], ['Host' => 'app.sa.test:7676'], ['action' => 'new', 'form_token' => $this->codes->formToken()]),
            $this->damaged(),
            'nonce',
        );
        $health = $this->gate()->response(new Request('GET', '/api/health', [], ['Host' => 'app.sa.test:7676']), $this->damaged(), 'nonce');

        self::assertSame([403, 403, 403], [$page->getStatusCode(), $choice->getStatusCode(), $health->getStatusCode()]);
        self::assertStringContainsString('Unknown Host Name', $page->getBody());
        self::assertStringNotContainsString($this->codes->formToken(), $page->getBody());
        self::assertStringNotContainsString('backup_good.db', $page->getBody());
        self::assertStringContainsString(HostNameGuard::REFUSED_CODE, $health->getBody());
        self::assertFileExists($this->databasePath);
    }

    /** The app's own names still get the page, and a path that carries its own token gets the short answer under any name. */
    public function testOwnNamesGetThePageAndATokenPathAnswersUnderAnyName(): void
    {
        $page = $this->gate()->response(new Request('GET', '/', [], ['Host' => '192.0.2.10:7676']), $this->damaged(), 'nonce');
        $hook = $this->gate()->response(new Request('GET', HookRoutes::PREFIX . 'sonarr', [], ['Host' => 'tabularr:7676']), $this->damaged(), 'nonce');

        self::assertStringContainsString('value="' . $this->codes->formToken() . '"', $page->getBody());
        self::assertSame(503, $hook->getStatusCode());
        self::assertStringContainsString('database_unavailable', $hook->getBody());
    }

    /** @param array<string, mixed> $body */
    private function post(array $body, string $method = 'none'): Response
    {
        return $this->gate($method)->response(
            new Request('POST', DatabaseRecoveryGate::ACTION_PATH, [], [], $body),
            $this->damaged(),
            'nonce',
        );
    }

    private function damaged(): DatabaseUnavailable
    {
        return new DatabaseUnavailable(
            new DatabaseFileInspection($this->databasePath, DatabaseFileState::Damaged, 'database disk image is malformed'),
            offersChoices: true,
        );
    }

    private function writeBackup(string $name): void
    {
        $db = new SqliteConnection($this->backupDir . '/' . $name);
        $db->exec('PRAGMA journal_mode=DELETE');
        $db->exec('CREATE TABLE media_files(id INTEGER PRIMARY KEY, path TEXT)');
        $db->exec('CREATE TABLE app_settings(key TEXT PRIMARY KEY, value TEXT)');
        // A backup always has a schema version, and a restore refuses a file without one.
        $db->exec('PRAGMA user_version = ' . \App\Core\Database\Migration\SchemaMigrator::SCHEMA_VERSION);
        $db->exec("INSERT INTO app_settings(key, value) VALUES ('marker', 'restored')");
        $db->close();
    }

    private function gate(string $authMethod = 'none', string $networkAccess = 'anywhere'): DatabaseRecoveryGate
    {
        $config = self::createStub(Config::class);
        $config->method('getDbBackupDir')->willReturn($this->backupDir);
        $config->method('getSecurityNetworkAccess')->willReturn($networkAccess);
        $config->method('getSecurityAllowedNetworks')->willReturn('');
        $config->method('getSecurityAuthenticationMethod')->willReturn($authMethod);
        $config->method('getSecurityAuthenticationRequired')->willReturn('enabled');
        $config->method('getSecurityTrustedProxies')->willReturn('');
        $config->method('settingInt')->willReturn(0);
        $logger = new SpyLogger();
        $policies = new AuthPolicyFactory($config);

        $recovery = new DatabaseRecovery(
            $config,
            new BackupStaging($logger),
            $this->consent,
            DatabaseDamageMarker::in($this->dir . '/runtime'),
            new ResultHandler($logger),
            new DatabaseFileInspector($logger),
            DatabaseRecoveryLock::in($this->dir . '/runtime'),
            new BackupFileProbe(new DatabaseFileInspector($logger)),
            new \App\Core\Database\Migration\MigrationState($this->dir . '/runtime/' . \App\Core\Database\Migration\MigrationState::FILE_NAME),
        );
        $record = BackgroundRestore::in($this->dir . '/runtime');
        $run = new BackgroundRestoreRun($record, $this->codes, $this->account, new ResultHandler($logger));
        // The restore runs inside the test, as its own process would run it.
        $this->launcher = new InlineRestoreLauncher(static function (BackgroundRestoreKind $kind, string $backup) use ($run, $recovery): void {
            $run->run($kind, static fn(\Closure $onStep): \App\Core\Models\Result => $recovery->restore($backup, $onStep));
        });

        return new DatabaseRecoveryGate(
            $recovery,
            $this->codes,
            new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'),
            new NetworkAccessGuard($policies, $config, new PublicRouteRegistry(), new UntrustedProxySighting($this->dir . '/sighting.json', '4242'), $logger, new PlainHttpVisitorSighting($this->dir . '/plain-http.json', '4242'), new LoopbackRelay(new ThisMachineNames(new SettableMonotonicClock(), static fn(): array => []), $config, true), new LoopbackRelaySighting($this->dir . '/loopback-relay.json', '4242')),
            $policies,
            $this->account,
            new PasswordHasher(new CommonPasswords()),
            $logger,
            new ResultHandler($logger),
            new PublicRouteRegistry(),
            new AppHostNames(new ThisMachineNames(new SettableMonotonicClock(), static fn(): array => []), $config, new AppAddress($config), false),
            $record,
            $this->launcher,
            new BackgroundRestorePage(new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views')),
        );
    }
}

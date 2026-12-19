<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Auth\ApiTokenRepository;
use App\Auth\ApiTokenService;
use App\Auth\LoginAttemptRepository;
use App\Auth\User;
use App\Auth\UserRepository;
use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Loading\ConfigNormalizer;
use App\Config\SettingsRegistry;
use App\Config\Writing\ConfigJsonStore;
use App\Core\AppAddress;
use App\Core\Cache\VersionedCache;
use App\Core\Events\EventRecorder;
use App\Core\Lifecycle\InstallShape;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Net\ServerNetworks;
use App\Core\Net\ThisMachineNames;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercureSettings;
use App\Web\Controllers\SecurityController;
use App\Web\Http\Request;
use App\Web\Security\AppHostNames;
use App\Web\Security\AuthMethod;
use App\Web\Security\AuthPolicyFactory;
use App\Web\Security\CommonPasswords;
use App\Web\Security\CsrfService;
use App\Web\Security\CurrentPasswordCheck;
use App\Web\Security\HostNameGuard;
use App\Web\Security\KnownBrowser;
use App\Web\Security\LoginRateLimiter;
use App\Web\Security\LoopbackRelay;
use App\Web\Security\LoopbackRelaySighting;
use App\Web\Security\NetworkAccessGuard;
use App\Web\Security\PasswordHasher;
use App\Web\Security\PlainHttpVisitor;
use App\Web\Security\PlainHttpVisitorSighting;
use App\Web\Security\PublicRouteRegistry;
use App\Web\Security\RefusedHostNames;
use App\Web\Security\SessionAuthenticator;
use App\Web\Security\UntrustedProxySighting;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\KnownBrowsers;
use Tests\Support\UnusedTempPath;

/**
 * The Security page's save handler.
 *
 * This is where an owner can lock themselves out of their own app, so the tests are
 * mostly about the states the handler must REFUSE to create, and the one it must
 * create on the caller's behalf (signing the saver in when they switch auth on).
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[AllowMockObjectsWithoutExpectations]
final class SecurityControllerTest extends TestCase
{
    private UserRepository&MockObject $userRepository;
    private SessionAuthenticator&MockObject $sessionAuthenticator;
    private CsrfService&MockObject $csrfService;
    private AppSettingsRepository&MockObject $appSettingsRepository;
    private string $configPath;

    private string $refusedPath;

    private string $knownBrowserKey;

    private ?KnownBrowser $knownBrowser = null;

    private ?LoginAttemptRepository $attempts = null;

    private int $recordedFailures = 0;

    /** @var array<string, string> The security keys the stubbed Config reports as stored. */
    private array $storedPolicy = [];

    protected function setUp(): void
    {
        $_SESSION = [];
        // The saver is on the local network unless a test says otherwise, because the save
        // check refuses a save that would refuse the browser making it.
        $_SERVER['REMOTE_ADDR'] = '192.168.1.20';
        unset($_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_X_REAL_IP'], $_SERVER['HTTP_FORWARDED']);
        unset($_SERVER['HTTPS'], $_SERVER['REQUEST_SCHEME'], $_SERVER['HTTP_X_FORWARDED_PROTO']);
        $this->storedPolicy = [
            'method'           => 'none',
            'requirement'      => 'enabled',
            'network_access'   => 'local_only',
            'allowed_networks' => '',
            'trusted_proxies'  => '',
            'api_allowed_origins' => '',
            'listen'           => '',
            'allowed_host_names' => '',
        ];
        $this->refusedPath = UnusedTempPath::with('refused-host-names-', '.json');
        $this->knownBrowserKey = UnusedTempPath::with('known-browser-', '.key');

        // A REAL ConfigJsonStore against a temp file: the class is final (it is the one
        // sanctioned config.json writer, deliberately unmockable), and going through it
        // for real also proves the four keys survive its normalization rather than only
        // reaching a mock.
        $this->configPath = UnusedTempPath::with('seccfg-', '.json');
        file_put_contents($this->configPath, (string) json_encode([
            'schema_version' => 2,
            'global_config'  => ['data_dir' => '', 'log_dir' => '/tmp', 'db_dir' => '/tmp'],
            'connections'    => [],
            'libraries'      => [],
        ], JSON_PRETTY_PRINT));

        $this->userRepository = $this->createMock(UserRepository::class);
        $this->sessionAuthenticator = $this->createMock(SessionAuthenticator::class);
        $this->csrfService = $this->createMock(CsrfService::class);
        $this->csrfService->method('validateRequest')->willReturn(true);
        $this->appSettingsRepository = $this->createMock(AppSettingsRepository::class);
        $this->appSettingsRepository->method('upsertRaw')
            ->willReturn(Result::successWithBool(true, 'stored'));
    }

    protected function tearDown(): void
    {
        putenv(InstallShape::ENV);
        UnusedTempPath::sweep($this->configPath);
        UnusedTempPath::sweep($this->refusedPath);
        UnusedTempPath::sweep($this->knownBrowserKey);
    }

    private function configJsonStore(): ConfigJsonStore
    {
        // bump() must be stubbed explicitly: Result is final, so PHPUnit cannot
        // auto-generate a return value for it.
        $versionedCache = self::createStub(VersionedCache::class);
        $versionedCache->method('bump')->willReturn(Result::successWithInt(1));

        return new ConfigJsonStore(
            new ConfigDocumentLoader(),
            new ConfigNormalizer(),
            $versionedCache,
            self::createStub(ResultHandler::class),
        );
    }

    /**
     * The global_config block as it currently stands on disk.
     *
     * @return array<string, mixed>
     */
    private function storedGlobalConfig(): array
    {
        $decoded = json_decode((string) file_get_contents($this->configPath), true);
        self::assertIsArray($decoded);
        self::assertArrayHasKey('global_config', $decoded);
        self::assertIsArray($decoded['global_config']);

        $globalConfig = [];
        foreach ($decoded['global_config'] as $key => $value) {
            $globalConfig[(string) $key] = $value;
        }

        return $globalConfig;
    }

    private function controller(): SecurityController
    {
        $config = self::createStub(Config::class);
        $config->method('getConfigJsonPath')->willReturn($this->configPath);
        $config->method('getSecurityAuthenticationMethod')->willReturn($this->storedPolicy['method']);
        $config->method('getSecurityAuthenticationRequired')->willReturn($this->storedPolicy['requirement']);
        $config->method('getSecurityNetworkAccess')->willReturn($this->storedPolicy['network_access']);
        $config->method('getSecurityAllowedNetworks')->willReturn($this->storedPolicy['allowed_networks']);
        $config->method('getSecurityTrustedProxies')->willReturn($this->storedPolicy['trusted_proxies']);
        $config->method('getSecurityApiAllowedOrigins')->willReturn($this->storedPolicy['api_allowed_origins']);
        $config->method('settingInt')->willReturn(0);
        $config->method('fileSettingString')->willReturnCallback(
            fn(string $key): string => match ($key) {
                'server.listen'       => $this->storedPolicy['listen'],
                AppHostNames::SETTING => $this->storedPolicy['allowed_host_names'],
                default               => '',
            },
        );

        return new SecurityController(
            $config,
            $this->configJsonStore(),
            $this->userRepository,
            new PasswordHasher(new CommonPasswords()),
            $this->sessionAuthenticator,
            self::createStub(ApiTokenService::class),
            self::createStub(ApiTokenRepository::class),
            $this->csrfService,
            self::createStub(ViewRenderer::class),
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
            new MercureSettings('', null, null, false),
            $this->appSettingsRepository,
            new NetworkAccessGuard(
                new AuthPolicyFactory($config),
                $config,
                new PublicRouteRegistry(),
                new UntrustedProxySighting(UnusedTempPath::with('untrusted-proxy-', '.json'), '1'),
                self::createStub(LoggerInterface::class),
                new PlainHttpVisitorSighting(UnusedTempPath::with('plain-http-visitor-', '.json'), '1'),
                new LoopbackRelay(new ThisMachineNames(new SettableMonotonicClock(), static fn(): array => []), $config, true),
                new LoopbackRelaySighting(UnusedTempPath::with('loopback-relay-', '.json'), '1'),
            ),
            new ServerNetworks(),
            new PlainHttpVisitor(new AuthPolicyFactory($config), $config),
            new HostNameGuard(
                new AppHostNames(new ThisMachineNames(new SettableMonotonicClock(), static fn(): array => []), $config, new AppAddress($config), true),
                new AuthPolicyFactory($config),
                $config,
                $this->configJsonStore(),
                new RefusedHostNames($this->refusedPath),
                self::createStub(EventRecorder::class),
                self::createStub(LoggerInterface::class),
                self::createStub(ResultHandler::class),
            ),
            new CurrentPasswordCheck(
                $this->userRepository,
                new PasswordHasher(new CommonPasswords()),
                new LoginRateLimiter($this->loginAttempts(), self::createStub(ResultHandler::class), self::createStub(LoggerInterface::class)),
                new AuthPolicyFactory($config),
                self::createStub(ResultHandler::class),
                $this->knownBrowser(),
            ),
            new AuthPolicyFactory($config),
            $this->knownBrowser(),
            new \App\Web\Services\SettingsSearchIndex(__DIR__ . '/../../../../src/Web/Views'),
        );
    }

    private function knownBrowser(): KnownBrowser
    {
        return $this->knownBrowser ??= KnownBrowsers::at($this->knownBrowserKey, $this->userRepository);
    }

    /** The sign-in attempts the current-password check counts against, empty and recording. */
    private function loginAttempts(): LoginAttemptRepository
    {
        if ($this->attempts === null) {
            $this->attempts = $this->createMock(LoginAttemptRepository::class);
            $this->attempts->method('countRecentFailures')->willReturn(Result::successWithInt(0));
            $this->attempts->method('countRecentFailuresOutside')->willReturn(Result::successWithInt(0));
            $this->attempts->method('record')->willReturnCallback(function (string $ip, string $username, bool $succeeded): Result {
                $this->recordedFailures += $succeeded ? 0 : 1;

                return Result::successWithInt(1);
            });
        }

        return $this->attempts;
    }

    /**
     * A save request under an account that already exists, so only the policy fields decide it.
     *
     * @param array<string, string> $overrides
     */
    private function credentialless(array $overrides = []): Request
    {
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($this->existingUser()));
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->existingUser()));

        return $this->saveRequest($overrides);
    }

    /** @param array<string, string> $overrides */
    private function saveRequest(array $overrides = []): Request
    {
        return new Request('POST', '/settings/security/save', [], [], array_merge([
            '_csrf'                   => 'token',
            'authentication_method'   => 'forms',
            'authentication_required' => 'enabled',
            'certificate_validation'  => 'enabled',
            'trusted_proxies'         => '',
            'username'                => 'owner',
            'password'                => '',
            'password_confirmation'   => '',
            'current_password'        => 'stored-password',
        ], $overrides));
    }

    private function existingUser(int $generation = 1): User
    {
        return new User(1, 'owner', password_hash('stored-password', PASSWORD_DEFAULT), $generation, null, '', '');
    }

    // The lock-yourself-out cases

    /**
     * The headline invariant: authentication cannot be switched on unless a credential
     * exists or is being set in the same request. Otherwise the app is left with a gate
     * and no key, reachable only by a config.json hand-edit.
     */
    public function testEnablingAuthWithNoCredentialIsRefusedAndPersistsNothing(): void
    {
        $this->userRepository->method('findByUsername')->willReturn(Result::success('none'));
        $this->userRepository->method('findFirst')->willReturn(Result::success('none'));
        // Nothing may be written. Not the policy, not the credential.
        $this->userRepository->expects($this->never())->method('upsertCredential');

        $response = $this->controller()->save($this->saveRequest(['authentication_method' => 'forms']));

        self::assertStringContainsString('inline-status--error', $response->getBody());
        self::assertStringContainsString('Set a password before enabling', $response->getBody());
        self::assertArrayNotHasKey(
            'security_authentication_method',
            $this->storedGlobalConfig(),
            'A refused save must not have touched config.json.',
        );
    }

    public function testEnablingAuthWithNoUsernameIsRefused(): void
    {
        $response = $this->controller()->save($this->saveRequest(['username' => '']));

        self::assertStringContainsString('inline-status--error', $response->getBody());
        self::assertStringContainsString('username is required', $response->getBody());
        self::assertArrayNotHasKey(
            'security_authentication_method',
            $this->storedGlobalConfig(),
            'A refused save must not have touched config.json.',
        );
    }

    public function testMismatchedPasswordsAreRefused(): void
    {
        $response = $this->controller()->save($this->saveRequest([
            'password'              => 's3cret-password',
            'password_confirmation' => 's3cret-different',
        ]));

        self::assertStringContainsString('do not match', $response->getBody());
        self::assertArrayNotHasKey(
            'security_authentication_method',
            $this->storedGlobalConfig(),
            'A refused save must not have touched config.json.',
        );
    }

    public function testAShortPasswordIsRefused(): void
    {
        $response = $this->controller()->save($this->saveRequest([
            'password'              => 'short',
            'password_confirmation' => 'short',
        ]));

        self::assertStringContainsString('at least', $response->getBody());
        self::assertArrayNotHasKey(
            'security_authentication_method',
            $this->storedGlobalConfig(),
            'A refused save must not have touched config.json.',
        );
    }

    public function testACommonPasswordIsRefusedWithTheReasonAndNothingIsWritten(): void
    {
        $this->userRepository->expects($this->never())->method('upsertCredential');

        $response = $this->controller()->save($this->saveRequest([
            'password'              => 'Password1',
            'password_confirmation' => 'Password1',
        ]));

        self::assertStringContainsString('inline-status--error', $response->getBody());
        self::assertStringContainsString('on a list of common passwords that attackers try first', $response->getBody());
        self::assertArrayNotHasKey(
            'security_authentication_method',
            $this->storedGlobalConfig(),
            'A refused save must not have touched config.json.',
        );
    }

    /** Turning auth OFF needs no credential. That direction cannot lock anyone out. */
    public function testDisablingAuthNeedsNoCredential(): void
    {
        $this->userRepository->method('findFirst')->willReturn(Result::success('none'));

        $response = $this->controller()->save($this->saveRequest([
            'authentication_method' => 'none',
            'username'              => '',
        ]));

        self::assertStringContainsString('inline-status--success', $response->getBody());
        self::assertSame('none', $this->storedGlobalConfig()['security_authentication_method']);
    }

    /**
     * A username with no password and no account to rename has nowhere to be stored, so the save
     * says so and writes nothing, rather than answer "saved" and drop the name.
     */
    public function testAUsernameWithNoPasswordAndNoAccountIsRefusedRatherThanDropped(): void
    {
        $this->userRepository->method('findByUsername')->willReturn(Result::success('none'));
        $this->userRepository->method('findFirst')->willReturn(Result::success('none'));
        $this->userRepository->expects($this->never())->method('upsertCredential');
        $this->userRepository->expects($this->never())->method('renameAccount');

        $response = $this->controller()->save($this->saveRequest([
            'authentication_method' => 'none',
            'username'              => 'owner',
        ]));

        self::assertStringContainsString('inline-status--error', $response->getBody());
        self::assertStringContainsString('Not saved, because a username needs a password. Enter a password too, or clear the username.', $response->getBody());
        self::assertArrayNotHasKey(
            'security_authentication_method',
            $this->storedGlobalConfig(),
            'A refused save must not have touched config.json.',
        );
    }

    /** A username posted with no password renames the account that exists, with sign-in off. */
    public function testAUsernameWithNoPasswordStillRenamesAnAccountThatExists(): void
    {
        $this->userRepository->method('findByUsername')->willReturn(Result::success('none'));
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->existingUser()));
        $this->userRepository->expects($this->once())->method('renameAccount')->with(1, 'keeper')->willReturn(Result::success('renamed'));

        $response = $this->controller()->save($this->saveRequest([
            'authentication_method' => 'none',
            'username'              => 'keeper',
        ]));

        self::assertStringContainsString('inline-status--success', $response->getBody());
    }

    /** An existing stored credential satisfies the requirement without re-typing it. */
    public function testEnablingAuthWithAnAlreadyStoredCredentialSucceeds(): void
    {
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($this->existingUser()));
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->existingUser()));

        $response = $this->controller()->save($this->saveRequest());

        self::assertStringContainsString('inline-status--success', $response->getBody());
        self::assertSame('forms', $this->storedGlobalConfig()['security_authentication_method']);
    }

    // Don't lock out the person doing the save

    /**
     * Enabling auth from `none`: the saver is anonymous at save time, so without this
     * their very next request bounces to /login. They just supplied the credential.
     * which is exactly what /login would ask for. So the session is established here.
     */
    public function testEnablingAuthSignsTheSavingSessionIn(): void
    {
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($this->existingUser()));
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->existingUser()));
        $this->userRepository->method('upsertCredential')->willReturn(Result::successWithInt(1));

        $this->sessionAuthenticator->method('isAuthenticated')->willReturn(false);
        $this->sessionAuthenticator->expects($this->once())->method('establish');
        $this->csrfService->expects($this->once())->method('rotate');

        $this->controller()->save($this->saveRequest([
            'password'              => 's3cret-password',
            'password_confirmation' => 's3cret-password',
        ]));
    }

    /**
     * Changing the password while signed in: the generation bump invalidates every
     * session including the saver's, so theirs is re-stamped with the new value.
     * only the OTHER browsers get signed out.
     */
    public function testChangingThePasswordRestampsTheSaversOwnSession(): void
    {
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($this->existingUser()));
        // After the upsert the row is at generation 2.
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->existingUser(2)));
        $this->userRepository->method('upsertCredential')->willReturn(Result::successWithInt(1));

        $this->sessionAuthenticator->method('isAuthenticated')->willReturn(true);
        $this->sessionAuthenticator->expects($this->once())->method('restamp')->with(2);
        $this->sessionAuthenticator->expects($this->never())->method('establish');

        $this->controller()->save($this->saveRequest([
            'password'              => 's3cret-password',
            'password_confirmation' => 's3cret-password',
        ]));
    }

    /**
     * A browser that signed in with the old password is no longer known once the password
     * changes, so its guesses meet the ceiling again.
     */
    public function testChangingThePasswordForgetsTheBrowsersThatKnewTheOldOne(): void
    {
        $this->storedPolicy['method'] = 'forms';
        $this->accountThatChanges();
        $other = (string) $this->knownBrowser()->value(null);

        $response = $this->controller()->save($this->saveRequest([
            'password'              => 's3cret-password',
            'password_confirmation' => 's3cret-password',
        ]));

        self::assertStringContainsString('inline-status--success', $response->getBody());
        self::assertNull($this->knownBrowser()->idFrom(new Request('POST', '/login', [], ['Cookie' => KnownBrowser::COOKIE . '=' . $other])));
    }

    /** A new account name with its password forgets them too, under Basic as under Forms. */
    public function testANewAccountNameUnderBasicForgetsTheBrowsersThatKnewTheOldOne(): void
    {
        $this->storedPolicy['method'] = 'basic';
        $this->accountThatChanges();
        $other = (string) $this->knownBrowser()->value(null);

        $response = $this->controller()->save($this->saveRequest([
            'authentication_method' => 'basic',
            'username'              => 'chris',
            'password'              => 's3cret-password',
            'password_confirmation' => 's3cret-password',
        ]));

        self::assertStringContainsString('inline-status--success', $response->getBody());
        self::assertNull($this->knownBrowser()->idFrom(new Request('GET', '/', [], ['Cookie' => KnownBrowser::COOKIE . '=' . $other])));
    }

    /**
     * A rename whose password then failed to save has changed the account, so the old cookies
     * are forgotten and the browser that saved it is known under the new name.
     */
    public function testARenameWhosePasswordFailsForgetsTheOldBrowsersAndKeepsTheSaver(): void
    {
        $this->storedPolicy['method'] = 'forms';
        $this->accountThatChanges(false);
        $saver = (string) $this->knownBrowser()->value(null);
        $real = $this->knownBrowser();
        $saverId = explode('.', $saver)[0];
        $this->knownBrowser = $this->createMock(KnownBrowser::class);
        $this->knownBrowser->method('idFrom')->willReturn($saverId);
        $this->knownBrowser->expects($this->once())->method('reissueAfterCredentialChange')->with($saverId, false, AuthMethod::Forms);

        $response = $this->controller()->save($this->saveRequest([
            'username'              => 'chris',
            'password'              => 's3cret-password',
            'password_confirmation' => 's3cret-password',
        ]));

        self::assertStringContainsString('Could not save the credential', $response->getBody());
        self::assertNull($real->idFrom(new Request('GET', '/', [], ['Cookie' => KnownBrowser::COOKIE . '=' . $saver])));
    }

    /** The stored account, which a rename and a saved password change as the database would. */
    private function accountThatChanges(bool $passwordSaves = true): void
    {
        $account = $this->existingUser();
        $this->userRepository->method('findByUsername')->willReturnCallback(static function () use (&$account): Result {
            return Result::successWithObject($account);
        });
        $this->userRepository->method('findFirst')->willReturnCallback(static function () use (&$account): Result {
            return Result::successWithObject($account);
        });
        $this->userRepository->method('renameAccount')->willReturnCallback(static function (int $id, string $username) use (&$account): Result {
            $account = new User($id, $username, $account->passwordHash, $account->sessionGeneration + 1, null, '', '');

            return Result::successWithInt(1);
        });
        $this->userRepository->method('upsertCredential')->willReturnCallback(static function (string $username, string $hash) use (&$account, $passwordSaves): Result {
            if (!$passwordSaves) {
                return Result::databaseFailure('The account could not be saved.');
            }
            $account = new User($account->id, $username, $hash, $account->sessionGeneration + 1, null, '', '');

            return Result::successWithInt(1);
        });
    }

    /** A save that keeps the account keeps every known browser. */
    public function testASaveThatKeepsTheAccountKeepsTheKnownBrowsers(): void
    {
        $this->storedPolicy['method'] = 'forms';
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($this->existingUser()));
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->existingUser()));
        $other = (string) $this->knownBrowser()->value(null);
        $id = $this->knownBrowser()->idFrom(new Request('GET', '/', [], ['Cookie' => KnownBrowser::COOKIE . '=' . $other]));

        $response = $this->controller()->save($this->saveRequest(['current_password' => '']));

        self::assertStringContainsString('inline-status--success', $response->getBody());
        self::assertNotNull($id);
        self::assertSame($id, $this->knownBrowser()->idFrom(new Request('GET', '/', [], ['Cookie' => KnownBrowser::COOKIE . '=' . $other])));
    }

    /**
     * The browser that saved the change is the one that proved the old password, so it gets a
     * cookie under the new key in the same response, keeping its id, under either method.
     */
    #[DataProvider('signInMethods')]
    public function testTheSavingBrowserIsKnownUnderTheNewPassword(string $method, AuthMethod $expected): void
    {
        $this->storedPolicy['method'] = $method;
        $saver = (string) KnownBrowsers::at($this->knownBrowserKey)->value(null);
        $saverId = KnownBrowsers::at($this->knownBrowserKey)->idFrom(new Request('GET', '/', [], ['Cookie' => KnownBrowser::COOKIE . '=' . $saver]));
        $this->knownBrowser = $this->createMock(KnownBrowser::class);
        $this->knownBrowser->method('idFrom')->willReturn($saverId);
        $this->knownBrowser->expects($this->once())->method('reissueAfterCredentialChange')->with($saverId, false, $expected);
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($this->existingUser()));
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->existingUser()));
        $this->userRepository->method('upsertCredential')->willReturn(Result::successWithInt(1));

        $response = $this->controller()->save(new Request('POST', '/settings/security/save', [], ['Cookie' => KnownBrowser::COOKIE . '=' . $saver], [
            ...$this->saveRequest()->getBodyParams(),
            'authentication_method' => $method,
            'password'              => 's3cret-password',
            'password_confirmation' => 's3cret-password',
        ]));

        self::assertStringContainsString('inline-status--success', $response->getBody());
    }

    /** @return array<string, array{0: string, 1: AuthMethod}> */
    public static function signInMethods(): array
    {
        return [
            'basic' => ['basic', AuthMethod::Basic],
            'forms' => ['forms', AuthMethod::Forms],
        ];
    }

    /** With auth off there is no session to keep alive. */
    public function testDisablingAuthDoesNotEstablishASession(): void
    {
        $this->userRepository->method('findFirst')->willReturn(Result::success('none'));

        $this->sessionAuthenticator->expects($this->never())->method('establish');

        $this->controller()->save($this->saveRequest(['authentication_method' => 'none', 'username' => '']));
    }

    // The single account stays single

    /**
     * Renaming the account WHILE setting a new password must update the one existing
     * row. upsertCredential() keys on username, so without the rename-first step the
     * new name would take the INSERT branch and create a second account. Leaving the
     * old row, old username and STILL-VALID old password as the one findFirst() keeps
     * serving to the session authenticator, and the new credential unable to hold a
     * session at all.
     */
    public function testRenamingWhileSettingAPasswordUpdatesTheOneAccountInsteadOfCreatingASecond(): void
    {
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->existingUser()));
        $this->userRepository->expects($this->once())->method('renameAccount')
            ->with(1, 'chris')->willReturn(Result::successWithInt(1));
        $this->userRepository->expects($this->once())->method('upsertCredential')
            ->with('chris', self::anything())->willReturn(Result::successWithInt(1));

        $response = $this->controller()->save($this->saveRequest([
            'username'              => 'chris',
            'password'              => 's3cret-password',
            'password_confirmation' => 's3cret-password',
        ]));

        self::assertStringContainsString('inline-status--success', $response->getBody());
    }

    /** An unchanged username is not a rename. The generation must not bump twice. */
    public function testChangingThePasswordAloneDoesNotRename(): void
    {
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->existingUser()));
        $this->userRepository->expects($this->never())->method('renameAccount');
        $this->userRepository->expects($this->once())->method('upsertCredential')
            ->with('owner', self::anything())->willReturn(Result::successWithInt(1));

        $response = $this->controller()->save($this->saveRequest([
            'password'              => 's3cret-password',
            'password_confirmation' => 's3cret-password',
        ]));

        self::assertStringContainsString('inline-status--success', $response->getBody());
    }

    // Ordering & validation

    /**
     * A trusted-proxy entry IpRange cannot parse is refused at save time. At request
     * time it fails closed. Safe, but silent: the local-address exemption behind the
     * proxy would just quietly stop applying. The save is the only moment the typo
     * can be pointed out.
     */
    public function testAnUnparseableTrustedProxyEntryIsRefused(): void
    {
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($this->existingUser()));
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->existingUser()));

        $response = $this->controller()->save($this->saveRequest([
            'trusted_proxies' => '10.0.0.0/8, chicken',
        ]));

        self::assertStringContainsString('inline-status--error', $response->getBody());
        self::assertStringContainsString('chicken', $response->getBody());
        self::assertArrayNotHasKey(
            'security_authentication_method',
            $this->storedGlobalConfig(),
            'A refused save must not have touched config.json.',
        );
    }

    /** @return list<array{string}> */
    public static function validTrustedProxyProvider(): array
    {
        return [
            ['10.0.0.0/8'],
            ['192.168.1.1'],
            ['172.16.0.0/12, 192.168.0.0/16'],
            ['::1/128'],
            ['fe80::/10 2001:db8::1'],
            [''],
        ];
    }

    #[DataProvider('validTrustedProxyProvider')]
    public function testWellFormedTrustedProxyListsAreAccepted(string $list): void
    {
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($this->existingUser()));
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->existingUser()));

        $response = $this->controller()->save($this->saveRequest(['trusted_proxies' => $list]));

        self::assertStringContainsString('inline-status--success', $response->getBody());
        self::assertSame($list, $this->storedGlobalConfig()['security_trusted_proxies']);
    }

    /**
     * The credential is written BEFORE the policy. If the credential write fails, the
     * app must stay in whatever working state it was already in rather than gaining a
     * gate whose key never got stored.
     */
    public function testAFailedCredentialWriteLeavesThePolicyUntouched(): void
    {
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($this->existingUser()));
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->existingUser()));
        $this->userRepository->method('upsertCredential')->willReturn(Result::databaseFailure('disk full'));
        $response = $this->controller()->save($this->saveRequest([
            'password'              => 's3cret-password',
            'password_confirmation' => 's3cret-password',
        ]));

        self::assertStringContainsString('inline-status--error', $response->getBody());
        self::assertArrayNotHasKey(
            'security_authentication_method',
            $this->storedGlobalConfig(),
            'The policy must not be written when the credential write failed.',
        );
    }

    /** @return list<array{array<string, string>}> */
    public static function invalidOptionProvider(): array
    {
        return [
            [['authentication_method' => 'sudo']],
            [['authentication_required' => 'whenever']],
            [['certificate_validation' => 'sometimes']],
        ];
    }

    /**
     * An unrecognized dropdown value is refused outright rather than coerced. The
     * enums' lenient `fromSetting()` fallback exists for hand-edited config.json, not
     * for form input, where a bad value means the form and the server disagree.
     *
     * @param array<string, string> $overrides
     */
    #[DataProvider('invalidOptionProvider')]
    public function testUnrecognizedOptionsAreRefused(array $overrides): void
    {
        $response = $this->controller()->save($this->saveRequest($overrides));

        self::assertStringContainsString('Unrecognized', $response->getBody());
        self::assertArrayNotHasKey(
            'security_authentication_method',
            $this->storedGlobalConfig(),
            'A refused save must not have touched config.json.',
        );
    }

    public function testAllFourPolicyKeysArePersistedTogether(): void
    {
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($this->existingUser()));
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->existingUser()));

        $this->controller()->save($this->saveRequest([
            'authentication_required' => 'disabled_for_local_addresses',
            'trusted_proxies'         => '10.0.0.0/8',
            'certificate_validation'  => 'disabled',
        ]));

        $stored = $this->storedGlobalConfig();
        self::assertSame('forms', $stored['security_authentication_method']);
        self::assertSame('disabled_for_local_addresses', $stored['security_authentication_required']);
        self::assertSame('10.0.0.0/8', $stored['security_trusted_proxies']);
        self::assertSame('disabled', $stored['security_certificate_validation']);
    }

    // Network access and Allowed Networks

    public function testNetworkAccessAndAllowedNetworksArePersistedWithThePolicy(): void
    {
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($this->existingUser()));
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->existingUser()));

        $response = $this->controller()->save($this->saveRequest([
            'network_access'    => 'anywhere',
            'allowed_networks'  => ' 100.64.0.0/10, 2001:db8:1::/64 ',
            'accept_plain_http' => '1',
        ]));

        self::assertStringContainsString('inline-status--success', $response->getBody());
        $stored = $this->storedGlobalConfig();
        self::assertSame('anywhere', $stored['security_network_access']);
        self::assertSame('100.64.0.0/10, 2001:db8:1::/64', $stored['security_allowed_networks']);
    }

    /** A POST that omits both fields keeps their stored values, the rule the session fields follow. */
    public function testAPostWithoutTheNetworkFieldsKeepsTheStoredValues(): void
    {
        $this->storedPolicy['network_access'] = 'anywhere';
        $this->storedPolicy['allowed_networks'] = '100.64.0.0/10';
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($this->existingUser()));
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->existingUser()));

        $this->controller()->save($this->saveRequest());

        $stored = $this->storedGlobalConfig();
        self::assertSame('anywhere', $stored['security_network_access']);
        self::assertSame('100.64.0.0/10', $stored['security_allowed_networks']);
    }

    public function testAllowedOriginsAreStoredAsABrowserSendsThem(): void
    {
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($this->existingUser()));
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->existingUser()));

        $response = $this->controller()->save($this->saveRequest([
            'api_allowed_origins' => ' HTTPS://Tools.Example.com/ , http://10.20.30.40:8080, https://tools.example.com:443 ',
        ]));

        self::assertStringContainsString('inline-status--success', $response->getBody());
        self::assertSame('https://tools.example.com, http://10.20.30.40:8080', $this->storedGlobalConfig()['security_api_allowed_origins']);
    }

    public function testAPostWithoutAllowedOriginsKeepsTheStoredValue(): void
    {
        $this->storedPolicy['api_allowed_origins'] = 'https://tools.example.com';
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($this->existingUser()));
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->existingUser()));

        $this->controller()->save($this->saveRequest());

        self::assertSame('https://tools.example.com', $this->storedGlobalConfig()['security_api_allowed_origins']);
    }

    public function testAnAllowedOriginWithAPathOrAWildcardIsRefused(): void
    {
        $response = $this->controller()->save($this->saveRequest(['api_allowed_origins' => 'https://tools.example.com/app, *']));

        self::assertStringContainsString('Unrecognized allowed origin: https://tools.example.com/app, *.', $response->getBody());
        self::assertArrayNotHasKey('security_api_allowed_origins', $this->storedGlobalConfig());
    }

    public function testAnUnparseableAllowedNetworkIsRefused(): void
    {
        $response = $this->controller()->save($this->saveRequest(['allowed_networks' => '100.64.0.0/10, tailnet']));

        self::assertStringContainsString('Unrecognized allowed network entry: tailnet.', $response->getBody());
        self::assertArrayNotHasKey('security_allowed_networks', $this->storedGlobalConfig());
    }

    /** An allowed network that covers every address would serve the internet without a password. */
    #[DataProvider('everyAddressBlocks')]
    public function testAnAllowedNetworkCoveringEveryAddressIsRefused(string $allowed, string $named): void
    {
        $response = $this->controller()->save($this->saveRequest(['allowed_networks' => $allowed]));

        self::assertStringContainsString(
            'Not saved, because ' . $named . ' covers every address. To allow every network, set a password and set <span class="option-name">Network Access</span> to <span class="option-name">Anywhere</span>.',
            $response->getBody(),
        );
        self::assertArrayNotHasKey('security_allowed_networks', $this->storedGlobalConfig());
    }

    /** @return iterable<string, array{string, string}> */
    public static function everyAddressBlocks(): iterable
    {
        yield 'IPv4'                  => ['0.0.0.0/0', '0.0.0.0/0'];
        yield 'IPv6'                  => ['::/0', '::/0'];
        yield 'beside a real network' => ['100.64.0.0/10, 10.1.2.3/0', '10.1.2.3/0'];
    }

    public function testAnUnknownNetworkAccessOptionIsRefused(): void
    {
        $response = $this->controller()->save($this->saveRequest(['network_access' => 'everywhere']));

        self::assertStringContainsString('Unrecognized network access option.', $response->getBody());
        self::assertArrayNotHasKey('security_network_access', $this->storedGlobalConfig());
    }

    /** Opening the app to every network from a plain HTTP page waits for the page's confirmation. */
    public function testChoosingAnywhereOverPlainHttpNeedsTheAcknowledgment(): void
    {
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($this->existingUser()));
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->existingUser()));

        $response = $this->controller()->save($this->saveRequest(['network_access' => 'anywhere']));

        self::assertStringContainsString('Not saved, because Tabularr is served over plain HTTP', $response->getBody());
        self::assertStringContainsString('Save again and confirm', $response->getBody());
        self::assertArrayNotHasKey('security_network_access', $this->storedGlobalConfig());
    }

    /** Over HTTPS, and with Anywhere already stored, the save needs no acknowledgment. */
    public function testAnywhereNeedsNoAcknowledgmentOverHttpsOrWhenAlreadyStored(): void
    {
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($this->existingUser()));
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->existingUser()));

        $_SERVER['HTTPS'] = 'on';
        $response = $this->controller()->save($this->saveRequest(['network_access' => 'anywhere']));
        self::assertStringContainsString('inline-status--success', $response->getBody());

        unset($_SERVER['HTTPS']);
        $this->storedPolicy['method'] = 'forms';
        $this->storedPolicy['network_access'] = 'anywhere';
        $response = $this->controller()->save($this->saveRequest(['network_access' => 'anywhere']));
        self::assertStringContainsString('inline-status--success', $response->getBody());
        self::assertSame('anywhere', $this->storedGlobalConfig()['security_network_access']);
    }

    /** Choosing Anywhere without a password would serve nobody new. */
    public function testChoosingAnywhereWithoutAPasswordIsRefused(): void
    {
        $response = $this->controller()->save($this->saveRequest([
            'authentication_method' => 'none',
            'username'              => '',
            'password'              => '',
            'network_access'        => 'anywhere',
        ]));

        self::assertStringContainsString('Set a password before allowing remote access.', $response->getBody());
        self::assertArrayNotHasKey('security_network_access', $this->storedGlobalConfig());
    }

    /** A hand-edited Anywhere with no password does not block an unrelated save. */
    public function testAStoredAnywhereWithoutAPasswordIsKept(): void
    {
        $this->storedPolicy['network_access'] = 'anywhere';
        $this->userRepository->method('findFirst')->willReturn(Result::success('none'));

        $response = $this->controller()->save($this->saveRequest([
            'authentication_method'  => 'none',
            'username'               => '',
            'network_access'         => 'anywhere',
            'certificate_validation' => 'disabled',
        ]));

        self::assertStringContainsString('<span class="inline-status__text">Saved.</span>', $response->getBody());
        self::assertSame('anywhere', $this->storedGlobalConfig()['security_network_access']);
    }

    /** Turning authentication off under Anywhere writes Local Network Only and says so. */
    public function testTurningAuthenticationOffUnderAnywhereClosesRemoteAccess(): void
    {
        $this->storedPolicy['method'] = 'forms';
        $this->storedPolicy['network_access'] = 'anywhere';
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->existingUser()));

        $response = $this->controller()->save($this->saveRequest([
            'authentication_method' => 'none',
            'network_access'        => 'anywhere',
        ]));

        self::assertStringContainsString('Saved. Network access is <span class="option-name">Local Network Only</span>, because remote access needs a password.', $response->getBody());
        $stored = $this->storedGlobalConfig();
        self::assertSame('none', $stored['security_authentication_method']);
        self::assertSame('local_only', $stored['security_network_access']);
    }

    /** The page moves the dropdown itself, and the status line says the same. */
    public function testThePagesOwnMoveToLocalOnlySaysRemoteAccessClosed(): void
    {
        $this->storedPolicy['method'] = 'forms';
        $this->storedPolicy['network_access'] = 'anywhere';
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->existingUser()));

        $response = $this->controller()->save($this->saveRequest([
            'authentication_method' => 'none',
            'network_access'        => 'local_only',
        ]));

        self::assertStringContainsString('Saved. Network access is <span class="option-name">Local Network Only</span>, because remote access needs a password.', $response->getBody());
    }

    /** A stored Anywhere that never had a password served nobody remote, so leaving it closes nothing. */
    public function testLeavingAnywhereThatNeverHadAPasswordSaysOnlySaved(): void
    {
        $this->storedPolicy['network_access'] = 'anywhere';
        $this->userRepository->method('findFirst')->willReturn(Result::success('none'));

        $response = $this->controller()->save($this->saveRequest([
            'authentication_method' => 'none',
            'username'              => '',
            'network_access'        => 'local_only',
        ]));

        self::assertStringContainsString('<span class="inline-status__text">Saved.</span>', $response->getBody());
        self::assertSame('local_only', $this->storedGlobalConfig()['security_network_access']);
    }

    /**
     * SECURITY.md "The Security page and its save rules", one row per way a save could refuse
     * the browser making it.
     *
     * @return array<string, array{string, array<string, string>, array<string, string>, string}>
     */
    public static function selfRefusingSaves(): array
    {
        $outside = 'Not saved, because <span class="option-name">Local Network Only</span> would refuse this device.';
        $needsPassword = 'Not saved, because this device is outside the local network and reaching Tabularr from there needs a password.';

        return [
            'a remote saver choosing local only' => [
                '203.0.113.9', ['method' => 'forms', 'network_access' => 'anywhere'], ['network_access' => 'local_only'], $outside,
            ],
            'a remote saver turning authentication off' => [
                '203.0.113.9', ['method' => 'forms', 'network_access' => 'anywhere'],
                ['authentication_method' => 'none', 'network_access' => 'anywhere'], $needsPassword,
            ],
            'a Tailscale saver removing its own network' => [
                '100.101.1.2', ['method' => 'forms', 'allowed_networks' => '100.64.0.0/10'],
                ['network_access' => 'local_only', 'allowed_networks' => ''], $outside,
            ],
            'a saver behind a proxy removing the proxy' => [
                '127.0.0.1', ['method' => 'forms', 'network_access' => 'anywhere', 'trusted_proxies' => '127.0.0.1'],
                ['network_access' => 'local_only', 'trusted_proxies' => ''], $outside,
            ],
        ];
    }

    /**
     * @param array<string, string> $stored
     * @param array<string, string> $submitted
     */
    #[DataProvider('selfRefusingSaves')]
    public function testASaveThatWouldRefuseTheSaverIsRefused(string $peer, array $stored, array $submitted, string $message): void
    {
        $_SERVER['REMOTE_ADDR'] = $peer;
        if ($peer === '127.0.0.1') {
            $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9';
        }
        $this->storedPolicy = array_replace($this->storedPolicy, $stored);
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($this->existingUser()));
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->existingUser()));
        $this->userRepository->expects($this->never())->method('upsertCredential');

        $response = $this->controller()->save($this->saveRequest(array_replace([
            'network_access'   => $this->storedPolicy['network_access'],
            'allowed_networks' => $this->storedPolicy['allowed_networks'],
            'trusted_proxies'  => $this->storedPolicy['trusted_proxies'],
        ], $submitted)));

        self::assertStringContainsString('inline-status--error', $response->getBody());
        self::assertStringContainsString($message, $response->getBody());
        self::assertArrayNotHasKey('security_authentication_method', $this->storedGlobalConfig());
    }

    /** A remote saver keeping Anywhere and a password saves as before. */
    public function testARemoteSaverKeepingRemoteAccessSaves(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        $this->storedPolicy['method'] = 'forms';
        $this->storedPolicy['network_access'] = 'anywhere';
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($this->existingUser()));
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->existingUser()));

        $response = $this->controller()->save($this->saveRequest(['network_access' => 'anywhere']));

        self::assertStringContainsString('inline-status--success', $response->getBody());
    }

    // The Sessions card

    /**
     * All three session preferences persist as registry-backed `app_settings` rows.
     */
    public function testTheSessionPreferencesArePersistedAsAppSettingsRows(): void
    {
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($this->existingUser()));
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->existingUser()));

        $written = [];
        $repository = $this->createMock(AppSettingsRepository::class);
        $repository->method('upsertRaw')->willReturnCallback(
            function (string $key, string $value) use (&$written): Result {
                $written[$key] = $value;

                return Result::successWithBool(true, 'stored');
            },
        );
        $this->appSettingsRepository = $repository;

        $response = $this->controller()->save($this->saveRequest([
            'security.session_idle_minutes' => '45',
            'security.session_max_age_days' => '17',
            'security.remember_me_days'     => '14',
        ]));

        self::assertStringContainsString('Saved.', $response->getBody());
        self::assertSame('45', $written['security.session_idle_minutes'] ?? null);
        self::assertSame('17', $written['security.session_max_age_days'] ?? null);
        self::assertSame('14', $written['security.remember_me_days'] ?? null);
    }

    /**
     * Out-of-range values are refused, and refused BEFORE anything is written. The same
     * all-or-nothing rule the policy keys follow. A save that wrote the policy and then
     * failed on a number would leave the page reporting an error over a half-applied change.
     *
     * @param array<string, string> $overrides
     */
    #[DataProvider('outOfRangeSessionValueProvider')]
    public function testOutOfRangeSessionValuesAreRefusedAndNothingIsWritten(array $overrides, string $expectedKey): void
    {
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($this->existingUser()));
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->existingUser()));

        $repository = $this->createMock(AppSettingsRepository::class);
        $repository->expects(self::never())->method('upsertRaw');
        $this->appSettingsRepository = $repository;

        $response = $this->controller()->save($this->saveRequest($overrides));

        self::assertStringContainsString((new \App\Web\Services\SettingsSearchIndex(__DIR__ . '/../../../../src/Web/Views'))->labelOf($expectedKey) . ' must be ', $response->getBody());
        self::assertArrayNotHasKey(
            'security_authentication_method',
            $this->storedGlobalConfig(),
            'A value the registry refuses must not have let the policy through either.',
        );
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function outOfRangeSessionValueProvider(): array
    {
        $idle = SettingsRegistry::intBounds('security.session_idle_minutes');
        $remember = SettingsRegistry::intBounds('security.remember_me_days');

        return [
            'idle below its minimum'     => [
                ['security.session_idle_minutes' => (string) ((int) $idle['min'] - 1)],
                'security.session_idle_minutes',
            ],
            'idle above its maximum'     => [
                ['security.session_idle_minutes' => (string) ((int) $idle['max'] + 1)],
                'security.session_idle_minutes',
            ],
            'remember below its minimum' => [
                ['security.remember_me_days' => (string) ((int) $remember['min'] - 1)],
                'security.remember_me_days',
            ],
            'remember above its maximum' => [
                ['security.remember_me_days' => (string) ((int) $remember['max'] + 1)],
                'security.remember_me_days',
            ],
            'not a number at all'        => [
                ['security.session_idle_minutes' => 'forever'],
                'security.session_idle_minutes',
            ],
        ];
    }

    /**
     * The registry's own bounds are the accepted edges, read from the registry rather than
     * typed here. Including 0, which is the documented "no idle timeout" value and the one
     * a naive `min > 0` check would reject.
     */
    public function testTheRegistryBoundsThemselvesAreAccepted(): void
    {
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($this->existingUser()));
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->existingUser()));

        $idle = SettingsRegistry::intBounds('security.session_idle_minutes');
        $remember = SettingsRegistry::intBounds('security.remember_me_days');

        foreach ([(int) $idle['min'], (int) $idle['max']] as $edge) {
            $response = $this->controller()->save($this->saveRequest([
                'security.session_idle_minutes' => (string) $edge,
                'security.remember_me_days'     => (string) $remember['min'],
            ]));
            self::assertStringContainsString('Saved.', $response->getBody(), 'idle=' . $edge);
        }

        foreach ([(int) $remember['min'], (int) $remember['max']] as $edge) {
            $response = $this->controller()->save($this->saveRequest([
                'security.remember_me_days' => (string) $edge,
            ]));
            self::assertStringContainsString('Saved.', $response->getBody(), 'remember=' . $edge);
        }
    }

    /**
     * A POST that omits the session fields leaves all three preferences untouched.
     */
    public function testAPostWithoutTheSessionFieldsWritesNothing(): void
    {
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($this->existingUser()));
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->existingUser()));

        $repository = $this->createMock(AppSettingsRepository::class);
        $repository->expects(self::never())->method('upsertRaw');
        $this->appSettingsRepository = $repository;

        $response = $this->controller()->save($this->saveRequest());

        self::assertStringContainsString('Saved.', $response->getBody());
    }

    /** The help text's bounds must come from the same constants the validator uses. */
    // Reachable From, on a Desktop Server

    /** Outside a Desktop Server the field means nothing, so it is neither checked nor written. */
    public function testOutsideADesktopServerReachableFromIsNotWritten(): void
    {
        $this->userRepository->method('findFirst')->willReturn(Result::success('none'));

        $response = $this->controller()->save($this->saveRequest([
            'authentication_method' => 'none',
            'username'              => '',
            'listen_scope'          => 'network',
        ]));

        self::assertStringContainsString('<span class="inline-status__text">Saved.</span>', $response->getBody());
        self::assertArrayNotHasKey('server.listen', $this->storedGlobalConfig());
    }

    /** A Desktop Server opens to the network while every visitor from it signs in, and says when. */
    public function testADesktopServerServesTheNetworkWhileEveryVisitorSignsIn(): void
    {
        putenv(InstallShape::ENV . '=desktop');
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($this->existingUser()));
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->existingUser()));

        $response = $this->controller()->save($this->saveRequest(['listen_scope' => 'network']));

        self::assertStringContainsString('Saved. Reachable From takes effect when Tabularr restarts.', $response->getBody());
        self::assertSame('network', $this->storedGlobalConfig()['server.listen']);
    }

    /**
     * Choosing the network is refused while a visitor from it could skip sign-in.
     *
     * @return array<string, array{array<string, string>}>
     */
    public static function signInsANetworkVisitorCanSkip(): array
    {
        return [
            'sign-in off'                  => [['authentication_method' => 'none', 'username' => '']],
            'local addresses skip sign-in' => [['authentication_required' => 'disabled_for_local_addresses']],
        ];
    }

    /** @param array<string, string> $signIn */
    #[DataProvider('signInsANetworkVisitorCanSkip')]
    public function testChoosingTheNetworkWithoutNetworkSignInIsRefused(array $signIn): void
    {
        putenv(InstallShape::ENV . '=desktop');
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($this->existingUser()));
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->existingUser()));

        $response = $this->controller()->save($this->saveRequest(['listen_scope' => 'network', ...$signIn]));

        self::assertStringContainsString('Not saved, because other devices may connect only while each one signs in.', $response->getBody());
        self::assertArrayNotHasKey('server.listen', $this->storedGlobalConfig());
        self::assertArrayNotHasKey('security_authentication_method', $this->storedGlobalConfig());
    }

    /** Turning sign-in off while the network is served is refused, so nobody is let in unsigned. */
    public function testTurningSignInOffWhileTheNetworkIsServedIsRefused(): void
    {
        putenv(InstallShape::ENV . '=desktop');
        $this->storedPolicy['method'] = 'forms';
        $this->storedPolicy['listen'] = 'network';
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->existingUser()));

        $response = $this->controller()->save($this->saveRequest(['authentication_method' => 'none']));

        self::assertStringContainsString('Not saved, because other devices reach Tabularr and would use it without signing in.', $response->getBody());
        self::assertArrayNotHasKey('security_authentication_method', $this->storedGlobalConfig());
    }

    /** This Computer Only needs nothing, and an unknown value is refused. */
    public function testThisComputerSavesAndAnUnknownScopeIsRefused(): void
    {
        putenv(InstallShape::ENV . '=desktop');
        $this->storedPolicy['listen'] = 'network';
        $this->userRepository->method('findFirst')->willReturn(Result::success('none'));

        $response = $this->controller()->save($this->saveRequest([
            'authentication_method' => 'none',
            'username'              => '',
            'listen_scope'          => 'this_computer',
        ]));
        self::assertStringContainsString('Saved. Reachable From takes effect when Tabularr restarts.', $response->getBody());
        self::assertSame('this_computer', $this->storedGlobalConfig()['server.listen']);

        $response = $this->controller()->save($this->saveRequest(['listen_scope' => 'everywhere']));
        self::assertStringContainsString('Unrecognized Reachable From option.', $response->getBody());
    }

    /** Allowed Host Names is stored in one spelling with the rest of the policy. */
    public function testAllowedHostNamesArePersistedWithThePolicy(): void
    {
        $response = $this->controller()->save($this->credentialless(['allowed_host_names' => ' NAS , tabularr.example.com. ,nas']));

        self::assertStringNotContainsString('Not saved', $response->getBody());
        self::assertSame('nas, tabularr.example.com', $this->storedGlobalConfig()[AppHostNames::SETTING] ?? null);
    }

    /** A post that does not carry the field keeps the stored list. */
    public function testAPostWithoutAllowedHostNamesKeepsTheStoredList(): void
    {
        $this->storedPolicy['allowed_host_names'] = 'nas';

        $this->controller()->save($this->credentialless());

        self::assertSame('nas', $this->storedGlobalConfig()[AppHostNames::SETTING] ?? null);
    }

    /** An entry that is not a host name is refused before anything is written. */
    public function testAnUnreadableHostNameIsRefused(): void
    {
        $response = $this->controller()->save($this->credentialless(['allowed_host_names' => 'nas, https://nas:7676/']));

        self::assertStringContainsString('Unrecognized host name: https://nas:7676/', $response->getBody());
        self::assertArrayNotHasKey(AppHostNames::SETTING, $this->storedGlobalConfig());
    }

    /** A list that leaves out the name the page is open under is refused, because the next request would be. */
    public function testAListThatRefusesTheSaversNameIsRefused(): void
    {
        $this->storedPolicy['allowed_host_names'] = 'nas';
        $request = new Request('POST', '/settings/security/save', [], ['Host' => 'nas:7676'], $this->credentialless(['allowed_host_names' => 'other'])->getBodyParams());

        $response = $this->controller()->save($request);

        self::assertStringContainsString('Not saved, because this page is open under a host name the list leaves out', $response->getBody());
        self::assertArrayNotHasKey(AppHostNames::SETTING, $this->storedGlobalConfig());
    }

    /**
     * Add puts a refused name on the list and off the notice, and the page stays: the answer
     * names the list as it is now, which the page writes into the field in place.
     */
    public function testAddingARefusedNameAllowsItAndClearsItsNotice(): void
    {
        file_put_contents($this->configPath, (string) json_encode([
            'schema_version' => 2,
            'global_config'  => ['data_dir' => '', 'log_dir' => '/tmp', 'db_dir' => '/tmp', AppHostNames::SETTING => 'nas'],
            'connections'    => [],
            'libraries'      => [],
        ]));
        (new RefusedHostNames($this->refusedPath))->record('media.lan');

        $response = $this->controller()->allowHostName(new Request('POST', '/settings/security/host-names/allow', [], [], ['name' => 'Media.LAN']));

        self::assertArrayNotHasKey('HX-Refresh', $response->getHeaders());
        self::assertSame('{"host-name-settled":{"allowed":"nas, media.lan"}}', $response->getHeaders()['HX-Trigger'] ?? null);
        self::assertSame('nas, media.lan', $this->storedGlobalConfig()[AppHostNames::SETTING] ?? null);
        self::assertSame([], (new RefusedHostNames($this->refusedPath))->names());
    }

    /** An address or a value that is not a host name is not added. */
    public function testAddingSomethingThatIsNotAHostNameIsRefused(): void
    {
        foreach (['10.0.0.5', 'a b', ''] as $name) {
            $response = $this->controller()->allowHostName(new Request('POST', '/settings/security/host-names/allow', [], [], ['name' => $name]));

            self::assertSame(422, $response->getStatusCode(), $name);
        }
        self::assertArrayNotHasKey(AppHostNames::SETTING, $this->storedGlobalConfig());
    }

    /** Dismiss takes a name off the notice and leaves the list alone. */
    public function testDismissingARefusedNameLeavesTheListAlone(): void
    {
        (new RefusedHostNames($this->refusedPath))->record('evil.example');

        $response = $this->controller()->dismissHostName(new Request('POST', '/settings/security/host-names/dismiss', [], [], ['name' => 'evil.example']));

        self::assertArrayNotHasKey('HX-Refresh', $response->getHeaders());
        self::assertSame('{"host-name-settled":{"allowed":null}}', $response->getHeaders()['HX-Trigger'] ?? null);
        self::assertSame([], (new RefusedHostNames($this->refusedPath))->names());
        self::assertArrayNotHasKey(AppHostNames::SETTING, $this->storedGlobalConfig());
    }

    /** @return iterable<string, array{array<string, string>, array<string, string>}> */
    public static function changesThatNeedTheCurrentPassword(): iterable
    {
        yield 'a new password' => [['method' => 'forms'], ['password' => 'a-new-password-1', 'password_confirmation' => 'a-new-password-1']];
        yield 'a new account name' => [['method' => 'forms'], ['username' => 'someone-else']];
        yield 'turning sign-in off' => [['method' => 'forms'], ['authentication_method' => 'none']];
        yield 'letting local addresses in' => [['method' => 'forms'], ['authentication_required' => 'disabled_for_local_addresses']];
        yield 'a new trusted proxy while local addresses skip sign-in' => [
            ['method' => 'forms', 'requirement' => 'disabled_for_local_addresses', 'trusted_proxies' => '127.0.0.1'],
            ['authentication_required' => 'disabled_for_local_addresses', 'trusted_proxies' => '127.0.0.1, 203.0.113.50'],
        ];
    }

    /**
     * Once a password exists, a change to the account or a weaker rule needs the current one,
     * so a borrowed session cannot take the account over. Nothing is written without it.
     *
     * @param array<string, string> $stored
     * @param array<string, string> $change
     */
    #[DataProvider('changesThatNeedTheCurrentPassword')]
    public function testAChangeToTheAccountOrAWeakerRuleNeedsTheCurrentPassword(array $stored, array $change): void
    {
        $this->storedPolicy = array_merge($this->storedPolicy, $stored);
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($this->existingUser()));
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->existingUser()));
        $this->userRepository->expects(self::never())->method('upsertCredential');
        $this->userRepository->expects(self::never())->method('renameAccount');

        $missing = $this->controller()->save($this->saveRequest(array_merge($change, ['current_password' => ''])));
        $wrong = $this->controller()->save($this->saveRequest(array_merge($change, ['current_password' => 'not-it'])));

        self::assertStringContainsString('Type the current password', $missing->getBody());
        self::assertStringContainsString('The current password is wrong', $wrong->getBody());
        self::assertSame(1, $this->recordedFailures, 'a wrong current password counts as a failed sign-in');
        self::assertArrayNotHasKey('security_authentication_method', $this->storedGlobalConfig());
    }

    /**
     * While sign-in is off anyone the app answers can use it, and turning sign-in off in
     * config.json is the way back in after a forgotten password, so a new one needs nothing.
     */
    public function testANewPasswordWhileSignInIsOffNeedsNoCurrentPassword(): void
    {
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($this->existingUser()));
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->existingUser()));
        $this->userRepository->expects(self::once())->method('upsertCredential')->willReturn(Result::successWithInt(1));

        $response = $this->controller()->save($this->saveRequest([
            'current_password'      => '',
            'password'              => 'a-new-password-1',
            'password_confirmation' => 'a-new-password-1',
        ]));

        self::assertStringNotContainsString('current password', $response->getBody());
    }

    /** A save that changes neither the account nor a rule protecting it needs no current password. */
    public function testASaveThatWeakensNothingNeedsNoCurrentPassword(): void
    {
        $this->storedPolicy['method'] = 'forms';
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($this->existingUser()));
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->existingUser()));

        $response = $this->controller()->save($this->saveRequest(['current_password' => '', 'network_access' => 'local_only']));

        self::assertStringContainsString('inline-status--success', $response->getBody());
    }

    /**
     * A trusted proxy decides who counts as local only while local addresses skip sign-in, so
     * removing one, or adding one while every visitor signs in, needs no current password.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function proxyChangesThatWeakenNothing(): iterable
    {
        yield 'removing a proxy while local addresses skip sign-in' => ['disabled_for_local_addresses', ''];
        yield 'adding a proxy while every visitor signs in' => ['enabled', '127.0.0.1, 203.0.113.50'];
    }

    #[DataProvider('proxyChangesThatWeakenNothing')]
    public function testAProxyChangeThatLetsNobodySkipSignInNeedsNoCurrentPassword(string $requirement, string $proxies): void
    {
        $this->storedPolicy = array_merge($this->storedPolicy, ['method' => 'forms', 'requirement' => $requirement, 'trusted_proxies' => '127.0.0.1']);
        $this->userRepository->method('findByUsername')->willReturn(Result::successWithObject($this->existingUser()));
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->existingUser()));

        $response = $this->controller()->save($this->saveRequest([
            'current_password'        => '',
            'authentication_required' => $requirement,
            'trusted_proxies'         => $proxies,
        ]));

        self::assertStringContainsString('inline-status--success', $response->getBody());
        self::assertSame($proxies, $this->storedGlobalConfig()['security_trusted_proxies']);
    }

    public function testPasswordRulesMatchTheEnforcedBounds(): void
    {
        $rules = SecurityController::passwordRules();
        $hasher = new PasswordHasher(new CommonPasswords());

        self::assertTrue($hasher->validate(substr(str_repeat('Kp4#vZ', 13), 0, $rules['min']))->isSuccess());
        self::assertTrue($hasher->validate(substr(str_repeat('Kp4#vZ', 13), 0, $rules['min'] - 1))->isFailure());
        self::assertTrue($hasher->validate(substr(str_repeat('Kp4#vZ', 13), 0, $rules['max']))->isSuccess());
        self::assertTrue($hasher->validate(str_repeat('a', $rules['max'] + 1))->isFailure());
    }
}

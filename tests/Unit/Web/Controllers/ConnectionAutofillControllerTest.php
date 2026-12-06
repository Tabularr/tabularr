<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Config;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionTarget;
use App\Connections\Registry\Detection\ConnectionDetection;
use App\Connections\Registry\Detection\ConnectionDetectorRegistry;
use App\Connections\Registry\SignIn\ConnectionPasswordSignInRegistry;
use App\Connections\Registry\SignIn\ConnectionSignIn;
use App\Connections\Registry\SignIn\ConnectionSignInRegistry;
use App\Connections\Registry\SignIn\SignInAddress;
use App\Connections\Registry\SignIn\SignInChallenge;
use App\Connections\Registry\SignIn\SignInOutcome;
use App\Connections\Registry\SignIn\SignInRequest;
use App\Connections\Registry\SignIn\SignInServer;
use App\Core\AppAddress;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Net\ThisMachineNames;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Web\Controllers\ConnectionAutofillController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Security\AppHostNames;
use App\Web\Services\ConnectionSignInSessions;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Connections\FakeKeyAtSaveSignIn;
use Tests\Support\Connections\FakePasswordSignIn;
use Tests\Support\Logging\SpyLogger;

/** The autofill routes keep a sign-in's key in the session and answer only a grant naming it. */
final class ConnectionAutofillControllerTest extends TestCase
{
    private const string RETURN_URL = 'http://app.lan:7676/settings/connections/sign-in/return';

    /** The `Host` every request in this test arrives with. */
    private const string HOST = 'app.lan:7676';

    /** @var array<array-key, mixed> */
    private array $session = [];

    /** @var list<SignInRequest> */
    private array $requests = [];

    private bool $approved = false;

    private FakeKeyAtSaveSignIn $jellyfin;

    private FakePasswordSignIn $password;

    private ?ConnectionSignInRegistry $signIns = null;

    protected function setUp(): void
    {
        $this->session = $_SESSION ?? [];
        $_SESSION = [];
        $this->jellyfin = new FakeKeyAtSaveSignIn();
        $this->password = new FakePasswordSignIn();
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->session;
    }

    /** @return array<string, array{string, string, bool}> */
    public static function returnUrls(): array
    {
        return [
            'the return page'                  => [self::RETURN_URL, 'http://app.lan:7676', true],
            'the return page with no origin'   => [self::RETURN_URL, '', true],
            'another site'                     => ['https://elsewhere.example/settings/connections/sign-in/return', 'http://app.lan:7676', false],
            'another site with no origin'      => ['https://elsewhere.example/settings/connections/sign-in/return', '', false],
            'another port'                     => ['http://app.lan:9999/settings/connections/sign-in/return', 'http://app.lan:7676', false],
            'another port with no origin'      => ['http://app.lan:9999/settings/connections/sign-in/return', '', false],
            'an origin the page is not at'     => [self::RETURN_URL, 'http://192.168.1.56:7676', false],
            'another page'                     => ['http://app.lan:7676/settings/connections', 'http://app.lan:7676', false],
            'a query'                          => [self::RETURN_URL . '?next=x', 'http://app.lan:7676', false],
            'a scheme that runs code'          => ['javascript:/settings/connections/sign-in/return', '', false],
            'no scheme before the host'        => ['//app.lan:7676/settings/connections/sign-in/return', '', false],
            'no scheme and another host'       => ['//elsewhere.example/settings/connections/sign-in/return', '', false],
            'a path alone'                     => ['/settings/connections/sign-in/return', '', false],
            'a user name before the host'      => ['http://app.lan:7676@elsewhere.example/settings/connections/sign-in/return', '', false],
            'a user name before Tabularr'      => ['http://elsewhere.example@app.lan:7676/settings/connections/sign-in/return', '', false],
            'a backslash after the host'       => ['http://elsewhere.example\\@app.lan:7676/settings/connections/sign-in/return', '', false],
            'a backslash before another host'  => ['http://app.lan:7676\\@elsewhere.example/settings/connections/sign-in/return', '', false],
            'a backslash inside the host'      => ['http://elsewhere.example\\.app.lan:7676/settings/connections/sign-in/return', '', false],
            'backslashes for the slashes'      => ['http:\\\\elsewhere.example\\settings\\connections\\sign-in\\return', '', false],
            'a backslash that starts the path' => ['http://elsewhere.example\\app.lan:7676/settings/connections/sign-in/return', '', false],
            'an encoded dot in the host'       => ['http://app.lan%2Eelsewhere.example:7676/settings/connections/sign-in/return', '', false],
            'an encoded slash after the host'  => ['http://elsewhere.example%2Fapp.lan:7676/settings/connections/sign-in/return', '', false],
            'an encoded at sign'               => ['http://app.lan%40elsewhere.example:7676/settings/connections/sign-in/return', '', false],
            'an encoded path'                  => ['http://app.lan:7676/settings/connections/sign-in/%72eturn', '', false],
            'a path that climbs out'           => ['http://app.lan:7676/settings/connections/sign-in/return/../../../x', '', false],
            'a fragment'                       => [self::RETURN_URL . '#@elsewhere.example', '', false],
            'a fragment before the host'       => ['http://elsewhere.example#@app.lan:7676/settings/connections/sign-in/return', '', false],
            'a tab inside the host'            => ["http://app.lan\t.elsewhere.example:7676/settings/connections/sign-in/return", '', false],
            'a line break inside the host'     => ["http://elsewhere.example\n.app.lan:7676/settings/connections/sign-in/return", '', false],
            'a null byte after the host'       => ["http://app.lan\0.elsewhere.example:7676/settings/connections/sign-in/return", '', false],
            'a host that only ends the same'   => ['http://elsewhereapp.lan:7676/settings/connections/sign-in/return', '', false],
            'a host that only starts the same' => ['http://app.lan.elsewhere.example:7676/settings/connections/sign-in/return', '', false],
            'another address with no origin'   => ['http://203.0.113.9:7676/settings/connections/sign-in/return', '', false],
            'a decimal address'                => ['http://3405803785:7676/settings/connections/sign-in/return', '', false],
            'two ports'                        => ['http://app.lan:7676:80/settings/connections/sign-in/return', '', false],
            'a scheme in capitals'             => ['HTTP://APP.LAN:7676/settings/connections/sign-in/return', 'http://app.lan:7676', true],
            'a file address'                   => ['file://app.lan/settings/connections/sign-in/return', '', false],
            'a data address'                   => ['data:text/html,/settings/connections/sign-in/return', '', false],
        ];
    }

    #[DataProvider('returnUrls')]
    public function testOnlyTabularrsOwnReturnPageIsAccepted(string $url, string $origin, bool $accepted): void
    {
        self::assertSame($accepted, $this->controller()->isReturnUrl($url, $origin, self::HOST));
    }

    public function testASignInOnARequestWithNoOriginRefusesAReturnPageOnAnotherHost(): void
    {
        $refused = $this->controller()->start($this->request(['type' => 'plex', 'return_url' => 'https://elsewhere.example/settings/connections/sign-in/return']));

        self::assertSame(400, $refused->getStatusCode());
        self::assertSame([], $this->requests);
    }

    public function testTabularrAddressCountsAsTabularrsOwnWhenAProxySendsAnotherHost(): void
    {
        self::assertTrue($this->controller('https://tabularr.example.org')->isReturnUrl('https://tabularr.example.org/settings/connections/sign-in/return', '', '127.0.0.1:7676'));
    }

    public function testASignInStartsWaitsAndFinishesWithAGrantInPlaceOfTheKey(): void
    {
        $controller = $this->controller();

        $started = $controller->start($this->request(['type' => 'plex', 'return_url' => self::RETURN_URL], 'http://app.lan:7676'));
        $answer = self::answer($started);
        self::assertSame(200, $started->getStatusCode());
        self::assertSame(['approve-here', true], [$answer['approve_url'] ?? null, $answer['returns_here'] ?? null]);
        $signIn = Cast::toString($answer['sign_in'] ?? '');

        $waiting = self::answer($controller->finish($this->request(['sign_in' => $signIn])));
        self::assertSame([true, true], [$waiting['ok'] ?? null, $waiting['pending'] ?? null]);

        $this->approved = true;
        $finished = $controller->finish($this->request(['sign_in' => $signIn]));
        self::assertStringNotContainsString('server-token', $finished->getBody());
        $servers = self::answer($finished)['servers'] ?? null;
        self::assertIsArray($servers);
        $server = $servers[0] ?? null;
        self::assertIsArray($server);
        self::assertSame([['address' => '192.168.1.10', 'port' => 32400, 'ssl' => false, 'local' => true]], $server['addresses'] ?? null);
        self::assertSame('server-token', $this->sessions()->grantedKey(
            Cast::toString($server['grant'] ?? ''),
            'plex',
            ConnectionTarget::of(['address' => '192.168.1.10', 'port' => 32400, 'ssl' => false]),
            time(),
        ));
        self::assertSame($this->requests[0]->clientId, $this->requests[2]->clientId);

        $again = $controller->finish($this->request(['sign_in' => $signIn]));
        self::assertSame(404, $again->getStatusCode());
    }

    /** A canceled dialog leaves neither the sign-in it waited for nor a key it was granted in the session. */
    public function testACancelDropsTheSignInAndItsGrants(): void
    {
        $controller = $this->controller();
        $waiting = Cast::toString(self::answer($controller->start($this->request(['type' => 'plex', 'return_url' => self::RETURN_URL])))['sign_in'] ?? '');

        self::assertSame(['ok' => true], self::answer($controller->cancel($this->request(['sign_in' => $waiting]))));
        self::assertSame(404, $controller->finish($this->request(['sign_in' => $waiting]))->getStatusCode());

        $this->approved = true;
        $signIn = Cast::toString(self::answer($controller->start($this->request(['type' => 'plex', 'return_url' => self::RETURN_URL])))['sign_in'] ?? '');
        $servers = self::answer($controller->finish($this->request(['sign_in' => $signIn])))['servers'] ?? null;
        self::assertIsArray($servers);
        $grant = Cast::toString(is_array($servers[0] ?? null) ? ($servers[0]['grant'] ?? '') : '');

        $controller->cancel($this->request(['sign_in' => '', 'grants' => [$grant]]));

        self::assertNull($this->sessions()->grantedKey($grant, 'plex', ConnectionTarget::of(['address' => '192.168.1.10', 'port' => 32400, 'ssl' => false]), time()));
        self::assertSame([], $_SESSION['connection_key_grants'] ?? []);
    }

    /**
     * The desktop window opens the sign-in page in the person's web browser, which holds no
     * Tabularr session, so it asks for no page to come back to, and the sign-in starts without one.
     */
    public function testASignInWithNoReturnPageStartsWithoutOne(): void
    {
        $started = $this->controller()->start($this->request(['type' => 'plex', 'return_url' => ''], 'http://app.lan:7676'));

        self::assertSame(200, $started->getStatusCode());
        self::assertSame('', $this->requests[0]->returnUrl);
    }

    public function testAStartForAnotherSitesPageIsRefused(): void
    {
        $response = $this->controller()->start($this->request(['type' => 'plex', 'return_url' => 'https://evil.example' . ConnectionAutofillController::RETURN_PATH], 'http://app.lan:7676'));

        self::assertSame([400, []], [$response->getStatusCode(), $this->requests]);
    }

    public function testATypeWithNoSignInIsRefused(): void
    {
        $response = $this->controller()->start($this->request(['type' => 'sonarr', 'return_url' => self::RETURN_URL]));

        self::assertSame(400, $response->getStatusCode());
    }

    /**
     * A sign-in that registers Tabularr as a device of the account leaves each grant the device's
     * client identifier and the account's session, which the save removes an earlier device with,
     * and neither reaches the page.
     */
    public function testADeviceSignInLeavesItsDeviceAndAccountSessionWithTheGrant(): void
    {
        $controller = $this->controller(plex: new \Tests\Support\Connections\FakeDeviceSignIn());
        $signIn = Cast::toString(self::answer($controller->start($this->request(['type' => 'plex', 'return_url' => self::RETURN_URL], 'http://app.lan:7676')))['sign_in'] ?? '');

        $finished = $controller->finish($this->request(['sign_in' => $signIn]));

        self::assertStringNotContainsString('account-session', $finished->getBody());
        $servers = self::answer($finished)['servers'] ?? null;
        self::assertIsArray($servers);
        $server = $servers[0] ?? null;
        self::assertIsArray($server);
        $grant = Cast::toString($server['grant'] ?? '');
        $target = ConnectionTarget::of(['address' => '192.168.1.10', 'port' => 32400, 'ssl' => false]);
        $device = $this->sessions()->grantedDevice($grant, 'plex', $target, time());
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $device, 'The device is the client identifier the sign-in started with.');
        self::assertSame('', $this->sessions()->grantedDevice($grant, 'plex', ConnectionTarget::of(['address' => '192.168.1.99', 'port' => 32400, 'ssl' => false]), time()), "Another address is not the grant's.");
    }

    /** A dialog canceled after a Plex sign-in removes the device that sign-in registered on plex.tv. */
    public function testACancelRemovesTheDeviceOfTheSignIn(): void
    {
        $plex = new \Tests\Support\Connections\FakeDeviceSignIn();
        $controller = $this->controller(plex: $plex);
        $signIn = Cast::toString(self::answer($controller->start($this->request(['type' => 'plex', 'return_url' => self::RETURN_URL])))['sign_in'] ?? '');
        $servers = self::answer($controller->finish($this->request(['sign_in' => $signIn])))['servers'] ?? null;
        self::assertIsArray($servers);
        $grant = Cast::toString(is_array($servers[0] ?? null) ? ($servers[0]['grant'] ?? '') : '');
        $device = $this->sessions()->grantedDevice($grant, 'plex', ConnectionTarget::of(['address' => '192.168.1.10', 'port' => 32400, 'ssl' => false]), time());
        $plex->devices = ['phone', $device];

        $controller->cancel($this->request(['sign_in' => '', 'grants' => [$grant]]));

        self::assertSame([[$device, 'account-session']], $plex->removed);
        self::assertSame(['phone'], $plex->devices);
    }

    private function controller(string $appAddress = '', ?ConnectionSignIn $plex = null): ConnectionAutofillController
    {
        $logger = new SpyLogger();
        $signIn = new class ($this) implements ConnectionSignIn {
            public function __construct(private ConnectionAutofillControllerTest $test) {}

            public function types(): array
            {
                return ['plex'];
            }

            public function buttonLabel(): string
            {
                return 'Sign In';
            }

            public function returnsHere(): bool
            {
                return true;
            }

            public function approvalSite(): string
            {
                return '';
            }

            public function needsAddress(): bool
            {
                return false;
            }

            public function start(SignInRequest $request): Result
            {
                $this->test->record($request);

                return Result::successWithObject(new SignInChallenge('', 'approve-here', ['pin' => '7'], 600), '', LogLevel::Debug);
            }

            public function finish(SignInRequest $request, array $state): Result
            {
                $this->test->record($request);
                if (!$this->test->isApproved()) {
                    return Result::successWithObject(SignInOutcome::pending('Waiting.'), '', LogLevel::Debug);
                }

                return Result::successWithObject(
                    SignInOutcome::finished([new SignInServer('Lab', true, [new SignInAddress('192.168.1.10', 32400, false, true)], 'server-token')]),
                    '',
                    LogLevel::Debug,
                );
            }
        };

        return new ConnectionAutofillController(
            new ConnectionDetection(new ConnectionDetectorRegistry([]), new ConnectionHttp(self::createStub(HttpClient::class), $logger), $logger),
            $this->signIns = new ConnectionSignInRegistry(['plex' => $plex ?? $signIn, 'jellyfin' => $this->jellyfin]),
            new ConnectionPasswordSignInRegistry(['jellyfin' => $this->password, 'emby' => $this->password]),
            $this->sessions(),
            self::createStub(ConnectionRegistry::class),
            new ResultHandler($logger),
            $logger,
            self::createStub(ViewRenderer::class),
            $this->hostNames($appAddress),
        );
    }

    /** Tabularr's names on a computer named `debian13` at 192.168.1.56, with Tabularr Address set to `$appAddress`. */
    private function hostNames(string $appAddress): AppHostNames
    {
        $config = self::createStub(Config::class);
        $config->method('fileSettingString')->willReturnCallback(static fn(string $key): string => $key === AppAddress::KEY ? $appAddress : '');

        return new AppHostNames(
            new ThisMachineNames(new SettableMonotonicClock(), static fn(): array => ['debian13', '192.168.1.56']),
            $config,
            new AppAddress($config),
            false,
        );
    }

    /**
     * Quick Connect's grant holds the Jellyfin session and no key, the page learns the save
     * creates one, and a cancel signs the session out with no key left on Jellyfin.
     */
    public function testAKeyAtSaveSignInHoldsItsSessionUntilTheDialogCancels(): void
    {
        $controller = $this->controller();
        $signIn = Cast::toString(self::answer($controller->start($this->request([
            'type' => 'jellyfin', 'address' => '192.168.1.30', 'port' => '8096', 'return_url' => self::RETURN_URL,
        ])))['sign_in'] ?? '');

        $finished = $controller->finish($this->request(['sign_in' => $signIn]));
        self::assertStringNotContainsString('session-1', $finished->getBody());
        $servers = self::answer($finished)['servers'] ?? null;
        self::assertIsArray($servers);
        $server = $servers[0] ?? null;
        self::assertIsArray($server);
        self::assertTrue($server['key_at_save'] ?? null);
        $grant = Cast::toString($server['grant'] ?? '');
        $target = ConnectionTarget::of(['address' => '192.168.1.30', 'port' => 8096, 'ssl' => false]);
        self::assertNull($this->sessions()->grantedKey($grant, 'jellyfin', $target, time()));
        self::assertSame('session-1', $this->sessions()->testKey($grant, 'jellyfin', $target, time()));

        $controller->cancel($this->request(['sign_in' => '', 'grants' => [$grant]]));

        self::assertSame([[], ['session-1']], [$this->jellyfin->keys, $this->jellyfin->signedOut]);
        self::assertSame([], $_SESSION['connection_key_grants'] ?? []);
    }

    /** A dialog closed while its sign-in finishes names only the sign-in, and no session stays on the server. */
    public function testACancelSentWhileASignInFinishesSignsItOut(): void
    {
        $controller = $this->controller();
        $signIn = $this->startJellyfin($controller);
        $controller->finish($this->request(['sign_in' => $signIn]));

        $controller->cancel($this->request(['sign_in' => $signIn, 'grants' => []]));

        self::assertSame([[], ['session-1']], [$this->jellyfin->keys, $this->jellyfin->signedOut]);
        self::assertSame([], $_SESSION['connection_key_grants'] ?? []);
    }

    /** A cancel before Continue abandons the sign-in, which the user may already have approved. */
    public function testACancelAbandonsAWaitingSignIn(): void
    {
        $controller = $this->controller();
        $signIn = $this->startJellyfin($controller);

        $controller->cancel($this->request(['sign_in' => $signIn, 'grants' => []]));

        self::assertSame(['s'], array_column($this->jellyfin->abandoned, 'secret'));
    }

    /** A finish that fails after the approval abandons the sign-in, and one that finishes does not. */
    public function testAFinishThatFailsAbandonsTheSignIn(): void
    {
        $controller = $this->controller();
        $controller->finish($this->request(['sign_in' => $this->startJellyfin($controller)]));
        self::assertSame([], $this->jellyfin->abandoned);

        $this->jellyfin->finishFails = true;
        $failed = $controller->finish($this->request(['sign_in' => $this->startJellyfin($controller)]));

        self::assertSame(502, $failed->getStatusCode());
        self::assertSame(['s'], array_column($this->jellyfin->abandoned, 'secret'));
    }

    /**
     * A password sign-in answers its server as a finished sign-in does, with a grant that holds
     * the session for the address it signed in at, and the page sees neither the session nor
     * the password.
     */
    public function testAPasswordSignInHoldsItsSessionForItsAddressOnly(): void
    {
        $fields = ['type' => 'emby', 'address' => '192.168.1.30', 'port' => '8097', 'ssl' => '0', 'base_url' => ''];
        $response = $this->controller()->password($this->request([...$fields, 'username' => 'admin', 'password' => 'right']));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringNotContainsString('session-of-admin', $response->getBody());
        self::assertStringNotContainsString('right', $response->getBody());
        self::assertSame(['http://192.168.1.30:8097', 'admin'], [$this->password->signedIn[0][0]->baseUrl, $this->password->signedIn[0][1]]);
        $servers = self::answer($response)['servers'] ?? null;
        self::assertIsArray($servers);
        $server = $servers[0] ?? null;
        self::assertIsArray($server);
        self::assertSame([true, [['address' => '192.168.1.30', 'port' => 8097, 'ssl' => false, 'local' => true]]], [$server['key_at_save'] ?? null, $server['addresses'] ?? null]);
        $grant = Cast::toString($server['grant'] ?? '');
        $here = ConnectionTarget::of($fields);
        $elsewhere = ConnectionTarget::of([...$fields, 'address' => '192.168.1.31']);
        $sessions = $this->sessions();
        self::assertSame(
            [null, 'session-of-admin', true, null, false],
            [
                $sessions->grantedKey($grant, 'emby', $here, time()),
                $sessions->testKey($grant, 'emby', $here, time()),
                $sessions->holdsSignIn($grant, 'emby', $here, time()),
                $sessions->testKey($grant, 'emby', $elsewhere, time()),
                $sessions->holdsSignIn($grant, 'emby', $elsewhere, time()),
            ],
        );
        self::assertSame([], $this->password->keys, 'Only a save creates a key.');
        self::assertStringNotContainsString('right', (string) json_encode($_SESSION), 'The password is kept nowhere.');
    }

    /** A canceled password sign-in signs its session out, and leaves no key on the server. */
    public function testACanceledPasswordSignInSignsItsSessionOut(): void
    {
        $controller = $this->controller();
        $servers = self::answer($controller->password($this->request([
            'type' => 'jellyfin', 'address' => '192.168.1.30', 'port' => '8096', 'username' => 'admin', 'password' => 'right',
        ])))['servers'] ?? null;
        self::assertIsArray($servers);
        $server = $servers[0] ?? null;
        self::assertIsArray($server);

        $controller->cancel($this->request(['sign_in' => '', 'grants' => [Cast::toString($server['grant'] ?? '')]]));

        self::assertSame([[], ['session-of-admin']], [$this->password->keys, $this->password->signedOut]);
        self::assertSame([], $_SESSION['connection_key_grants'] ?? []);
    }

    /** A wrong password is refused with the server's reason, and a type without a password sign-in is refused. */
    public function testAWrongPasswordAndATypeWithoutOneAreRefused(): void
    {
        $controller = $this->controller();
        $wrong = $controller->password($this->request(['type' => 'jellyfin', 'address' => '192.168.1.30', 'port' => '8096', 'username' => 'admin', 'password' => 'wrong']));
        self::assertSame([400, 'Jellyfin did not accept this username and password.'], [$wrong->getStatusCode(), self::answer($wrong)['error'] ?? null]);

        $plex = $controller->password($this->request(['type' => 'plex', 'address' => '192.168.1.30', 'port' => '32400', 'username' => 'admin', 'password' => 'right']));
        self::assertSame(400, $plex->getStatusCode());
        self::assertSame([], $_SESSION['connection_key_grants'] ?? []);
    }

    private function startJellyfin(ConnectionAutofillController $controller): string
    {
        return Cast::toString(self::answer($controller->start($this->request([
            'type' => 'jellyfin', 'address' => '192.168.1.30', 'port' => '8096', 'return_url' => self::RETURN_URL,
        ])))['sign_in'] ?? '');
    }

    private function sessions(): ConnectionSignInSessions
    {
        return new ConnectionSignInSessions(
            new \App\Connections\Registry\SignIn\HeldSignIns(
                $this->signIns ?? new ConnectionSignInRegistry(['jellyfin' => $this->jellyfin]),
                new ConnectionPasswordSignInRegistry(['jellyfin' => $this->password, 'emby' => $this->password]),
                new ResultHandler(self::createStub(LoggerInterface::class)),
                self::createStub(LoggerInterface::class),
            ),
            new ResultHandler(self::createStub(LoggerInterface::class)),
        );
    }

    public function record(SignInRequest $request): void
    {
        $this->requests[] = $request;
    }

    public function isApproved(): bool
    {
        return $this->approved;
    }

    /** @return array<array-key, mixed> the response's JSON object */
    private static function answer(Response $response): array
    {
        $answer = json_decode($response->getBody(), true);
        self::assertIsArray($answer);

        return $answer;
    }

    /** @param array<string, mixed> $body */
    private function request(array $body, string $origin = ''): Request
    {
        $request = self::createStub(Request::class);
        $request->method('getBodyParams')->willReturn($body);
        $request->method('getStringInput')->willReturnCallback(
            static fn(string $key, string $default = ''): string => isset($body[$key]) ? Cast::toString($body[$key], $default) : $default,
        );
        $request->method('getHeader')->willReturnCallback(
            static fn(string $name, ?string $default = null): ?string => match (strtolower($name)) {
                'origin' => $origin !== '' ? $origin : $default,
                'host'   => self::HOST,
                default  => $default,
            },
        );

        return $request;
    }
}

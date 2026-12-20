<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Config\Config;
use App\Core\AppVersion;
use App\Core\Logging\LoggerInterface;
use App\Core\Net\IpRange;
use App\Core\Net\ThisMachineNames;
use App\Core\Utils\SettingsPath;
use App\Web\Http\Request;
use App\Web\Security\AuthPolicyFactory;
use App\Web\Security\LoopbackRelay;
use App\Web\Security\LoopbackRelaySighting;
use App\Web\Security\NetworkAccess;
use App\Web\Security\NetworkAccessDecision;
use App\Web\Security\NetworkAccessGuard;
use App\Web\Security\PlainHttpVisitorSighting;
use App\Web\Security\PublicRouteRegistry;
use App\Web\Security\UntrustedProxySighting;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\UnusedTempPath;

/**
 * The network access rule of docs/SECURITY.md "Network access", one row per cell.
 *
 * Each case is a way the gate could serve a stranger or refuse the user's own network.
 */
final class NetworkAccessGuardTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $savedServer = [];

    private const array SERVER_KEYS = [
        'REMOTE_ADDR', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_FORWARDED',
        'HTTPS', 'REQUEST_SCHEME', 'HTTP_X_FORWARDED_PROTO',
    ];

    private string $sightingPath = '';

    private string $plainHttpPath = '';

    protected function setUp(): void
    {
        $this->sightingPath = UnusedTempPath::with('untrusted-proxy-', '.json');
        $this->plainHttpPath = UnusedTempPath::with('plain-http-visitor-', '.json');
        foreach (self::SERVER_KEYS as $key) {
            $this->savedServer[$key] = $_SERVER[$key] ?? null;
            unset($_SERVER[$key]);
        }
    }

    protected function tearDown(): void
    {
        UnusedTempPath::sweep($this->sightingPath);
        UnusedTempPath::sweep($this->plainHttpPath);
        UnusedTempPath::sweep($this->plainHttpPath . '.loopback');
        foreach ($this->savedServer as $key => $value) {
            if ($value === null) {
                unset($_SERVER[$key]);
                continue;
            }
            $_SERVER[$key] = $value;
        }
    }

    /**
     * Network Access, the method, the client, the path, and the code the guard answers
     * with, where '' means served.
     *
     * @return iterable<string, array{string, string, string, string, string}>
     */
    public static function ruleTable(): iterable
    {
        $local = '192.168.1.20';
        $remote = '203.0.113.9';
        $refused = NetworkAccessDecision::REMOTE_ACCESS_REFUSED;
        $needsPassword = NetworkAccessDecision::REMOTE_ACCESS_NEEDS_PASSWORD;

        yield 'local only, no password, local browser'  => ['local_only', 'none', $local, '/media', ''];
        yield 'local only, no password, remote browser' => ['local_only', 'none', $remote, '/media', $refused];
        yield 'local only, no password, remote API'     => ['local_only', 'none', $remote, '/api/v1/tasks', $refused];
        yield 'local only, password, local browser'     => ['local_only', 'forms', $local, '/media', ''];
        yield 'local only, password, remote browser'    => ['local_only', 'forms', $remote, '/media', $refused];
        yield 'local only, password, remote API'        => ['local_only', 'forms', $remote, '/api/v1/tasks', $refused];
        yield 'anywhere, no password, local browser'    => ['anywhere', 'none', $local, '/media', ''];
        yield 'anywhere, no password, remote browser'   => ['anywhere', 'none', $remote, '/media', $needsPassword];
        yield 'anywhere, no password, remote API'       => ['anywhere', 'none', $remote, '/api/v1/tasks', ''];
        yield 'anywhere, password, local browser'       => ['anywhere', 'forms', $local, '/media', ''];
        yield 'anywhere, password, remote browser'      => ['anywhere', 'forms', $remote, '/media', ''];
        yield 'anywhere, password, remote API'          => ['anywhere', 'forms', $remote, '/api/v1/tasks', ''];
        yield 'anywhere, Basic counts as a password'    => ['anywhere', 'basic', $remote, '/media', ''];
    }

    #[DataProvider('ruleTable')]
    public function testTheRuleTable(string $access, string $method, string $client, string $path, string $expectedCode): void
    {
        $_SERVER['REMOTE_ADDR'] = $client;

        // An API row is a script with its token, so it sends the Bearer header.
        $headers = str_starts_with($path, '/api/v1/') ? ['Authorization' => 'Bearer tbr_x'] : [];
        $decision = $this->guard($access, $method)->guard(new Request('GET', $path, [], $headers));

        self::assertSame($expectedCode === '', $decision->allowed);
        self::assertSame($expectedCode, $decision->code);
    }

    /** A remote browser on the API brings no token, so it is a remote browser like any other. */
    public function testARemoteBrowserOnTheApiNeedsThePassword(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';

        self::assertFalse($this->guard('anywhere', 'none')->guard(new Request('GET', '/api/v1/tasks'))->allowed);
    }

    /** No path is exempt, the login page and the uptime probe included. */
    public function testLocalOnlyRefusesEveryPublicRoute(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        $guard = $this->guard('local_only', 'forms');

        foreach (['/login', '/api/health', '/migration-status', '/api/v1/system/status', '/hooks/triggers/12'] as $path) {
            self::assertFalse($guard->guard(new Request('GET', $path))->allowed, $path);
        }
    }

    /** Anywhere with no password keeps the login page closed, because it has nothing to check. */
    public function testAnywhereWithoutAPasswordRefusesTheLoginPage(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';

        $decision = $this->guard('anywhere', 'none')->guard(new Request('GET', '/login'));

        self::assertSame(NetworkAccessDecision::REMOTE_ACCESS_NEEDS_PASSWORD, $decision->code);
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function allowedNetworks(): iterable
    {
        yield 'a Tailscale address inside the Tailscale block' => ['100.101.102.103', '100.64.0.0/10', true];
        yield 'a global IPv6 address inside its prefix'          => ['2001:db8:1::42', '2001:db8:1::/64', true];
        yield 'a bare address entry'                             => ['198.51.100.7', '198.51.100.7', true];
        yield 'an address outside every entry'                   => ['203.0.113.9', '100.64.0.0/10, 2001:db8:1::/64', false];
        yield 'a malformed entry matches nothing'                => ['203.0.113.9', 'not-a-cidr, 203.0.113.0/99', false];
        yield 'Tailscale is not local without the entry'         => ['100.101.102.103', '', false];
        yield 'a hand-edited IPv4 catch-all matches nothing'     => ['203.0.113.9', '0.0.0.0/0', false];
        yield 'a hand-edited IPv6 catch-all matches nothing'     => ['2001:db8:1::42', '::/0', false];
        yield 'a catch-all beside a real entry keeps the entry'  => ['100.101.102.103', '0.0.0.0/0, 100.64.0.0/10', true];
    }

    #[DataProvider('allowedNetworks')]
    public function testAnAllowedNetworkCountsAsLocalForTheGate(string $client, string $allowed, bool $served): void
    {
        $_SERVER['REMOTE_ADDR'] = $client;

        $decision = $this->guard('local_only', 'none', $allowed)->guard(new Request('GET', '/media'));

        self::assertSame($served, $decision->allowed);
    }

    /** An IPv4-mapped peer, as a dual-stack listener reports it, is classified by its IPv4 rules. */
    public function testAnIpv4MappedLanPeerIsLocal(): void
    {
        $_SERVER['REMOTE_ADDR'] = '::ffff:192.168.1.4';

        self::assertTrue($this->guard('local_only', 'none')->guard(new Request('GET', '/media'))->allowed);
    }

    /** A link-local peer as FrankenPHP reports it on Windows, with a zone holding a space. */
    public function testALinkLocalPeerWithAZoneIsLocal(): void
    {
        $_SERVER['REMOTE_ADDR'] = 'fe80::b42f:804e:4b5c:690c%Ethernet 3';

        self::assertTrue($this->guard('local_only', 'none')->guard(new Request('GET', '/media'))->allowed);
    }

    /** No peer address at all is not local, because an unknown answer has to mean no. */
    public function testAMissingPeerIsRefused(): void
    {
        self::assertFalse($this->guard('local_only', 'none')->guard(new Request('GET', '/media'))->allowed);
    }

    /** @return iterable<string, array{string, string}> */
    public static function forwardedHeaders(): iterable
    {
        yield 'X-Forwarded-For' => ['HTTP_X_FORWARDED_FOR', '8.8.8.8'];
        yield 'X-Real-IP'       => ['HTTP_X_REAL_IP', '8.8.8.8'];
        yield 'Forwarded'       => ['HTTP_FORWARDED', 'for=8.8.8.8'];
    }

    /**
     * A LAN peer that forwards for someone and is not a trusted proxy is remote.
     *
     * A reverse proxy added without listing it refuses outside visitors rather than serving
     * them as local. The same holds for a LAN client forging the header.
     */
    #[DataProvider('forwardedHeaders')]
    public function testAForwardedRequestFromAnUntrustedLanPeerIsRemote(string $header, string $value): void
    {
        $_SERVER['REMOTE_ADDR'] = '192.168.1.20';
        $_SERVER[$header] = $value;

        $decision = $this->guard('local_only', 'none')->guard(new Request('GET', '/media'));

        self::assertSame(NetworkAccessDecision::REMOTE_ACCESS_REFUSED, $decision->code);
    }

    /** A forged loopback header from a LAN peer is the attack, and it is remote too. */
    public function testAForgedLoopbackHeaderFromALanPeerIsRemote(): void
    {
        $_SERVER['REMOTE_ADDR'] = '192.168.1.20';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '127.0.0.1';

        self::assertFalse($this->guard('local_only', 'none')->guard(new Request('GET', '/media'))->allowed);
    }

    /** A forwarded request from an untrusted peer stays remote inside an allowed network. */
    public function testAnAllowedNetworkDoesNotExemptAnUntrustedForwarder(): void
    {
        $_SERVER['REMOTE_ADDR'] = '100.101.102.103';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '8.8.8.8';

        self::assertFalse($this->guard('local_only', 'none', '100.64.0.0/10')->guard(new Request('GET', '/media'))->allowed);
    }

    /** A trusted proxy reporting a LAN client is local, and one reporting a public client is not. */
    public function testATrustedProxyReportsTheRealClient(): void
    {
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '192.168.1.20';
        self::assertTrue($this->guard('local_only', 'none', '', '127.0.0.0/8')->guard(new Request('GET', '/media'))->allowed);

        $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9';
        self::assertFalse($this->guard('local_only', 'none', '', '127.0.0.0/8')->guard(new Request('GET', '/media'))->allowed);
    }

    /** An unparseable setting reads as the registry default, so a typo cannot widen access. */
    public function testAnUnknownNetworkAccessValueIsLocalOnly(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';

        $decision = $this->guard('everywhere', 'forms')->guard(new Request('GET', '/media'));

        self::assertSame(NetworkAccessDecision::REMOTE_ACCESS_REFUSED, $decision->code);
    }

    /** A refusal is logged at Debug and names the code. */
    public function testARefusalIsLoggedAtDebug(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('debug')->with(self::stringContains('remote_access_refused'));
        $logger->expects(self::never())->method('warning');
        $logger->expects(self::never())->method('info');

        self::assertNotNull($this->guard('local_only', 'none', '', '', $logger)->refusalFor(new Request('GET', '/media')));
    }

    /** A served request gets no response from the guard, and no log line. */
    public function testAServedRequestGetsNoRefusal(): void
    {
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('debug');

        self::assertNull($this->guard('local_only', 'none', '', '', $logger)->refusalFor(new Request('GET', '/media')));
    }

    /** @return iterable<string, array{Request}> */
    public static function machineClients(): iterable
    {
        yield 'HTMX'                  => [new Request('GET', '/media', [], ['HX-Request' => 'true'])];
        yield 'fetch asking for JSON' => [new Request('GET', '/media', [], ['Accept' => 'application/json'])];
        yield 'the external API'      => [new Request('GET', '/api/v1/tasks')];
        yield 'the uptime probe'      => [new Request('GET', '/api/health')];
        yield 'a UI route'            => [new Request('GET', '/ui/tasks/active-cards')];
    }

    /** A machine client gets a 403 JSON body with the code that names the failed condition. */
    #[DataProvider('machineClients')]
    public function testAMachineClientGetsJsonWithTheCode(Request $request): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';

        foreach (['local_only' => NetworkAccessDecision::refuseRemote(), 'anywhere' => NetworkAccessDecision::refuseWithoutPassword()] as $access => $decision) {
            if ($access === 'anywhere' && str_starts_with($request->getPath(), '/api/v1/')) {
                continue;
            }
            $response = $this->guard($access, 'none')->refusalFor($request);

            self::assertNotNull($response);
            self::assertSame(403, $response->getStatusCode());
            $body = json_decode($response->getBody(), true);
            self::assertIsArray($body);
            self::assertSame(['ok' => false, 'error' => $decision->reason, 'code' => $decision->code], $body);
            self::assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        }
    }

    /** A page navigation gets a plain page naming the setting, its path and the key. */
    public function testAPageNavigationGetsAPlainPageNamingTheSettingAndTheKey(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';

        $response = $this->guard('local_only', 'none')->refusalFor(new Request('GET', '/'));

        self::assertNotNull($response);
        self::assertSame(403, $response->getStatusCode());
        self::assertStringStartsWith('text/html', $response->getHeaders()['Content-Type'] ?? '-');
        $body = $response->getBody();
        self::assertStringContainsString('<title>Local Network Only</title>', $body);
        self::assertStringContainsString('Network Access to Anywhere in ' . SettingsPath::Security->value, $body);
        self::assertStringContainsString('<code>security_network_access</code>', $body);
        self::assertDoesNotMatchRegularExpression('/[\x{2061}\x{2062}]/u', $body, 'The page has no stylesheet to draw a name, so it writes the words alone.');
        self::assertStringContainsString('SSH tunnel', $body);
    }

    public function testThePasswordRefusalSaysToSetAPassword(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';

        $response = $this->guard('anywhere', 'none')->refusalFor(new Request('GET', '/'));

        self::assertNotNull($response);
        self::assertStringContainsString('<title>Password Required</title>', $response->getBody());
        self::assertStringContainsString('Set a password in ' . SettingsPath::Security->value, $response->getBody());
    }

    /** No layout, no stylesheet, no script and no app name, on either page. */
    public function testThePageCarriesNothingThatNamesTheApp(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';

        foreach (['local_only', 'anywhere'] as $access) {
            $response = $this->guard($access, 'none')->refusalFor(new Request('GET', '/'));
            self::assertNotNull($response);
            $body = $response->getBody();

            self::assertStringNotContainsStringIgnoringCase(AppVersion::NAME, $body);
            foreach (['<link', '<style', '<script', '/assets/'] as $asset) {
                self::assertStringNotContainsString($asset, $body, $access);
            }
        }
    }

    /**
     * The kernel asks the gate after the hydrator, before the session and `AuthGuard`.
     *
     * A source read, because the order is the property. Below the session start a refused
     * request carries a cookie that names the app, and above the hydrator it reads a policy
     * one save old.
     */
    public function testTheKernelAsksTheGateBeforeTheSessionAndAuthGuard(): void
    {
        $dispatch = self::methodBody('dispatchRequest');
        $positions = [];
        foreach (['hydrate($config)', 'NetworkAccessGuard', 'ensureSessionStarted()', 'AuthGuard::class'] as $needle) {
            $position = strpos($dispatch, $needle === 'NetworkAccessGuard' ? '$networkRefusal = $this->refuseOutsideTheNetwork(' : $needle);
            self::assertIsInt($position, 'WebKernel::dispatchRequest() no longer contains ' . $needle);
            $positions[] = $position;
        }

        $sorted = $positions;
        sort($sorted);
        self::assertSame($sorted, $positions, 'The hydrator, the network gate, the session and AuthGuard run in that order.');
        self::assertStringNotContainsString('ensureSessionStarted()', self::methodBody('handle'));
        self::assertStringContainsString('NetworkAccessGuard::class', self::methodBody('refuseOutsideTheNetwork'));
    }

    /**
     * The save check asks the rule about values not saved yet, so each case is one a save could
     * create for the browser making it. The stored policy is the opposite of each case.
     *
     * @return iterable<string, array{string, string, bool, string, string}>
     */
    public static function unsavedPolicyTable(): iterable
    {
        $refused = NetworkAccessDecision::REMOTE_ACCESS_REFUSED;
        $needsPassword = NetworkAccessDecision::REMOTE_ACCESS_NEEDS_PASSWORD;

        yield 'a remote saver choosing local only'             => ['203.0.113.9', 'local_only', true, '', $refused];
        yield 'a remote saver turning the password off'        => ['203.0.113.9', 'anywhere', false, '', $needsPassword];
        yield 'a remote saver keeping anywhere and a password' => ['203.0.113.9', 'anywhere', true, '', ''];
        yield 'a Tailscale saver inside the allowed network'   => ['100.101.1.2', 'local_only', false, '100.64.0.0/10', ''];
        yield 'a Tailscale saver removing its own network'     => ['100.101.1.2', 'local_only', false, '', $refused];
        yield 'a local saver choosing local only'              => ['192.168.1.20', 'local_only', false, '', ''];
    }

    #[DataProvider('unsavedPolicyTable')]
    public function testDecidesUnderUnsavedValues(
        string $client,
        string $access,
        bool   $passwordSet,
        string $allowedNetworks,
        string $expectedCode,
    ): void {
        $_SERVER['REMOTE_ADDR'] = $client;
        $guard = $this->guard($access === 'anywhere' ? 'local_only' : 'anywhere', $passwordSet ? 'none' : 'forms', '100.64.0.0/10');

        $decision = $guard->decideUnder(
            new Request('POST', '/settings/security/save'),
            NetworkAccess::from($access),
            $passwordSet,
            [],
            IpRange::parseList($allowedNetworks),
        );

        self::assertSame($expectedCode, $decision->code);
    }

    /** A saver behind a proxy becomes the proxy's relayed client once the proxy leaves the list. */
    public function testDecidesUnderTheSubmittedTrustedProxies(): void
    {
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9';
        $guard = $this->guard('anywhere', 'forms', '', '127.0.0.1');
        $request = new Request('POST', '/settings/security/save');

        self::assertTrue($guard->decideUnder($request, NetworkAccess::Anywhere, true, ['127.0.0.1'], [])->allowed);
        self::assertSame(
            NetworkAccessDecision::REMOTE_ACCESS_REFUSED,
            $guard->decideUnder($request, NetworkAccess::LocalOnly, true, ['127.0.0.1'], [])->code,
        );
        self::assertSame(
            NetworkAccessDecision::REMOTE_ACCESS_NEEDS_PASSWORD,
            $guard->decideUnder($request, NetworkAccess::Anywhere, false, [], [])->code,
        );
        self::assertTrue($guard->decideUnder($request, NetworkAccess::Anywhere, true, [], [])->allowed);
    }

    /** A settings import asks with the rules as config.json spells them and reads a sentence back. */
    public function testRefusalUnderReadsStoredSpellings(): void
    {
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9';
        $guard = $this->guard('anywhere', 'forms');
        $request = new Request('POST', '/partials/settings/import');

        self::assertNull($guard->refusalUnder($request, 'forms', 'anywhere', '127.0.0.1', ''));
        self::assertSame(
            'This server accepts connections from its local network only.',
            $guard->refusalUnder($request, 'forms', 'local_only', '127.0.0.1', ''),
        );
        self::assertSame(
            'This server accepts connections from outside its local network only while a password is set.',
            $guard->refusalUnder($request, 'none', 'anywhere', '127.0.0.1', ''),
        );
        self::assertNull($guard->refusalUnder($request, 'forms', 'local_only', '127.0.0.1', '203.0.113.0/24'));
    }

    /** The guard records a local proxy nobody listed, and records nothing for a plain request. */
    public function testRecordsALocalPeerThatRelaysWithoutBeingTrusted(): void
    {
        $_SERVER['REMOTE_ADDR'] = '172.18.0.5';
        $this->guard('local_only', 'none')->refusalFor(new Request('GET', '/'));
        self::assertNull($this->sighting()->peerSeenByThisProcess());

        $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9';
        $this->guard('local_only', 'none')->refusalFor(new Request('GET', '/'));
        self::assertSame('172.18.0.5', $this->sighting()->peerSeenByThisProcess());
    }

    /** A served visitor from outside reached over plain HTTP is recorded by address. */
    public function testRecordsAServedOutsideVisitorOverPlainHttp(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';

        self::assertNull($this->guard('anywhere', 'forms')->refusalFor(new Request('GET', '/login')));
        self::assertSame('203.0.113.9', $this->plainHttpSighting()->addressSeenByThisProcess());
    }

    /**
     * Each case is a request that must leave no plain HTTP sighting: refused, local, allowed,
     * on a tailnet, encrypted directly or through a trusted proxy.
     *
     * @return iterable<string, array{array<string, string>, string, string}>
     */
    public static function quietRequests(): iterable
    {
        yield 'refused outside visitor' => [['REMOTE_ADDR' => '203.0.113.9'], 'local_only', ''];
        yield 'LAN visitor' => [['REMOTE_ADDR' => '192.168.1.20'], 'anywhere', ''];
        yield 'allowed network' => [['REMOTE_ADDR' => '198.51.100.7'], 'anywhere', '198.51.100.0/24'];
        yield 'tailnet visitor' => [['REMOTE_ADDR' => '100.101.102.103'], 'anywhere', ''];
        yield 'direct TLS' => [['REMOTE_ADDR' => '203.0.113.9', 'HTTPS' => 'on'], 'anywhere', ''];
        yield 'trusted proxy with TLS' => [
            ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9', 'HTTP_X_FORWARDED_PROTO' => 'https'],
            'anywhere',
            '',
        ];
    }

    /** @param array<string, string> $server */
    #[DataProvider('quietRequests')]
    public function testLeavesNoPlainHttpSighting(array $server, string $access, string $allowedNetworks): void
    {
        foreach ($server as $key => $value) {
            $_SERVER[$key] = $value;
        }

        $this->guard($access, 'forms', $allowedNetworks, '127.0.0.1')->refusalFor(new Request('GET', '/login'));

        self::assertNull($this->plainHttpSighting()->addressSeenByThisProcess());
    }

    /** A visitor relayed by a trusted proxy over plain HTTP is recorded by its own address. */
    public function testRecordsTheRealClientBehindATrustedPlainHttpProxy(): void
    {
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9';

        $this->guard('anywhere', 'forms', '', '127.0.0.1')->refusalFor(new Request('GET', '/login'));

        self::assertSame('203.0.113.9', $this->plainHttpSighting()->addressSeenByThisProcess());
    }

    /** A served loopback visit that asks for another machine's name or port is recorded, and an own one is not. */
    public function testRecordsALoopbackVisitThatAsksForAnotherHost(): void
    {
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $config = $this->config('local_only', 'none', '', '');
        $config->method('fileSettingInt')->willReturn(7676);
        $sighting = new LoopbackRelaySighting($this->plainHttpPath . '.loopback', '4242');
        $guard = new NetworkAccessGuard(
            new AuthPolicyFactory($config),
            $config,
            new PublicRouteRegistry(),
            $this->sighting(),
            self::createStub(LoggerInterface::class),
            $this->plainHttpSighting(),
            new LoopbackRelay(new ThisMachineNames(new SettableMonotonicClock(), static fn(): array => ['debian13']), $config, false),
            $sighting,
        );

        self::assertNull($guard->refusalFor(new Request('GET', '/', [], ['host' => 'debian13:7676'])));
        self::assertNull($sighting->hostSeenByThisProcess());

        self::assertNull($guard->refusalFor(new Request('GET', '/', [], ['host' => '192.168.1.56:8090'])));
        self::assertSame('192.168.1.56:8090', $sighting->hostSeenByThisProcess());
    }

    /** The source of one `WebKernel` method. */
    private static function methodBody(string $method): string
    {
        $reflection = new \ReflectionMethod(\App\Web\WebKernel::class, $method);
        $lines = file((string) $reflection->getFileName());
        self::assertIsArray($lines);

        return implode('', array_slice(
            $lines,
            $reflection->getStartLine() - 1,
            $reflection->getEndLine() - $reflection->getStartLine() + 1,
        ));
    }

    private function guard(
        string           $access,
        string           $method,
        string           $allowedNetworks = '',
        string           $trustedProxies = '',
        ?LoggerInterface $logger = null,
    ): NetworkAccessGuard {
        $config = $this->config($access, $method, $allowedNetworks, $trustedProxies);

        return new NetworkAccessGuard(
            new AuthPolicyFactory($config),
            $config,
            new PublicRouteRegistry(),
            $this->sighting(),
            $logger ?? self::createStub(LoggerInterface::class),
            $this->plainHttpSighting(),
            new LoopbackRelay(new ThisMachineNames(new SettableMonotonicClock(), static fn(): array => []), $config, true),
            new LoopbackRelaySighting($this->plainHttpPath . '.loopback', '4242'),
        );
    }

    private function plainHttpSighting(): PlainHttpVisitorSighting
    {
        return new PlainHttpVisitorSighting($this->plainHttpPath, '4242');
    }

    private function sighting(): UntrustedProxySighting
    {
        return new UntrustedProxySighting($this->sightingPath, '4242');
    }

    private function config(string $access, string $method, string $allowedNetworks, string $trustedProxies): Config&Stub
    {
        $config = self::createStub(Config::class);
        $config->method('getSecurityNetworkAccess')->willReturn($access);
        $config->method('getSecurityAllowedNetworks')->willReturn($allowedNetworks);
        $config->method('getSecurityAuthenticationMethod')->willReturn($method);
        $config->method('getSecurityAuthenticationRequired')->willReturn('enabled');
        $config->method('getSecurityTrustedProxies')->willReturn($trustedProxies);
        $config->method('settingInt')->willReturn(0);

        return $config;
    }
}

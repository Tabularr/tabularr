<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Config\AppDataRoot;
use App\Config\Deployment\ClaimCodeFile;
use App\Config\Deployment\ClaimCodeSwitch;
use App\Config\Loading\ConfigDocumentLoader;
use App\Connections\Registry\ConnectionProperty;
use App\Core\Background\BackgroundSupervisor;
use App\Core\Database\SqliteConnection;
use App\Core\Files\PrivateDataFile;
use App\Core\Logging\BootError;
use App\Kernel\Bootstrap;
use App\Web\Http\Request;
use App\Web\Http\RequestBody;
use App\Web\Http\Response;
use App\Web\PlexProvider\PlexProviderActivity;
use App\Web\PlexProvider\PlexProviderGate;
use App\Web\PlexProvider\PlexProviderKeyFile;
use App\Web\Security\CommonPasswords;
use App\Web\Security\PasswordHasher;
use App\Web\WebKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\Library\ConfigJsonLibraries;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The Tabularr Metadata Provider's address through the real kernel, on a fresh data root.
 *
 * Every refusal is compared with the answer of a path no route has, sent the same way, because an
 * address that is off or wrong must say nothing the app does not say of any path. An address that
 * was replaced is answered 404 by the provider's gate instead, because Plex keeps asking it until
 * it is given the new one, and each request would otherwise meet the sign-in or CSRF check.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class KernelPlexProviderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string LAN = '192.168.1.20';
    private const string REMOTE = '203.0.113.9';

    private string $root;

    private string $savePathBefore = '';

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('kernel-plex-provider');
        foreach (['log', 'db'] as $directory) {
            mkdir($this->root . '/' . $directory);
        }
        putenv('TABULARR_DB_PATH');
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        // A served request launches the background runner, which would inherit the pipe
        // this separate process reports through and hold the run open.
        putenv(BackgroundSupervisor::DISABLED_ENV . '=1');
        AppDataRoot::resetForTests();
        BootError::setStderrSink(static function (string $line): void {});
        unset($_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_X_REAL_IP'], $_SERVER['HTTP_FORWARDED']);
        $savePath = ini_get('session.save_path');
        $this->savePathBefore = $savePath === false ? '' : $savePath;
        ini_set('session.save_path', '');
        $_SERVER['REMOTE_ADDR'] = self::LAN;
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        BootError::setStderrSink(null);
        ini_set('session.save_path', $this->savePathBefore);
        putenv(BackgroundSupervisor::DISABLED_ENV);
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();
    }

    public function testTheAddressAnswersPlexWithoutASession(): void
    {
        $kernel = $this->boot(['security_authentication_method' => 'forms'], true);
        $response = $kernel->handle($this->request('GET', $this->path()));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringStartsWith('application/json', $response->getHeaders()['Content-Type'] ?? '');
        self::assertStringContainsString('"MediaProvider"', $response->getBody());
        self::assertSame([], $this->sessionFiles());

        $match = $kernel->handle($this->request('POST', $this->path() . '/library/metadata/matches', ['type' => 2, 'filename' => 'A/B/c.mkv']));
        self::assertSame(200, $match->getStatusCode(), 'A POST needs no CSRF token.');
        self::assertStringContainsString('"Metadata":[]', $match->getBody());
        self::assertSame([], $this->sessionFiles());
    }

    /** @return iterable<string, array{string}> */
    public static function addressesNobodyOpens(): iterable
    {
        yield 'the switch off' => ['off'];
        yield 'another secret part' => ['wrong'];
        yield 'a secret part one character short' => ['short'];
        yield 'no secret part' => ['empty'];
        yield 'no key' => ['no key'];
        yield 'a key that cannot be read' => ['broken key'];
        yield 'an unclaimed install' => ['unclaimed'];
    }

    #[DataProvider('addressesNobodyOpens')]
    public function testAnyOtherAddressIsAnsweredAsAPathThatDoesNotExist(string $case): void
    {
        $kernel = $this->boot(['security_authentication_method' => 'forms', PlexProviderGate::SETTING => $case !== 'off'], true);
        $path = $this->refusedPath($case);

        foreach (['GET', 'POST'] as $method) {
            foreach ([['Accept' => 'application/json'], ['Accept' => 'text/html'], ['HX-Request' => 'true'], ['Accept' => 'application/json', 'X-Plex-Client-Identifier' => 'attic']] as $headers) {
                self::assertSame(
                    $this->shape($kernel->handle(new Request($method, '/no-such-path/abc/library', [], $headers))),
                    $this->shape($kernel->handle(new Request($method, $path, [], $headers))),
                    $method . ' ' . json_encode($headers),
                );
                $this->dropSession();
            }
        }
        self::assertSame([], $this->sessionFiles());
    }

    #[DataProvider('addressesNobodyOpens')]
    public function testSoItIsWhereNobodySignsIn(string $case): void
    {
        $kernel = $this->boot([PlexProviderGate::SETTING => $case !== 'off']);
        $path = $this->refusedPath($case);

        foreach (['GET', 'POST'] as $method) {
            foreach ([['Accept' => 'application/json'], ['Accept' => 'text/html']] as $headers) {
                self::assertSame(
                    $this->shape($kernel->handle(new Request($method, '/no-such-path/abc/library', [], $headers))),
                    $this->shape($kernel->handle(new Request($method, $path, [], $headers))),
                    $method . ' ' . json_encode($headers),
                );
                $this->dropSession();
            }
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function signIn(): iterable
    {
        yield 'sign-in off' => [false];
        yield 'sign-in on' => [true];
    }

    /**
     * Plex keeps asking an address that was replaced until Add to Plex gives it the new one. Each
     * request gets the 404 the provider gives a path it does not have, before the sign-in check and
     * the CSRF check, so none of them writes a warning line or starts a session, and the server is
     * still named on the page as one that asks the old address.
     */
    #[DataProvider('signIn')]
    public function testAReplacedAddressIsAnsweredNotFoundAndWritesNoWarning(bool $signIn): void
    {
        $kernel = $this->boot($signIn ? ['security_authentication_method' => 'forms'] : [], $signIn);
        $path = $this->path();
        $this->replaceAddress();

        foreach (['GET', 'POST'] as $method) {
            foreach ([['Accept' => 'application/json'], ['Accept' => 'text/html'], ['HX-Request' => 'true']] as $headers) {
                $response = $kernel->handle(new Request($method, $path . '/library/metadata/matches', [], $headers + ['X-Plex-Client-Identifier' => 'attic', 'X-Plex-Device-Name' => 'Attic']));
                self::assertSame([404, '{"error":"Not found."}', 'no-store'], [$response->getStatusCode(), $response->getBody(), $response->getHeaders()['Cache-Control'] ?? ''], $method . ' ' . json_encode($headers));
                $this->dropSession();
            }
        }
        self::assertSame([], $this->sessionFiles());
        self::assertSame([], $this->warnings());
        self::assertGreaterThan(0, (new PlexProviderActivity($this->root . '/runtime/' . PlexProviderActivity::FILE_NAME))->servers()[0]['former']);
    }

    /** The 404 comes after the network gate and the host names, so an address that was replaced passes neither. */
    public function testAReplacedAddressMeetsTheNetworkGateAndTheHostNamesFirst(): void
    {
        $kernel = $this->boot([]);
        $path = $this->path();
        $this->replaceAddress();
        $plex = ['X-Plex-Client-Identifier' => 'attic', 'X-Plex-Device-Name' => 'Attic'];
        $_SERVER['REMOTE_ADDR'] = self::REMOTE;
        $outside = $kernel->handle($this->request('POST', $path . '/library/metadata/matches', [], $plex));
        $other = $kernel->handle($this->request('POST', '/no-such-path/abc/library', [], $plex));
        $_SERVER['REMOTE_ADDR'] = self::LAN;
        self::assertSame($this->shape($other), $this->shape($outside));
        self::assertSame(403, $outside->getStatusCode());

        $named = ['Host' => 'somewhere.example.org'];
        self::assertSame(
            $this->shape($kernel->handle($this->request('GET', '/no-such-path/abc/library', [], $named + $plex))),
            $this->shape($kernel->handle($this->request('GET', $path . '/library/metadata/matches', [], $named + $plex))),
        );
        self::assertSame(
            [],
            array_filter((new PlexProviderActivity($this->root . '/runtime/' . PlexProviderActivity::FILE_NAME))->servers(), static fn(array $server): bool => $server['former'] > 0),
            'a request the network gate or the host names refused notes no former address in Last Asked',
        );
    }

    /** Plex keeps asking a replaced address, so each request would otherwise leave a session file. */
    public function testARefusedAddressLeavesNoSessionWhereNobodySignsIn(): void
    {
        $kernel = $this->boot([]);

        self::assertSame(404, $kernel->handle($this->request('GET', '/plex-provider/wrong/library/metadata/show-1'))->getStatusCode());
        self::assertSame(404, $kernel->handle($this->request('GET', '/plex-provider'))->getStatusCode());
        self::assertSame(404, $kernel->handle($this->request('GET', '/no-such-path/wrong'))->getStatusCode());
        self::assertSame([], $this->sessionFiles());
    }

    public function testOnlyAGetAndAPostAreAnswered(): void
    {
        $kernel = $this->boot(['security_authentication_method' => 'forms'], true);
        foreach (['HEAD', 'PUT', 'DELETE', 'PATCH', 'OPTIONS', 'PROPFIND'] as $method) {
            self::assertSame(
                $this->shape($kernel->handle($this->request($method, '/no-such-path/abc'))),
                $this->shape($kernel->handle($this->request($method, $this->path()))),
                $method,
            );
            $this->dropSession();
        }
    }

    public function testAClientOutsideTheNetworkIsRefusedWithTheAddressToo(): void
    {
        $kernel = $this->boot([]);
        $_SERVER['REMOTE_ADDR'] = self::REMOTE;

        self::assertSame(403, $kernel->handle($this->request('GET', $this->path()))->getStatusCode());
        self::assertSame([], $this->sessionFiles());
    }

    public function testAnywhereNeedsAPasswordForTheAddressToo(): void
    {
        $kernel = $this->boot(['security_network_access' => 'anywhere']);
        $_SERVER['REMOTE_ADDR'] = self::REMOTE;
        self::assertSame(403, $kernel->handle($this->request('GET', $this->path()))->getStatusCode());
    }

    public function testAnywhereWithAPasswordServesTheAddress(): void
    {
        $kernel = $this->boot(['security_network_access' => 'anywhere', 'security_authentication_method' => 'forms'], true);
        $_SERVER['REMOTE_ADDR'] = self::REMOTE;

        self::assertSame(200, $kernel->handle($this->request('GET', $this->path()))->getStatusCode());
        self::assertSame(401, $kernel->handle($this->request('GET', '/plex-provider/wrong'))->getStatusCode());
    }

    public function testAProxyNobodyListedIsRefusedAndAListedOneCarriesItsClient(): void
    {
        $kernel = $this->boot([]);
        $_SERVER['HTTP_X_FORWARDED_FOR'] = self::LAN;
        self::assertSame(403, $kernel->handle($this->request('GET', $this->path()))->getStatusCode(), 'An unlisted proxy.');
    }

    public function testAListedProxyCarriesItsClient(): void
    {
        $kernel = $this->boot(['security_trusted_proxies' => '192.168.1.0/24']);
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '10.0.0.8';
        self::assertSame(200, $kernel->handle($this->request('GET', $this->path()))->getStatusCode());

        $_SERVER['HTTP_X_FORWARDED_FOR'] = self::REMOTE;
        self::assertSame(403, $kernel->handle($this->request('GET', $this->path()))->getStatusCode(), 'The client behind it is outside the network.');
    }

    /**
     * A request from the address of a Plex connection uses that connection's allowance, so it is
     * answered while every other caller's allowance is used up, and its row in Recent Requests names
     * the connection. A request from any other address, which may name the Plex's own id, is another
     * caller's and is refused.
     */
    public function testAConnectedPlexIsAnsweredWhileOtherCallersAreRefused(): void
    {
        $kernel = $this->boot([], connections: ['attic-plex' => [
            'name' => 'Attic', 'type' => 'plex', 'enabled' => true, 'address' => self::LAN, 'port' => 32400, 'ssl' => false,
            'base_url' => '', 'api_key' => 'made-up-token', 'web_url' => '',
        ]]);
        file_put_contents($this->root . '/runtime/' . PlexProviderActivity::FILE_NAME, (string) json_encode(['left' => 0.0, 'at' => microtime(true) + 3600]));
        $plex = ['X-Plex-Client-Identifier' => 'attic', 'X-Plex-Device-Name' => 'Attic'];

        $_SERVER['REMOTE_ADDR'] = '192.168.1.30';
        self::assertSame(429, $kernel->handle($this->request('GET', $this->path(), [], $plex))->getStatusCode(), 'Another address that claims the Plex.');
        $_SERVER['REMOTE_ADDR'] = self::LAN;
        self::assertSame(200, $kernel->handle($this->request('GET', $this->path(), [], $plex))->getStatusCode());

        $runtime = new SqliteConnection($this->root . '/db/runtime.db');
        $rows = [];
        $result = $runtime->query('SELECT connection_key, outcome FROM mediaserver_provider_requests ORDER BY id');
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }
        $runtime->close();
        self::assertSame([['connection_key' => '', 'outcome' => 'rate_limited'], ['connection_key' => 'attic-plex', 'outcome' => 'answered']], $rows);
    }

    /**
     * Two Plex servers on one machine have one address. A request from it that gives the second
     * server's ID is the second connection's, so its row in Recent Requests names that connection,
     * and it is answered from that connection's allowance while the first one's is used up.
     */
    public function testTwoConnectedPlexServersAtOneAddressKeepTheirOwnRowsAndAllowances(): void
    {
        $plex = static fn(string $name, int $port): array => [
            'name' => $name, 'type' => 'plex', 'enabled' => true, 'address' => self::LAN, 'port' => $port, 'ssl' => false,
            'base_url' => '', 'api_key' => 'made-up-token', 'web_url' => '',
        ];
        $kernel = $this->boot([], connections: ['main-plex' => $plex('Main', 32400), 'music-plex' => $plex('Music', 32401)]);
        $database = new SqliteConnection($this->root . '/db/tabularr.db');
        foreach (['main-plex' => 'mainserverid', 'music-plex' => 'musicserverid'] as $key => $serverId) {
            $update = $database->prepare('UPDATE connections SET properties_json = json_object(:name, :id) WHERE config_key = :key');
            self::assertNotFalse($update);
            $update->bindValue(':name', ConnectionProperty::PlexMachineIdentifier->value, SQLITE3_TEXT);
            $update->bindValue(':id', $serverId, SQLITE3_TEXT);
            $update->bindValue(':key', $key, SQLITE3_TEXT);
            self::assertNotFalse($update->execute());
            self::assertSame(1, $database->changes(), 'The connection ' . $key . ' is in the database.');
        }
        $database->close();
        $_SERVER['REMOTE_ADDR'] = self::LAN;
        $main = ['X-Plex-Client-Identifier' => 'mainserverid', 'X-Plex-Device-Name' => 'Main'];
        $music = ['X-Plex-Client-Identifier' => 'musicserverid', 'X-Plex-Device-Name' => 'Music'];

        self::assertSame(200, $kernel->handle($this->request('GET', $this->path(), [], $main))->getStatusCode());
        // The first connection's allowance is used up, and every other caller's with it.
        $activity = $this->root . '/runtime/' . PlexProviderActivity::FILE_NAME;
        $kept = json_decode((string) file_get_contents($activity), true);
        self::assertIsArray($kept);
        self::assertIsArray($kept['callers'] ?? null);
        self::assertSame(['main-plex'], array_keys($kept['callers']), 'The allowance is kept by the connection that asked.');
        $kept['callers']['main-plex'] = ['left' => 0.0, 'at' => microtime(true) + 3600];
        $kept = ['left' => 0.0, 'at' => microtime(true) + 3600] + $kept;
        file_put_contents($activity, (string) json_encode($kept));

        self::assertSame(429, $kernel->handle($this->request('GET', $this->path(), [], $main))->getStatusCode());
        self::assertSame(200, $kernel->handle($this->request('GET', $this->path(), [], $music))->getStatusCode());

        $runtime = new SqliteConnection($this->root . '/db/runtime.db');
        $rows = [];
        $result = $runtime->query('SELECT connection_key, outcome FROM mediaserver_provider_requests ORDER BY id');
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }
        $runtime->close();
        self::assertSame([
            ['connection_key' => 'main-plex', 'outcome' => 'answered'],
            ['connection_key' => 'main-plex', 'outcome' => 'rate_limited'],
            ['connection_key' => 'music-plex', 'outcome' => 'answered'],
        ], $rows);
    }

    /** The secret part is a proof no page under a borrowed name can give, as a token is. */
    public function testAnUnknownHostNameIsServedWithTheSecretPartAloneAndNotLearned(): void
    {
        $kernel = $this->boot([]);

        self::assertSame(200, $kernel->handle($this->request('GET', $this->path(), [], ['Host' => 'tabularr.example.org:7676']))->getStatusCode());
        self::assertSame(403, $kernel->handle($this->request('GET', '/plex-provider/wrong', [], ['Host' => 'tabularr.example.org:7676']))->getStatusCode());
        self::assertStringNotContainsString('tabularr.example.org', (string) file_get_contents($this->root . '/config.json'));
    }

    public function testALargeBodyIsRefusedUndecoded(): void
    {
        $kernel = $this->boot(['security_authentication_method' => 'forms'], true);
        foreach ([20_000, 70_000, 9_000_000] as $bytes) {
            $request = new Request('POST', $this->path() . '/library/metadata/matches', [], ['Accept' => 'application/json'], RequestBody::undecoded('{"filename":"' . str_repeat('x', $bytes) . '"}', 'application/json'));

            self::assertSame(413, $kernel->handle($request)->getStatusCode(), (string) $bytes);
        }
    }

    /**
     * The secret part is in no file the app writes but its own, whatever was asked and refused, with
     * the log at its most talkative.
     */
    public function testTheSecretPartIsInNoFileButItsOwn(): void
    {
        $kernel = $this->boot(['security_authentication_method' => 'forms', 'minimum_log_level' => 'debug'], true);
        $path = $this->path();
        $secret = substr($path, strlen('/plex-provider/'));

        foreach (['GET', 'POST', 'PUT', 'HEAD'] as $method) {
            $kernel->handle($this->request($method, $path . '/library/metadata/matches', ['type' => 2, 'filename' => 'A/B/c.mkv']));
            $kernel->handle($this->request($method, $path . 'x'));
            $kernel->handle($this->request($method, $path, [], ['Host' => 'somewhere.example.org']));
            $kernel->handle(new Request($method, $path, [], ['Accept' => 'text/html', 'Sec-Fetch-Site' => 'cross-site', 'Origin' => 'http://evil.example.org']));
            $this->dropSession();
        }
        $_SERVER['REMOTE_ADDR'] = self::REMOTE;
        $kernel->handle($this->request('GET', $path));
        $_SERVER['REMOTE_ADDR'] = self::LAN;
        $this->replaceAddress();
        $refused = $kernel->handle(new Request('GET', $path, [], ['Accept' => 'text/html']));
        self::assertStringNotContainsString($secret, $refused->getBody() . json_encode($refused->getHeaders()));
        $kernel->handle($this->request('GET', $path, [], ['X-Plex-Client-Identifier' => 'attic', 'X-Plex-Device-Name' => 'Attic']));

        $found = [];
        $read = 0;
        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $read++;
            if ($file->isFile() && str_contains((string) file_get_contents($file->getPathname()), $secret)) {
                $found[] = $file->getPathname();
            }
        }
        self::assertSame([], $found, 'Replaced, so even its own file holds the hash alone.');
        self::assertGreaterThan(5, $read);
        $log = implode('', array_map(static fn(string $name): string => (string) file_get_contents($name), glob($this->root . '/log/*.log') ?: []));
        self::assertStringContainsString('/plex-provider', $log, 'A refusal names the path.');
        self::assertSame('Attic', (new PlexProviderActivity($this->root . '/runtime/' . PlexProviderActivity::FILE_NAME))->servers()[0]['name']);
    }

    /**
     * @param array<string, bool|string> $global
     * @param array<string, array<string, mixed>> $connections
     */
    private function boot(array $global, bool $withAccount = false, array $connections = []): WebKernel
    {
        $this->writeConfig($global + [PlexProviderGate::SETTING => true], $connections);
        self::assertTrue($this->keyFile()->readOrMake()->isSuccess());
        $kernel = new WebKernel(new Bootstrap());
        $kernel->warmRuntimeBootstrap();
        if ($withAccount) {
            $database = new SqliteConnection($this->root . '/db/tabularr.db');
            $insert = $database->prepare(
                'INSERT INTO users (username, password_hash, session_generation, created_at, updated_at)
                      VALUES (:username, :hash, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)',
            );
            self::assertNotFalse($insert);
            $insert->bindValue(':username', 'owner', SQLITE3_TEXT);
            $insert->bindValue(':hash', (new PasswordHasher(new CommonPasswords()))->hash('correct horse battery'), SQLITE3_TEXT);
            self::assertNotFalse($insert->execute());
            $database->close();
        }

        return $kernel;
    }

    /** The address that nobody opens in a case, with the install put into that case. */
    private function refusedPath(string $case): string
    {
        $path = $this->path();
        $keyPath = $this->root . '/runtime/' . PlexProviderKeyFile::FILE_NAME;
        switch ($case) {
            case 'replaced':
                $this->replaceAddress();
                break;
            case 'no key':
                unlink($keyPath);
                break;
            case 'broken key':
                file_put_contents($keyPath, '{');
                break;
            case 'unclaimed':
                // The claim code is off by default, and this case is an install that turned it on.
                putenv(ClaimCodeSwitch::ENV_VAR . '=1');
                self::assertTrue((new ClaimCodeFile(AppDataRoot::claimCodePath()))->mint()->isSuccess());
                break;
        }

        return match ($case) {
            'wrong' => '/plex-provider/' . str_repeat('A', 43) . '/library/metadata/matches',
            'short' => substr($path, 0, -1),
            'empty' => '/plex-provider/',
            default => $path . '/library/metadata/matches',
        };
    }

    private function replaceAddress(): void
    {
        self::assertTrue($this->keyFile()->replace()->isSuccess());
    }

    private function path(): string
    {
        $key = $this->keyFile()->read();
        self::assertNotNull($key);

        return $key->path();
    }

    private function keyFile(): PlexProviderKeyFile
    {
        return new PlexProviderKeyFile($this->root . '/runtime/' . PlexProviderKeyFile::FILE_NAME, new PrivateDataFile());
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     */
    private function request(string $method, string $path, array $body = [], array $headers = []): Request
    {
        return new Request($method, $path, [], $headers + ['Accept' => 'application/json'], $body);
    }

    /**
     * What a client sees of an answer, without what differs on every request and without the path
     * the sign-in page would return to, which is the only thing a refusal says of the path.
     *
     * @return array{int, array<string, string>, string}
     */
    private function shape(Response $response): array
    {
        $headers = $response->getHeaders();
        unset($headers['Content-Security-Policy'], $headers['Content-Security-Policy-Report-Only']);
        $plain = static fn(string $text): string => (string) preg_replace(
            ['~returnUrl=[^"&]*~', '~nonce(="|-)[^"\']+~', '~(_csrf" value="|csrf-token" content="|"csrf[A-Za-z]*":")[^"]+~i', '~"?(?:nonce|requestId|csrfToken)"?\s*[:=]\s*"[^"]+"~'],
            ['returnUrl=', 'nonce', '$1', ''],
            $text,
        );

        return [$response->getStatusCode(), array_map($plain, $headers), $plain($response->getBody())];
    }

    private function dropSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        $_SESSION = [];
    }

    /** @return list<string> */
    private function warnings(): array
    {
        $lines = [];
        foreach (glob($this->root . '/log/*.log') ?: [] as $file) {
            foreach (file($file) ?: [] as $line) {
                if (preg_match('/(WARNING|ERROR)/', $line) === 1) {
                    $lines[] = $line;
                }
            }
        }

        return $lines;
    }

    /** @return list<string> */
    private function sessionFiles(): array
    {
        return glob($this->root . '/runtime/sessions/sess_*') ?: [];
    }

    /**
     * @param array<string, bool|string> $overrides
     * @param array<string, array<string, mixed>> $connections
     */
    private function writeConfig(array $overrides, array $connections = []): void
    {
        $template = (new ConfigDocumentLoader())->load(dirname(__DIR__, 3) . '/src/Config/.config.json.template');
        if ($template->isFailure()) {
            self::fail('The bundled config template is unreadable: ' . $template->getMessage());
        }
        $config = $template->getValue();
        $global = is_array($config['global_config'] ?? null) ? $config['global_config'] : [];
        $global['log_dir'] = $this->root . '/log';
        $global['db_dir'] = $this->root . '/db';
        $config['global_config'] = array_merge($global, $overrides);
        $config['libraries'] = [];
        $config['connections'] = $connections;

        file_put_contents($this->root . '/config.json', (string) json_encode($config, JSON_PRETTY_PRINT));
        // A new database imports its libraries and connections from the copy, not from config.json.
        ConfigJsonLibraries::moveIntoTheCopy($this->root . '/config.json');
    }
}

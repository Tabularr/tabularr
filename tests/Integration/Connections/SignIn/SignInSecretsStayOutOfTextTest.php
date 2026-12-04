<?php

declare(strict_types=1);

namespace Tests\Integration\Connections\SignIn;

use App\Config\Config;
use App\Connections\Jellyfin\SignIn\JellyfinFamilyApiKeys;
use App\Connections\Jellyfin\SignIn\JellyfinFamilyPasswordSignIn;
use App\Connections\Jellyfin\SignIn\JellyfinQuickConnect;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\SignIn\SignInChallenge;
use App\Connections\Registry\SignIn\SignInRequest;
use App\Core\Http\HttpClient;
use App\Core\Http\TlsVerificationPolicy;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Net\PortHolder;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\BuildsDestinationPolicy;
use Tests\Support\Http\RunsBuiltInServer;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A sign-in to Jellyfin or Emby puts its password, its session, its Quick Connect secret, and
 * the key it creates into no message and no log line, whatever the server answers.
 *
 * The server is a real one on a loopback port, `sign_in_echo_router.php`, which repeats the
 * whole request in every answer, and the client is the real {@see HttpClient}, so its own
 * debug lines are read too. Each case names how the server behaves. Every message a failure
 * carries, with its causes, and every line any class logged at any level is searched for each
 * secret as it is, URL-encoded, JSON-escaped, and in Base64.
 */
final class SignInSecretsStayOutOfTextTest extends TestCase
{
    use BuildsDestinationPolicy;
    use CreatesTemporaryDirectories;
    use RunsBuiltInServer;

    private const string STAND_INS = 'APP_STAND_IN_SERVICES';

    /** A password with every character that a careless message would escape or cut, and a plain run of letters at its end. */
    private const string PASSWORD = 'Pw-9!x"y\z&k=1 %2F<é>#frag-probeTail8c1f2e9a';
    private const string USERNAME = 'admin-of-the-probe';
    private const string SESSION = 'echo-session-7f3a9c1e5b2d4860';
    private const string KEY = 'echo-key-0a1b2c3d4e5f67890a1b2c3d';
    private const string QUICK_SECRET = 'echo-quick-secret-55aa66bb77cc';

    /** @var resource */
    private $server;

    private int $port = 0;

    private SpyLogger $logger;

    /** @var list<string> */
    private array $said = [];

    protected function setUp(): void
    {
        [$this->server, $this->port] = $this->startBuiltInServer(
            $this->createTemporaryDirectory('sign-in-echo'),
            dirname(__DIR__, 3) . '/Support/Http/sign_in_echo_router.php',
        );
        fclose($this->connect($this->port));
        @unlink($this->counter());
        putenv(self::STAND_INS . '=127.0.0.1:' . $this->port);
        $this->logger = new SpyLogger();
        $this->said = [];
    }

    protected function tearDown(): void
    {
        putenv(self::STAND_INS);
        $this->stopBuiltInServer($this->server);
        @unlink($this->counter());
        parent::tearDown();
    }

    /** @return array<string, array{string, string}> the server's behavior, then the connection type */
    public static function servers(): array
    {
        $cases = [];
        foreach (['s400', 's401', 's403', 's404', 's500', 's503', 'text', 'moved', 'admin', 'keys', 'other'] as $behavior) {
            foreach (['jellyfin', 'emby'] as $type) {
                $cases[$behavior . ' ' . $type] = [$behavior, $type];
            }
        }

        return $cases;
    }

    #[DataProvider('servers')]
    public function testAPasswordSignInSaysNoSecret(string $behavior, string $type): void
    {
        $request = $this->request($type, $behavior);
        $signIn = new JellyfinFamilyPasswordSignIn($this->http(), $this->keys());

        $session = $this->heard($signIn->signIn($request, self::USERNAME, self::PASSWORD));
        // The two behaviors that sign in prove that the requests reach the server at all.
        self::assertSame(in_array($behavior, ['admin', 'keys'], true), $session->isSuccess(), $session->getMessage());
        if ($session->isSuccess()) {
            self::assertSame(self::SESSION, $session->getValue());
            $key = $this->heard($signIn->createKey($request, self::SESSION));
            self::assertSame($behavior === 'keys', $key->isSuccess(), $key->getMessage());
            $this->hear($signIn->deleteKey($request, self::SESSION, $key->isSuccess() ? $key->getValue() : self::KEY));
            $signIn->signOut($request, self::SESSION);
        }

        $this->assertNoSecretWasSaid($behavior);
    }

    #[DataProvider('servers')]
    public function testAQuickConnectSaysNoSecret(string $behavior, string $type): void
    {
        if ($type !== 'jellyfin') {
            self::assertNotContains('emby', (new JellyfinQuickConnect($this->http(), $this->keys()))->types());

            return;
        }
        $request = $this->request($type, $behavior);
        $signIn = new JellyfinQuickConnect($this->http(), $this->keys());

        $started = $this->heard($signIn->start($request));
        $state = $started->isSuccess() && $started->getValue() instanceof SignInChallenge
            ? $started->getValue()->state
            : ['secret' => self::QUICK_SECRET];
        $this->hear($signIn->finish($request, $state));
        $this->hear($signIn->abandon($request, $state));
        $this->hear($signIn->createKey($request, self::SESSION));

        $this->assertNoSecretWasSaid($behavior);
    }

    /** A server nothing listens at, and an address a person wrote with a name and a password in it. */
    public function testAServerThatIsNotThereAndAnAddressWithAPasswordSayNoSecret(): void
    {
        $gone = new SignInRequest('jellyfin', 'http://127.0.0.1:' . $this->port . '0/s500', '', '', 'client-1', 'Tabularr', '0.1.0');
        $withPassword = new SignInRequest('emby', 'http://probe-user:' . rawurlencode(self::PASSWORD) . '@127.0.0.1:' . $this->port . '/s500', '', '', 'client-1', 'Tabularr', '0.1.0');
        $signIn = new JellyfinFamilyPasswordSignIn($this->http(), $this->keys());

        foreach ([$gone, $withPassword] as $request) {
            $this->hear($signIn->signIn($request, self::USERNAME, self::PASSWORD));
            $this->hear($signIn->createKey($request, self::SESSION));
            $signIn->signOut($request, self::SESSION);
        }

        $this->assertNoSecretWasSaid('a server that is not there');
    }

    /** The search finds a secret that is said, in each spelling, so a clean result means something. */
    public function testTheSearchFindsASecretInEverySpelling(): void
    {
        foreach (self::spellings(self::PASSWORD) as $spelling) {
            self::assertNotSame([], self::secretsIn('The server said ' . $spelling . ' back.'), $spelling);
        }
        self::assertSame([], self::secretsIn('Jellyfin did not sign in and answered HTTP 500.'));
    }

    private function assertNoSecretWasSaid(string $behavior): void
    {
        foreach ($this->logger->entries as $entry) {
            $this->said[] = implode("\n", (array) $entry['message']);
        }
        self::assertNotSame([], $this->said, 'The sign-in said and logged nothing, so nothing was searched.');
        $found = [];
        foreach ($this->said as $text) {
            foreach (self::secretsIn($text) as $secret) {
                $found[] = $secret . ' in: ' . substr($text, 0, 200);
            }
        }

        self::assertSame([], $found, 'A server that behaves as "' . $behavior . '" made the sign-in repeat a secret.');
    }

    /**
     * Keeps every message of `$result`, its causes, and what a page shows a reader of it.
     *
     * @param Result<mixed> $result
     */
    private function hear(Result $result): void
    {
        $result->log(new ResultHandler($this->logger), __METHOD__);
        $this->said[] = ReaderMessage::of($result);
        for ($cause = $result; $cause !== null; $cause = $cause->getCause()) {
            $this->said[] = $cause->getMessage();
        }
    }

    /**
     * Keeps what {@see hear()} keeps of `$result`, and hands it back for the test to read.
     *
     * @template T
     * @param Result<T> $result
     * @return Result<T>
     */
    private function heard(Result $result): Result
    {
        $this->hear($result);

        return $result;
    }

    /** @return list<string> the name of each secret `$text` holds in any spelling */
    private static function secretsIn(string $text): array
    {
        $found = [];
        foreach (['the password' => self::PASSWORD, 'the session' => self::SESSION, 'the key' => self::KEY, 'the Quick Connect secret' => self::QUICK_SECRET] as $name => $secret) {
            foreach (self::spellings($secret) as $spelling) {
                if (str_contains($text, $spelling)) {
                    $found[] = $name;
                    break;
                }
            }
        }

        return $found;
    }

    /**
     * A secret as text can hold it: as it is, URL-encoded both ways, in Base64, and its longest
     * run of letters and digits, which every way of escaping a text leaves as it is, so a secret
     * that an answer repeats inside a JSON string, escaped once or twice, is still found.
     *
     * @return list<string>
     */
    private static function spellings(string $secret): array
    {
        preg_match_all('/[A-Za-z0-9]{12,}/', $secret, $runs);
        $longest = '';
        foreach ($runs[0] as $run) {
            $longest = strlen($run) > strlen($longest) ? $run : $longest;
        }

        return array_values(array_filter([$secret, rawurlencode($secret), urlencode($secret), base64_encode($secret), $longest]));
    }

    private function request(string $type, string $behavior): SignInRequest
    {
        return new SignInRequest($type, 'http://127.0.0.1:' . $this->port . '/' . $behavior, '', '', 'client-1', 'Tabularr', '0.1.0');
    }

    private function http(): ConnectionHttp
    {
        $config = self::createStub(Config::class);
        $config->method('getSecurityCertificateValidation')->willReturn(TlsVerificationPolicy::ENABLED);

        return new ConnectionHttp(
            new HttpClient($this->logger, new TlsVerificationPolicy($config), self::destinationPolicy(1, [], new PortHolder(PortHolder::tableForThisHost()))),
            $this->logger,
        );
    }

    private function keys(): JellyfinFamilyApiKeys
    {
        return new JellyfinFamilyApiKeys($this->http(), new ResultHandler($this->logger), $this->logger);
    }

    /** The file in which the stand-in counts the times its key list was read. */
    private function counter(): string
    {
        return sys_get_temp_dir() . '/sign-in-echo-' . $this->port . '.count';
    }
}

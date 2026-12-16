<?php

declare(strict_types=1);

namespace Tests\Unit\Web;

use App\Web\WebKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The session cookie's attributes, which PHP only reads at session_start().
 *
 * This deployment makes the defaults worse than usual: cookies are scoped by host
 * and never by port, so this app shares one jar with every other service on the
 * same hostname. Sonarr, Radarr, Lidarr, Grafana. A PHPSESSID without HttpOnly is
 * readable by script on any of them, not only ours.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SessionCookiePolicyTest extends TestCase
{
    /** @var array<mixed> */
    private array $serverBackup = [];

    protected function setUp(): void
    {
        $this->serverBackup = $_SERVER;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->serverBackup;
    }

    private function applyPolicy(): void
    {
        $method = new ReflectionMethod(WebKernel::class, 'applySessionCookiePolicy');
        $method->invoke($this->kernelWithoutBooting());
    }

    /** Reflection-constructed: booting a real WebKernel would open the library database. */
    private function kernelWithoutBooting(): WebKernel
    {
        return (new \ReflectionClass(WebKernel::class))->newInstanceWithoutConstructor();
    }

    /**
     * A name of the app's own, rather than PHPSESSID.
     *
     * Cookies here are scoped by host and never by port, so two PHP services on this
     * hostname both called PHPSESSID are one cookie and whichever wrote last wins. Signing
     * in to another one would silently replace this app's session id.
     */
    public function testTheSessionCookieHasANameOfTheAppsOwn(): void
    {
        $this->applyPolicy();

        self::assertSame(WebKernel::sessionCookieName(), session_name());
        self::assertMatchesRegularExpression('/^tabularr_session_[0-9a-f]{8}$/', session_name());
    }

    /**
     * Two installs on one host name keep a session each. A cookie is scoped by host and never by
     * port, so under one name the second install's strict mode replaced the first one's session
     * at every visit, and the first one's next request was refused for a stale token.
     */
    public function testAnotherInstallOnTheHostKeepsASessionOfItsOwn(): void
    {
        $previous = getenv(\App\Config\AppDataRoot::ENV_VAR);
        try {
            putenv(\App\Config\AppDataRoot::ENV_VAR . '=' . sys_get_temp_dir() . '/install-one');
            \App\Config\AppDataRoot::resetForTests();
            $one = WebKernel::sessionCookieName();
            putenv(\App\Config\AppDataRoot::ENV_VAR . '=' . sys_get_temp_dir() . '/install-two');
            \App\Config\AppDataRoot::resetForTests();
            self::assertNotSame($one, WebKernel::sessionCookieName());
        } finally {
            putenv($previous === false ? \App\Config\AppDataRoot::ENV_VAR : \App\Config\AppDataRoot::ENV_VAR . '=' . $previous);
            \App\Config\AppDataRoot::resetForTests();
        }
    }

    /**
     * Two installations whose data roots have one path keep a session each: every Docker container
     * with its data in `/config`, and two machines with a package's `/var/lib/tabularr` that one
     * browser reaches through one host name. Under one name each one's answer replaced the other's
     * cookie, and its next request was refused for a token from no session it knew. The name comes
     * from the key each installation's provisioning makes for itself, which it does not reveal, and
     * it stays the same across restarts.
     */
    public function testInstallationsWithDataRootsOfOnePathKeepASessionEach(): void
    {
        $previous = getenv(\App\Config\AppDataRoot::ENV_VAR);
        $root = sys_get_temp_dir() . '/cookie-key-' . uniqid();
        mkdir($root);
        $nameWith = static function (string $key) use ($root): array {
            file_put_contents($root . '/config.json', "\xEF\xBB\xBF" . json_encode(['global_config' => ['mercure_subscriber_jwt_key' => $key]]));
            \App\Config\AppDataRoot::resetForTests();
            $first = [WebKernel::sessionCookieName(), \App\Config\Deployment\MercureHubIdentity::cookieName()];
            \App\Config\AppDataRoot::resetForTests();

            return [$first, [WebKernel::sessionCookieName(), \App\Config\Deployment\MercureHubIdentity::cookieName()]];
        };
        try {
            putenv(\App\Config\AppDataRoot::ENV_VAR . '=' . $root);
            [$one, $oneAgain] = $nameWith('key-of-the-first-machine');
            [$two] = $nameWith('key-of-the-second-machine');

            self::assertSame($one, $oneAgain, 'An installation keeps its names.');
            self::assertNotSame($one[0], $two[0]);
            self::assertNotSame($one[1], $two[1]);
            self::assertSame(substr($one[0], -8), substr($one[1], -8), 'The hub and the app name the live updates cookie alike.');
            self::assertStringNotContainsString(substr(hash('xxh3', 'key-of-the-first-machine'), 0, 8), $one[0]);
        } finally {
            putenv($previous === false ? \App\Config\AppDataRoot::ENV_VAR : \App\Config\AppDataRoot::ENV_VAR . '=' . $previous);
            \App\Config\AppDataRoot::resetForTests();
            @unlink($root . '/config.json');
            @rmdir($root);
        }
    }

    /**
     * `use_strict_mode` makes PHP refuse a session id it never issued.
     *
     * Without it a page on any service in the shared cookie jar can plant an id of its
     * choosing, wait for the user to sign in, and hold a cookie for the authenticated
     * session. It is off by default in PHP, and it is read at `session_start()`, which is
     * why it is set here rather than left to php.ini.
     */
    public function testAPlantedSessionIdIsRefused(): void
    {
        $this->applyPolicy();

        self::assertSame('1', ini_get('session.use_strict_mode'));
    }

    /**
     * `use_only_cookies` stops PHP taking a session id out of the URL, where it would leak
     * into a Referer, a bookmark, a shared link and the access log.
     */
    public function testASessionIdIsNeverTakenFromTheUrl(): void
    {
        $this->applyPolicy();

        self::assertSame('1', ini_get('session.use_only_cookies'));
    }

    /**
     * PHP's own session collector stays off, so SessionFileSweeper alone decides when a
     * session file expires.
     *
     * The bundled FrankenPHP loads no php.ini, and PHP's default deletes every session idle
     * for 24 minutes, which ends the session of an open tab that is only listening to
     * Mercure. The test sets that default first, so the answer does not come from this
     * machine's php.ini.
     */
    public function testPhpsOwnSessionCollectorIsOff(): void
    {
        ini_set('session.gc_probability', '1');

        $this->applyPolicy();

        self::assertSame('0', ini_get('session.gc_probability'));
    }

    /**
     * Session files are written in the one format SessionDataDecoder reads, so
     * SessionFileSweeper can tell a sign-in from a session without one. The test sets the
     * other format first, so the answer does not come from this machine's php.ini.
     */
    public function testSessionFilesAreWrittenInTheFormatTheSweeperReads(): void
    {
        ini_set('session.serialize_handler', 'php_serialize');

        $this->applyPolicy();

        self::assertSame('php', ini_get('session.serialize_handler'));
    }

    /**
     * The ini values and the name are read at `session_start()`, so they are worth
     * nothing unless they are set before it.
     *
     * The order is asserted from the source rather than from behavior, because a policy
     * applied one line late still passes every test above and protects nothing.
     */
    public function testThePolicyIsAppliedBeforeTheSessionStarts(): void
    {
        $ensure = new ReflectionMethod(WebKernel::class, 'ensureSessionStarted');
        $file = $ensure->getFileName();
        self::assertIsString($file);

        $lines = file($file);
        self::assertIsArray($lines);

        $body = implode('', array_slice(
            $lines,
            $ensure->getStartLine() - 1,
            $ensure->getEndLine() - $ensure->getStartLine() + 1,
        ));

        $applied = strpos($body, 'applySessionCookiePolicy(');
        $started = strpos($body, 'session_start(');

        self::assertIsInt($applied, 'ensureSessionStarted() no longer applies the policy.');
        self::assertIsInt($started, 'ensureSessionStarted() no longer starts the session.');
        self::assertLessThan($started, $applied, 'The policy is applied after session_start(), so PHP never reads it.');
    }

    public function testTheSessionCookieIsHttpOnlyAndSameSiteLax(): void
    {
        $this->applyPolicy();

        $params = session_get_cookie_params();

        self::assertTrue($params['httponly'], 'PHPSESSID must not be readable from document.cookie.');
        self::assertSame('Lax', $params['samesite']);
        self::assertSame('/', $params['path']);
        self::assertSame(0, $params['lifetime']);
    }

    public function testTheSecureFlagStaysOffOnPlainHttpSoSessionsKeepWorking(): void
    {
        unset($_SERVER['HTTPS'], $_SERVER['REQUEST_SCHEME'], $_SERVER['HTTP_X_FORWARDED_PROTO']);

        $this->applyPolicy();

        // A Secure cookie on an http:// origin is dropped by the browser outright,
        // which would log the user out of their own app on every request.
        self::assertFalse(session_get_cookie_params()['secure']);
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('httpsSignals')]
    public function testTheSecureFlagTurnsItselfOnBehindTls(array $server): void
    {
        unset($_SERVER['HTTPS'], $_SERVER['REQUEST_SCHEME'], $_SERVER['HTTP_X_FORWARDED_PROTO']);
        foreach ($server as $key => $value) {
            $_SERVER[$key] = $value;
        }

        $this->applyPolicy();

        self::assertTrue(session_get_cookie_params()['secure']);
    }

    /** @return array<string, array{0: array<string, string>}> */
    public static function httpsSignals(): array
    {
        return [
            'HTTPS=on'                 => [['HTTPS' => 'on']],
            'HTTPS=1'                  => [['HTTPS' => '1']],
            'REQUEST_SCHEME'           => [['REQUEST_SCHEME' => 'https']],
            'terminating proxy header' => [['HTTP_X_FORWARDED_PROTO' => 'https']],
        ];
    }

    public function testHttpsOffIsNotMistakenForHttps(): void
    {
        unset($_SERVER['REQUEST_SCHEME'], $_SERVER['HTTP_X_FORWARDED_PROTO']);
        // IIS sends the header with the literal value "off" rather than omitting it.
        $_SERVER['HTTPS'] = 'off';

        $this->applyPolicy();

        self::assertFalse(session_get_cookie_params()['secure']);
    }
}

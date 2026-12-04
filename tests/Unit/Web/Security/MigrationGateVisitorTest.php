<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Auth\SessionLifetime;
use App\Config\Config;
use App\Core\Net\ThisMachineNames;
use App\Web\Http\Request;
use App\Web\Security\AuthPolicyFactory;
use App\Web\Security\LoopbackRelay;
use App\Web\Security\MigrationGateVisitor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;

/**
 * Once sign-in is on, the text of a failed update is for a visitor on the computer Tabularr
 * runs on, one whom sign-in would let in anyway, or one whose session was signed in and has
 * not run out. The real factory reads a real REMOTE_ADDR, because the address is the rule.
 */
final class MigrationGateVisitorTest extends TestCase
{
    private const array SET = ['REMOTE_ADDR', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_FORWARDED'];

    /** @var array<array-key, mixed> */
    private array $saved = [];

    protected function setUp(): void
    {
        $this->saved = array_intersect_key($_SERVER, array_flip(self::SET));
    }

    protected function tearDown(): void
    {
        foreach (self::SET as $key) {
            unset($_SERVER[$key]);
        }
        $_SERVER += $this->saved;
    }

    /** A browser on this computer reads the text without a session, and its session is never read. */
    public function testABrowserOnThisComputerReadsTheText(): void
    {
        self::assertTrue($this->mayRead('127.0.0.1', 'forms', 'enabled', static function (): ?array {
            self::fail('the session was read');
        }));
        self::assertTrue($this->mayRead('::1', 'forms', 'enabled', static fn(): ?array => null));
    }

    /** With sign-in off every visitor could use Tabularr, so every visitor reads the text. */
    public function testWithSignInOffEveryVisitorReadsTheText(): void
    {
        self::assertTrue($this->mayRead('203.0.113.9', 'none', 'enabled', static fn(): ?array => null));
    }

    /** A visitor whom sign-in lets in because the address is local reads the text, and one outside does not. */
    public function testALocalVisitorReadsTheTextWhenLocalAddressesSkipSignIn(): void
    {
        self::assertTrue($this->mayRead('192.168.1.20', 'forms', 'disabled_for_local_addresses', static fn(): ?array => null));
        self::assertFalse($this->mayRead('203.0.113.9', 'forms', 'disabled_for_local_addresses', static fn(): ?array => null));
    }

    /** @return iterable<string, array{array<string, int>|null, bool}> */
    public static function sessions(): iterable
    {
        $now = time();
        yield 'no session' => [null, false];
        yield 'a session nobody signed in to' => [[], false];
        yield 'a signed-in session' => [[SessionLifetime::KEY_USER_ID => 1, SessionLifetime::KEY_LAST_SEEN => $now - 60, SessionLifetime::KEY_STARTED_AT => $now - 3600], true];
        yield 'a session idle past its deadline' => [[SessionLifetime::KEY_USER_ID => 1, SessionLifetime::KEY_LAST_SEEN => $now - 3 * 3600, SessionLifetime::KEY_STARTED_AT => $now - 4 * 3600], false];
        yield 'a session past its lifetime' => [[SessionLifetime::KEY_USER_ID => 1, SessionLifetime::KEY_LAST_SEEN => $now - 60, SessionLifetime::KEY_STARTED_AT => $now - 40 * 86400], false];
        yield 'a remembered session past its deadline' => [[SessionLifetime::KEY_USER_ID => 1, SessionLifetime::KEY_LAST_SEEN => $now - 60, SessionLifetime::KEY_EXPIRES_AT => $now - 1], false];
    }

    /**
     * A visitor from another computer reads the text only with a session that was signed in and
     * whose deadlines, read from the session itself, have not passed.
     *
     * @param array<string, int>|null $session
     */
    #[DataProvider('sessions')]
    public function testAVisitorFromAnotherComputerNeedsALiveSignedInSession(?array $session, bool $reads): void
    {
        self::assertSame($reads, $this->mayRead('192.168.1.20', 'forms', 'enabled', static fn(): ?array => $session));
    }

    /** A loopback visitor that a proxy nobody listed relayed is another computer. */
    public function testAVisitorRelayedByAnUnlistedProxyIsAnotherComputer(): void
    {
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9';

        self::assertFalse($this->mayRead('127.0.0.1', 'forms', 'enabled', static fn(): ?array => null));
    }

    /** @param \Closure(): ?array<array-key, mixed> $session */
    private function mayRead(string $address, string $method, string $requirement, \Closure $session): bool
    {
        $_SERVER['REMOTE_ADDR'] = $address;
        $config = self::createStub(Config::class);
        $config->method('getSecurityAuthenticationMethod')->willReturn($method);
        $config->method('getSecurityAuthenticationRequired')->willReturn($requirement);
        $config->method('getSecurityNetworkAccess')->willReturn('local_only');
        $config->method('getSecurityTrustedProxies')->willReturn('');
        $config->method('fileSettingInt')->willReturn(7676);
        $config->method('settingInt')->willReturnCallback(static fn(string $key): int => match ($key) {
            'security.session_idle_minutes' => 120,
            'security.session_max_age_days' => 30,
            default => 0,
        });
        $visitor = new MigrationGateVisitor(
            new AuthPolicyFactory($config),
            new LoopbackRelay(new ThisMachineNames(new SettableMonotonicClock(), static fn(): array => ['gatebox']), $config, false),
        );

        return $visitor->mayReadDetails(new Request('GET', '/'), $session);
    }
}

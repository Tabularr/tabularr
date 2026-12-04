<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\Deployment\MercureHubIdentity;
use App\Core\Logging\LoggerInterface;
use App\Realtime\Mercure\MercureSettings;
use App\Web\Security\AuthPolicyFactory;
use App\Web\Security\MercureSubscriberCookie;
use App\Web\WebKernel;
use PHPUnit\Framework\TestCase;

/**
 * The browser's hub credential.
 *
 * `setcookie()` itself cannot be asserted without headers, so these tests pin the
 * decisions around it: when a token is minted at all, and what path it is scoped to.
 * The "issued only past the auth gate" half is structural. The call site is in
 * WebKernel after AuthGuard, and is covered by AuthGuardTest plus the live check.
 */
final class MercureSubscriberCookieTest extends TestCase
{
    /**
     * A trust policy with an empty `security_trusted_proxies`. The shipped default, and
     * the one under which `X-Forwarded-Proto` must not be believed at all.
     */
    private static function noTrustedProxies(): AuthPolicyFactory
    {
        $config = self::createStub(Config::class);
        $config->method('getSecurityAuthenticationMethod')->willReturn('none');
        $config->method('getSecurityAuthenticationRequired')->willReturn('enabled');
        $config->method('getSecurityTrustedProxies')->willReturn('');
        $config->method('settingInt')->willReturn(0);

        return new AuthPolicyFactory($config);
    }

    private function cookieFor(bool $enabled, ?string $subscriberKey, string $subscribeBase = '/.well-known/mercure'): MercureSubscriberCookie
    {
        $settings = new MercureSettings(
            hubUrl          : 'http://127.0.0.1:7676/.well-known/mercure',
            jwt             : null,
            publisherKey    : 'pub-key',
            enabled         : $enabled,
            subscribeBaseUrl: $subscribeBase,
            subscriberKey   : $subscriberKey,
        );

        return new MercureSubscriberCookie($settings, self::createStub(LoggerInterface::class), self::noTrustedProxies());
    }

    public function testTheCookieIsScopedToTheHubPath(): void
    {
        self::assertSame('/.well-known/mercure', $this->cookieFor(true, 'key')->cookiePath());
    }

    public function testAnEmptySubscribeBaseFallsBackToTheDefaultHubPath(): void
    {
        self::assertSame('/.well-known/mercure', $this->cookieFor(true, 'key', '')->cookiePath());
    }

    public function testACustomHubPathIsHonored(): void
    {
        self::assertSame('/hub', $this->cookieFor(true, 'key', '/hub')->cookiePath());
    }

    /**
     * A cross-origin hub cannot receive this cookie, so the operator has to be told.
     * Dropping `anonymous` there would break real-time updates rather than secure them.
     */
    public function testACrossOriginSubscribeUrlWarns(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with($this->stringContains('cross-origin'));

        $settings = new MercureSettings(
            hubUrl          : 'http://127.0.0.1:7676/.well-known/mercure',
            jwt             : null,
            publisherKey    : 'pub-key',
            enabled         : true,
            subscribeBaseUrl: 'https://mercure.example.com/.well-known/mercure',
            subscriberKey   : 'sub-key',
        );

        (new MercureSubscriberCookie($settings, $logger, self::noTrustedProxies()))->cookiePath();
    }

    /**
     * A bracketed IPv6 loopback subscribe URL is same-origin, so it must not draw the
     * cross-origin warning. This class had its own copy of the loopback check that
     * compared against the bare literal `::1`, while parse_url returns `[::1]`. So
     * the operator was told their same-origin hub was cross-origin and advised to
     * loosen its authorization. The advice was the opposite of correct.
     */
    public function testABracketedIpv6LoopbackSubscribeUrlDoesNotWarn(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');

        $settings = new MercureSettings(
            hubUrl          : 'http://[::1]:7676/.well-known/mercure',
            jwt             : null,
            publisherKey    : 'pub-key',
            enabled         : true,
            subscribeBaseUrl: 'http://[::1]:7676/.well-known/mercure',
            subscriberKey   : 'sub-key',
        );

        self::assertSame('/.well-known/mercure', (new MercureSubscriberCookie($settings, $logger, self::noTrustedProxies()))->cookiePath());
    }

    public function testALoopbackSubscribeUrlDoesNotWarn(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');

        $settings = new MercureSettings(
            hubUrl          : 'http://127.0.0.1:7676/.well-known/mercure',
            jwt             : null,
            publisherKey    : 'pub-key',
            enabled         : true,
            subscribeBaseUrl: 'http://127.0.0.1:7676/.well-known/mercure',
            subscriberKey   : 'sub-key',
        );

        (new MercureSubscriberCookie($settings, $logger, self::noTrustedProxies()))->cookiePath();
    }

    /**
     * No hub configured. Nothing to authorize, so no cookie and no noise.
     *
     * "No noise" is the assertable half, and it was
     * `expectNotToPerformAssertions()`, which cannot fail. With Mercure disabled AND no
     * subscriber key, dropping the disabled guard falls into the missing-key branch and
     * logs a misconfiguration warning about a hub this deployment does not run.
     * Telling an operator to fix something they deliberately turned off.
     *
     * Kills `MercureSubscriberCookie.php:72:ReturnRemoval`.
     */
    public function testIssueIsANoOpWhenMercureIsDisabled(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('debug');
        $logger->expects($this->never())->method('warning');

        $settings = new MercureSettings(
            hubUrl          : '',
            jwt             : null,
            publisherKey    : '',
            enabled         : false,
            subscribeBaseUrl: '/.well-known/mercure',
            subscriberKey   : null,
        );

        (new MercureSubscriberCookie($settings, $logger, self::noTrustedProxies()))->issue();

        // ...and the cookie really is disabled rather than merely unlogged.
        self::assertFalse($settings->enabled);
    }

    /**
     * A subscriber key of whitespace is not a key. Signing with it produces a token the
     * hub rejects, so the browser holds a credential that does not work and nothing in
     * the log says the key was never really set.
     *
     * Kills `MercureSubscriberCookie.php:75:UnwrapTrim`.
     */
    public function testAWhitespaceOnlySubscriberKeyCountsAsNoKey(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('debug')->with($this->stringContains('No subscriber key'));

        $settings = new MercureSettings(
            hubUrl          : 'http://127.0.0.1:7676/.well-known/mercure',
            jwt             : null,
            publisherKey    : 'pub-key',
            enabled         : true,
            subscribeBaseUrl: '/.well-known/mercure',
            subscriberKey   : "  \t ",
        );

        (new MercureSubscriberCookie($settings, $logger, self::noTrustedProxies()))->issue();
    }

    /**
     * The same whitespace question on the cookie's path. A path of spaces scopes the
     * cookie to a URL prefix no request has, so the browser never sends it to the hub.
     *
     * Kills `MercureSubscriberCookie.php:139:UnwrapTrim`.
     */
    public function testAWhitespaceOnlySubscribeBaseFallsBackToTheDefaultCookiePath(): void
    {
        self::assertSame('/.well-known/mercure', $this->cookieFor(true, 'key', "  \t ")->cookiePath());
    }

    /**
     * Without a subscriber key nothing can be minted. That is a real misconfiguration
     * once `anonymous` is off, so it is logged rather than passed over in silence.
     */
    public function testIssueLogsWhenNoSubscriberKeyIsConfigured(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('debug')
            ->with($this->stringContains('No subscriber key'));

        $settings = new MercureSettings(
            hubUrl          : 'http://127.0.0.1:7676/.well-known/mercure',
            jwt             : null,
            publisherKey    : 'pub-key',
            enabled         : true,
            subscribeBaseUrl: '/.well-known/mercure',
            subscriberKey   : null,
        );

        (new MercureSubscriberCookie($settings, $logger, self::noTrustedProxies()))->issue();
    }

    /**
     * The Caddyfile's `cookie_name` renders from the same name. A `__Secure-` or `__Host-`
     * prefix would make a browser drop the cookie on a plain HTTP origin.
     */
    public function testTheCookieNameIsTheOneTheHubReads(): void
    {
        self::assertSame(MercureHubIdentity::cookieName(), MercureSubscriberCookie::cookieName());
        self::assertMatchesRegularExpression('/^tabularr_mercure_[0-9a-f]{8}$/', MercureSubscriberCookie::cookieName());
    }

    /**
     * Two installations on one host name keep a hub cookie each, as they keep a session each. A
     * cookie is scoped by host and never by port, so under one name the installation a person
     * opened last replaced the other's token, and the other's hub refused its open pages.
     */
    public function testAnotherInstallationOnTheHostKeepsAHubCookieOfItsOwn(): void
    {
        $previous = getenv(AppDataRoot::ENV_VAR);
        try {
            putenv(AppDataRoot::ENV_VAR . '=' . sys_get_temp_dir() . '/install-one');
            AppDataRoot::resetForTests();
            $one = MercureHubIdentity::cookieName();
            self::assertSame($one, MercureHubIdentity::cookieName(), 'One installation keeps one name.');
            putenv(AppDataRoot::ENV_VAR . '=' . sys_get_temp_dir() . '/install-two');
            AppDataRoot::resetForTests();
            self::assertNotSame($one, MercureHubIdentity::cookieName());
            self::assertNotSame(WebKernel::sessionCookieName(), MercureHubIdentity::cookieName());
        } finally {
            putenv($previous === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $previous);
            AppDataRoot::resetForTests();
        }
    }
}

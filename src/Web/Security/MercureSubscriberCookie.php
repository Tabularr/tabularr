<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Config\Deployment\MercureHubIdentity;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Net\IpRange;
use App\Core\Utils\Cast;
use App\Realtime\Mercure\MercureJwtSigner;
use App\Realtime\Mercure\MercureSettings;

/**
 * Issues the cookie that lets a browser subscribe to the hub.
 *
 * The hub runs without Caddy's `anonymous` directive, so every subscriber needs a token.
 * The login gate in {@see \App\Web\Security\AuthGuard} stops an unauthenticated visitor from
 * learning the hub URL from a page, which is not the same as stopping them. The URL is a
 * fixed, guessable path on the same origin, and task events carry real file paths.
 *
 * A cookie rather than a header, because `EventSource` cannot set request headers and this
 * is the mechanism Mercure documents for browsers. It is `HttpOnly`, because the token is
 * for the hub and no application JavaScript reads it.
 *
 * The token lasts {@see SettingsRegistry::MERCURE_SUBSCRIBER_TOKEN_TTL_SECONDS}, and the hub
 * ends a subscription when it expires. An open page renews it through
 * {@see MercureHubIdentity::RENEW_PATH}, so only a browser that is still signed in keeps one.
 *
 * The token authorizes `['*']`. This app is single-user, with one `users` row and one
 * Security page, so there is no second principal to partition topics between. The boundary
 * enforced here is authenticated against anonymous, not one user against another. Multi-user
 * would make the topic list per-session, and this is the seam.
 *
 * Cookies reach the hub only when the browser considers it same-origin. The subscribe URL is
 * a relative path in the loopback-collapsed deployment, so this holds. An absolute
 * cross-origin `mercure_subscribe_url` means the cookie is not attached, so {@see issue()}
 * logs a warning rather than reporting something secured.
 */
class MercureSubscriberCookie
{
    /** The cookie name the hub reads, which the Caddyfile's `cookie_name` sets. */
    public static function cookieName(): string
    {
        return MercureHubIdentity::cookieName();
    }

    public function __construct(
        private readonly MercureSettings   $settings,
        private readonly LoggerInterface   $logger,
        // For the trusted-proxy list, and nothing else. WebKernel issues the cookie once
        // AuthGuard has passed, so the container is up and, unlike the session cookie, this
        // can ask what the forwarded scheme is worth. See {@see ForwardedProto}.
        private readonly AuthPolicyFactory $authPolicyFactory,
    ) {}

    /**
     * Issue or refresh the cookie for a caller that has already passed the auth gate.
     *
     * A no-op when Mercure is disabled or no subscriber key is configured. A hub that is not
     * there needs no token, and inventing one would put a useless cookie in the jar this
     * deployment shares with every other service on the host.
     */
    public function issue(): void
    {
        if (!$this->settings->enabled) {
            return;
        }

        $key = trim((string) $this->settings->subscriberKey);
        if ($key === '') {
            // Without a subscriber key nothing can be minted. A hub that still has
            // `anonymous` keeps working, and one that does not stops delivering real-time
            // updates, which is the misconfiguration worth a log line.
            $this->logger->debug(
                'No subscriber key configured; not issuing a token. '
                . 'Real-time updates require either a key or `anonymous` on the hub.',
                LogCategory::forClass(self::class),
            );
            return;
        }

        if (headers_sent()) {
            return;
        }

        $token = MercureJwtSigner::signSubscriber($key, ['*'], SettingsRegistry::MERCURE_SUBSCRIBER_TOKEN_TTL_SECONDS);
        if ($token === '') {
            return;
        }

        setcookie(self::cookieName(), $token, [
            // Session-scoped: the token dies with the browser session and a fresh one is
            // minted on the next page load.
            'expires'  => 0,
            'path'     => $this->cookiePath(),
            'domain'   => '',
            'secure'   => $this->isHttpsRequest(),
            'httponly' => true,
            // Lax, matching the session cookie. The app is navigated to from other tools on
            // the same host, and Strict would drop the token on those links.
            'samesite' => 'Lax',
        ]);
    }

    /**
     * Clear the token on sign-out, so a logged-out browser cannot keep an open
     * subscription alive on the strength of a cookie nobody revoked.
     */
    public function clear(): void
    {
        if (headers_sent()) {
            return;
        }

        setcookie(self::cookieName(), '', [
            'expires'  => time() - 3600,
            'path'     => $this->cookiePath(),
            'domain'   => '',
            'secure'   => $this->isHttpsRequest(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /**
     * Scope the cookie to the hub's own path so it is not attached to every ordinary
     * request. Falls back to `/` if the configured subscribe URL has no usable path.
     *
     * A cross-origin subscribe URL gets a warning, because the cookie cannot reach the hub
     * and dropping `anonymous` there breaks real-time updates rather than securing them.
     */
    public function cookiePath(): string
    {
        $base = trim($this->settings->subscribeBaseUrl);
        if ($base === '') {
            return '/.well-known/mercure';
        }

        $host = Cast::toString(parse_url($base, PHP_URL_HOST) ?? '');
        if ($host !== '' && !IpRange::isLoopbackHost($host)) {
            $this->logger->warning(sprintf(
                'The subscribe URL (%s) is cross-origin, so the '
                . 'authorization cookie will not be sent to the hub. Keep `anonymous` on that '
                . 'hub or serve it same-origin — see docs/SECURITY.md.',
                $base,
            ), LogCategory::forClass(self::class));
        }

        $path = Cast::toString(parse_url($base, PHP_URL_PATH) ?? '');

        return $path !== '' ? $path : '/.well-known/mercure';
    }

    /**
     * Mirrors WebKernel's session-cookie reasoning. `secure` is derived rather than pinned
     * on, because a Secure cookie on an http:// origin is dropped outright and this app is
     * served over plain HTTP today.
     *
     * The forwarded scheme goes through {@see ForwardedProto}, and this caller passes the
     * real `security_trusted_proxies` list, because by the time the cookie is issued the
     * container is up and the policy is readable.
     */
    private function isHttpsRequest(): bool
    {
        /** @var array<string, mixed> $server */
        $server = $_SERVER;

        return ForwardedProto::isHttps($server, $this->authPolicyFactory->current()->trustedProxies);
    }
}

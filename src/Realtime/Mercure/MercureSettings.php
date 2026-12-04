<?php

declare(strict_types=1);

namespace App\Realtime\Mercure;

use App\Core\Net\IpRange;

/**
 * Immutable Mercure connection settings resolved once at bootstrap.
 *
 * Every transport reads these rather than calling getenv(). They are built once by
 * {@see MercureSettingsFactory}, which resolves an environment variable first, then the
 * config.json value.
 */
final readonly class MercureSettings
{
    /**
     * @param string $hubUrl Resolved Mercure hub URL (loopback for server-side publish).
     * @param ?string $jwt Pre-built JWT for publishing, or null to sign on-demand.
     * @param ?string $publisherKey Publisher JWT secret key, or null if a pre-built JWT is used.
     * @param bool $enabled Whether Mercure publishing is enabled.
     * @param string $subscribeBaseUrl Browser-facing subscribe base URL, not loopback-rewritten.
     * @param ?string $subscriberKey Subscriber JWT secret key used server-side to sign an
     *        authorized JWT for the Mercure subscriptions (presence) API, or null when
     *        active-subscription presence detection is not configured.
     */
    public function __construct(
        public string  $hubUrl,
        #[\SensitiveParameter]
        public ?string $jwt,
        #[\SensitiveParameter]
        public ?string $publisherKey,
        public bool    $enabled,
        public string  $subscribeBaseUrl = '',
        #[\SensitiveParameter]
        public ?string $subscriberKey = null,
    ) {}

    /**
     * Whether server-side active-subscription presence detection is configured.
     *
     * Requires both an enabled hub and a subscriber key to sign the authorized
     * subscriptions-API request. When false, presence is always unknown and callers fall
     * back to their declared failure policy.
     */
    public function canQueryPresence(): bool
    {
        return $this->enabled
            && $this->hubUrl !== ''
            && $this->subscriberKey !== null
            && $this->subscriberKey !== '';
    }

    /**
     * Base URL of the Mercure subscriptions API, which reports presence.
     *
     * The subscriptions API lives at `<hub>/subscriptions` on the same hub the publisher
     * posts to, so it inherits the loopback rewrite already applied to {@see self::$hubUrl}.
     * Returns '' when no hub is configured.
     */
    public function subscriptionsApiUrl(): string
    {
        if ($this->hubUrl === '') {
            return '';
        }

        return rtrim($this->hubUrl, '/') . '/subscriptions';
    }

    /**
     * Whether the hub URL points to a loopback address, which requires a proxy bypass.
     */
    public function isLoopbackHub(): bool
    {
        return IpRange::isLoopbackHost((string) (parse_url($this->hubUrl, PHP_URL_HOST) ?? ''));
    }

    /**
     * Whether a cURL error number means the server's own hub is not listening.
     *
     * The hub is a route on the server's own listener. Each worker flushes its start's events
     * before that listener opens, and the background runner outlives it during a stop, so
     * every restart meets a refused connection. No page can be subscribed while the listener
     * is closed, so nothing is lost, and the transport's circuit breaker still warns about a
     * hub that stays down.
     */
    public function ownHubIsNotListening(int $curlErrno): bool
    {
        return $curlErrno === CURLE_COULDNT_CONNECT && $this->isLoopbackHub();
    }

    /**
     * Build the browser-facing EventSource subscribe URL for the given topics.
     *
     * A loopback subscribe base is collapsed to a same-origin relative path, because a
     * remote browser cannot be told to connect to `localhost`. A non-loopback base is used
     * as it stands, so a configured public URL is honored.
     *
     * @param array<int, string> $topics
     */
    public function subscribeUrl(array $topics = []): string
    {
        $base = trim($this->subscribeBaseUrl);
        if ($base === '') {
            $base = '/.well-known/mercure';
        }

        $parts = parse_url($base);
        $query = [];
        $hasOwnQuery = is_array($parts) && isset($parts['query']) && $parts['query'] !== '';
        if ($hasOwnQuery) {
            parse_str((string) $parts['query'], $query);
        }

        $isLoopbackHost = IpRange::isLoopbackHost((string) (is_array($parts) ? ($parts['host'] ?? '') : ''));
        $path = (string) (is_array($parts) ? ($parts['path'] ?? '/.well-known/mercure') : '/.well-known/mercure');
        if ($path === '') {
            $path = '/.well-known/mercure';
        }

        // The base's own query is parsed into $query above and rebuilt into $queryString
        // below, so it must not be left on $url as well. Appending '?' . $queryString to a
        // base that still carries its query emits it twice with a second '?' between them,
        // and the hub then reads the first parameter's value as "abc?apikey=abc". The
        // loopback branch collapses to the parsed path, so it never carries one.
        $url = $isLoopbackHost ? $path : ($hasOwnQuery ? (string) strstr($base, '?', true) : $base);

        $queryString = $query === [] ? '' : http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        foreach ($topics as $topic) {
            $topic = trim($topic);
            if ($topic === '') {
                continue;
            }
            $queryString .= ($queryString === '' ? '' : '&') . 'match=' . rawurlencode($topic);
        }

        return $queryString === '' ? $url : $url . '?' . $queryString;
    }

    /**
     * Propagate the resolved settings into the process environment, so a spawned subprocess
     * inherits them. Task workers launched by
     * {@see \App\Tasks\Execution\TaskWorkerLauncher} are the callers.
     *
     * The values are already resolved from the environment and config.json, so
     * writing them back is idempotent when the environment was the source. Publishing in the
     * current process never needs this, because it reads the injected settings.
     */
    public function propagateToEnvironment(): void
    {
        if ($this->hubUrl !== '') {
            putenv('MERCURE_HUB_URL=' . $this->hubUrl);
        }
        if ($this->subscribeBaseUrl !== '') {
            putenv('MERCURE_SUBSCRIBE_URL=' . rtrim($this->subscribeBaseUrl, '/'));
        }
        if ($this->jwt !== null && $this->jwt !== '') {
            putenv('MERCURE_JWT=' . $this->jwt);
        }
        if ($this->publisherKey !== null && $this->publisherKey !== '') {
            putenv('MERCURE_PUBLISHER_JWT_KEY=' . $this->publisherKey);
        }
        // Presence queries run inside the task-worker subprocess. Without this hand-off it
        // resolves settings with no subscriber key and falls down every publish decision's
        // failure policy.
        if ($this->subscriberKey !== null && $this->subscriberKey !== '') {
            putenv('MERCURE_SUBSCRIBER_JWT_KEY=' . $this->subscriberKey);
        }
    }
}

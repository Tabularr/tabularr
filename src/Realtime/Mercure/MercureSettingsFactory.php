<?php

declare(strict_types=1);

namespace App\Realtime\Mercure;

use App\Config\Config;
use App\Config\Deployment\ServedPort;
use App\Core\Net\IpRange;

/**
 * Single resolution point for Mercure connection settings.
 *
 * Resolves the hub URL, JWT, publisher key and enabled state from the environment first and
 * config.json second. It builds one immutable {@see MercureSettings} that the transport
 * consumes directly, so getenv() is called nowhere else.
 *
 * The hub is served by the same Caddy site as the pages, on every install shape, so the
 * address Tabularr publishes to is that site's loopback address on the port the Caddyfile rendered
 * into the data root names, which {@see ServedPort::rendered()} reads, and changing `server.port`
 * moves the hub with the restart. `MERCURE_HUB_URL` overrides it for a development server whose
 * Caddy renders its Caddyfile elsewhere. A data root with neither, such as a development data root
 * or a copy of a database that a command such as `bin/migrate.php` runs on, has no hub of its own,
 * so publishing is off there. It never falls back to `server.port`, whose default, 7676, is the
 * port of a Tabularr installed on the same computer, which would refuse the publish or, worse,
 * show another install's events.
 *
 * config.json is the sole store for the other `mercure_*` keys, because they are deployment
 * infrastructure and restoring a database backup must not resurrect another deployment's
 * keys. See CODING_STANDARDS "Settings storage — one owner per key".
 */
final readonly class MercureSettingsFactory
{
    public function __construct(
        private Config $config,
    ) {}

    public function create(): MercureSettings
    {
        $defaults = $this->config->getMercureConfigDefaults();

        // Every value resolves once, from the environment and then the config.json default.
        $ownPort = ServedPort::rendered();
        $hubResolved = $this->resolve('MERCURE_HUB_URL', $ownPort === null ? '' : self::hubUrlForPort($ownPort));

        $subscribeBase = $this->resolve('MERCURE_SUBSCRIBE_URL', $defaults->subscribeUrl);
        if ($subscribeBase === '') {
            $subscribeBase = $hubResolved;
        }

        // The environment is also how the application hands a key to its own children.
        // {@see MercureSettings::propagateToEnvironment()} exports it, and every launcher
        // forwards the publisher key to its detached child.
        $publisherKey = $this->resolve('MERCURE_PUBLISHER_JWT_KEY', $defaults->publisherJwtKey);
        $publisherKey = $publisherKey !== '' ? $publisherKey : null;

        $subscriberKey = $this->resolve('MERCURE_SUBSCRIBER_JWT_KEY', $defaults->subscriberJwtKey);
        $subscriberKey = $subscriberKey !== '' ? $subscriberKey : null;

        $jwt = $this->resolve('MERCURE_JWT', $defaults->jwt);
        $jwt = $jwt !== '' ? $jwt : null;

        // With no hub of this install, or no JWT and no publisher key, publishing is disabled and
        // the transport returns a quiet no-op.
        $enabled = $hubResolved !== '' && $this->resolveEnabled();

        // The loopback rewrite resolves at build time, so the transport never parses the URL
        // twice.
        $hubUrl = $hubResolved !== '' ? $this->resolveToLoopback($hubResolved) : '';

        return new MercureSettings($hubUrl, $jwt, $publisherKey, $enabled, $subscribeBase, $subscriberKey);
    }

    /** The hub address of the Caddy site that listens on `$port` on this machine. */
    public static function hubUrlForPort(int $port): string
    {
        return 'http://127.0.0.1:' . $port . '/.well-known/mercure';
    }

    /**
     * Resolve a single Mercure value. An environment variable wins over the config.json one.
     */
    private function resolve(string $envKey, string $configValue): string
    {
        $envValue = trim((string) getenv($envKey));
        if ($envValue !== '') {
            return $envValue;
        }

        return trim($configValue);
    }

    /**
     * Rewrite localhost and 127.x to the canonical 127.0.0.1 loopback address, so the
     * server-side publish bypasses any proxy and reaches the hub directly.
     */
    private function resolveToLoopback(string $hubUrl): string
    {
        if (!IpRange::isLoopbackHost((string) (parse_url($hubUrl, PHP_URL_HOST) ?? ''))) {
            return $hubUrl;
        }

        $scheme = (string) (parse_url($hubUrl, PHP_URL_SCHEME) ?: 'http');
        $port = parse_url($hubUrl, PHP_URL_PORT);
        $path = (string) (parse_url($hubUrl, PHP_URL_PATH) ?: '/.well-known/mercure');
        $query = (string) (parse_url($hubUrl, PHP_URL_QUERY) ?: '');

        $resolved = $scheme . '://127.0.0.1';
        if ($port !== null) {
            $resolved .= ':' . $port;
        }
        $resolved .= $path;
        if ($query !== '') {
            $resolved .= '?' . $query;
        }

        return $resolved;
    }

    private function resolveEnabled(): bool
    {
        $raw = trim((string) getenv('MERCURE_PUBLISH_ENABLED'));
        if ($raw === '') {
            return true;
        }

        $value = strtolower($raw);
        return in_array($value, ['1', 'true', 'yes', 'on'], true);
    }
}

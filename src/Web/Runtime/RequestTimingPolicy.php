<?php

declare(strict_types=1);

namespace App\Web\Runtime;

use App\Config\SettingsRegistry;
use App\Core\Models\LogLevel;
use App\Web\Services\IconProxyUrls;

/** Decides when a request is unexpectedly slow and what its log line holds. {@see SlowRequestNames} words its Events row. */
final class RequestTimingPolicy
{
    /**
     * The request header in which Caddy writes the time a request arrived, in milliseconds since
     * 1970, see Caddyfile.template. Caddy sets it on every request and replaces any value the
     * sender gave it, so it says when the request reached the server, before it waited for a
     * worker. FrankenPHP's worker mode sets `REQUEST_TIME_FLOAT` when a worker takes the request,
     * so that value never shows the wait.
     */
    public const string ARRIVED_HEADER = 'X-Tabularr-Arrived';

    public static function thresholdMs(string $path): int
    {
        if ($path === '/media') {
            return SettingsRegistry::SLOW_MEDIA_REQUEST_THRESHOLD_MS;
        }
        if (str_starts_with($path, IconProxyUrls::PREFIX . '/')) {
            return self::iconProxyThresholdMs();
        }
        if (str_contains($path, '/set-episode-order')) {
            return SettingsRegistry::SLOW_EPISODE_ORDER_REQUEST_THRESHOLD_MS;
        }

        return SettingsRegistry::SLOW_REQUEST_THRESHOLD_MS;
    }

    /**
     * Whether a request was slow, counting the time it waited for a busy worker, which a person
     * waited through as well, with the time PHP took.
     */
    public static function isSlow(string $path, float $elapsedMs, ?float $waitedMs): bool
    {
        return $elapsedMs + ($waitedMs ?? 0.0) > self::thresholdMs($path);
    }

    /**
     * How many milliseconds a request waited between arriving, which the {@see ARRIVED_HEADER}
     * header Caddy set says, and `$startedAt`, the Unix time in seconds at which a worker took it,
     * or null when the header is missing, as it is behind PHP's own development server, or holds
     * no time. A wait below zero, which the clock's precision gives, reads as zero, and a wait
     * past {@see SettingsRegistry::ARRIVAL_WAIT_LIMIT_MS} reads as unknown.
     */
    public static function waitedMs(?string $arrived, float $startedAt): ?float
    {
        $arrived = trim((string) $arrived);
        if (preg_match('/^\d{1,15}$/', $arrived) !== 1) {
            return null;
        }
        $waited = $startedAt * 1000 - (float) $arrived;
        if ($waited > SettingsRegistry::ARRIVAL_WAIT_LIMIT_MS) {
            return null;
        }

        return max(0.0, $waited);
    }

    /**
     * An icon request waits on a third party, so it is slow only past the proxy's own bounds.
     *
     * Those are the wait for another request's first connection and the catalog's whole
     * timeout. A catalog that never answers is an outage the host marker and its Health
     * item report, and a slow-page row for every icon it held up says nothing more.
     */
    private static function iconProxyThresholdMs(): int
    {
        return SettingsRegistry::ICON_PROXY_PROBE_WAIT_MILLISECONDS
            + SettingsRegistry::ICON_PROXY_TIMEOUT_SECONDS * 1000
            + SettingsRegistry::SLOW_REQUEST_THRESHOLD_MS;
    }

    /**
     * The line that names a slow request's route, the time PHP took, and its status, then the
     * milliseconds it waited for a busy worker before that, or "unknown" when no arrival time
     * reached it, see {@see waitedMs()}, the worker that served it, the seconds that worker sat
     * idle before it or "first" for its first request, and the kept values it counted again with
     * their milliseconds. Together they tell a request that waited behind others from one a cold
     * worker served, and both from one that counted again what a write had dropped.
     */
    public static function detailMessage(float $elapsedMs, string $method, string $uri, int $status, ?float $waitedMs, string $worker, ?float $idleSeconds, int $recounts, float $recountMs): string
    {
        return sprintf(
            'Slow request detail: %.0fms %s %s (status=%d) waited=%s worker=%s idle=%s recounts=%d (%.0fms)',
            $elapsedMs,
            $method,
            $uri,
            $status,
            $waitedMs === null ? 'unknown' : sprintf('%.0fms', $waitedMs),
            $worker,
            $idleSeconds === null ? 'first' : sprintf('%.1fs', $idleSeconds),
            $recounts,
            $recountMs,
        );
    }

    /**
     * The level of the line that names a slow page's route, time, and status. The Events row
     * names none of them, so this line is kept at the default Minimum Log Level, and stays
     * below warning so the page makes one Events row.
     */
    public static function detailLevel(): LogLevel
    {
        return LogLevel::Info;
    }

    /**
     * The level of the line whose sentence {@see SlowRequestNames} gives. A worker still warming up
     * logs at notice, which keeps the line off the Events page, and a warm one at warning, which puts
     * it there.
     */
    public static function eventLevel(float $workerAgeSeconds): LogLevel
    {
        return $workerAgeSeconds < SettingsRegistry::SLOW_REQUEST_WARM_UP_SECONDS ? LogLevel::Notice : LogLevel::Warning;
    }
}

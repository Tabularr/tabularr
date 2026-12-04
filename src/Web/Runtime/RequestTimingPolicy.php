<?php

declare(strict_types=1);

namespace App\Web\Runtime;

use App\Config\SettingsRegistry;
use App\Core\Diagnostics\WorkerActivity;
use App\Core\Models\LogLevel;
use App\Web\Services\IconProxyUrls;

/** Decides when a route is unexpectedly slow and how its Health event is worded. */
final class RequestTimingPolicy
{
    /** The route the Windows tray asks every few seconds whether anybody is using Tabularr. */
    private const string TRAY_ACTIVITY_PATH = '/ui/system/tray-activity';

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

    /** A stable user-facing sentence; variable timing and query detail stay in logs. */
    public static function eventMessage(string $path): string
    {
        if ($path === '/media') {
            return 'The Media Table took longer than expected to respond.';
        }
        if (str_starts_with($path, '/settings')) {
            return 'A Settings page took longer than expected to respond.';
        }
        return 'A page took longer than expected to respond.';
    }

    /**
     * The line that names a slow request's route, time, and status, then the worker that served
     * it, the seconds that worker sat idle before it or "first" for its first request, and the
     * kept values it counted again with their milliseconds. Together they tell a request a cold
     * worker served from one that counted again what a write had dropped. The time a request
     * waited for a busy worker is not named, because FrankenPHP's worker mode sets
     * `REQUEST_TIME_FLOAT` when a worker takes the request rather than when it arrives.
     */
    public static function detailMessage(float $elapsedMs, string $method, string $uri, int $status, string $worker, ?float $idleSeconds, int $recounts, float $recountMs): string
    {
        return sprintf(
            'Slow request detail: %.0fms %s %s (status=%d) worker=%s idle=%s recounts=%d (%.0fms)',
            $elapsedMs,
            $method,
            $uri,
            $status,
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
     * The level a slow page logs at. A worker still warming up logs at notice, which keeps the
     * line off the Events page, and a warm one at warning, which puts it there. Tabularr's own
     * calls log at notice too, because nobody waited for them: the background runner's memory
     * release, {@see WorkerActivity::RELEASE_PROBE_PATH}, and the Windows tray's activity poll.
     */
    public static function eventLevel(string $path, float $workerAgeSeconds): LogLevel
    {
        return $workerAgeSeconds < SettingsRegistry::SLOW_REQUEST_WARM_UP_SECONDS || self::isOwnCall($path)
            ? LogLevel::Notice
            : LogLevel::Warning;
    }

    /** Whether Tabularr itself calls the route, rather than a person's page or another program. */
    private static function isOwnCall(string $path): bool
    {
        return $path === WorkerActivity::RELEASE_PROBE_PATH || $path === self::TRAY_ACTIVITY_PATH;
    }
}

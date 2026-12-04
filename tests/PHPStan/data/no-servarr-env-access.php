<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

/**
 * Flagged: reads RADARR_BASE_URL directly instead of using Config connections.
 */
final class ServiceReadingRadarrBaseUrl
{
    public function getBaseUrl(): string
    {
        return trim((string) getenv('RADARR_BASE_URL'));
    }
}

/**
 * Flagged: reads SONARR_URL directly.
 */
final class ServiceReadingSonarrUrl
{
    public function getUrl(): string
    {
        return trim((string) getenv('SONARR_URL'));
    }
}

/**
 * Flagged: reads SERVARR_HOST directly.
 */
final class ServiceReadingServarrHost
{
    public function getHost(): string
    {
        return trim((string) getenv('SERVARR_HOST'));
    }
}

/**
 * Flagged: reads SERVARR_SCHEME directly.
 */
final class ServiceReadingServarrScheme
{
    public function getScheme(): string
    {
        return strtolower(trim((string) getenv('SERVARR_SCHEME')));
    }
}

/**
 * Flagged: reads PLEX_TOKEN directly.
 */
final class ServiceReadingPlexToken
{
    public function getToken(): string
    {
        return trim((string) getenv('PLEX_TOKEN'));
    }
}

/**
 * NOT flagged: reads a non-Servarr env var (PATH).
 */
final class ServiceReadingNonServarrEnv
{
    public function getPath(): string
    {
        return trim((string) getenv('PATH'));
    }
}

/**
 * NOT flagged: getenv with a dynamic variable name (not a string literal).
 */
final class ServiceReadingDynamicServarrEnv
{
    public function getEnv(string $name): string
    {
        return trim((string) getenv($name));
    }
}

/**
 * NOT flagged: this class is in the rule's allowlist.
 */
final class AllowedServarrConfig
{
    public function resolve(): array
    {
        $baseUrl = trim((string) getenv('RADARR_BASE_URL'));
        $host = trim((string) getenv('SERVARR_HOST'));
        return ['baseUrl' => $baseUrl, 'host' => $host];
    }
}

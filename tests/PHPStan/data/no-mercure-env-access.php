<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

/**
 * Flagged: reads MERCURE_HUB_URL directly instead of injecting MercureSettings.
 */
final class ServiceReadingMercureHubUrl
{
    public function getHubUrl(): string
    {
        return trim((string) getenv('MERCURE_HUB_URL'));
    }
}

/**
 * Flagged: reads MERCURE_JWT directly.
 */
final class ServiceReadingMercureJwt
{
    public function getJwt(): string
    {
        return trim((string) getenv('MERCURE_JWT'));
    }
}

/**
 * Flagged: reads MERCURE_PUBLISHER_JWT_KEY directly.
 */
final class ServiceReadingMercurePublisherKey
{
    public function getKey(): string
    {
        return trim((string) getenv('MERCURE_PUBLISHER_JWT_KEY'));
    }
}

/**
 * Flagged: reads MERCURE_PUBLISH_ENABLED directly.
 */
final class ServiceReadingMercurePublishEnabled
{
    public function isEnabled(): bool
    {
        $raw = trim((string) getenv('MERCURE_PUBLISH_ENABLED'));
        return $raw === '' || in_array(strtolower($raw), ['1', 'true', 'yes', 'on'], true);
    }
}

/**
 * NOT flagged: reads a non-Mercure env var (PATH).
 */
final class ServiceReadingNonMercureEnv
{
    public function getPath(): string
    {
        return trim((string) getenv('PATH'));
    }
}

/**
 * NOT flagged: getenv with a dynamic variable name (not a string literal).
 */
final class ServiceReadingDynamicEnv
{
    public function getEnv(string $name): string
    {
        return trim((string) getenv($name));
    }
}

/**
 * NOT flagged: this class is in the rule's allowlist.
 */
final class AllowedMercureSettingsFactory
{
    public function create(): array
    {
        $hubUrl = trim((string) getenv('MERCURE_HUB_URL'));
        $jwt = trim((string) getenv('MERCURE_JWT'));
        return ['hubUrl' => $hubUrl, 'jwt' => $jwt];
    }
}

<?php

declare(strict_types=1);

namespace App\SensitiveParameterFixture;

/**
 * Flagged: a password with no attribute. The shape a login handler actually takes.
 */
final class MissingPassword
{
    public function login(string $username, string $password): void
    {
    }
}

/**
 * Flagged: a Servarr/Plex-style API key.
 */
final class MissingApiKey
{
    public function connect(string $baseUrl, string $apiKey): void
    {
    }
}

/**
 * Flagged: a bearer / Plex / Jellyfin token.
 */
final class MissingToken
{
    public function fetch(string $baseUrl, string $token): void
    {
    }
}

/**
 * Flagged: a Mercure JWT and a publisher signing key.
 */
final class MissingJwt
{
    public function publish(string $jwt, string $publisherKey): void
    {
    }
}

/**
 * Flagged: constructor-promoted property (the Connection::$apiKey shape).
 */
final class MissingPromoted
{
    public function __construct(public string $apiKey)
    {
    }
}

/**
 * Flagged: a compound *Token name the suffix match exists to catch.
 */
final class MissingSessionToken
{
    public function refresh(string $sessionToken, string $refreshToken): void
    {
    }
}

/**
 * Flagged: a URL that has had `?apikey=` appended (ServarrCoverClient::httpFetch).
 */
final class MissingUrlWithKey
{
    public function fetch(string $urlWithKey): void
    {
    }
}

/**
 * Covered: every secret-shaped name carries the attribute.
 */
final class Attributed
{
    public function login(string $username, #[\SensitiveParameter] string $password): void
    {
    }

    public function connect(string $baseUrl, #[\SensitiveParameter] string $apiKey): void
    {
    }

    public function fetch(string $baseUrl, #[\SensitiveParameter] string $token): void
    {
    }

    public function publish(#[\SensitiveParameter] string $jwt, #[\SensitiveParameter] string $publisherKey): void
    {
    }

    public function __construct(#[\SensitiveParameter] public string $apiKey)
    {
    }

    public function refresh(#[\SensitiveParameter] string $sessionToken): void
    {
    }

    public function cover(#[\SensitiveParameter] string $urlWithKey): void
    {
    }
}

/**
 * Booleans named after a secret are flags, not values. Not the rule's business.
 */
final class BoolIsNotASecret
{
    public function interpret(bool $hasApiKey, bool $settingPassword): void
    {
    }
}

/**
 * A generic `$key` is a settings/cache key; `$path` is a path. Neither is a credential.
 */
final class UnrelatedNames
{
    public function lookup(string $key, string $path): void
    {
    }
}

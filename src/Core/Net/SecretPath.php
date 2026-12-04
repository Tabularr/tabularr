<?php

declare(strict_types=1);

namespace App\Core\Net;

/**
 * The one address of the app that holds a secret: `/plex-provider/<secret>/…`, which Plex asks
 * without signing in.
 *
 * {@see \App\Web\Http\Request} cuts the part after {@see PREFIX} off the path as it is built, so a
 * log line, an event, a redirect, or a timing that names the path never has it. {@see redact()} is
 * what the loggers and {@see UrlRedactor} run over text that came from anywhere else, such as an
 * address Plex answers with.
 */
final class SecretPath
{
    public const string PREFIX = '/plex-provider';

    /** The part in a shape a query string carries too, with its slashes encoded or escaped for JSON. */
    private const string PATTERN = '~(plex-provider(?:/|%2F|%252F|\x5C+/)+)(?!\[redacted\])[A-Za-z0-9_.\~%-]+~i';

    private function __construct(
        #[\SensitiveParameter]
        private readonly string $secret,
        public readonly string $rest,
    ) {}

    /** The address's secret and the path behind it, or null for any other path. */
    public static function of(#[\SensitiveParameter] string $path): ?self
    {
        if (!self::isUnder($path)) {
            return null;
        }
        $parts = explode('/', substr($path, strlen(self::PREFIX) + 1), 2);

        return new self($parts[0], '/' . trim($parts[1] ?? '', '/'));
    }

    /** The path as everything but the address's own reader sees it. */
    public static function masked(#[\SensitiveParameter] string $path): string
    {
        return self::isUnder($path) ? self::PREFIX : $path;
    }

    /** Replaces the secret part of every such address in a text. */
    public static function redact(string $text): string
    {
        return stripos($text, 'plex-provider') === false ? $text : preg_replace(self::PATTERN, '$1' . UrlRedactor::PLACEHOLDER, $text) ?? UrlRedactor::PLACEHOLDER;
    }

    /** Whether the secret is this one, in a time that does not tell where they differ. */
    public function holds(#[\SensitiveParameter] string $secret): bool
    {
        return $secret !== '' && hash_equals($secret, $this->secret);
    }

    /** Whether the secret's hash is this one, which is how an address that was replaced is known. */
    public function hasHash(string $hash): bool
    {
        return $hash !== '' && hash_equals($hash, self::hash($this->secret));
    }

    public static function hash(#[\SensitiveParameter] string $secret): string
    {
        return hash('sha256', $secret);
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['secret' => UrlRedactor::PLACEHOLDER, 'rest' => $this->rest];
    }

    private static function isUnder(#[\SensitiveParameter] string $path): bool
    {
        return strncasecmp($path, self::PREFIX . '/', strlen(self::PREFIX) + 1) === 0;
    }
}

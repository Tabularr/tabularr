<?php

declare(strict_types=1);

namespace App\Notifications;

/**
 * An http or https address a chat or push target stores, split into the parts its type
 * checks.
 *
 * A user name and password written into the address become a Basic `Authorization` header and
 * leave the address, so the request carries the credential once and in the header. The
 * address is a stored secret, so nothing here reaches a log.
 */
final readonly class NotificationAddress
{
    private function __construct(
        public string $origin,
        public string $path,
        public string $query,
        #[\SensitiveParameter]
        public ?string $authorization,
    ) {}

    /** The address's parts, or null for one that is not http or https with a host. */
    public static function parse(#[\SensitiveParameter] string $value): ?self
    {
        $parts = parse_url(trim($value));
        if ($parts === false) {
            return null;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['fragment'])) {
            return null;
        }
        $user = rawurldecode((string) ($parts['user'] ?? ''));
        $password = rawurldecode((string) ($parts['pass'] ?? ''));

        return new self(
            $scheme . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : ''),
            (string) ($parts['path'] ?? ''),
            (string) ($parts['query'] ?? ''),
            $user === '' && $password === '' ? null : 'Authorization: Basic ' . base64_encode($user . ':' . $password),
        );
    }

    /** The address without its credentials, with `$path` in place of its own when given. */
    public function url(?string $path = null): string
    {
        return $this->origin . ($path ?? $this->path) . ($path === null && $this->query !== '' ? '?' . $this->query : '');
    }
}

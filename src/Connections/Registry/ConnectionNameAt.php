<?php

declare(strict_types=1);

namespace App\Connections\Registry;

/**
 * The name a person gave the connection a request went to, found from the request's address.
 *
 * A client that is handed only a server's address and key, such as the Plex and Jellyfin clients,
 * words the sentence for a failed request with it, so the Events row and the message of the task
 * that read the server name "Lab Jellyfin" rather than the type or "The media server". The
 * connection is the one whose address has the request's scheme, host, and port, and whose base
 * path the request's path starts with, the longest such path first and a connection that is on
 * before one that is off. A request to no connection's address keeps the name the caller passes.
 */
class ConnectionNameAt
{
    public function __construct(private readonly ConnectionRegistry $registry) {}

    /** The name of the connection the URL is at, or `$fallback` when it is at no connection's address. */
    public function nameAt(string $url, string $fallback): string
    {
        $best = $this->at($url)[0] ?? null;

        return match (true) {
            $best === null     => $fallback,
            $best->name !== '' => $best->name,
            default            => $best->id,
        };
    }

    /**
     * The connections the URL is at, which are several when they share one address and are all on
     * or all off, and none when it is at no connection's address.
     *
     * @return list<Connection>
     */
    public function at(string $url): array
    {
        $target = self::place($url);
        if ($target === null) {
            return [];
        }
        $best = [];
        $bestRank = -1;
        foreach ($this->registry->getConnections() as $connection) {
            $base = self::place(ConnectionHttp::baseUrl($connection->toArray()));
            if ($base === null || $base['origin'] !== $target['origin'] || !str_starts_with($target['path'] . '/', $base['path'] . '/')) {
                continue;
            }
            // A longer base path is the closer match, and between two at one address the one
            // that is on is the one a request goes to.
            $rank = strlen($base['path']) * 2 + ($connection->enabled ? 1 : 0);
            if ($rank >= $bestRank) {
                $best = $rank === $bestRank ? [...$best, $connection] : [$connection];
                $bestRank = $rank;
            }
        }

        return $best;
    }

    /**
     * A URL's scheme, host, and port, with the scheme's own port where it names none, and its
     * path without a trailing slash, or null for a URL with no host.
     *
     * @return array{origin: string, path: string}|null
     */
    private static function place(string $url): ?array
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['host']) || $parts['host'] === '') {
            return null;
        }
        $scheme = strtolower($parts['scheme'] ?? 'http');
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        return [
            'origin' => $scheme . '://' . strtolower(trim($parts['host'], '[]')) . ':' . $port,
            'path' => rtrim($parts['path'] ?? '', '/'),
        ];
    }
}

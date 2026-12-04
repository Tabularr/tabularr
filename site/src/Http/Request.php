<?php

declare(strict_types=1);

namespace Site\Http;

/**
 * The method, the path and the search inputs of one request. The site reads nothing else.
 */
final readonly class Request
{
    /** The query string keys the site reads, which only `/search` uses. */
    public const array QUERY_KEYS = ['q', 'section'];

    /**
     * @param array<string, string> $query   The values of the kept keys the request carries as text.
     * @param string                $machine The name a local preview was opened by, or the empty string
     *                                       on a real host.
     */
    public function __construct(
        public string $method,
        public string $path,
        public array $query = [],
        public string $machine = '',
    ) {}

    /**
     * Reads the request from the server globals. Of the query string, only the given keys are kept.
     *
     * @param list<string> $keys
     */
    public static function fromGlobals(array $keys = self::QUERY_KEYS): self
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $uri    = $_SERVER['REQUEST_URI'] ?? '/';
        $path   = self::path(is_string($uri) ? $uri : '/');

        $query = [];
        foreach ($keys as $key) {
            if (is_string($_GET[$key] ?? null)) {
                $query[$key] = $_GET[$key];
            }
        }

        return new self(
            is_string($method) ? strtoupper($method) : 'GET',
            $path,
            $query,
            self::machine(),
        );
    }

    /**
     * The path of the address a server gives in `REQUEST_URI`: the part before `?`, with a run of slashes at its start
     * read as one. `parse_url()` read an address that starts with `//` as a host name followed by a path, so
     * `//api/1/index.json` reached `/1/index.json` and `///api/1/index.json` reached the home page, where each now
     * reaches the route its path names. A slash inside the path stays as it came.
     */
    public static function path(string $uri): string
    {
        $path = explode('?', $uri, 2)[0];

        return '/' . ltrim($path, '/');
    }

    /**
     * The name this machine's own preview server was opened by. Only PHP's development server
     * reads the host, and only a name of this machine, so no visitor can choose a link's host.
     */
    private static function machine(): string
    {
        $host = PHP_SAPI === 'cli-server' ? $_SERVER['HTTP_HOST'] ?? '' : '';

        return is_string($host) && preg_match('~^(127\\.0\\.0\\.1|localhost|[a-z0-9-]+(?:\\.[a-z0-9-]+)*\\.localhost)(?::\\d+)?$~D', $host, $m) === 1 ? $m[1] : '';
    }

    public function input(string $key): string
    {
        return $this->query[$key] ?? '';
    }
}

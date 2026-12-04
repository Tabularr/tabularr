<?php

declare(strict_types=1);

namespace PresetSite\Http;

use Site\Http\Request;

/**
 * One request with everything the site reads of it: its path and query, the fields of a sent form,
 * the cookies, and where it came from.
 *
 * The address is the connection's own. A forwarding header is never read, because any visitor can
 * write one.
 */
final readonly class WebRequest
{
    /** The query string keys of a sign-in: where it leads, and those of GitHub's answer. */
    public const array SIGN_IN_KEYS = ['to', 'code', 'state', 'error'];

    /** The query string key of the preset a new version replaces. */
    public const array SUBMIT_KEYS = ['replaces'];

    /** The query string key of a later part of the list for the app. */
    public const array API_KEYS = ['list'];

    /** More than any form of the site sends, and more than a message of GitHub's that the site reads. */
    public const int MAX_BYTES = 262_144;

    /** The headers the site reads, by lowercase name. */
    private const array HEADERS = [
        'accept-encoding'     => 'HTTP_ACCEPT_ENCODING',
        'content-type'        => 'CONTENT_TYPE',
        'if-none-match'       => 'HTTP_IF_NONE_MATCH',
        'origin'              => 'HTTP_ORIGIN',
        'sec-fetch-site'      => 'HTTP_SEC_FETCH_SITE',
        'user-agent'          => 'HTTP_USER_AGENT',
        'x-draw-mode'         => 'HTTP_X_DRAW_MODE',
        'x-draw-seal'         => 'HTTP_X_DRAW_SEAL',
        'x-draw-time'         => 'HTTP_X_DRAW_TIME',
        'x-github-event'      => 'HTTP_X_GITHUB_EVENT',
        'x-hub-signature-256' => 'HTTP_X_HUB_SIGNATURE_256',
    ];

    /**
     * @param array<string, string> $fields  The sent form's fields that hold text.
     * @param array<string, string> $cookies The cookies that hold text.
     * @param array<string, string> $headers The headers the site reads, by lowercase name.
     * @param string                $body    The raw body of a request that is JSON, and empty for any other.
     */
    public function __construct(
        public Request $page,
        public array $fields = [],
        public array $cookies = [],
        public array $headers = [],
        public string $address = '',
        public int $bytes = 0,
        public string $body = '',
    ) {}

    /**
     * A plain read of a page.
     *
     * @param array<string, string> $query
     */
    public static function get(string $path, array $query = [], string $method = 'GET'): self
    {
        return new self(new Request($method, $path, $query));
    }

    /**
     * Reads the request from the server globals. Of the query string, only the given keys are kept.
     *
     * @param list<string> $keys
     */
    public static function fromGlobals(array $keys): self
    {
        $headers = array_map(self::server(...), self::HEADERS);
        $fields  = self::texts($_POST);
        $body    = self::isType($headers['content-type'], 'application/json') ? (string) file_get_contents('php://input', length: self::MAX_BYTES + 1) : '';

        return new self(
            Request::fromGlobals($keys),
            $fields,
            self::texts($_COOKIE),
            $headers,
            self::server('REMOTE_ADDR'),
            max(array_sum(array_map(strlen(...), $fields)), strlen($body), (int) self::server('CONTENT_LENGTH')),
            $body,
        );
    }

    public function method(): string
    {
        return $this->page->method;
    }

    public function path(): string
    {
        return $this->page->path;
    }

    public function query(string $key): string
    {
        return $this->page->input($key);
    }

    public function field(string $name): string
    {
        return $this->fields[$name] ?? '';
    }

    public function cookie(string $name): string
    {
        return $this->cookies[$name] ?? '';
    }

    public function header(string $name): string
    {
        return $this->headers[$name] ?? '';
    }

    public function isPost(): bool
    {
        return $this->page->method === 'POST';
    }

    public function isTooLarge(): bool
    {
        return $this->bytes > self::MAX_BYTES;
    }

    /** Whether the body is in the encoding a form of this site sends. */
    public function isForm(): bool
    {
        return self::isType($this->header('content-type'), 'application/x-www-form-urlencoded');
    }

    /**
     * Whether a page of this site sent the form. Every browser names the sending site on a form that
     * posts, so a form that names none is refused.
     *
     * @param string $url The site's own address.
     */
    public function isFrom(string $url): bool
    {
        return $this->header('origin') === $url && in_array($this->header('sec-fetch-site'), ['', 'same-origin'], true);
    }

    private static function isType(string $header, string $type): bool
    {
        return strtolower(trim(explode(';', $header)[0])) === $type;
    }

    /**
     * @param array<array-key, mixed> $values
     * @return array<string, string>
     */
    private static function texts(array $values): array
    {
        $texts = [];
        foreach ($values as $name => $value) {
            if (is_string($name) && is_string($value)) {
                $texts[$name] = $value;
            }
        }

        return $texts;
    }

    private static function server(string $key): string
    {
        $value = $_SERVER[$key] ?? '';

        return is_string($value) ? $value : '';
    }
}

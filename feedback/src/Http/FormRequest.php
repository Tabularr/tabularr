<?php

declare(strict_types=1);

namespace FeedbackSite\Http;

use FeedbackSite\Inbox\Cookies;
use SensitiveParameter;
use Site\Http\Request;

/**
 * One request: its method, its path, and for a sent form the fields and where they came from.
 *
 * The address is the connection's own. A forwarding header is never read, because any visitor can
 * write one. Of the query string and the cookies, only the Inbox's own are kept.
 */
final readonly class FormRequest
{
    /** More than every field at its limit takes in the form's encoding, with room to spare. */
    public const int MAX_BYTES = 98_304;

    /** The query string keys the Inbox reads: GitHub's answer, a page, and a download's days. */
    public const array QUERY_KEYS = ['code', 'state', 'error', 'page', 'days'];

    /**
     * @param array<string, string> $fields  The sent fields that hold text.
     * @param array<string, string> $query   The values of the kept query string keys.
     * @param array<string, string> $cookies The Inbox's own cookies the browser sent.
     */
    public function __construct(
        public string $method,
        public string $path,
        public array $fields = [],
        public string $address = '',
        public string $contentType = 'application/x-www-form-urlencoded',
        public int $bytes = 0,
        public string $origin = '',
        public string $host = '',
        public string $machine = '',
        public string $fetchSite = '',
        public array $query = [],
        #[SensitiveParameter]
        public array $cookies = [],
    ) {}

    /** Reads the request from the server globals. */
    public static function fromGlobals(): self
    {
        $request = Request::fromGlobals(self::QUERY_KEYS);
        $fields  = [];
        foreach ($_POST as $name => $value) {
            if (is_string($name) && is_string($value)) {
                $fields[$name] = $value;
            }
        }
        $cookies = [];
        foreach (Cookies::NAMES as $name) {
            if (is_string($_COOKIE[$name] ?? null)) {
                $cookies[$name] = $_COOKIE[$name];
            }
        }

        return new self(
            $request->method,
            $request->path,
            $fields,
            self::server('REMOTE_ADDR'),
            self::server('CONTENT_TYPE'),
            max(array_sum(array_map(strlen(...), $fields)), (int) self::server('CONTENT_LENGTH')),
            self::server('HTTP_ORIGIN'),
            self::server('HTTP_HOST'),
            $request->machine,
            self::server('HTTP_SEC_FETCH_SITE'),
            $request->query,
            $cookies,
        );
    }

    public function field(string $name): string
    {
        return $this->fields[$name] ?? '';
    }

    /** A kept query string value, and empty when the request has none. */
    public function query(string $key): string
    {
        return $this->query[$key] ?? '';
    }

    /** A cookie of the Inbox, and empty when the browser sent none. */
    public function cookie(string $name): string
    {
        return $this->cookies[$name] ?? '';
    }

    public function isTooLarge(): bool
    {
        return $this->bytes > self::MAX_BYTES;
    }

    /** Whether the body is in the encoding the form sends. */
    public function isForm(): bool
    {
        return strtolower(trim(explode(';', $this->contentType)[0])) === 'application/x-www-form-urlencoded';
    }

    /** Whether the browser says that a page of another website sent the form. Some browsers hide where. */
    public function isFromElsewhere(): bool
    {
        return $this->fetchSite === 'cross-site'
            || !in_array($this->origin, ['', 'null'], true) && preg_replace('~^https?://~', '', $this->origin) !== $this->host;
    }

    private static function server(string $key): string
    {
        $value = $_SERVER[$key] ?? '';

        return is_string($value) ? $value : '';
    }
}

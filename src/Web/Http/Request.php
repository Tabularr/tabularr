<?php

declare(strict_types=1);

namespace App\Web\Http;

use App\Config\SettingsRegistry;
use App\Core\Http\InputNulByteRefusals;
use App\Core\Net\SecretPath;
use App\Core\Utils\Cast;
use App\Core\Utils\NulByteSweep;

class Request
{
    private readonly string $method;
    private readonly string $path;
    /** @var array<string, mixed> */
    private array $query;
    /** @var array<string, mixed> */
    private readonly array $headers;
    /** Sixteen hex digits, minted per request and kept across {@see withRouteParams()}. */
    private readonly string $requestId;

    private readonly RequestBody $body;

    /** The secret part of the path, which {@see getPath()} leaves out, or null for every other path. */
    private readonly ?SecretPath $secretPath;

    /** Whether the gate found {@see SecretPath} to be the address's own. */
    private bool $secretPathAccepted = false;

    /**
     * @param array<string, mixed> $query
     * @param array<mixed> $headers
     * @param array<string, mixed>|RequestBody $body
     * @param array<string, mixed> $routeParams
     * @param list<string> $repeatedQueryNames The query parameters the URL named more than once.
     */
    public function __construct(
        string $method,
        string $path,
        array $query = [],
        array $headers = [],
        array|RequestBody $body = [],
        /** @var array<string, mixed> */
        private readonly array $routeParams = [],
        ?string $requestId = null,
        private readonly array $repeatedQueryNames = [],
    ) {
        $this->method = strtoupper($method);
        $path = $this->normalizePath($path);
        $this->secretPath = SecretPath::of($path);
        $this->path = SecretPath::masked($path);
        $this->query = $query;
        $this->headers = $this->normalizeHeaders($headers);
        $this->body = is_array($body) ? RequestBody::ofFields($body) : $body;
        $this->requestId = $requestId ?? bin2hex(random_bytes(8));
    }

    public static function fromGlobals(): self
    {
        /** @var array<string, mixed> $_SERVER */
        /** @var array<string, mixed> $_GET */
        /** @var array<string, mixed> $_POST */
        return self::fromInputs($_SERVER, $_GET, $_POST, function_exists('getallheaders') ? getallheaders() : null, static fn(int $maxBytes): string|false => file_get_contents('php://input', length: max(0, $maxBytes)));
    }

    /**
     * Builds a request from supplied inputs.
     * The body reader stays lazy so binary uploads remain available for streaming.
     *
     * The body is read here and not decoded, because this runs for every caller before any of
     * them signs in. {@see RequestBody} decodes it once the caller proved who it is. One past
     * {@see SettingsRegistry::REQUEST_BODY_MAX_BYTES} is not kept. `Content-Length` refuses it
     * unread. A chunked body sends no length, so the reader is asked for one byte past the limit
     * and no more.
     *
     * A header map with no Host takes the server's `HTTP_HOST`. Go's net/http moves Host out of
     * the header map, so under FrankenPHP `getallheaders()` never carries it.
     *
     * @param array<string, mixed> $server
     * @param array<string, mixed> $query
     * @param array<string, mixed> $post
     * @param array<mixed>|null $headers Null selects the server header fallback.
     * @param \Closure(int): (string|false) $readBody Reads at most the number of bytes it is given.
     * @param int|null $phpPostLimit PHP's `post_max_size` in bytes, 0 for none, or null to read it.
     * @param int|null $phpFieldLimit PHP's `max_input_vars`, 0 for none, or null to read it.
     */
    public static function fromInputs(array $server, array $query, array $post, ?array $headers, \Closure $readBody, ?int $phpPostLimit = null, ?int $phpFieldLimit = null): self
    {
        $method = Cast::toString($server['REQUEST_METHOD'] ?? 'GET');
        $path = parse_url(Cast::toString($server['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';

        $headers ??= self::extractHeaders($server);
        $serverHost = $server['HTTP_HOST'] ?? null;
        $hasHost = array_any(array_keys($headers), static fn(int|string $name): bool => strcasecmp((string) $name, 'Host') === 0);
        if (!$hasHost && is_string($serverHost)) {
            $headers['Host'] = $serverHost;
        }

        $described = strtoupper($method) . ' ' . SecretPath::masked($path);
        $query = self::swept($query, 'A query parameter of the request ' . $described);

        return new self(
            $method,
            $path,
            $query,
            $headers,
            self::bodyOf($server, $post, $readBody, $phpPostLimit ?? self::phpPostLimit(ini_get('post_max_size')), $phpFieldLimit ?? (int) ini_get('max_input_vars'), 'A field of the request ' . $described),
            repeatedQueryNames: self::repeatedNames(Cast::toString($server['REQUEST_URI'] ?? '')),
        );
    }

    /**
     * The fields with every text that holds a NUL byte left out, as {@see NulByteSweep} leaves
     * them out, with the refusals held for the kernel to log. A request from outside is swept
     * here and in {@see RequestBody} where it is taken in, so the raw readers, such as
     * {@see getBodyParams()} and {@see getInputParam()}, never hand on such a text either.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private static function swept(array $fields, string $whose): array
    {
        $sweep = NulByteSweep::of($fields, $whose);
        if ($sweep->isClean()) {
            return $fields;
        }
        InputNulByteRefusals::hold($sweep);

        /** @var array<string, mixed> */
        return is_array($sweep->value) ? $sweep->value : [];
    }

    /**
     * The query parameters a URL names more than once. PHP keeps the last value of each.
     *
     * @return list<string>
     */
    private static function repeatedNames(string $uri): array
    {
        $mark = strpos($uri, '?');
        if ($mark === false) {
            return [];
        }
        $seen = [];
        foreach (explode('&', substr($uri, $mark + 1)) as $pair) {
            $name = urldecode(explode('=', $pair, 2)[0]);
            $seen[$name] = ($seen[$name] ?? 0) + 1;
        }
        unset($seen['']);

        return array_map(strval(...), array_keys(array_filter($seen, static fn(int $count): bool => $count > 1)));
    }

    /**
     * @param array<string, mixed> $server
     * @param array<string, mixed> $post
     * @param \Closure(int): (string|false) $readBody
     * @param string $whose What a refusal of a field with a NUL byte names, as {@see NulByteSweep::of()} takes it.
     */
    private static function bodyOf(array $server, array $post, \Closure $readBody, int $phpPostLimit, int $phpFieldLimit, string $whose): RequestBody
    {
        $declared = self::declaredLength($server);
        // PHP parsed the form before any of this code ran, bounded by `post_max_size` and
        // `max_input_vars`. A chunked one declares no length, so its values say what it weighs.
        // PHP keeps the first `max_input_vars` values and drops the rest with only a warning,
        // so a form that holds that many may have lost some, and acting on part of a choice
        // could remove a third of what a person checked.
        if ($post !== [] && $phpFieldLimit > 0 && self::valueCount($post) >= $phpFieldLimit) {
            return RequestBody::cutShort();
        }
        if ($post !== []) {
            return RequestBody::ofFields(self::swept($post, $whose), min($declared > 0 ? $declared : self::valueBytes($post), SettingsRegistry::REQUEST_BODY_MAX_BYTES));
        }
        $contentType = Cast::toString($server['CONTENT_TYPE'] ?? '');
        // PHP drops a form past `post_max_size` whole, so it arrives with no fields.
        if ($phpPostLimit > 0 && $declared > $phpPostLimit && in_array(self::mediaType($contentType), ['application/x-www-form-urlencoded', 'multipart/form-data'], true)) {
            return RequestBody::oversized();
        }
        // A binary body is left in php://input for the controller to stream. An upload
        // chunk is megabytes, and reading it here would hold it in memory to parse as a
        // form it is not.
        if (self::isBinaryBody($contentType)) {
            return RequestBody::ofFields([]);
        }
        if ($declared > SettingsRegistry::REQUEST_BODY_MAX_BYTES) {
            return RequestBody::oversized();
        }
        $raw = $readBody(SettingsRegistry::REQUEST_BODY_MAX_BYTES + 1);
        if (!is_string($raw)) {
            return RequestBody::ofFields([]);
        }

        return strlen($raw) > SettingsRegistry::REQUEST_BODY_MAX_BYTES
            ? RequestBody::oversized()
            : RequestBody::undecoded($raw, $contentType, $whose);
    }

    /**
     * The bytes of a parsed form's values, without its keys.
     *
     * @param array<mixed> $fields
     */
    private static function valueBytes(array $fields): int
    {
        $bytes = 0;
        array_walk_recursive($fields, static function (mixed $value) use (&$bytes): void {
            $bytes += is_string($value) ? strlen($value) : 0;
        });

        return $bytes;
    }

    /**
     * The values of a parsed form, each value of a list counted as PHP counts it against
     * `max_input_vars`.
     *
     * @param array<mixed> $fields
     */
    private static function valueCount(array $fields): int
    {
        $count = 0;
        array_walk_recursive($fields, static function () use (&$count): void {
            $count++;
        });

        return $count;
    }

    /**
     * PHP's `post_max_size` as bytes, as `8M`, `512K`, or `1G` writes it. 0 is no limit, and so
     * is a value PHP would not read.
     */
    public static function phpPostLimit(string|false $value): int
    {
        if ($value === false || preg_match('/^\s*(\d{1,12})\s*([kmg]?)\s*$/iD', $value, $match) !== 1) {
            return 0;
        }

        return (int) $match[1] * match (strtolower($match[2])) {
            'k' => 1024,
            'm' => 1024 ** 2,
            'g' => 1024 ** 3,
            default => 1,
        };
    }

    /**
     * The `Content-Length` the request declares, or 0 when it declares none.
     *
     * @param array<string, mixed> $server
     */
    private static function declaredLength(array $server): int
    {
        $length = trim(Cast::toString($server['CONTENT_LENGTH'] ?? ''));

        // A value past PHP_INT_MAX reads as PHP_INT_MAX, which is past every limit.
        return ctype_digit($length) ? (int) $length : 0;
    }

    /** True for a content type that declares a JSON body, a JSON Merge Patch included. */
    public static function isJsonBody(string $contentType): bool
    {
        return in_array(self::mediaType($contentType), ['application/json', 'application/merge-patch+json'], true);
    }

    /** The media type of a `Content-Type` value, lowercase and without its parameters. */
    public static function mediaType(string $contentType): string
    {
        return strtolower(trim(explode(';', $contentType)[0]));
    }

    /**
     * Whether the body was declared JSON and did not decode to an array, such as a truncated
     * object. Its fields are then unknown, so a JSON endpoint refuses it.
     */
    public function hasUnreadableJsonBody(): bool
    {
        return $this->body->hasUnreadableJson();
    }

    /**
     * Whether the body was past {@see SettingsRegistry::REQUEST_BODY_MAX_BYTES}. It was not
     * kept, so the request carries no fields, and the kernel refuses it before the session.
     */
    public function hasOversizedBody(): bool
    {
        return $this->body->isOversized();
    }

    /**
     * Lets the body be decoded past the signed-out limit. Only the code that established who the
     * caller is calls it: the kernel for a signed-in one, and
     * {@see \App\Web\Api\ApiAuthGuard} for a valid token.
     */
    public function acceptBody(): void
    {
        $this->body->accept();
    }

    /**
     * Why this request's body cannot be read, or null when it can. A request with a refused body
     * carries no fields, so it is answered `413` rather than handled.
     */
    public function bodyRefusal(): ?RequestBodyRefusal
    {
        return $this->body->refusal();
    }

    /** What the body weighs, whether or not it was decoded. */
    public function bodyBytes(): int
    {
        return $this->body->bytes();
    }

    /** True for the content type whose body {@see fromGlobals()} never reads. */
    public static function isBinaryBody(string $contentType): bool
    {
        return strtolower(trim(explode(';', $contentType)[0])) === 'application/octet-stream';
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    /** The secret part of a path under {@see SecretPath::PREFIX} and what follows it, or null. */
    public function secretPath(): ?SecretPath
    {
        return $this->secretPath;
    }

    /** Marks the secret part as the address's own. Only the kernel calls it, for the gate that checked it. */
    public function acceptSecretPath(): void
    {
        $this->secretPathAccepted = $this->secretPath !== null;
    }

    /** Whether this request carries the address's own secret, so it is served without signing in. */
    public function hasAcceptedSecretPath(): bool
    {
        return $this->secretPathAccepted;
    }

    public function getQueryParam(string $key, mixed $default = null): mixed
    {
        return $this->query[$key] ?? $default;
    }

    /**
     * Inject a query parameter so that fromRequest()-style factories pick it up.
     * Useful for applying server-side defaults before passing the request to services.
     */
    public function withQueryParam(string $key, ?string $value): void
    {
        if ($value === null) {
            unset($this->query[$key]);
        } else {
            $this->query[$key] = $value;
        }
    }

    /**
     * This request with `$values` as its query's `$key`, a list of IDs or one ID.
     *
     * @param list<int>|int $values
     */
    public function withQueryIds(string $key, array|int $values): self
    {
        $request = clone $this;
        $request->query[$key] = $values;

        return $request;
    }

    /**
     * This request with `$values` as its body's field `$key`, a list of IDs or one ID, and every
     * other field as it was.
     *
     * @param list<int>|int $values
     */
    public function withBodyIds(string $key, array|int $values): self
    {
        $body = RequestBody::ofFields([$key => $values] + $this->body->fields(), $this->body->bytes());

        return new self($this->method, $this->path, $this->query, $this->headers, $body, $this->routeParams, $this->requestId, $this->repeatedQueryNames);
    }

    /** @return array<string, mixed> */
    public function getQueryParams(): array
    {
        return $this->query;
    }

    /** @return list<string> The query parameters the URL named more than once, of which PHP keeps the last. */
    public function repeatedQueryNames(): array
    {
        return $this->repeatedQueryNames;
    }

    // Typed query accessors for filters and paging. An absent param falls back to the
    // default.

    public function getStringQuery(string $key, string $default = ''): string
    {
        return Cast::toString(self::withoutNul($this->getQueryParam($key, $default), $default), $default);
    }

    /**
     * A query parameter that the page encoded once more itself, such as a folder's path, decoded
     * with `rawurldecode()`, or an empty text when the decoded text holds a NUL byte.
     *
     * The request's own sweep sees the parameter before this second decode, so `%2500` passes it
     * as the text `%00` and only turns into a NUL byte here. This decode is swept the same way,
     * so its refusal is logged with the request's other refusals and the path reads as not sent.
     */
    public function getDecodedStringQuery(string $key): string
    {
        return self::decodedOnceMore($this->getStringQuery($key), 'The query parameter ' . $key . ' of the request ' . $this->method . ' ' . $this->path . ', decoded once more');
    }

    /**
     * `$encoded` decoded with `rawurldecode()`, or an empty text when the decoded text holds a NUL
     * byte, whose refusal {@see InputNulByteRefusals} holds for the kernel to log. `$whose` names
     * where the text came from, as {@see NulByteSweep::of()} takes it.
     */
    public static function decodedOnceMore(string $encoded, string $whose): string
    {
        $sweep = NulByteSweep::of(rawurldecode($encoded), $whose);
        InputNulByteRefusals::hold($sweep);

        return is_string($sweep->value) ? $sweep->value : '';
    }

    public function getIntQuery(string $key, int $default = 0): int
    {
        return Cast::toInt($this->getQueryParam($key, $default), $default);
    }

    public function getBoolQuery(string $key, bool $default = false): bool
    {
        return Cast::toBool($this->getQueryParam($key, $default), $default);
    }

    /** Null when the param is absent or blank, for a caller to which "not sent" means something. */
    public function getStringQueryOrNull(string $key): ?string
    {
        return Cast::toStringOrNull(self::withoutNul($this->getQueryParam($key), null));
    }

    /** Null when the param is absent/non-numeric. */
    public function getIntQueryOrNull(string $key): ?int
    {
        return Cast::toIntOrNull($this->getQueryParam($key));
    }

    // Typed input accessors, reading the body first, then the route, then the query.

    public function getStringInput(string $key, string $default = ''): string
    {
        return Cast::toString(self::withoutNul($this->getInputParam($key, $default), $default), $default);
    }

    public function getIntInput(string $key, int $default = 0): int
    {
        return Cast::toInt($this->getInputParam($key, $default), $default);
    }

    public function getBoolInput(string $key, bool $default = false): bool
    {
        return Cast::toBool($this->getInputParam($key, $default), $default);
    }

    /**
     * Null when the field is absent or blank, so a field a person can empty, whose empty value
     * means "clear it", reads through getStringInputIfSent() instead.
     */
    public function getStringInputOrNull(string $key): ?string
    {
        return Cast::toStringOrNull(self::withoutNul($this->getInputParam($key), null));
    }

    /**
     * The field as text, an empty one included, or null only when the request leaves it out,
     * so an edit can tell "keep what is stored" from "the person emptied this field". A value
     * that holds a NUL byte reads as not sent, as everywhere else.
     */
    public function getStringInputIfSent(string $key): ?string
    {
        $value = self::withoutNul($this->getInputParam($key), null);

        return $value === null ? null : Cast::toString($value);
    }

    /** Null when the field is absent/non-numeric. */
    public function getIntInputOrNull(string $key): ?int
    {
        return Cast::toIntOrNull($this->getInputParam($key));
    }

    // Typed route accessors for path params.

    public function getStringRoute(string $key, string $default = ''): string
    {
        return Cast::toString(self::withoutNul($this->getRouteParam($key, $default), $default), $default);
    }

    public function getIntRoute(string $key, int $default = 0): int
    {
        return Cast::toInt($this->getRouteParam($key, $default), $default);
    }

    /** A positive id, or null, so a caller guards with `=== null` rather than `< 1`. */
    public function getRouteId(string $key = 'id'): ?int
    {
        return Cast::toPositiveIntOrNull($this->getRouteParam($key));
    }

    /**
     * A positive id written as plain decimal digits with no leading zero, or null. `1e3`,
     * `1.5`, `+3` and `007` are null, where {@see getRouteId()} reads them as numbers. The
     * public API reads its ids with this, so one id has one spelling. A param set as an
     * integer has no spelling, and counts when it is positive.
     */
    public function getStrictRouteId(string $key = 'id'): ?int
    {
        $raw = $this->getRouteParam($key);
        if (is_int($raw)) {
            return $raw > 0 ? $raw : null;
        }
        if (!is_string($raw) || !ctype_digit($raw)) {
            return null;
        }
        $id = (int) $raw;

        return $id > 0 && (string) $id === $raw ? $id : null;
    }

    public function getBodyParam(string $key, mixed $default = null): mixed
    {
        return $this->body->fields()[$key] ?? $default;
    }

    /** @return array<string, mixed> */
    public function getBodyParams(): array
    {
        return $this->body->fields();
    }

    public function getInputParam(string $key, mixed $default = null): mixed
    {
        $body = $this->body->fields();
        if (array_key_exists($key, $body)) {
            return $body[$key];
        }

        // PHP converts '.' to '_' in $_POST keys under some configurations.
        // Fall back to the underscore version so dotted keys like "ui.show_poster_in_detail" resolve.
        $underscoreKey = str_replace('.', '_', $key);
        if ($underscoreKey !== $key && array_key_exists($underscoreKey, $body)) {
            return $body[$underscoreKey];
        }

        if (array_key_exists($key, $this->routeParams)) {
            return $this->routeParams[$key];
        }

        return $this->query[$key] ?? $default;
    }

    /**
     * The default in place of a text that holds a NUL byte, so the typed string reads above
     * read such a text as not sent.
     *
     * No field of a form, a query, or a route holds a NUL byte honestly, and a path that holds
     * one makes PHP 8.6's `is_file()`, `is_dir()`, and the other stat calls throw a ValueError,
     * where PHP 8.5 returns false. Reading it as not sent gives the refusal of a missing path on
     * both versions.
     */
    private static function withoutNul(mixed $value, mixed $default): mixed
    {
        return is_string($value) && str_contains($value, "\0") ? $default : $value;
    }

    public function getRouteParam(string $key, mixed $default = null): mixed
    {
        return $this->routeParams[$key] ?? $default;
    }

    /** @return array<string, mixed> */
    public function getRouteParams(): array
    {
        return $this->routeParams;
    }

    /**
     * This request with the parameters the router read from its address, each text that holds a
     * NUL byte left out as a query parameter's is.
     *
     * @param array<string, mixed> $routeParams
     */
    public function withRouteParams(array $routeParams): self
    {
        $routeParams = self::swept($routeParams, 'A route parameter of the request ' . $this->method . ' ' . $this->path);

        return new self($this->method, $this->path, $this->query, $this->headers, $this->body, $routeParams, $this->requestId, $this->repeatedQueryNames);
    }

    /**
     * The GET request at `$path` that this posted request stands for, with the decoded body's
     * fields as its query, this request's headers, and no body.
     *
     * A selection of thousands of rows is too long for an address, so the page posts it as a
     * JSON body, and {@see \App\Web\Routing\Router::getWithPostedQuery()} hands the GET handler
     * this request. Each value takes the shape PHP gives a query string's value, a string or a
     * map of them, so the handler reads it exactly as it reads an address: a number becomes its
     * digits, true and false become "1" and "0", and null becomes "". A list of whole numbers is
     * the one exception and stays a list of integers, because the page posts a selection's ids
     * as numbers, and every handler reads such a list through {@see Cast}, which reads both. A
     * name takes the shape PHP gives a query's name too, with a space or a dot made an
     * underscore. The post's own address is not part of the query.
     */
    public function asGetOf(string $path): self
    {
        $query = [];
        foreach ($this->body->fields() as $name => $value) {
            $query[strtr(ltrim((string) $name, ' '), [' ' => '_', '.' => '_', '[' => '_'])] = self::queryValue($value);
        }

        return new self('GET', $path, $query, $this->headers, [], $this->routeParams, $this->requestId);
    }

    /**
     * A list already of strings, or of integers, as the page posts a selection's ids, is kept as
     * it is rather than copied, because the ids of a selection of a whole large library take tens
     * of megabytes, and a copy adds about half as much again.
     *
     * @return string|array<array-key, mixed>
     */
    private static function queryValue(mixed $value): string|array
    {
        if (is_array($value) && (array_all($value, static fn(mixed $item): bool => is_string($item))
            || array_all($value, static fn(mixed $item): bool => is_int($item)))) {
            return $value;
        }

        return match (true) {
            is_array($value) => array_map(self::queryValue(...), $value),
            is_bool($value) => $value ? '1' : '0',
            $value === null => '',
            default => Cast::toString($value),
        };
    }

    /**
     * The id `/api/v1` answers in `X-Request-Id` and in a problem's `requestId`, so a caller
     * can quote one id that the log lines of the request also name.
     */
    public function requestId(): string
    {
        return $this->requestId;
    }

    public function isMethod(string $method): bool
    {
        return $this->method === strtoupper($method);
    }

    public function getHeader(string $name, ?string $default = null): ?string
    {
        return Cast::toStringOrNull($this->headers[strtolower($name)] ?? $default);
    }

    /**
     * The token in `Authorization: Bearer <token>`, or '' when the header is absent or uses
     * another scheme. The scheme is case-insensitive per RFC 7235.
     */
    public function bearerToken(): string
    {
        $header = trim((string) $this->getHeader('Authorization', ''));
        if (preg_match('/^Bearer\s+(.+)$/i', $header, $matches) !== 1) {
            return '';
        }

        return trim($matches[1]);
    }

    public function getCookie(string $name, ?string $default = null): ?string
    {
        return $this->getCookieValues($name)[0] ?? $default;
    }

    /**
     * Every value the request carries for the cookie `$name`, in the order the browser sent them.
     *
     * A browser holds one cookie per name and path, and sends the one of the longer path first.
     *
     * @return list<string>
     */
    public function getCookieValues(string $name): array
    {
        $values = [];
        foreach (explode(';', (string) $this->getHeader('Cookie', '')) as $part) {
            $pair = explode('=', trim($part), 2);
            if (count($pair) === 2 && trim($pair[0]) === $name) {
                $values[] = urldecode(trim($pair[1]));
            }
        }

        return $values;
    }

    public function isHtmx(): bool
    {
        return strtolower((string) $this->getHeader('HX-Request', 'false')) === 'true';
    }

    public function wantsJson(): bool
    {
        $accept = strtolower((string) $this->getHeader('Accept', ''));
        return str_contains($accept, 'application/json');
    }

    private function normalizePath(string $path): string
    {
        $path = trim($path);
        if ($path === '' || $path === '/') {
            return '/';
        }

        $path = '/' . ltrim($path, '/');
        return rtrim($path, '/');
    }

    /** @param array<mixed> $headers
     * @return array<string, string>
     */
    private function normalizeHeaders(array $headers): array
    {
        $normalized = [];
        foreach ($headers as $key => $value) {
            $normalized[strtolower(Cast::toString($key))] = is_array($value) ? implode(',', array_map(static fn($v) => Cast::toString($v), $value)) : Cast::toString($value);
        }

        return $normalized;
    }

    /**
     * Extracts headers from HTTP server parameters.
     * @param array<string, mixed> $server
     * @return array<string, string>
     */
    private static function extractHeaders(array $server): array
    {
        $headers = [];
        foreach ($server as $key => $value) {
            if (!str_starts_with(Cast::toString($key), 'HTTP_')) {
                continue;
            }

            $headerName = str_replace('_', '-', substr(Cast::toString($key), 5));
            $headers[$headerName] = Cast::toString($value);
        }

        return $headers;
    }
}

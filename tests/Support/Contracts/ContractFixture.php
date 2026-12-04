<?php

declare(strict_types=1);

namespace Tests\Support\Contracts;

use App\Core\Utils\Cast;
use stdClass;

/**
 * One recorded external HTTP exchange, as it is committed under
 * `tests/Fixtures/Contracts/<product>/<case>.json`.
 *
 * Sonarr, Radarr, Lidarr, Plex, Jellyfin and Emby are moving targets this project does not
 * control, and every integration failure this suite seeds, listed in
 * {@see ContractFixtureLibrary}, was a shape problem. A query parameter the server ignored, a
 * field a request claimed to ask for and the response did not carry, a list that paged
 * differently than assumed. None of them is visible in a hand-written payload, because a
 * hand-written payload says whatever its author believed.
 *
 * The exchange is recorded off a live server by `tools/record-integration-fixtures.php`,
 * redacted, trimmed and committed. The contract tests replay it through the real client and
 * mapper code, which turns two things into failures:
 *
 *  - a parser change that drops a field the recorded payload carries, and
 *  - shape drift, when the recorder is re-run against an upgraded product and the committed
 *    JSON changes.
 *
 * The request is stored as well as the response. The recorder captures what the real client
 * asked for, so the replay lookup key is the URL the client under test builds and nothing in
 * the test restates it. That is what makes Radarr's `addImportExclusion` parameter, and the
 * music walk's comma-joined `AlbumArtistIds`, assertable against a recording rather than
 * against a second copy of the production string.
 *
 * `requestedQuery` is the parsed query string, which is where the Jellyfin `Fields=` contract
 * lives. The test reads the fields the client asked for out of the request and checks them
 * against the keys the response carries. A parameter the client sent more than once is kept as
 * a list, because for Lidarr's batch album route that repetition is the only accepted form.
 */
final readonly class ContractFixture
{
    /**
     * @param string                             $product        `sonarr` | `radarr` | `lidarr` | `plex` | `jellyfin` | `emby`
     * @param string                             $case           file stem, unique per product
     * @param string                             $productVersion version string reported by the server when this was recorded
     * @param string                             $recordedAt     ISO-8601 stamp of the recording run
     * @param string                             $why            one line on what this case is here to pin
     * @param string                             $method         HTTP method the client used
     * @param string                             $url            full URL the client built, with the host canonicalized
     * @param array<string, string|list<string>> $requestedQuery parsed query string of `$url`
     * @param int                                $status         HTTP status the server answered
     * @param array<string, string>              $responseHeaders allowlisted response headers, lowercased
     * @param mixed                              $body           decoded, redacted, trimmed response body
     * @param bool                               $truncated      whether the body is a salvaged prefix of a transfer
     *                                                           the recorder abandoned, as {@see DecodedBody} explains
     * @param array<string, int>                 $trimmed        JSON pointer to original element count, for lists the sampler cut
     */
    public function __construct(
        public string $product,
        public string $case,
        public string $productVersion,
        public string $recordedAt,
        public string $why,
        public string $method,
        public string $url,
        public array  $requestedQuery,
        public int    $status,
        public array  $responseHeaders,
        public mixed  $body,
        public bool   $truncated,
        public array  $trimmed,
    ) {}

    /**
     * Rebuilds a fixture from its committed JSON.
     *
     * Every field is required. A fixture missing its `recorded_at` or `product_version` is one
     * nobody can tell an upgrade from, which is the only reason the stamps are there, so this
     * refuses rather than defaults.
     *
     * `response.truncated` is the exception. It is a property of the recording rather than a
     * stamp, an absent one is unambiguously `false`, and requiring it would refuse every
     * fixture written before the flag existed for no gain.
     *
     * @param array<array-key, mixed> $data
     * @return self|string the fixture, or the reason it could not be read
     */
    public static function fromArray(array $data): self|string
    {
        foreach (['product', 'case', 'product_version', 'recorded_at', 'why', 'request', 'response'] as $key) {
            if (!isset($data[$key])) {
                return 'missing "' . $key . '"';
            }
        }

        $request = $data['request'];
        $response = $data['response'];
        if (!is_array($request) || !is_array($response)) {
            return '"request" and "response" must both be objects';
        }
        if (!array_key_exists('body', $response)) {
            return 'missing "response.body"';
        }

        return new self(
            product        : Cast::toString($data['product']),
            case           : Cast::toString($data['case']),
            productVersion : Cast::toString($data['product_version']),
            recordedAt     : Cast::toString($data['recorded_at']),
            why            : Cast::toString($data['why']),
            method         : Cast::toString($request['method'] ?? 'GET'),
            url            : Cast::toString($request['url'] ?? ''),
            requestedQuery : self::queryMap($request['query'] ?? null),
            status         : Cast::toInt($response['status'] ?? 0),
            responseHeaders: self::stringMap($response['headers'] ?? null),
            body           : $response['body'],
            truncated      : Cast::toBool($response['truncated'] ?? false),
            trimmed        : self::intMap($data['trimmed'] ?? null),
        );
    }

    /**
     * The committed JSON shape.
     *
     * Key order is fixed, so re-recording an unchanged endpoint produces a byte-identical file
     * apart from the stamps. A fixture diff is meant to read as shape drift rather than as a
     * reordering.
     *
     * The three maps are emitted as JSON objects even when empty. PHP encodes an empty array as
     * `[]`, so a fixture with nothing trimmed would say `"trimmed": []` while one with an entry
     * says `"trimmed": {…}`. That is the same field changing JSON type with its contents, which
     * is the shape sloppiness this suite exists to catch in other people's APIs.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'product'         => $this->product,
            'case'            => $this->case,
            'product_version' => $this->productVersion,
            'recorded_at'     => $this->recordedAt,
            'why'             => $this->why,
            'trimmed'         => self::jsonMap($this->trimmed),
            'request'         => [
                'method' => $this->method,
                'url'    => $this->url,
                'query'  => self::jsonMap($this->requestedQuery),
            ],
            'response'        => [
                'status'    => $this->status,
                'truncated' => $this->truncated,
                'headers'   => self::jsonMap($this->responseHeaders),
                'body'      => $this->body,
            ],
        ];
    }

    /**
     * The body as a JSON object/list, or `[]` when the recording is a scalar or null.
     *
     * @return array<array-key, mixed>
     */
    public function bodyArray(): array
    {
        return is_array($this->body) ? $this->body : [];
    }

    /**
     * The body re-encoded as the transport would hand it to a client.
     */
    public function bodyJson(): string
    {
        return (string) json_encode($this->body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * One recorded query parameter, as a single value.
     *
     * A parameter the client repeated collapses to its first value here. A caller that cares
     * about repetition asks {@see queryList()} instead, and a caller reading `Fields` is asking
     * about a parameter that is sent once.
     */
    public function queryValue(string $key): string
    {
        $value = $this->requestedQuery[$key] ?? '';

        return is_array($value) ? Cast::toString($value[0] ?? '') : $value;
    }

    /**
     * One recorded query parameter, as the list of values the client sent. A parameter sent
     * once has one entry, a repeated one has several, and an absent one has none.
     *
     * @return list<string>
     */
    public function queryList(string $key): array
    {
        $value = $this->requestedQuery[$key] ?? null;
        if ($value === null) {
            return [];
        }

        return is_array($value) ? $value : [$value];
    }

    public function hasQuery(string $key): bool
    {
        return array_key_exists($key, $this->requestedQuery);
    }

    /** The replay lookup key, the method plus the URL the recorded client built. */
    public function requestKey(): string
    {
        return $this->method . ' ' . $this->url;
    }

    /**
     * An empty map as something that encodes to `{}` rather than `[]`.
     *
     * @param array<array-key, mixed> $map
     * @return array<array-key, mixed>|stdClass
     */
    private static function jsonMap(array $map): array|stdClass
    {
        return $map === [] ? new stdClass() : $map;
    }

    /**
     * @return array<string, string|list<string>>
     */
    private static function queryMap(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $out = [];
        foreach ($value as $key => $entry) {
            if (!is_array($entry)) {
                $out[Cast::toString($key)] = Cast::toString($entry);
                continue;
            }
            $list = [];
            foreach ($entry as $item) {
                $list[] = Cast::toString($item);
            }
            $out[Cast::toString($key)] = $list;
        }

        return $out;
    }

    /**
     * @return array<string, string>
     */
    private static function stringMap(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $key => $entry) {
            $out[Cast::toString($key)] = Cast::toString($entry);
        }

        return $out;
    }

    /**
     * @return array<string, int>
     */
    private static function intMap(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $key => $entry) {
            $out[Cast::toString($key)] = Cast::toInt($entry);
        }

        return $out;
    }
}

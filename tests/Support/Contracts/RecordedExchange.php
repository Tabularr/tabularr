<?php

declare(strict_types=1);

namespace Tests\Support\Contracts;

use App\Core\Utils\JsonArrayStream;

/**
 * One request/response pair as {@see RecordingHttpClient} saw it, before redaction and
 * trimming. The raw material a {@see ContractFixture} is built from.
 */
final readonly class RecordedExchange
{
    /**
     * How many leading elements are salvaged from a body that was cut off mid-transfer.
     * Comfortably more than {@see FixtureSampler}'s list cap, so the sampler decides what a
     * fixture keeps and this constant does not.
     */
    private const int SALVAGE_ELEMENTS = 25;

    /**
     * @param array<string, string> $responseHeaders allowlisted, lowercased
     * @param string                $body            the response body, exactly as it arrived
     */
    public function __construct(
        public string $method,
        public string $url,
        public int    $status,
        public array  $responseHeaders,
        public string $body,
    ) {}

    /**
     * The query string of {@see $url}, parsed.
     *
     * The recording keeps what the client asked for, so a test can compare the requested field
     * list against the keys the response carried without restating either. That is what pins the
     * Jellyfin `Fields=` contract.
     *
     * The query is parsed by hand rather than with `parse_str()`, because a repeated parameter
     * is a shape. `albumIds=1&albumIds=2` is the only form Lidarr's batch album route accepts,
     * because the comma-joined one answers 400, and `parse_str()` collapses it to its last
     * value, which would record the request as something the product rejects. A key seen more
     * than once comes back as a list, in the order it was sent.
     *
     * @return array<string, string|list<string>>
     */
    public function query(): array
    {
        $query = parse_url($this->url, PHP_URL_QUERY);
        if (!is_string($query) || $query === '') {
            return [];
        }

        /** @var array<string, string|list<string>> $out */
        $out = [];
        foreach (explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }
            $split = explode('=', $pair, 2);
            $key = urldecode($split[0]);
            if ($key === '') {
                continue;
            }
            $value = urldecode($split[1] ?? '');

            $existing = $out[$key] ?? null;
            if ($existing === null) {
                $out[$key] = $value;
                continue;
            }
            $out[$key] = is_array($existing) ? [...$existing, $value] : [$existing, $value];
        }

        return $out;
    }

    /**
     * The decoded body, plus whether it had to be salvaged.
     *
     * A body that does not parse whole is salvaged to its leading complete elements, but only
     * when it is a JSON list. That is the one case the recorder's byte cap produces.
     * `GET /api/v3/movie` is 165.9 MB on a production Radarr, and downloading it in full to keep
     * three records is absurd, so the transfer is abandoned partway and what arrived is a valid
     * array prefix followed by half a record. {@see JsonArrayStream}, the same production decoder
     * `ServarrBulkClient` reads that endpoint with, yields the complete elements and reports the
     * truncation as its error, which is the distinction wanted here.
     *
     * Anything else that fails to parse decodes to null rather than to an empty list. An HTML
     * error page recorded as `[]` would be a fixture that lies.
     */
    public function decode(): DecodedBody
    {
        if (trim($this->body) === '') {
            return new DecodedBody(null, false);
        }

        /** @var mixed $decoded */
        $decoded = json_decode($this->body, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            return new DecodedBody($decoded, false);
        }

        return str_starts_with(ltrim($this->body), '[')
            ? new DecodedBody($this->leadingElements(), true)
            : new DecodedBody(null, false);
    }

    /**
     * The complete top-level elements at the head of a truncated JSON array.
     *
     * @return list<mixed>
     */
    private function leadingElements(): array
    {
        $handle = fopen('php://temp', 'w+b');
        if ($handle === false) {
            return [];
        }
        fwrite($handle, $this->body);
        rewind($handle);

        $out = [];
        // getError() is not consulted here. The body is known to be truncated on this path, so
        // an error is the expected outcome and the elements yielded before it are the payload.
        foreach ((new JsonArrayStream())->elements($handle) as $element) {
            $out[] = $element;
            if (count($out) >= self::SALVAGE_ELEMENTS) {
                break;
            }
        }
        fclose($handle);

        return $out;
    }
}

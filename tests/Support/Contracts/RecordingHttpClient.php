<?php

declare(strict_types=1);

namespace Tests\Support\Contracts;

use App\Core\Http\HttpClient;
use App\Core\Utils\Cast;

/**
 * A pass-through transport that remembers every exchange, so the recorder can hand a real
 * client a real server and keep what came back.
 *
 * The recorder drives the production clients rather than curling endpoints itself. The replay
 * key is the URL, and the URL has to be production code's opinion rather than the test's. A
 * recorder that assembled its own request for
 * `GET /api/v3/movie/7?deleteFiles=false&addImportExclusion=false` would drift from the client
 * the day someone changed a parameter spelling, and every contract test would still pass
 * against the stale key. Recording from inside the client commits what `ServarrItemClient`
 * asked a live Radarr, headers and all.
 *
 * It also means the recorder needs no knowledge of pagination, batching or retries. Asking
 * `JellyfinFamilyApiClient::getItemsByIds()` for an album on Emby captures both requests it
 * makes, the one with a user context that returns nothing and the retry without.
 *
 * Response headers are kept to {@see KEPT_HEADERS}. `Date` is read by
 * {@see \App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient::probeLibraryTotal()}, which derives
 * the incremental-walk watermark from it. The rest are noise, and `Set-Cookie` above all must
 * never reach a committed file.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 * @phpstan-import-type HttpOptions from HttpClient
 */
final class RecordingHttpClient extends HttpClient
{
    /**
     * Response headers a recording keeps, lowercased.
     *
     * @var list<string>
     */
    public const array KEPT_HEADERS = ['date', 'content-type'];

    /** @var list<RecordedExchange> */
    private array $exchanges = [];

    public function __construct(private readonly HttpClient $inner)
    {
        // No parent::__construct(). Every entry point delegates to $inner, which is the fully
        // wired transport from the container.
    }

    /**
     * @param array<int, string> $headers
     * @param array<string, mixed>|string|null $jsonBody
     * @param HttpOptions $options
     * @return HttpResponse
     */
    public function request(string $method, string $url, #[\SensitiveParameter] array $headers = [], array|string|null $jsonBody = null, array $options = []): array
    {
        /** @var HttpResponse $response */
        $response = $this->inner->request($method, $url, $headers, $jsonBody, $options);
        $this->remember(strtoupper($method), $url, $response, $response['body']);

        return $response;
    }

    /**
     * @param array<int, string> $urls
     * @param array<int, string> $headers
     * @param HttpOptions $options
     * @return array<int, HttpResponse>
     */
    public function getConcurrent(array $urls, #[\SensitiveParameter] array $headers = [], array $options = []): array
    {
        /** @var array<int, HttpResponse> $responses */
        $responses = $this->inner->getConcurrent($urls, $headers, $options);
        foreach ($urls as $key => $url) {
            $response = $responses[$key] ?? null;
            if ($response !== null) {
                $this->remember('GET', $url, $response, $response['body']);
            }
        }

        return $responses;
    }

    /**
     * The streamed body is recorded by teeing it. The inner transport writes into a scratch
     * stream, which is then copied to the caller's sink. A recorder that read the caller's
     * sink instead would have to seek in a handle it does not own.
     *
     * @param resource $sink
     * @param array<int, string> $headers
     * @param HttpOptions $options
     * @return HttpResponse
     */
    public function getToStream(string $url, $sink, #[\SensitiveParameter] array $headers = [], array $options = []): array
    {
        $scratch = fopen('php://temp/maxmemory:16777216', 'w+b');
        if ($scratch === false) {
            /** @var HttpResponse $direct */
            $direct = $this->inner->getToStream($url, $sink, $headers, $options);

            return $direct;
        }

        /** @var HttpResponse $response */
        $response = $this->inner->getToStream($url, $scratch, $headers, $options);
        rewind($scratch);
        $body = stream_get_contents($scratch);
        fclose($scratch);
        $body = is_string($body) ? $body : '';
        fwrite($sink, $body);

        $this->remember('GET', $url, $response, $body);

        return $response;
    }

    /**
     * @param array<int, string> $headers
     * @param array<string, mixed> $jsonBody
     * @param HttpOptions $options
     * @return list<HttpResponse>
     */
    public function postConcurrent(string $url, int $copies, #[\SensitiveParameter] array $headers = [], array $jsonBody = [], array $options = []): array
    {
        /** @var list<HttpResponse> $responses */
        $responses = $this->inner->postConcurrent($url, $copies, $headers, $jsonBody, $options);
        foreach ($responses as $response) {
            $this->remember('POST', $url, $response, $response['body']);
        }

        return $responses;
    }

    /**
     * Everything seen since the last {@see reset()}, in call order.
     *
     * @return list<RecordedExchange>
     */
    public function exchanges(): array
    {
        return $this->exchanges;
    }

    /** Drops the log, so the next recorded case starts from nothing. */
    public function reset(): void
    {
        $this->exchanges = [];
    }

    /**
     * @param HttpResponse $response
     */
    private function remember(string $method, string $url, array $response, string $body): void
    {
        $headers = [];
        foreach ($response['headers'] ?? [] as $name => $value) {
            $lower = strtolower(Cast::toString($name));
            if (in_array($lower, self::KEPT_HEADERS, true)) {
                $headers[$lower] = Cast::toString($value);
            }
        }

        $this->exchanges[] = new RecordedExchange(
            $method,
            $url,
            Cast::toInt($response['status']),
            $headers,
            $body,
        );
    }
}

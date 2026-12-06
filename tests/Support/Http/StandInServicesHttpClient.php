<?php

declare(strict_types=1);

namespace Tests\Support\Http;

use App\Core\Http\HttpClient;

/**
 * The transport of a test that runs the whole application against stand-ins of the services it
 * reaches. Every request, by any entry point, is answered by `$world` from its method, URL, and
 * body, and recorded in {@see $requests}, so a test can read every request a run sent.
 *
 * The parent constructor is not called, and every public entry point is overridden here, so no
 * request reaches cURL from inside a test.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 * @phpstan-import-type HttpOptions from HttpClient
 */
final class StandInServicesHttpClient extends HttpClient
{
    /** @var list<array{method: string, url: string}> Every request in the order it was sent. */
    public array $requests = [];

    /** @param \Closure(string, string, string): HttpResponse $world answers a method, a URL, and a body */
    public function __construct(private readonly \Closure $world)
    {
        // No parent constructor: nothing is sent.
    }

    /** @return HttpResponse */
    public static function json(mixed $data, int $status = 200): array
    {
        return ['ok' => $status >= 200 && $status < 300, 'status' => $status, 'body' => json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'error' => null, 'errno' => CURLE_OK, 'content_type' => 'application/json; charset=utf-8'];
    }

    /** @return HttpResponse */
    public static function xml(string $body, int $status = 200): array
    {
        return ['ok' => $status >= 200 && $status < 300, 'status' => $status, 'body' => $body, 'error' => null, 'errno' => CURLE_OK, 'content_type' => 'application/xml; charset=utf-8'];
    }

    /** @return HttpResponse */
    public static function notFound(): array
    {
        return ['ok' => false, 'status' => 404, 'body' => '', 'error' => null, 'errno' => CURLE_OK, 'content_type' => 'text/plain'];
    }

    /**
     * The recorded URLs, each once per request.
     *
     * @return list<string>
     */
    public function urls(): array
    {
        return array_column($this->requests, 'url');
    }

    public function forget(): void
    {
        $this->requests = [];
    }

    public function request(string $method, string $url, #[\SensitiveParameter] array $headers = [], #[\SensitiveParameter] array|string|null $jsonBody = null, array $options = []): array
    {
        return $this->answer(strtoupper($method), $url, is_array($jsonBody) ? json_encode($jsonBody, JSON_THROW_ON_ERROR) : (string) $jsonBody);
    }

    public function postConcurrent(string $url, int $copies, #[\SensitiveParameter] array $headers = [], array $jsonBody = [], array $options = []): array
    {
        $out = [];
        for ($i = 0; $i < $copies; $i++) {
            $out[] = $this->answer('POST', $url, json_encode($jsonBody, JSON_THROW_ON_ERROR));
        }

        return $out;
    }

    public function getConcurrent(array $urls, #[\SensitiveParameter] array $headers = [], array $options = []): array
    {
        $out = [];
        foreach ($urls as $key => $url) {
            $out[$key] = $this->answer('GET', $url, '');
        }

        return $out;
    }

    public function getEach(#[\SensitiveParameter] array $requests, array $options = [], int $window = 0): array
    {
        $out = [];
        foreach ($requests as $key => $request) {
            $out[$key] = $this->answer('GET', $request['url'], '');
        }

        return $out;
    }

    public function postEach(#[\SensitiveParameter] array $requests, array $options = []): array
    {
        $out = [];
        foreach ($requests as $key => $request) {
            $out[$key] = $this->answer('POST', $request['url'], $request['body']);
        }

        return $out;
    }

    public function getToStream(string $url, $sink, #[\SensitiveParameter] array $headers = [], array $options = []): array
    {
        $response = $this->answer('GET', $url, '');
        if ($response['ok'] && is_resource($sink)) {
            fwrite($sink, $response['body']);
        }

        return $response;
    }

    /** @return HttpResponse */
    private function answer(string $method, string $url, string $body): array
    {
        $this->requests[] = ['method' => $method, 'url' => $url];

        return ($this->world)($method, $url, $body);
    }
}

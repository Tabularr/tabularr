<?php

declare(strict_types=1);

namespace Tests\Support\Http;

use App\Core\Http\HttpClient;

/**
 * Answers each GET by its URL, through a function of the URL and how many times it was asked before, and
 * records every request and each batch asked for together.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 */
final class AnswersByUrlHttpClient extends HttpClient
{
    /** @var list<string> */
    public array $asked = [];

    /** @var list<list<string>> The URLs of each call, one alone or several together. */
    public array $batches = [];

    /** @var array<string, int> */
    private array $times = [];

    /** @param \Closure(string, int): HttpResponse $website */
    public function __construct(private \Closure $website)
    {
        // No parent constructor: nothing is sent.
    }

    /** @return HttpResponse */
    public static function json(int $status, mixed $data): array
    {
        return ['ok' => $status >= 200 && $status < 300, 'status' => $status, 'body' => json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'error' => null, 'errno' => CURLE_OK, 'content_type' => 'application/json; charset=utf-8'];
    }

    public function request(string $method, string $url, #[\SensitiveParameter] array $headers = [], array|string|null $jsonBody = null, array $options = []): array
    {
        $this->batches[] = [$url];

        return $this->answer($url);
    }

    public function getConcurrent(array $urls, #[\SensitiveParameter] array $headers = [], array $options = []): array
    {
        $this->batches[] = array_values($urls);

        return array_map($this->answer(...), $urls);
    }

    /** @return HttpResponse */
    private function answer(string $url): array
    {
        $this->asked[] = $url;
        $before = $this->times[$url] ?? 0;
        $this->times[$url] = $before + 1;

        return ($this->website)($url, $before);
    }
}

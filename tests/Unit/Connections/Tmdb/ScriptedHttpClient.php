<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Tmdb;

use App\Core\Http\HttpClient;
use PHPUnit\Framework\Assert;

/**
 * Answers each request with the next queued response and records the URL and headers it was
 * sent, so a test reads what the adapter asked for. An empty queue fails the test.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 */
final class ScriptedHttpClient extends HttpClient
{
    /** @var list<array{url: string, headers: list<string>}> */
    public array $sent = [];

    /** @var list<array<string, mixed>> The options of each request, in the order of {@see $sent}. */
    public array $options = [];

    /** @param list<HttpResponse> $responses */
    public function __construct(private array $responses)
    {
        // No parent constructor: every request is answered from the queue.
    }

    public function request(string $method, string $url, #[\SensitiveParameter] array $headers = [], array|string|null $jsonBody = null, array $options = []): array
    {
        $this->sent[] = ['url' => $url, 'headers' => array_values($headers)];
        $this->options[] = $options;
        $next = array_shift($this->responses);
        if ($next === null) {
            Assert::fail('No scripted answer is left for ' . $method . ' ' . $url . '.');
        }

        return $next;
    }

    /**
     * Queues more responses, after those not yet answered.
     *
     * @param HttpResponse ...$responses
     */
    public function answerNext(array ...$responses): void
    {
        $this->responses = [...$this->responses, ...array_values($responses)];
    }

    /** Answers a batch one queued response per URL, in the batch's order, keyed as asked. */
    public function getConcurrent(array $urls, #[\SensitiveParameter] array $headers = [], array $options = []): array
    {
        $out = [];
        foreach ($urls as $key => $url) {
            $out[$key] = $this->request('GET', $url, $headers);
        }

        return $out;
    }
}

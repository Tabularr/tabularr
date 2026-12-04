<?php

declare(strict_types=1);

namespace Tests\Support\Contracts;

use App\Core\Http\HttpClient;

/**
 * The transport the contract tests run the real clients on. It answers from committed
 * recordings instead of a network, keyed by the exact request the client builds.
 *
 * It is a subclass rather than a stub. `self::createStub(HttpClient::class)` is the house
 * pattern for a client unit test and stays right for one, but a stub answers anything. These
 * tests exist to prove that the URL the production code assembles is the URL a real server was
 * asked, which covers the *arr exclusion parameter, Jellyfin's comma-joined `AlbumArtistIds`
 * and Plex's `X-Plex-Container-Start`. A transport that answered a mismatched URL with a valid
 * payload would destroy that. A request with no recording gets a transport failure and is
 * remembered in {@see unmatchedRequests()}, which the tests assert is empty.
 *
 * The parent constructor is not called. Every public entry point is overridden here, so the
 * inherited `$logger` and `$tlsVerificationPolicy` are never touched. Leaving them unset means
 * an entry point added upstream and not overridden here fails loudly on its first use rather
 * than reaching cURL from inside a test.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 * @phpstan-import-type HttpOptions from HttpClient
 */
final class ReplayHttpClient extends HttpClient
{
    /** @var array<string, ContractFixture> request key => recording */
    private array $byRequest = [];

    /** @var list<string> request keys asked for that nothing was recorded against */
    private array $unmatched = [];

    /** @var list<string> request keys actually served, in call order */
    private array $served = [];

    /** @var array<string, array{status: int, body: string}> request key => canned answer */
    private array $canned = [];

    /**
     * @param list<ContractFixture> $fixtures
     */
    public function __construct(array $fixtures)
    {
        // No parent::__construct(). The class docblock says why.
        foreach ($fixtures as $fixture) {
            $this->byRequest[$fixture->requestKey()] = $fixture;
        }
    }

    /**
     * @param array<int, string> $headers
     * @param array<string, mixed>|string|null $jsonBody
     * @param HttpOptions $options
     * @return HttpResponse
     */
    public function request(string $method, string $url, #[\SensitiveParameter] array $headers = [], array|string|null $jsonBody = null, array $options = []): array
    {
        return $this->answer(strtoupper($method), $url);
    }

    /**
     * @param array<int, string> $urls
     * @param array<int, string> $headers
     * @param HttpOptions $options
     * @return array<int, HttpResponse> Same keys as `$urls`, as the real transport promises.
     */
    public function getConcurrent(array $urls, #[\SensitiveParameter] array $headers = [], array $options = []): array
    {
        $out = [];
        foreach ($urls as $key => $url) {
            $out[$key] = $this->answer('GET', $url);
        }

        return $out;
    }

    /**
     * @param resource $sink
     * @param array<int, string> $headers
     * @param HttpOptions $options
     * @return HttpResponse
     */
    public function getToStream(string $url, $sink, #[\SensitiveParameter] array $headers = [], array $options = []): array
    {
        $response = $this->answer('GET', $url);
        if ($response['ok']) {
            fwrite($sink, $response['body']);
        }

        // The real streamed transport leaves the body in the sink and returns it empty. A
        // caller that read it from here would work in a test and fail in production.
        $response['body'] = '';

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
        $out = [];
        for ($i = 0; $i < max(0, $copies); $i++) {
            $out[] = $this->answer('POST', $url);
        }

        return $out;
    }

    /**
     * Requests the code under test made that no fixture answers.
     *
     * Asserting that this is empty turns a client that asked for something else entirely from a
     * passing test into a failing one.
     *
     * @return list<string>
     */
    public function unmatchedRequests(): array
    {
        return $this->unmatched;
    }

    /**
     * Every request served, in order. A test can assert the shape of the conversation, two
     * pages and then a batch, rather than only its outcome.
     *
     * @return list<string>
     */
    public function servedRequests(): array
    {
        return $this->served;
    }

    /**
     * Supplies an answer for a request that cannot be recorded off a live server.
     *
     * There is one shape of those, a destructive call. `DELETE /movie/{id}` is the request that
     * the *arr exclusion contract is about, and recording it would remove a title from the
     * user's library, so its response is canned while the URL stays the client's own. The test
     * still checks the URL production built, and still gets it from the client rather than
     * restating it.
     *
     * This is not a way to paper over a missing recording of a readable endpoint, which is what
     * {@see unmatchedRequests()} is for.
     */
    public function canned(string $method, string $url, int $status, string $body = ''): void
    {
        $this->canned[strtoupper($method) . ' ' . $url] = ['status' => $status, 'body' => $body];
    }

    /**
     * @return HttpResponse
     */
    private function answer(string $method, string $url): array
    {
        $key = $method . ' ' . $url;

        $canned = $this->canned[$key] ?? null;
        if ($canned !== null) {
            $this->served[] = $key;

            return [
                'ok'           => $canned['status'] >= 200 && $canned['status'] < 300,
                'status'       => $canned['status'],
                'body'         => $canned['body'],
                'error'        => null,
                'errno'        => CURLE_OK,
                'content_type' => 'application/json',
                'headers'      => [],
            ];
        }

        $fixture = $this->byRequest[$key] ?? null;
        if ($fixture === null) {
            $this->unmatched[] = $key;

            return [
                'ok'           => false,
                'status'       => 0,
                'body'         => '',
                'error'        => 'No contract fixture recorded for ' . $key,
                'errno'        => CURLE_OK,
                'content_type' => '',
                'headers'      => [],
            ];
        }

        $this->served[] = $key;
        $status = $fixture->status;

        return [
            'ok'           => $status >= 200 && $status < 300,
            'status'       => $status,
            'body'         => $fixture->bodyJson(),
            'error'        => null,
            'errno'        => CURLE_OK,
            'content_type' => 'application/json',
            'headers'      => $fixture->responseHeaders,
        ];
    }
}

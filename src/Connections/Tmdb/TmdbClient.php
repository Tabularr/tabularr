<?php

declare(strict_types=1);

namespace App\Connections\Tmdb;

use App\Config\SettingsRegistry;
use App\Core\Http\HttpClient;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\MetadataProvider\MetadataProviderFailure;
use App\MetadataProvider\MetadataProviderPass;
use App\MetadataProvider\MetadataProviderRequester;
use App\MetadataProvider\MetadataProviderRequests;

/**
 * Sends GETs to the TMDB v3 API under the rate limit and the rules of a provider pass, one at
 * a time or a batch at once.
 *
 * {@see MetadataProviderRequests} keeps the rate limit and the 429 retries. A 401 or 403 ends
 * the pass, and so does a run of requests that got no answer, a server error, or a 429 after
 * every retry. Each
 * failure carries a {@see MetadataProviderFailure} reason.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 */
final readonly class TmdbClient
{
    /**
     * The `status_code` TMDB answers a page past the last page it serves with, "Invalid page".
     * Such a page is a list longer than TMDB serves, so its failure is
     * {@see MetadataProviderFailure::FeedDayUnlisted} rather than an answer Tabularr cannot read.
     */
    public const int INVALID_PAGE_STATUS_CODE = 22;

    private MetadataProviderRequester $requester;

    public function __construct(
        private HttpClient $http,
        private MetadataProviderRequests $requests,
        private TmdbAddress $address = new TmdbAddress(),
    ) {
        $this->requester = new MetadataProviderRequester(TmdbModule::TYPE, 'TMDB', LogCategory::forClass(self::class));
    }

    /**
     * The decoded JSON object TMDB answers for a v3 path.
     *
     * @param array<string, string> $query
     * @return Result<array<array-key, mixed>>
     */
    public function get(TmdbCredential $credential, string $path, array $query, MetadataProviderPass $pass): Result
    {
        $refused = $this->refusedBeforeSending($credential, $path, $pass);
        if ($refused !== null) {
            return $refused;
        }

        $url = $credential->url($path, $query, $this->address->baseUrl());

        return $this->requests->sendBatch(
            $this->requester,
            [0 => ['path' => $path, 'query' => $query]],
            $pass,
            function () use ($credential, $url): array {
                $this->requests->waitTurn($this->requester);

                return [0 => $this->http->get($url, $credential->headers())];
            },
            fn(array $request, array $response): Result => $this->read($credential, $request['path'], $response, $pass),
        )[0];
    }

    /**
     * The decoded answers for several v3 paths, sent in batches of the registry's concurrency
     * and keyed as the requests are. A batch takes one limiter slot per request, so the
     * batches keep TMDB's rate.
     *
     * @param array<int, array{path: string, query: array<string, string>}> $requests
     * @return array<int, Result<array<array-key, mixed>>>
     */
    public function getMany(TmdbCredential $credential, array $requests, MetadataProviderPass $pass): array
    {
        $results = [];
        foreach (array_chunk($requests, SettingsRegistry::METADATA_PROVIDER_CONCURRENCY, true) as $batch) {
            $answered = $this->requests->sendBatch(
                $this->requester,
                $batch,
                $pass,
                fn(array $pending): array|Result => $this->sendRound($credential, $pending, $pass),
                fn(array $request, array $response): Result => $this->read($credential, $request['path'], $response, $pass),
            );
            foreach ($answered as $key => $result) {
                $results[$key] = $result;
            }
        }

        return $results;
    }

    /**
     * The responses of one round keyed as its requests, or the failure all of them get unsent.
     *
     * @param non-empty-array<int, array{path: string, query: array<string, string>}> $pending
     * @return array<int, HttpResponse>|Result<never>
     */
    private function sendRound(TmdbCredential $credential, array $pending, MetadataProviderPass $pass): array|Result
    {
        $refused = $this->refusedBeforeSending($credential, $pending[array_key_first($pending)]['path'], $pass);
        if ($refused !== null) {
            return $refused;
        }

        $urls = [];
        foreach ($pending as $key => $request) {
            $urls[$key] = $credential->url($request['path'], $request['query'], $this->address->baseUrl());
        }
        $this->requests->waitTurns($this->requester, count($urls));

        return $this->http->getConcurrent($urls, $credential->headers());
    }

    /**
     * The failure a request gets without being sent, on an ended pass or with no key, or null.
     *
     * @return Result<never>|null
     */
    private function refusedBeforeSending(TmdbCredential $credential, string $path, MetadataProviderPass $pass): ?Result
    {
        if ($pass->isOver()) {
            return self::failure('The TMDB pass has ended, so ' . $path . ' was not requested.', MetadataProviderFailure::PassEnded, LogLevel::Debug);
        }
        if ($credential->isEmpty()) {
            $pass->recordKeyRefused();

            return self::failure('This build carries no TMDB key, and the connection has none of its own.', MetadataProviderFailure::KeyRefused);
        }

        return null;
    }

    /**
     * @param HttpResponse $response
     * @return Result<array<array-key, mixed>>
     */
    private function read(TmdbCredential $credential, string $path, array $response, MetadataProviderPass $pass): Result
    {
        $status = $response['status'];
        if ($status === 401 || $status === 403) {
            $pass->recordKeyRefused();

            return self::failure(
                $credential->isProjectKey
                    ? 'TMDB refused the key this build carries (HTTP ' . $status . '). Enter a key of your own on the connection.'
                    : 'TMDB refused the connection\'s API key (HTTP ' . $status . ').',
                MetadataProviderFailure::KeyRefused,
            );
        }
        if ($status === 404) {
            return self::failure('TMDB holds nothing at ' . $path . '.', MetadataProviderFailure::NotFound, LogLevel::Debug);
        }

        $decoded = Json::decodeValue($response['body'], $jsonError);
        if ($status >= 400 && is_array($decoded) && Cast::toInt($decoded['status_code'] ?? null) === self::INVALID_PAGE_STATUS_CODE) {
            return self::failure('TMDB refused a page of ' . $path . ' as past the last page it serves.', MetadataProviderFailure::FeedDayUnlisted, LogLevel::Debug);
        }
        if ($status >= 400 || !is_array($decoded)) {
            return self::failure(sprintf('TMDB answered %s with HTTP %d and %s.', $path, $status, is_array($decoded) ? 'an error' : 'no JSON'), MetadataProviderFailure::BadAnswer);
        }

        return Result::successWithArray($decoded, '', LogLevel::Debug);
    }

    /** @return Result<never> */
    private static function failure(string $message, MetadataProviderFailure $reason, LogLevel $level = LogLevel::Warning): Result
    {
        return Result::invalidArgumentFailure($message, $level, $reason)->withCategory(LogCategory::forClass(self::class));
    }
}

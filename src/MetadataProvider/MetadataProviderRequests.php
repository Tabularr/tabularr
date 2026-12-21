<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionFailure;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use Closure;

/**
 * The request rules every provider client keeps: its type's rate limit, the 429 retries and
 * the pass's tally of answers.
 *
 * A 429 waits for its `Retry-After`, or the registry's default, and goes again up to the
 * registry's count. The 429s of a round wait for the longest `Retry-After` among them and go
 * again together. A request that never got an answer counts toward the pass's network
 * failures, and one still answered 429 after its retries toward its rate limited run.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 * @phpstan-type ProviderRequest array{path: string, query: array<string, string>}
 */
final readonly class MetadataProviderRequests
{
    public function __construct(
        private MetadataProviderRateLimiters $limiters,
        private LoggerInterface $logger,
    ) {}

    /** Takes one turn of the requester's limiter. */
    public function waitTurn(MetadataProviderRequester $requester): void
    {
        $this->limiters->for($requester->type)->waitTurn();
    }

    /** Takes one turn of the requester's limiter for each request of a batch sent at once. */
    public function waitTurns(MetadataProviderRequester $requester, int $count): void
    {
        $this->limiters->for($requester->type)->waitTurns($count);
    }

    /**
     * The results of a batch, keyed as its requests, sent in rounds until each has one.
     *
     * `$send` takes the limiter's turns and sends one round, and answers its responses keyed as
     * the requests, or the failure every request of the round gets unsent. `$read` turns an
     * answered response into its result, or answers null to send the request in the next round
     * without counting a retry. The round number starts at 0.
     *
     * @param array<int, ProviderRequest> $batch
     * @param Closure(non-empty-array<int, ProviderRequest>): (Result<never>|array<int, HttpResponse>) $send
     * @param Closure(ProviderRequest, HttpResponse, int): (Result<array<array-key, mixed>>|null) $read
     * @return array<int, Result<array<array-key, mixed>>>
     */
    public function sendBatch(MetadataProviderRequester $requester, array $batch, MetadataProviderPass $pass, Closure $send, Closure $read): array
    {
        $results = [];
        $pending = $batch;
        $retries = 0;
        for ($round = 0; $pending !== []; $round++) {
            $responses = $send($pending);
            if ($responses instanceof Result) {
                foreach (array_keys($pending) as $key) {
                    $results[$key] = $responses;
                }
                break;
            }

            $again = [];
            $resend = [];
            $longest = null;
            foreach ($pending as $key => $request) {
                $response = $responses[$key];
                $unanswered = $this->unanswered($requester, $response, $pass);
                if ($unanswered !== null) {
                    $results[$key] = $unanswered;
                    continue;
                }
                if ($response['status'] === 429 && $retries < SettingsRegistry::METADATA_PROVIDER_RATE_LIMIT_RETRIES) {
                    $again[$key] = $request;
                    if ($longest === null || self::retryAfterSeconds($response) > self::retryAfterSeconds($longest)) {
                        $longest = $response;
                    }
                    continue;
                }
                $result = $response['status'] === 429
                    ? $this->stillRateLimited($requester, $request['path'], $pass)
                    : $read($request, $response, $round);
                if ($result === null) {
                    $resend[$key] = $request;
                    continue;
                }
                $results[$key] = $result;
            }

            if ($again !== [] && $longest !== null) {
                $retries++;
                $this->pauseForRetry($requester, $longest, self::retryLabel($again), $retries);
            }
            $pending = $resend + $again;
        }

        ksort($results);

        return $results;
    }

    /**
     * Records one response on the pass, and answers the failure of one that never arrived.
     *
     * @param HttpResponse $response
     * @return Result<never>|null
     */
    public function unanswered(MetadataProviderRequester $requester, array $response, MetadataProviderPass $pass): ?Result
    {
        if ($response['status'] < 100) {
            $pass->recordNetworkFailure(ConnectionFailure::fromResponse($response));

            return self::failure($requester, $requester->name . ' could not be reached: ' . rtrim($response['error'] ?? 'no answer', '.') . '.', MetadataProviderFailure::Unreachable);
        }
        $pass->recordAnswer($response['status']);

        return null;
    }

    /**
     * The seconds a 429 asks for, from `Retry-After` as seconds or as a date, else the default.
     * A value past the registry's cap is cut to it, so one header cannot hold a worker for hours.
     *
     * @param HttpResponse $response
     */
    public static function retryAfterSeconds(array $response): int
    {
        $header = trim($response['headers']['retry-after'] ?? '');
        if ($header === '') {
            return SettingsRegistry::METADATA_PROVIDER_RATE_LIMIT_WAIT_SECONDS;
        }
        if (ctype_digit($header)) {
            $seconds = (int) $header;
        } else {
            $at = strtotime($header);
            $seconds = $at === false ? SettingsRegistry::METADATA_PROVIDER_RATE_LIMIT_WAIT_SECONDS : $at - time();
        }

        return max(1, min($seconds, SettingsRegistry::METADATA_PROVIDER_RETRY_AFTER_CAP_SECONDS));
    }

    /** @return Result<never> */
    private function stillRateLimited(MetadataProviderRequester $requester, string $path, MetadataProviderPass $pass): Result
    {
        $pass->recordRateLimited();

        return self::failure(
            $requester,
            $requester->name . ' still answered 429 to ' . $path . ' after ' . SettingsRegistry::METADATA_PROVIDER_RATE_LIMIT_RETRIES . ' retries.',
            MetadataProviderFailure::RateLimited,
        );
    }

    /** @param HttpResponse $response */
    private function pauseForRetry(MetadataProviderRequester $requester, array $response, string $what, int $retry): void
    {
        $wait = self::retryAfterSeconds($response);
        $this->logger->info(sprintf('%s answered 429 to %s. Retry %d waits %d s.', LogText::name($requester->name), $what, $retry, $wait), $requester->category);
        $this->limiters->for($requester->type)->pause($wait);
    }

    /**
     * What a retry's log line names: a lone request by its path, a batch by its count.
     *
     * @param non-empty-array<int, ProviderRequest> $again
     */
    private static function retryLabel(array $again): string
    {
        $first = reset($again);

        return count($again) === 1 ? $first['path'] : CountFormatter::withNoun(count($again), 'request', 'requests');
    }

    /** @return Result<never> */
    private static function failure(MetadataProviderRequester $requester, string $message, MetadataProviderFailure $reason): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Warning, $reason)->withCategory($requester->category);
    }
}

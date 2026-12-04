<?php

declare(strict_types=1);

namespace App\Connections\Tvdb;

use App\Config\SettingsRegistry;
use App\Core\Http\HttpClient;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\MetadataProviderFailure;
use App\MetadataProvider\MetadataProviderPass;
use App\MetadataProvider\MetadataProviderRequester;
use App\MetadataProvider\MetadataProviderRequests;
use App\MetadataProvider\Repositories\MetadataProviderTokenRepository;

/**
 * Sends GETs to the TheTVDB v4 API with a login token, under the rate limit and the rules of a
 * provider pass, one at a time or a batch at once.
 *
 * The token comes from {@see MetadataProviderTokenRepository} while it lives, else from
 * `POST /login`, and lasts a month. A 401 to a request drops the token and logs in once more,
 * and a second 401, or a login refused, ends the pass as a refused key.
 * {@see MetadataProviderRequests} keeps the rate limit and the 429 retries. A run of requests
 * that got no answer, a server error, or a 429 after every retry ends the pass too, and a login
 * answered 429 counts as such a request.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 */
final readonly class TvdbClient
{
    /** The days a token lasts when its claims name no expiry. TheTVDB issues a month. */
    private const int TOKEN_FALLBACK_DAYS = 28;

    private MetadataProviderRequester $requester;

    public function __construct(
        private HttpClient $http,
        private MetadataProviderRequests $requests,
        private MetadataProviderTokenRepository $tokens,
        private ResultHandler $resultHandler,
        private LoggerInterface $logger,
        private string $baseUrl = TvdbModule::BASE_URL,
    ) {
        $this->requester = new MetadataProviderRequester(TvdbModule::TYPE, 'TVDB', LogCategory::forClass(self::class));
    }

    /**
     * The decoded JSON object TheTVDB answers for a v4 path.
     *
     * @param array<string, string> $query
     * @return Result<array<array-key, mixed>>
     */
    public function get(TvdbCredential $credential, string $path, array $query, MetadataProviderPass $pass): Result
    {
        return $this->getMany($credential, [0 => ['path' => $path, 'query' => $query]], $pass)[0];
    }

    /**
     * The decoded answers for several v4 paths, sent in batches of the registry's concurrency
     * and keyed as the requests are.
     *
     * A batch takes one limiter slot per request, so the batches keep the rate.
     *
     * @param array<int, array{path: string, query: array<string, string>}> $requests
     * @return array<int, Result<array<array-key, mixed>>>
     */
    public function getMany(TvdbCredential $credential, array $requests, MetadataProviderPass $pass): array
    {
        $results = [];
        foreach (array_chunk($requests, SettingsRegistry::METADATA_PROVIDER_CONCURRENCY, true) as $batch) {
            foreach ($this->sendBatch($credential, $batch, $pass) as $key => $result) {
                $results[$key] = $result;
            }
        }

        return $results;
    }

    /**
     * Logs in with the key and stores the token, which the connection test also uses to prove
     * the key.
     *
     * @return Result<string>
     */
    public function login(TvdbCredential $credential, MetadataProviderPass $pass): Result
    {
        $refused = $this->refusedBeforeSending($credential, '/login', $pass);
        if ($refused !== null) {
            return $refused;
        }

        $this->requests->waitTurn($this->requester);
        $response = $this->http->post($this->baseUrl . '/login', ['Accept: application/json'], $credential->loginBody());
        $unanswered = $this->requests->unanswered($this->requester, $response, $pass);
        if ($unanswered !== null) {
            return $unanswered;
        }
        if ($response['status'] === 401 || $response['status'] === 403) {
            $pass->recordKeyRefused();
            $this->tokens->forget(TvdbModule::TYPE, $credential->keyHash())->log($this->resultHandler, __METHOD__);

            return self::refusedKey($credential, $response['status']);
        }
        if ($response['status'] === 429) {
            // The login is not sent again here, because the batch it was for fails as rate limited
            // and the next batch logs in again, until a run of them ends the pass.
            $pass->recordRateLimited();

            return self::failure('TVDB answered the login with 429 Too Many Requests.', MetadataProviderFailure::RateLimited);
        }
        $decoded = Json::decodeValue($response['body'], $jsonError);
        $token = is_array($decoded) ? trim(Cast::toString(Cast::toStringKeyedArray($decoded['data'] ?? null)['token'] ?? null)) : '';
        if ($response['status'] !== 200 || $token === '') {
            return self::failure(sprintf('TVDB answered the login with HTTP %d and no token.', $response['status']), MetadataProviderFailure::BadAnswer);
        }

        $saved = $this->tokens->save(TvdbModule::TYPE, $credential->keyHash(), $token, self::expiryOf($token));
        if ($saved->isFailure()) {
            $this->logger->warning('TVDB\'s token could not be stored, so the next process logs in again: ' . $saved->getMessage(), LogCategory::forClass(self::class));
        }

        return Result::successWithString($token, '', LogLevel::Debug);
    }

    /**
     * The unix time a token's `exp` claim names, else a month from now. The token is a JWT,
     * whose middle part is base64url JSON, and the claim is read without checking the signature,
     * because it only decides when to log in again.
     */
    public static function expiryOf(#[\SensitiveParameter] string $token): int
    {
        $parts = explode('.', $token);
        $claims = count($parts) === 3 ? Json::decodeValue((string) base64_decode(strtr($parts[1], '-_', '+/'), true), $jsonError) : null;
        $exp = is_array($claims) ? Cast::toInt($claims['exp'] ?? null) : 0;

        return $exp > time() ? $exp : time() + self::TOKEN_FALLBACK_DAYS * 86_400;
    }

    /**
     * The answers of one batch. A 401 or 403 to the stored token drops it, and the requests it
     * refused go again in the next round under a fresh login's token. A 401 after that login
     * is a refused key.
     *
     * @param array<int, array{path: string, query: array<string, string>}> $batch
     * @return array<int, Result<array<array-key, mixed>>>
     */
    private function sendBatch(TvdbCredential $credential, array $batch, MetadataProviderPass $pass): array
    {
        $loggedInAgainAfterRound = null;

        return $this->requests->sendBatch(
            $this->requester,
            $batch,
            $pass,
            fn(array $pending): array|Result => $this->sendRound($credential, $pending, $pass),
            function (array $request, array $response, int $round) use ($credential, $pass, &$loggedInAgainAfterRound): ?Result {
                $tokenRefused = $response['status'] === 401 || $response['status'] === 403;
                if ($tokenRefused && ($loggedInAgainAfterRound ?? $round) === $round) {
                    if ($loggedInAgainAfterRound === null) {
                        $loggedInAgainAfterRound = $round;
                        $this->tokens->forget(TvdbModule::TYPE, $credential->keyHash())->log($this->resultHandler, __METHOD__);
                        $this->logger->info('TVDB refused its stored token. Logging in again.', LogCategory::forClass(self::class));
                    }

                    return null;
                }

                return $this->read($credential, $request['path'], $response, $pass);
            },
        );
    }

    /**
     * The responses of one round keyed as its requests, or the failure all of them get unsent.
     *
     * @param non-empty-array<int, array{path: string, query: array<string, string>}> $pending
     * @return array<int, HttpResponse>|Result<never>
     */
    private function sendRound(TvdbCredential $credential, array $pending, MetadataProviderPass $pass): array|Result
    {
        $token = $this->token($credential, $pending[array_key_first($pending)]['path'], $pass);
        if ($token->isFailure()) {
            return $token;
        }

        $urls = [];
        foreach ($pending as $key => $request) {
            $urls[$key] = $this->baseUrl . $request['path'] . ($request['query'] === [] ? '' : '?' . http_build_query($request['query'], '', '&', PHP_QUERY_RFC3986));
        }
        $this->requests->waitTurns($this->requester, count($urls));

        return $this->http->getConcurrent($urls, ['Accept: application/json', 'Authorization: Bearer ' . $token->getValue()]);
    }

    /**
     * The stored token while it lives, else a fresh login's, or the failure that kept either.
     *
     * @return Result<string>
     */
    private function token(TvdbCredential $credential, string $path, MetadataProviderPass $pass): Result
    {
        $refused = $this->refusedBeforeSending($credential, $path, $pass);
        if ($refused !== null) {
            return $refused;
        }
        $stored = $this->tokens->find(TvdbModule::TYPE, $credential->keyHash())->log($this->resultHandler, __METHOD__);
        if ($stored->isSuccess() && $stored->getValue() !== '') {
            return $stored;
        }

        return $this->login($credential, $pass);
    }

    /**
     * The failure a request gets without being sent, on an ended pass or with no key, or null.
     *
     * @return Result<never>|null
     */
    private function refusedBeforeSending(TvdbCredential $credential, string $path, MetadataProviderPass $pass): ?Result
    {
        if ($pass->isOver()) {
            return self::failure('The TVDB pass has ended, so ' . $path . ' was not requested.', MetadataProviderFailure::PassEnded, LogLevel::Debug);
        }
        if ($credential->isEmpty()) {
            $pass->recordKeyRefused();

            return self::failure('This build carries no TVDB key, and the connection has none of its own.', MetadataProviderFailure::KeyRefused);
        }

        return null;
    }

    /**
     * @param HttpResponse $response
     * @return Result<array<array-key, mixed>>
     */
    private function read(TvdbCredential $credential, string $path, array $response, MetadataProviderPass $pass): Result
    {
        $status = $response['status'];
        if ($status === 401 || $status === 403) {
            $pass->recordKeyRefused();
            $this->tokens->forget(TvdbModule::TYPE, $credential->keyHash())->log($this->resultHandler, __METHOD__);

            return self::refusedKey($credential, $status);
        }
        if ($status === 404) {
            return self::failure('TVDB holds nothing at ' . $path . '.', MetadataProviderFailure::NotFound, LogLevel::Debug);
        }

        $decoded = Json::decodeValue($response['body'], $jsonError);
        if ($status >= 400 || !is_array($decoded)) {
            $message = is_array($decoded) ? trim(Cast::toString($decoded['message'] ?? null)) : '';

            return self::failure(
                sprintf('TVDB answered %s with HTTP %d and %s.', $path, $status, $message !== '' ? '"' . $message . '"' : (is_array($decoded) ? 'an error' : 'no JSON')),
                MetadataProviderFailure::BadAnswer,
            );
        }

        return Result::successWithArray($decoded, '', LogLevel::Debug);
    }

    /** @return Result<never> */
    private static function refusedKey(TvdbCredential $credential, int $status): Result
    {
        return self::failure(
            $credential->isProjectKey
                ? 'TVDB refused the key this build carries (HTTP ' . $status . '). Enter a key of your own on the connection.'
                : 'TVDB refused the connection\'s API key (HTTP ' . $status . ').',
            MetadataProviderFailure::KeyRefused,
        );
    }

    /** @return Result<never> */
    private static function failure(string $message, MetadataProviderFailure $reason, LogLevel $level = LogLevel::Warning): Result
    {
        return Result::invalidArgumentFailure($message, $level, $reason)->withCategory(LogCategory::forClass(self::class));
    }
}

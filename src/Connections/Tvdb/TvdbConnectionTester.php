<?php

declare(strict_types=1);

namespace App\Connections\Tvdb;

use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionTester;
use App\Connections\Registry\ConnectionTestPass;
use App\Core\Logging\LogChannel;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\MetadataProviderRateLimiters;
use App\MetadataProvider\Repositories\MetadataProviderTokenRepository;

/**
 * Tests a TheTVDB connection with the login token the passes share, so the connection monitor
 * sends one small GET each cycle and logs in about once a month.
 *
 * A stored token that lives is proven by {@see PROBE_PATH}. With none, or one TheTVDB answers
 * 401 or 403, the key logs in through POST /login, and the token it issues is stored for the
 * passes and the next test. The connection's own key wins, else the key this build carries. A
 * refused build key says so, because the remedy is a key of the user's own.
 */
final readonly class TvdbConnectionTester implements ConnectionTester
{
    /** TheTVDB's smallest authenticated answer, three records in about a hundred bytes. */
    public const string PROBE_PATH = '/genders';

    private const string MISSING_KEY = '%s requires an API key (HTTP %d).';

    private const string REJECTED_KEY = '%s refused the API key (HTTP %d).';

    public function __construct(
        private ConnectionHttp $http,
        private MetadataProviderRateLimiters $limiters,
        private MetadataProviderTokenRepository $tokens,
        private ResultHandler $resultHandler,
    ) {}

    public function types(): array
    {
        return [TvdbModule::TYPE];
    }

    public function test(string $type, array $connection, array $httpOptions): Result
    {
        $credential = TvdbCredential::forConnectionKey(Cast::toString($connection['api_key'] ?? ''));
        if ($credential->isEmpty()) {
            return self::failure('This build carries no TVDB key. Enter a key of your own.', LogLevel::Notice);
        }

        $stored = $this->tokens->find(TvdbModule::TYPE, $credential->keyHash())->log($this->resultHandler, __METHOD__);
        $token = $stored->isSuccess() ? $stored->getValue() : '';
        if ($token !== '') {
            $probed = $this->probe($token, $httpOptions);
            if ($probed !== null) {
                return $probed;
            }
            $this->tokens->forget(TvdbModule::TYPE, $credential->keyHash())->log($this->resultHandler, __METHOD__);
        }

        return $this->logIn($credential, $httpOptions);
    }

    /**
     * The test's outcome from one GET under a stored token, or null when TheTVDB refused the
     * token and the key logs in again.
     *
     * @param array{connect_timeout?: int, timeout?: int, log_failure?: bool} $httpOptions
     * @return Result<ConnectionTestPass>|null
     */
    private function probe(#[\SensitiveParameter] string $token, array $httpOptions): ?Result
    {
        $this->limiters->for(TvdbModule::TYPE)->waitTurn();
        $sent = $this->http->testGet(TvdbModule::BASE_URL . self::PROBE_PATH, ['Accept: application/json', 'Authorization: Bearer ' . $token], $httpOptions);
        if ($sent->isFailure()) {
            return $sent;
        }
        $response = $sent->getValue();
        if (ConnectionHttp::isAuthRefusal($response['status'])) {
            return null;
        }
        $failure = ConnectionHttp::testFailure($response, 'TVDB', true, self::MISSING_KEY, self::REJECTED_KEY);

        return $failure ?? self::connected();
    }

    /**
     * Logs in with the key and stores the token it issues.
     *
     * @param array{connect_timeout?: int, timeout?: int, log_failure?: bool} $httpOptions
     * @return Result<ConnectionTestPass>
     */
    private function logIn(TvdbCredential $credential, array $httpOptions): Result
    {
        $this->limiters->for(TvdbModule::TYPE)->waitTurn();
        $sent = $this->http->testPost(TvdbModule::BASE_URL . '/login', ['Accept: application/json'], $credential->loginBody(), $httpOptions);
        if ($sent->isFailure()) {
            return $sent;
        }
        $response = $sent->getValue();
        if ($credential->isProjectKey && ConnectionHttp::isAuthRefusal($response['status'])) {
            return self::failure(sprintf('TVDB refused the key this build carries (HTTP %d). Enter a key of your own.', $response['status']));
        }
        $failure = ConnectionHttp::testFailure($response, 'TVDB', true, self::MISSING_KEY, self::REJECTED_KEY);
        if ($failure !== null) {
            return $failure;
        }
        $token = trim(Cast::toString(Cast::toStringKeyedArray(ConnectionHttp::decode($response['body'])['data'] ?? null)['token'] ?? null));
        if ($token === '') {
            return self::failure('TVDB answered the login without a token.');
        }
        $this->tokens->save(TvdbModule::TYPE, $credential->keyHash(), $token, TvdbClient::expiryOf($token))->log($this->resultHandler, __METHOD__);

        return self::connected();
    }

    /** @return Result<ConnectionTestPass> */
    private static function connected(): Result
    {
        return Result::successWithObject(new ConnectionTestPass('Connected to TVDB.'), '');
    }

    /** @return Result<never> */
    private static function failure(string $message, LogLevel $level = LogLevel::Warning): Result
    {
        return Result::invalidArgumentFailure($message, $level)->withCategory(LogChannel::CONNECTION_TESTER);
    }
}

<?php

declare(strict_types=1);

namespace App\Connections\Tmdb;

use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionTester;
use App\Connections\Registry\ConnectionTestPass;
use App\Core\Logging\LogChannel;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\MetadataProvider\MetadataProviderRateLimiters;

/**
 * Tests a TMDB connection through GET /authentication, which answers 200 with `success`
 * true for an accepted key and 401 for a missing or refused one.
 *
 * The connection's own key wins, else the key this build carries. A refused build key says
 * so, because the remedy is a key of the user's own rather than a fix to the one entered.
 */
final readonly class TmdbConnectionTester implements ConnectionTester
{
    private const string MISSING_KEY = '%s requires an API key (HTTP %d).';

    private const string REJECTED_KEY = '%s refused the API key (HTTP %d).';

    public function __construct(
        private ConnectionHttp $http,
        private MetadataProviderRateLimiters $limiters,
        private TmdbAddress $address = new TmdbAddress(),
    ) {}

    public function types(): array
    {
        return [TmdbModule::TYPE];
    }

    public function test(string $type, array $connection, array $httpOptions): Result
    {
        $credential = TmdbCredential::forConnectionKey(Cast::toString($connection['api_key'] ?? ''));
        if ($credential->isEmpty()) {
            return self::failure('This build carries no TMDB key. Enter a key of your own.', LogLevel::Notice);
        }

        $this->limiters->for(TmdbModule::TYPE)->waitTurn();
        $sent = $this->http->testGet($credential->url('/authentication', [], $this->address->baseUrl()), $credential->headers(), $httpOptions);
        if ($sent->isFailure()) {
            return $sent;
        }
        $response = $sent->getValue();
        if ($credential->isProjectKey && ConnectionHttp::isAuthRefusal($response['status'])) {
            return self::failure(sprintf('TMDB refused the key this build carries (HTTP %d). Enter a key of your own.', $response['status']));
        }
        $failure = ConnectionHttp::testFailure($response, 'TMDB', true, self::MISSING_KEY, self::REJECTED_KEY);
        if ($failure !== null) {
            return $failure;
        }
        if ((ConnectionHttp::decode($response['body'])['success'] ?? null) !== true) {
            return self::failure('TMDB answered the key check without confirming the key.');
        }

        return Result::successWithObject(new ConnectionTestPass('Connected to TMDB.'), '');
    }

    /** @return Result<never> */
    private static function failure(string $message, LogLevel $level = LogLevel::Warning): Result
    {
        return Result::invalidArgumentFailure($message, $level)->withCategory(LogChannel::CONNECTION_TESTER);
    }
}

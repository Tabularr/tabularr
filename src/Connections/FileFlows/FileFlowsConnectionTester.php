<?php

declare(strict_types=1);

namespace App\Connections\FileFlows;

use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionTester;
use App\Connections\Registry\ConnectionTestPass;
use App\Core\Logging\LogChannel;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;

/**
 * Tests a FileFlows connection through a signed GET /api/status, the read the file-use check
 * starts with.
 *
 * FileFlows answers 404 to every request while its API is off or it is unlicensed, and 401
 * with the reason as plain text to a wrong token, a stale clock or a reused nonce. Measured on
 * FileFlows 26.10.9 on 2026-10-28. The API reports no version.
 */
final readonly class FileFlowsConnectionTester implements ConnectionTester
{
    private const string NO_API = 'FileFlows answered 404. Turn the API on in FileFlows under Config > API, which needs a FileFlows license.';

    public function __construct(private ConnectionHttp $http) {}

    public function types(): array
    {
        return ['fileflows'];
    }

    public function test(string $type, array $connection, array $httpOptions): Result
    {
        $baseUrl = ConnectionHttp::baseUrl($connection);
        if ($baseUrl === '') {
            return ConnectionHttp::invalidUrl('FileFlows');
        }

        $token = trim(Cast::toString($connection['api_key'] ?? ''));
        if ($token === '') {
            return self::failure('FileFlows needs its API token, from Config > API in FileFlows.');
        }

        $headers = ['Accept: application/json', ...FileFlowsSigner::headersNow('GET', '/api/status', $token)];
        $status = $this->http->testGet($baseUrl . '/api/status', $headers, $httpOptions);
        if ($status->isFailure()) {
            return $status;
        }

        $response = $status->getValue();
        if ($response['status'] === 404) {
            return self::failure(self::NO_API);
        }
        if ($response['status'] === 401) {
            $reason = trim(mb_substr(strip_tags($response['body']), 0, 200));
            return self::failure(sprintf('FileFlows refused the API token (HTTP 401)%s', $reason !== '' ? ': ' . $reason : '.'));
        }
        $failure = ConnectionHttp::testFailure($response, ConnectionHttp::nameOf($connection, $type), $baseUrl, true, '%s refused the request (HTTP %d).', ConnectionFailure::credentialOf('fileflows'));
        if ($failure !== null) {
            return $failure;
        }

        return Result::successWithObject(new ConnectionTestPass('Connected to FileFlows.', null), '');
    }

    /** @return Result<never> */
    private static function failure(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Warning)->withCategory(LogChannel::CONNECTION_TESTER);
    }
}

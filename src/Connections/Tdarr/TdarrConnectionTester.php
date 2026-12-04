<?php

declare(strict_types=1);

namespace App\Connections\Tdarr;

use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionTester;
use App\Connections\Registry\ConnectionTestPass;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * Tests a Tdarr connection through GET /api/v2/status for the version, then
 * POST /api/v2/client/status-tables for the key.
 *
 * Tdarr answers the status endpoint whatever the key, so only the queue read the file-use
 * check makes can show a refused key. Measured on Tdarr 3.00.00 with authentication on, on
 * 2026-10-12: the status endpoint answered 200 to no key and to a wrong one, and the queue
 * read 401 to both.
 */
final readonly class TdarrConnectionTester implements ConnectionTester
{
    private const string MISSING_KEY = '%s requires authentication but no API key was provided (HTTP %d).';

    private const string REJECTED_KEY = '%s rejected the API key (HTTP %d).';

    public function __construct(private ConnectionHttp $http) {}

    public function types(): array
    {
        return ['tdarr'];
    }

    public function test(string $type, array $connection, array $httpOptions): Result
    {
        $baseUrl = ConnectionHttp::baseUrl($connection);
        if ($baseUrl === '') {
            return ConnectionHttp::invalidUrl('Tdarr');
        }

        $apiKey = trim(Cast::toString($connection['api_key'] ?? ''));
        $headers = ['Accept: application/json'];
        if ($apiKey !== '') {
            $headers[] = 'X-Api-Key: ' . $apiKey;
        }

        $status = $this->http->testGet($baseUrl . '/api/v2/status', $headers, $httpOptions);
        if ($status->isFailure()) {
            return $status;
        }
        $statusFailure = ConnectionHttp::testFailure($status->getValue(), 'Tdarr', $apiKey !== '', self::MISSING_KEY, self::REJECTED_KEY);
        if ($statusFailure !== null) {
            return $statusFailure;
        }

        $body = ['data' => ['filters' => [], 'sorts' => [], 'opts' => ['table' => 'table1'], 'start' => 0, 'pageSize' => 1]];
        $queue = $this->http->testPost($baseUrl . '/api/v2/client/status-tables', $headers, $body, $httpOptions);
        if ($queue->isFailure()) {
            return $queue;
        }
        $queueFailure = ConnectionHttp::testFailure($queue->getValue(), 'Tdarr', $apiKey !== '', self::MISSING_KEY, self::REJECTED_KEY);
        if ($queueFailure !== null) {
            return $queueFailure;
        }

        $decoded = Json::decodeValue($status->getValue()['body'], $jsonError);
        $version = is_array($decoded) ? ConnectionHttp::reportedVersion($decoded['version'] ?? $decoded['tdarrVersion'] ?? '') : '';

        return Result::successWithObject(new ConnectionTestPass(
            $version !== '' ? sprintf('Connected to Tdarr %s.', $version) : 'Connected to Tdarr.',
            $version !== '' ? $version : null,
        ), '');
    }
}

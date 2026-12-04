<?php

declare(strict_types=1);

namespace App\Connections\Bazarr;

use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionTester;
use App\Connections\Registry\ConnectionTestPass;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * Tests a Bazarr connection through `GET /api/system/status`, which needs the key and answers
 * `bazarr_version` under `data` on 1.5.4 to 1.6.
 */
final readonly class BazarrConnectionTester implements ConnectionTester
{
    private const string MISSING_KEY = '%s requires an API key, and none was entered (HTTP %d).';

    private const string REJECTED_KEY = '%s rejected the API key (HTTP %d).';

    public function __construct(private ConnectionHttp $http) {}

    public function types(): array
    {
        return ['bazarr'];
    }

    public function test(string $type, array $connection, array $httpOptions): Result
    {
        $baseUrl = ConnectionHttp::baseUrl($connection);
        if ($baseUrl === '') {
            return ConnectionHttp::invalidUrl('Bazarr');
        }
        $apiKey = trim(Cast::toString($connection['api_key'] ?? ''));
        $headers = ['Accept: application/json'];
        if ($apiKey !== '') {
            $headers[] = 'X-API-KEY: ' . $apiKey;
        }

        $status = $this->http->testGet($baseUrl . '/api/system/status', $headers, $httpOptions);
        if ($status->isFailure()) {
            return $status;
        }
        $failure = ConnectionHttp::testFailure($status->getValue(), 'Bazarr', $apiKey !== '', self::MISSING_KEY, self::REJECTED_KEY);
        if ($failure !== null) {
            return $failure;
        }
        $decoded = Json::decodeValue($status->getValue()['body'], $error);
        $data = is_array($decoded) && is_array($decoded['data'] ?? null) ? $decoded['data'] : [];
        $version = ConnectionHttp::reportedVersion($data['bazarr_version'] ?? '');

        return Result::successWithObject(new ConnectionTestPass(
            $version !== '' ? sprintf('Connected to Bazarr %s.', $version) : 'Connected to Bazarr.',
            $version !== '' ? $version : null,
        ), '');
    }
}

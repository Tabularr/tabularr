<?php

declare(strict_types=1);

namespace App\Connections\Unmanic;

use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionTester;
use App\Connections\Registry\ConnectionTestPass;
use App\Core\Models\Result;
use App\Core\Utils\Json;

/**
 * Tests an Unmanic connection through GET /unmanic/api/v2/version/read for the version, then
 * GET /unmanic/api/v2/workers/status, the read the file-use check starts with.
 */
final readonly class UnmanicConnectionTester implements ConnectionTester
{
    private const string MISSING_KEY = '%s requires authentication, which this connection does not support (HTTP %d).';

    public function __construct(private ConnectionHttp $http) {}

    public function types(): array
    {
        return ['unmanic'];
    }

    public function test(string $type, array $connection, array $httpOptions): Result
    {
        $baseUrl = ConnectionHttp::baseUrl($connection);
        if ($baseUrl === '') {
            return ConnectionHttp::invalidUrl('Unmanic');
        }

        $headers = ['Accept: application/json'];
        $version = $this->http->testGet($baseUrl . UnmanicClient::API . '/version/read', $headers, $httpOptions);
        if ($version->isFailure()) {
            return $version;
        }
        $versionFailure = ConnectionHttp::testFailure($version->getValue(), ConnectionHttp::nameOf($connection, $type), $baseUrl, false, self::MISSING_KEY);
        if ($versionFailure !== null) {
            return $versionFailure;
        }

        $workers = $this->http->testGet($baseUrl . UnmanicClient::API . '/workers/status', $headers, $httpOptions);
        if ($workers->isFailure()) {
            return $workers;
        }
        $workersFailure = ConnectionHttp::testFailure($workers->getValue(), ConnectionHttp::nameOf($connection, $type), $baseUrl, false, self::MISSING_KEY);
        if ($workersFailure !== null) {
            return $workersFailure;
        }

        $decoded = Json::decodeValue($version->getValue()['body'], $jsonError);
        $number = is_array($decoded) ? ConnectionHttp::reportedVersion($decoded['version'] ?? '') : '';

        return Result::successWithObject(new ConnectionTestPass(
            $number !== '' ? sprintf('Connected to Unmanic %s.', $number) : 'Connected to Unmanic.',
            $number !== '' ? $number : null,
        ), '');
    }
}

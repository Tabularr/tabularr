<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\Probes;

use App\Connections\Jellyfin\Support\JellyfinFamilyAuth;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionTester;
use App\Connections\Registry\ConnectionTestPass;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\FolderWatchStatus;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\MediaServer\FolderWatchStatusStore;

/**
 * Tests a Jellyfin or Emby connection. Both speak the same API and authenticate with the
 * {@see JellyfinFamilyAuth} headers.
 *
 * With a key it probes `/System/Info`, which answers 401 for an absent or wrong key and 200 for a
 * good one, on Jellyfin 10.11.11 and 12.0.0 and Emby 4.9.5.0. `/System/Info/Public`, the obvious
 * choice, is the unauthenticated pre-login banner and answers 200 to a wrong key, so it is used
 * only when no key is supplied, and the message then says the key is unverified.
 */
final readonly class JellyfinFamilyConnectionTester implements ConnectionTester
{
    public function __construct(
        private ConnectionHttp $http,
        private FolderWatchStatusStore $folderWatchStatus,
        private ResultHandler $resultHandler,
    ) {}

    public function types(): array
    {
        return ['jellyfin', 'emby'];
    }

    public function test(string $type, array $connection, array $httpOptions): Result
    {
        $result = $this->testReachability($type, $connection, $httpOptions);
        $baseUrl = ConnectionHttp::baseUrl($connection);
        $token = trim(Cast::toString($connection['api_key'] ?? ''));
        if ($result->isFailure() || $baseUrl === '' || $token === '') {
            $this->folderWatchStatus->record($this->folderWatchStatus->idForTest($connection), FolderWatchStatus::Unknown);
            return $result;
        }
        if ($this->folderWatchStatus->idForTest($connection) < 1) {
            return $result;
        }
        $folders = $this->http->testGet($baseUrl . '/Library/VirtualFolders', [
            'Accept: application/json', ...JellyfinFamilyAuth::headers($token),
        ], $httpOptions)->log($this->resultHandler, __METHOD__);
        $libraries = null;
        if ($folders->isSuccess() && $folders->getValue()['status'] === 200) {
            $body = Json::decodeValue($folders->getValue()['body'], $jsonError);
            $libraries = is_array($body) && array_is_list($body)
                ? array_values(array_filter($body, is_array(...))) : null;
        }
        $this->folderWatchStatus->recordJellyfinTest($connection, $libraries);
        return $result;
    }

    /**
     * @param array<string, mixed> $connection
     * @param array{connect_timeout?: int, timeout?: int, log_failure?: bool} $httpOptions
     * @return Result<ConnectionTestPass>
     */
    private function testReachability(string $type, array $connection, array $httpOptions): Result
    {
        $label = ConnectionTypeCatalog::label($type);
        $baseUrl = ConnectionHttp::baseUrl($connection);
        if ($baseUrl === '') {
            return ConnectionHttp::invalidUrl($label);
        }

        $token = trim(Cast::toString($connection['api_key'] ?? ''));
        $headers = ['Accept: application/json', ...JellyfinFamilyAuth::headers($token)];

        $url = $baseUrl . ($token !== '' ? '/System/Info' : '/System/Info/Public');
        $response = $this->http->testGet($url, $headers, $httpOptions);
        if ($response->isFailure()) {
            return $response;
        }

        $failure = ConnectionHttp::testFailure(
            $response->getValue(),
            ConnectionHttp::nameOf($connection, $type),
            $baseUrl,
            $token !== '',
            '%s requires an API key but none was provided (HTTP %d).',
        );
        if ($failure !== null) {
            return $failure;
        }

        // The authenticated and the public variant both carry `Version` and `ServerName`.
        $body = Json::decodeValue($response->getValue()['body'], $jsonError);
        $version = is_array($body) ? ConnectionHttp::reportedVersion($body['Version'] ?? '') : '';
        $serverName = is_array($body) ? ConnectionHttp::reportedName($body['ServerName'] ?? '') : '';

        $message = sprintf('Connected to %s%s%s.', $label, $version !== '' ? ' ' . $version : '', $serverName !== '' ? ' (' . $serverName . ')' : '');
        if ($token === '') {
            // The public banner answers for anyone, so this says only that the host is up.
            $message .= ' No API key was provided, so the credential is unverified.';
        }

        return Result::successWithObject(new ConnectionTestPass($message, $version !== '' ? $version : null), '');
    }
}

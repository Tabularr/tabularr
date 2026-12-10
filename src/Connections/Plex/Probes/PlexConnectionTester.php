<?php

declare(strict_types=1);

namespace App\Connections\Plex\Probes;

use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionTester;
use App\Connections\Registry\ConnectionTestPass;
use App\Connections\Registry\FolderWatchStatus;
use App\Core\Logging\LogChannel;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\MediaServer\FolderWatchStatusStore;

/**
 * Tests a Plex connection through GET /library/sections, which answers 401 to an absent or
 * wrong `X-Plex-Token`.
 *
 * `/identity` answers without a token, so it proves the address and nothing about the key.
 * The section list is also what every sync reads first. A Plex that lists the caller's
 * network under `allowedNetworks` answers any token, which no request can tell apart from a
 * good one. `/identity` then reports the version, and a failed read of it fails nothing.
 */
final readonly class PlexConnectionTester implements ConnectionTester
{
    public function __construct(
        private ConnectionHttp $http,
        private FolderWatchStatusStore $folderWatchStatus,
        private ResultHandler $resultHandler,
    ) {}

    public function types(): array
    {
        return ['plex'];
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
        $connectionId = $this->folderWatchStatus->idForTest($connection);
        if ($connectionId < 1) {
            return $result;
        }
        $prefs = $this->http->testGet($baseUrl . '/:/prefs', [
            'Accept: application/json', 'X-Plex-Token: ' . $token,
        ], $httpOptions)->log($this->resultHandler, __METHOD__);
        $status = FolderWatchStatus::Unknown;
        if ($prefs->isSuccess() && $prefs->getValue()['status'] === 200) {
            $body = Json::decodeValue($prefs->getValue()['body'], $jsonError);
            $settings = is_array($body) && is_array($body['MediaContainer'] ?? null)
                ? $body['MediaContainer']['Setting'] ?? [] : [];
            $status = \App\Connections\Plex\Support\PlexFolderWatch::fromSettings($settings);
        }
        $this->folderWatchStatus->record($connectionId, $status);
        return $result;
    }

    /**
     * @param array<string, mixed> $connection
     * @param array{connect_timeout?: int, timeout?: int, log_failure?: bool} $httpOptions
     * @return Result<ConnectionTestPass>
     */
    private function testReachability(string $type, array $connection, array $httpOptions): Result
    {
        $baseUrl = ConnectionHttp::baseUrl($connection);
        if ($baseUrl === '') {
            return ConnectionHttp::invalidUrl('Plex');
        }

        $token = trim(Cast::toString($connection['api_key'] ?? ''));
        $headers = ['Accept: application/json'];
        if ($token !== '') {
            $headers[] = 'X-Plex-Token: ' . $token;
        }

        $response = $this->http->testGet($baseUrl . '/library/sections', $headers, $httpOptions);
        if ($response->isFailure()) {
            return $response;
        }

        $failure = ConnectionHttp::testFailure(
            $response->getValue(),
            ConnectionHttp::nameOf($connection, $type),
            $baseUrl,
            $token !== '',
            '%s requires authentication but no token was provided (HTTP %d).',
            ConnectionFailure::credentialOf('plex'),
        );
        if ($failure !== null) {
            return $failure;
        }

        $body = Json::decodeValue($response->getValue()['body'], $jsonError);
        $container = is_array($body) && isset($body['MediaContainer']) && is_array($body['MediaContainer'])
            ? $body['MediaContainer']
            : null;
        if ($container === null) {
            return Result::invalidArgumentFailure(
                'Plex answered, but not with a library list. Check the address and the port.',
                LogLevel::Warning,
            )->withCategory(LogChannel::CONNECTION_TESTER);
        }

        $libraries = is_array($container['Directory'] ?? null) ? count($container['Directory']) : 0;
        $version = $this->version($baseUrl, $httpOptions);
        // The message names the release a person reads in Plex, 1.43.5, and the stored
        // version keeps its build too.
        $release = $version !== null && preg_match('/^\d+\.\d+\.\d+/', $version, $match) === 1 ? $match[0] : $version;
        $message = sprintf(
            'Connected to Plex%s, with %s.',
            $release !== null ? ' ' . $release : '',
            CountFormatter::withNoun($libraries, 'library', 'libraries'),
        );
        if ($token === '') {
            // A Plex that trusts this network answers without a token.
            $message .= ' No token was provided, so the credential is unverified.';
        }

        return Result::successWithObject(new ConnectionTestPass($message, $version), '');
    }

    /**
     * The version `/identity` reports, or null when it answers with none.
     *
     * @param array{connect_timeout?: int, timeout?: int, log_failure?: bool} $httpOptions
     */
    private function version(string $baseUrl, array $httpOptions): ?string
    {
        $response = $this->http->testGet($baseUrl . '/identity', ['Accept: application/json'], $httpOptions);
        if ($response->isFailure() || !$response->getValue()['ok']) {
            return null;
        }
        $body = Json::decodeValue($response->getValue()['body'], $jsonError);
        $container = is_array($body) && is_array($body['MediaContainer'] ?? null) ? $body['MediaContainer'] : [];
        $version = ConnectionHttp::reportedVersion($container['version'] ?? '');

        return $version !== '' ? $version : null;
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\ConnectionPorts;

/**
 * Pins probe verdicts across service response shapes and transport failures.
 * Every HTTP request runs through a fake client.
 */
final class ConnectionProbeCoverageTest extends TestCase
{
    /** @return iterable<string, array{string, string, bool, string}> */
    public static function successShapes(): iterable
    {
        foreach (['sonarr', 'radarr', 'lidarr', 'tdarr', 'jellyfin', 'emby'] as $type) {
            $label = ucfirst($type);
            $versionBody = match ($type) {
                'jellyfin', 'emby' => '{"Version":"1.2","ServerName":"Home"}',
                default => '{"version":"1.2"}',
            };
            yield $type . ' version' => [$type, $versionBody, true,
                'Connected to ' . $label . ' 1.2' . (in_array($type, ['jellyfin', 'emby'], true) ? ' (Home)' : '') . '.'];
            foreach (['{}', '{', 'null', '42', '[]'] as $body) {
                yield $type . ' ' . $body => [$type, $body, true, 'Connected to ' . $label . '.'];
            }
        }
        yield 'Tdarr fallback' => ['tdarr', '{"tdarrVersion":"2.3"}', true, 'Connected to Tdarr 2.3.'];
        yield 'Tdarr precedence' => ['tdarr', '{"version":"1.2","tdarrVersion":"2.3"}', true, 'Connected to Tdarr 1.2.'];
        yield 'Plex two libraries' => ['plex', '{"MediaContainer":{"size":2,"Directory":[{"key":"1"},{"key":"2"}]}}', true,
            'Connected to Plex, with 2 libraries.'];
        yield 'Plex one library' => ['plex', '{"MediaContainer":{"Directory":[{"key":"1"}]}}', true, 'Connected to Plex, with 1 library.'];
        yield 'Plex no library' => ['plex', '{"MediaContainer":{"size":0}}', true, 'Connected to Plex, with 0 libraries.'];
        yield 'Plex scalar directory' => ['plex', '{"MediaContainer":{"Directory":"bad"}}', true, 'Connected to Plex, with 0 libraries.'];
        yield 'Plex trusted network' => ['plex', '{"MediaContainer":{"Directory":[{"key":"1"}]}}', false,
            'Connected to Plex, with 1 library. No token was provided, so the credential is unverified.'];
        foreach (['jellyfin', 'emby'] as $type) {
            yield $type . ' name only' => [$type, '{"ServerName":"Home"}', true, 'Connected to ' . ucfirst($type) . ' (Home).'];
            yield $type . ' public banner' => [$type, '{"Version":"1.2"}', false,
                'Connected to ' . ucfirst($type) . ' 1.2. No API key was provided, so the credential is unverified.'];
        }
    }

    /** Reads service version shapes and preserves the fallback for absent version data. */
    #[DataProvider('successShapes')]
    public function testSuccessShapeVerdict(string $type, string $body, bool $hasKey, string $message): void
    {
        $client = self::createStub(HttpClient::class);
        $client->method('get')->willReturn(['ok' => true, 'status' => 200, 'body' => $body, 'error' => null]);
        $client->method('post')->willReturn(['ok' => true, 'status' => 200, 'body' => '{"array":[]}', 'error' => null]);
        $result = ConnectionPorts::probe($client, self::createStub(LoggerInterface::class))->test(
            ['type' => $type, 'address' => 'probe.invalid', 'api_key' => $hasKey ? 'key' : ''],
        );
        self::assertSame([true, $message], [$result->isSuccess(), $result->isSuccess() ? $result->getValue()->message : $result->getMessage()]);
    }

    /** @return iterable<string, array{string}> */
    public static function nonPlexBodies(): iterable
    {
        foreach (['{}', '{', 'null', '42', '[]', '{"MediaContainer":"bad"}', '<html></html>'] as $body) {
            yield $body => [$body];
        }
    }

    /** A 200 that carries no section list is not taken for a working Plex. */
    #[DataProvider('nonPlexBodies')]
    public function testPlexSuccessWithoutSectionListFails(string $body): void
    {
        $client = self::createStub(HttpClient::class);
        $client->method('get')->willReturn(['ok' => true, 'status' => 200, 'body' => $body, 'error' => null]);
        $result = ConnectionPorts::probe($client, self::createStub(LoggerInterface::class))->test(
            ['type' => 'plex', 'address' => 'probe.invalid', 'api_key' => 'key'],
        );
        self::assertSame(
            [true, 'Plex answered, but not with a library list. Check the address and the port.'],
            [$result->isInvalidArgumentFailure(), $result->getMessage()],
        );
    }

    /** @return iterable<string, array{string, bool, bool, int, ?string, string}> */
    public static function failureResponses(): iterable
    {
        foreach (['sonarr', 'radarr', 'lidarr', 'tdarr', 'plex', 'jellyfin', 'emby'] as $type) {
            $label = ucfirst($type);
            foreach ([401, 403] as $status) {
                foreach ([false, true] as $hasKey) {
                    $message = $hasKey
                        ? $label . ' at probe.invalid refused the ' . ($type === 'plex' ? 'token' : 'API key') . '.'
                        : match ($type) {
                            'plex' => 'Plex requires authentication but no token was provided (HTTP ' . $status . ').',
                            'jellyfin', 'emby' => $label . ' requires an API key but none was provided (HTTP ' . $status . ').',
                            default => $label . ' requires authentication but no API key was provided (HTTP ' . $status . ').',
                        };
                    yield $type . ' ' . $status . ' key=' . (int) $hasKey => [$type, $hasKey, false, $status, 'Unauthorized', $message];
                }
            }
            foreach ([
                'Connection refused' => '; nothing is accepting connections there.',
                'Operation timed out' => '; the request ran out of time.',
                'unknown' => '.',
            ] as $error => $why) {
                yield $type . ' ' . $error => [$type, true, false, 0, $error === 'unknown' ? null : $error, $label . ' did not answer at probe.invalid' . $why];
            }
            yield $type . ' HTTP 500' => [$type, true, false, 500, null, $label . ' at probe.invalid answered with an error of its own.'];
            yield $type . ' error despite ok' => [$type, true, true, 200, 'partial read', $label . ' at probe.invalid sent an answer Tabularr could not read.'];
        }
    }

    /** Distinguishes missing credentials, rejected credentials, and unreachable services, in the words of ConnectionFailure. */
    #[DataProvider('failureResponses')]
    public function testFailureVerdict(string $type, bool $hasKey, bool $ok, int $status, ?string $error, string $message): void
    {
        $client = self::createStub(HttpClient::class);
        $errno = match ($error) {
            'Connection refused' => CURLE_COULDNT_CONNECT,
            'Operation timed out' => CURLE_OPERATION_TIMEDOUT,
            default => 0,
        };
        $client->method('get')->willReturn(['ok' => $ok, 'status' => $status, 'body' => '{}', 'error' => $error, 'errno' => $errno]);
        $result = ConnectionPorts::probe($client, self::createStub(LoggerInterface::class))->test(
            ['type' => $type, 'address' => 'probe.invalid', 'api_key' => $hasKey ? 'key' : ''],
        );
        self::assertSame([true, $message], [$result->isInvalidArgumentFailure(), $result->getMessage()]);
    }

    /** @return iterable<string, array{string, string, list<string>, list<string>}> */
    public static function transports(): iterable
    {
        yield 'sonarr' => ['sonarr', '/api/v3/system/status', ['X-Api-Key: key'], []];
        yield 'radarr' => ['radarr', '/api/v3/system/status', ['X-Api-Key: key'], []];
        yield 'lidarr' => ['lidarr', '/api/v1/system/status', ['X-Api-Key: key'], []];
        yield 'tdarr' => ['tdarr', '/api/v2/status', ['Accept: application/json', 'X-Api-Key: key'], ['Accept: application/json']];
        yield 'plex' => ['plex', '/library/sections', ['Accept: application/json', 'X-Plex-Token: key'], ['Accept: application/json']];
        foreach (['jellyfin', 'emby'] as $type) {
            yield $type => [$type, '/System/Info', ['Accept: application/json', 'Authorization: MediaBrowser Token="key"', 'X-Emby-Token: key'], ['Accept: application/json']];
        }
    }

    /**
     * @param list<string> $headers
     * @param list<string> $unused
     */
    #[DataProvider('transports')]
    public function testTransportReceivesTrimmedCredentialsAndOptions(string $type, string $path, array $headers, array $unused): void
    {
        $request = null;
        $client = self::createStub(HttpClient::class);
        $client->method('get')->willReturnCallback(static function (string $url, array $sentHeaders, array $options) use (&$request): array {
            $request ??= [$url, $sentHeaders, $options];
            return ['ok' => true, 'status' => 200, 'body' => '{"MediaContainer":{}}', 'error' => null];
        });
        $client->method('post')->willReturn(['ok' => true, 'status' => 200, 'body' => '{"array":[]}', 'error' => null]);
        $options = ['connect_timeout' => 2, 'timeout' => 5, 'log_failure' => false];
        $result = ConnectionPorts::probe($client, self::createStub(LoggerInterface::class))->test(
            ['type' => ' ' . strtoupper($type) . ' ', 'address' => ' probe.invalid ', 'port' => 1234,
                'ssl' => true, 'base_url' => '/prefix/', 'api_key' => ' key '],
            $options,
        );
        self::assertSame([true, ['https://probe.invalid:1234/prefix' . $path, $headers, $options]], [$result->isSuccess(), $request]);
    }

    /**
     * @param list<string> $headers
     * @param list<string> $unused
     */
    #[DataProvider('transports')]
    public function testBlankAddressDoesNotReachHttp(string $type, string $path, array $headers, array $unused): void
    {
        $requests = 0;
        $client = self::createStub(HttpClient::class);
        $client->method('get')->willReturnCallback(static function () use (&$requests): array {
            ++$requests;
            return ['ok' => true, 'status' => 200, 'body' => '{}', 'error' => null];
        });
        $result = ConnectionPorts::probe($client, self::createStub(LoggerInterface::class))->test(['type' => $type, 'address' => ' ']);
        self::assertSame([true, 'Invalid ' . ucfirst($type) . ' URL.', 0], [$result->isInvalidArgumentFailure(), $result->getMessage(), $requests]);
    }

    /**
     * @param list<string> $headers
     * @param list<string> $unused
     */
    #[DataProvider('transports')]
    public function testTransportExceptionsBecomeFailures(string $type, string $path, array $headers, array $unused): void
    {
        $client = self::createStub(HttpClient::class);
        $client->method('get')->willThrowException(new \RuntimeException('Operation timed out'));
        $result = ConnectionPorts::probe($client, self::createStub(LoggerInterface::class))->test(['type' => $type, 'address' => 'probe.invalid', 'api_key' => 'key']);
        self::assertSame([true, 'Request to http://probe.invalid' . $path . ' failed: Operation timed out'], [$result->isInvalidArgumentFailure(), $result->getMessage()]);
    }

    /**
     * @param list<string> $headers
     * @param list<string> $unused
     */
    #[DataProvider('transports')]
    public function testBlankCredentialsDoNotSendHeaders(string $type, string $path, array $unused, array $headers): void
    {
        $request = null;
        $client = self::createStub(HttpClient::class);
        $client->method('get')->willReturnCallback(static function (string $url, array $sentHeaders) use (&$request): array {
            $request ??= [$url, $sentHeaders];
            return ['ok' => true, 'status' => 200, 'body' => '{"MediaContainer":{}}', 'error' => null];
        });
        $client->method('post')->willReturn(['ok' => true, 'status' => 200, 'body' => '{"array":[]}', 'error' => null]);
        $result = ConnectionPorts::probe($client, self::createStub(LoggerInterface::class))->test(['type' => $type, 'address' => 'probe.invalid', 'api_key' => ' ']);
        $path = in_array($type, ['jellyfin', 'emby'], true) ? '/System/Info/Public' : $path;
        self::assertSame([true, ['http://probe.invalid' . $path, $headers]], [$result->isSuccess(), $request]);
    }
}

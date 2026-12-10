<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\SettingsRegistry;
use App\Connections\Registry\WebUrlIdentityVerdict as Verdict;
use App\Core\Http\HttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\Connections\ConnectionPorts;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;

/**
 * Pins identity verdicts for response shapes and offline HTTP failures.
 * @phpstan-import-type HttpResponse from HttpClient
 */
final class WebUrlIdentityProbeTest extends TestCase
{
    /** @return iterable<string, array{string, string, Verdict, string}> */
    public static function shapes(): iterable
    {
        foreach (['sonarr', 'radarr', 'lidarr'] as $type) {
            yield $type => [$type, '{"appName":"' . strtoupper($type) . '"}', Verdict::Confirmed, 'Answers as ' . ucfirst($type) . '.'];
            yield "$type absent name" => [$type, '{}', Verdict::Unknown, 'Reached this URL, but it did not identify itself as ' . ucfirst($type) . '.'];
        }
        yield 'wrong Servarr' => ['sonarr', '{"appName":"Radarr"}', Verdict::Mismatch, self::mismatch('Radarr', 'Sonarr')];
        yield 'Plex' => ['plex', '{"MediaContainer":{"machineIdentifier":"server-id"}}', Verdict::Confirmed, 'Answers as Plex.'];
        foreach (['{}', '{"MediaContainer":false}', '{"MediaContainer":{}}', '{"MediaContainer":{"machineIdentifier":""}}'] as $body) {
            yield "Plex $body" => ['plex', $body, Verdict::Unknown, 'Reached this URL, but it did not identify itself as Plex.'];
        }
        foreach (['jellyfin', 'emby'] as $type) {
            foreach (['{"Id":"server-id"}', '{"ProductName":"' . strtoupper($type) . ' Server"}', '{"ProductName":"' . ucfirst($type) . '","Id":"server-id"}'] as $body) {
                yield "$type $body" => [$type, $body, Verdict::Confirmed, 'Answers as a ' . ucfirst($type) . '-compatible server.'];
            }
            $other = $type === 'emby' ? 'Jellyfin' : 'Emby';
            yield "$type mismatch" => [$type, '{"Id":"server-id","ProductName":"' . $other . ' Server"}', Verdict::Mismatch, self::mismatch($other, ucfirst($type))];
            yield "$type empty" => [$type, '{}', Verdict::Unknown, 'Reached this URL, but it did not identify itself as ' . ucfirst($type) . '.'];
        }
    }

    #[DataProvider('shapes')]
    public function testIdentityFieldsDetermineTheVerdict(string $type, string $body, Verdict $verdict, string $message): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response($body)]);
        $result = ConnectionPorts::webIdentity($fixture->http, $fixture->logger)->check(' https://fixture.invalid/base/// ', ' ' . strtoupper($type) . ' ', ' ' . Fixture::SECRET . ' ');

        self::assertSame(
            [['verdict' => $verdict, 'message' => $message], [self::request($type, Fixture::SECRET)], []],
            [$result, $fixture->requests, $fixture->diagnostics()],
        );
    }

    /** @return iterable<string, array{string, array<string, mixed>, Verdict, string}> */
    public static function failures(): iterable
    {
        foreach (['sonarr', 'radarr', 'lidarr', 'plex', 'jellyfin', 'emby'] as $type) {
            foreach (Fixture::failures() as $name => [$response]) {
                $verdict = Verdict::Unknown;
                $message = 'Reached this URL, but it did not identify itself as ' . ucfirst($type) . '.';
                if ($response['status'] === 0) {
                    $message = 'Could not check this URL from the server. That is fine if it only resolves on your own network.';
                } elseif (in_array($response['status'], [401, 403], true)) {
                    $verdict = Verdict::Confirmed;
                    $message = 'Something answers here and asks for a credential, which a proxied URL often does.';
                }
                yield "$type $name" => [$type, $response, $verdict, $message];
            }
        }
    }

    /** @param HttpResponse $response */
    #[DataProvider('failures')]
    public function testHttpFailuresRemainAdvisoryAndDoNotExposeTheKey(string $type, array $response, Verdict $verdict, string $message): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [$response]);
        $result = ConnectionPorts::webIdentity($fixture->http, $fixture->logger)->check('https://fixture.invalid/base', $type, Fixture::SECRET);

        self::assertSame([['verdict' => $verdict, 'message' => $message], []], [$result, $fixture->diagnostics()]);
    }

    /** @return array<string, array{string}> */
    public static function keylessTypes(): array
    {
        return ['Servarr' => ['sonarr'], 'Plex' => ['plex'], 'Jellyfin' => ['jellyfin'], 'Emby' => ['emby']];
    }

    #[DataProvider('keylessTypes')]
    public function testAnEmptyKeySendsNoCredentialHeader(string $type): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response()]);
        $result = ConnectionPorts::webIdentity($fixture->http, $fixture->logger)->check('https://fixture.invalid/base', $type, ' ');

        self::assertSame([Verdict::Unknown, [self::request($type, '')]], [$result['verdict'], $fixture->requests]);
    }

    public function testAnExceptionLogsARedactedUrlAndGivesAnUnknownVerdict(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), new RuntimeException('Transport unavailable'));
        $result = ConnectionPorts::webIdentity($fixture->http, $fixture->logger)->check('https://user:' . Fixture::SECRET . '@fixture.invalid', 'plex', Fixture::SECRET);

        self::assertSame(
            [['verdict' => Verdict::Unknown, 'message' => 'Could not check this URL from the server. That is fine if it only resolves on your own network.'],
                ['https://user:[redacted]@fixture.invalid/identity failed: Transport unavailable']],
            [$result, $fixture->diagnostics()],
        );
    }

    public function testAnInformationalStatusStillCarriesIdentity(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"appName":"Sonarr"}', 100)]);
        $result = ConnectionPorts::webIdentity($fixture->http, $fixture->logger)->check('https://fixture.invalid', 'sonarr');

        self::assertSame(Verdict::Confirmed, $result['verdict']);
    }

    /** @return array<string, array{string, string}> */
    public static function unsupported(): array
    {
        return ['empty URL' => [' ', 'plex'], 'empty type' => ['https://fixture.invalid', ' '], 'Tdarr' => ['https://fixture.invalid', 'tdarr']];
    }

    #[DataProvider('unsupported')]
    public function testMissingInputAndUnsupportedTypesDoNotRequestAnything(string $url, string $type): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response()]);
        $result = ConnectionPorts::webIdentity($fixture->http, $fixture->logger)->check($url, $type);

        self::assertSame([['verdict' => Verdict::Unknown, 'message' => ''], []], [$result, $fixture->requests]);
    }

    private static function mismatch(string $found, string $expected): string
    {
        return "This URL answers as $found, not $expected. Links from this connection would open the wrong service.";
    }

    /** @return array<mixed> */
    private static function request(string $type, string $apiKey): array
    {
        $path = match ($type) {
            'sonarr', 'radarr' => '/api/v3/system/status',
            'lidarr' => '/api/v1/system/status',
            'plex' => '/identity',
            default => '/System/Info/Public',
        };
        $headers = ['Accept: application/json'];
        if ($apiKey !== '') {
            $headers = match ($type) {
                'plex' => [...$headers, 'X-Plex-Token: ' . $apiKey],
                'jellyfin', 'emby' => [...$headers, 'Authorization: MediaBrowser Token="' . $apiKey . '"', 'X-Emby-Token: ' . $apiKey],
                default => [...$headers, 'X-Api-Key: ' . $apiKey],
            };
        }
        return ['get', 'https://fixture.invalid/base' . $path, $headers, [
            'connect_timeout' => SettingsRegistry::INTERACTIVE_PROBE_CONNECT_TIMEOUT_SECONDS,
            'timeout' => SettingsRegistry::INTERACTIVE_PROBE_TIMEOUT_SECONDS,
            // The dialog shows the answer, so the HTTP client writes no line of its own.
            'log_failure' => false,
        ]];
    }
}

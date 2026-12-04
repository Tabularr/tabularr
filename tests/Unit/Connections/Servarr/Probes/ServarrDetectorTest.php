<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Probes;

use App\Connections\Registry\Detection\DetectedService;
use App\Connections\Registry\Detection\DetectionProbe;
use App\Connections\Servarr\Probes\ServarrDetector;
use App\Core\Http\HttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;

/**
 * Sonarr, Radarr and Lidarr are found by the app their sign-in page or basic realm names.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 */
final class ServarrDetectorTest extends TestCase
{
    public function testEachTypeIsAskedForItsSignInPageAtItsDefaultPort(): void
    {
        $probes = new ServarrDetector()->probes('nas.lan');

        self::assertSame(
            [['http://nas.lan:7878/login', 7878, ['radarr']], ['http://nas.lan:8989/login', 8989, ['sonarr']], ['http://nas.lan:8686/login', 8686, ['lidarr']]],
            array_map(static fn(DetectionProbe $probe): array => [$probe->url, $probe->port, $probe->types], $probes),
        );
    }

    /** @return array<string, array{HttpResponse, string|null}> */
    public static function answers(): array
    {
        return [
            'Sonarr sign-in page'      => [Fixture::response('<html><head><title>Login - Sonarr</title></head></html>'), 'sonarr'],
            'Radarr app page'          => [Fixture::response('<title>Radarr</title>'), 'radarr'],
            'Lidarr basic realm'       => [[...Fixture::response('', 401), 'headers' => ['www-authenticate' => 'Basic realm="Lidarr"']], 'lidarr'],
            'Prowlarr is no type'      => [Fixture::response('<title>Login - Prowlarr</title>'), null],
            'a page with no title'     => [Fixture::response('{"status":"OK"}'), null],
            'a word inside another'    => [Fixture::response('<title>Sonarrish</title>'), null],
        ];
    }

    /** @param HttpResponse $response */
    #[DataProvider('answers')]
    public function testTheAnswerNamesTheType(array $response, ?string $type): void
    {
        $probe = new DetectionProbe('http://nas.lan:8989/login', 'nas.lan', 8989, false, ['sonarr']);

        $found = new ServarrDetector()->identify($probe, $response);

        self::assertEquals($type === null ? null : new DetectedService($type, 'nas.lan', 8989, false), $found);
    }
}

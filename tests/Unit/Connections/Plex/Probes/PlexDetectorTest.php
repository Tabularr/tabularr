<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Plex\Probes;

use App\Connections\Plex\Probes\PlexDetector;
use App\Connections\Registry\Connection;
use App\Connections\Registry\Detection\DetectedService;
use App\Connections\Registry\Detection\DetectionProbe;
use App\Core\Http\HttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;

/**
 * Plex answers `/identity` without a token, and the answer carries its machine identifier.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 */
final class PlexDetectorTest extends TestCase
{
    public function testOneProbeAsksTheDefaultPort(): void
    {
        $probes = new PlexDetector()->probes('10.0.0.5');

        self::assertSame(
            [['http://10.0.0.5:32400/identity', 32400, ['plex']]],
            array_map(static fn(DetectionProbe $probe): array => [$probe->url, $probe->port, $probe->types], $probes),
        );
    }

    public function testAConnectionsOwnServerIsAskedAtItsOwnAddressWithNoToken(): void
    {
        $probe = new PlexDetector()->idProbe(new Connection('plex', 'Plex', 'plex', true, 'nas.lan', 32401, true, '', 'key', ''));

        self::assertEquals(new DetectionProbe('https://nas.lan:32401/identity', 'nas.lan', 32401, true, ['plex']), $probe);
    }

    /** @return array<string, array{HttpResponse, DetectedService|null}> */
    public static function answers(): array
    {
        $found = new DetectedService('plex', '10.0.0.5', 32400, false, '', '1.41.3.9314-a0bfb8370', 'f3a9c0e1d2b4a6c8e0f1a2b3c4d5e6f7a8b9c0d1');

        return [
            'XML'                  => [Fixture::response('<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<MediaContainer size="0" apiVersion="1.1.1" claimed="1" machineIdentifier="f3a9c0e1d2b4a6c8e0f1a2b3c4d5e6f7a8b9c0d1" version="1.41.3.9314-a0bfb8370"> </MediaContainer>'), $found],
            'JSON'                 => [Fixture::response('{"MediaContainer":{"size":0,"claimed":true,"machineIdentifier":"f3a9c0e1d2b4a6c8e0f1a2b3c4d5e6f7a8b9c0d1","version":"1.41.3.9314-a0bfb8370"}}'), $found],
            'no identifier'        => [Fixture::response('<MediaContainer size="0" version="1.41.3"/>'), null],
            'a stray identifier'   => [Fixture::response('<MediaContainer machineIdentifier="a b"/>'), null],
            'another web server'   => [Fixture::response('<html><title>Router</title></html>'), null],
            'a refusal'            => [Fixture::response('<MediaContainer machineIdentifier="f3a9c0e1d2b4a6c8"/>', 401), null],
        ];
    }

    /** @param HttpResponse $response */
    #[DataProvider('answers')]
    public function testTheAnswerNamesThePlexServer(array $response, ?DetectedService $expected): void
    {
        $probe = new DetectionProbe('http://10.0.0.5:32400/identity', '10.0.0.5', 32400, false, ['plex']);

        self::assertEquals($expected, new PlexDetector()->identify($probe, $response));
    }
}

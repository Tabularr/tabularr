<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Jellyfin\Probes;

use App\Connections\Jellyfin\Probes\JellyfinFamilyDetector;
use App\Connections\Registry\Connection;
use App\Connections\Registry\Detection\DetectedService;
use App\Connections\Registry\Detection\DetectionProbe;
use App\Core\Http\HttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;

/**
 * Jellyfin and Emby share a default port, and their public system info tells them apart.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 */
final class JellyfinFamilyDetectorTest extends TestCase
{
    public function testOneProbeAsksTheSharedPortForBothAndOneTheirHttpsPort(): void
    {
        $probes = new JellyfinFamilyDetector()->probes('10.0.0.5');

        self::assertSame(
            [
                ['http://10.0.0.5:8096/System/Info/Public', 8096, ['jellyfin', 'emby']],
                ['https://10.0.0.5:8920/System/Info/Public', 8920, ['jellyfin', 'emby']],
            ],
            array_map(static fn(DetectionProbe $probe): array => [$probe->url, $probe->port, $probe->types], $probes),
        );
    }

    /** One of the two on the shared port leads to the port beside it, for the other one. */
    public function testAServerOnTheSharedPortLeadsToThePortBesideItForTheOther(): void
    {
        $detector = new JellyfinFamilyDetector();

        self::assertEquals(
            [new DetectionProbe('http://10.0.0.5:8097/System/Info/Public', '10.0.0.5', 8097, false, ['emby'])],
            $detector->followUps(new DetectedService('jellyfin', '10.0.0.5', 8096, false)),
        );
        self::assertEquals(
            [new DetectionProbe('http://10.0.0.5:8097/System/Info/Public', '10.0.0.5', 8097, false, ['jellyfin'])],
            $detector->followUps(new DetectedService('emby', '10.0.0.5', 8096, false)),
        );
        self::assertSame([], $detector->followUps(new DetectedService('emby', '10.0.0.5', 8920, true)));
        self::assertSame([], $detector->followUps(new DetectedService('emby', '10.0.0.5', 8097, false)));
    }

    public function testAConnectionsOwnServerIsAskedAtItsOwnAddress(): void
    {
        $probe = new JellyfinFamilyDetector()->idProbe(new Connection('emby', 'Emby', 'emby', true, 'nas.lan', 8920, true, '/emby/', 'key', ''));

        self::assertEquals(new DetectionProbe('https://nas.lan:8920/emby/System/Info/Public', 'nas.lan', 8920, true, ['emby']), $probe);
    }

    /** @return array<string, array{HttpResponse, DetectedService|null}> */
    public static function answers(): array
    {
        return [
            'Jellyfin'          => [Fixture::response('{"ProductName":"Jellyfin Server","ServerName":"den","Version":"10.11.2","Id":"a1"}'), new DetectedService('jellyfin', '10.0.0.5', 8096, false, 'den', '10.11.2')],
            'Emby with no name' => [Fixture::response('{"ServerName":"attic","Version":"4.9.5.0","Id":"b2"}'), new DetectedService('emby', '10.0.0.5', 8096, false, 'attic', '4.9.5.0')],
            'its own id'        => [Fixture::response('{"ProductName":"Jellyfin Server","Id":"9f3c1d2b4a6c8e0f"}'), new DetectedService('jellyfin', '10.0.0.5', 8096, false, id: '9f3c1d2b4a6c8e0f')],
            'an id of markup'   => [Fixture::response('{"ProductName":"Jellyfin Server","Id":"<b>9f3c1d2b</b>"}'), new DetectedService('jellyfin', '10.0.0.5', 8096, false)],
            'Emby by name'      => [Fixture::response('{"ProductName":"Emby Server","Id":"b2"}'), new DetectedService('emby', '10.0.0.5', 8096, false)],
            'no server id'      => [Fixture::response('{"Version":"1"}'), null],
            'a refusal'         => [Fixture::response('{"Id":"x"}', 401), null],
        ];
    }

    /** @param HttpResponse $response */
    #[DataProvider('answers')]
    public function testTheAnswerNamesTheProduct(array $response, ?DetectedService $expected): void
    {
        $probe = new DetectionProbe('http://10.0.0.5:8096/System/Info/Public', '10.0.0.5', 8096, false, ['jellyfin', 'emby']);

        self::assertEquals($expected, new JellyfinFamilyDetector()->identify($probe, $response));
    }
}

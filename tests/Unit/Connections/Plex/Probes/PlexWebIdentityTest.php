<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Plex\Probes;

use App\Connections\Plex\Probes\PlexWebIdentity;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\WebUrlIdentityVerdict;
use App\Core\Http\HttpClient;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;

/** The Plex identity check confirms a server that names its machine identifier. */
final class PlexWebIdentityTest extends TestCase
{
    public function testAMachineIdentifierConfirmsPlex(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"MediaContainer":{"machineIdentifier":"id"}}')]);
        $check = new PlexWebIdentity(new ConnectionHttp($fixture->http, $fixture->logger));

        self::assertSame(
            [['plex'], ['verdict' => WebUrlIdentityVerdict::Confirmed, 'message' => 'Answers as Plex.'], 'https://fixture.invalid/identity'],
            [$check->types(), $check->check('plex', 'https://fixture.invalid', ''), $fixture->requests[0][1]],
        );
    }
}

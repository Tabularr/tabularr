<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Jellyfin\Probes;

use App\Connections\Jellyfin\Probes\JellyfinFamilyWebIdentity;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ScanRequests;
use App\Connections\Registry\WebUrlIdentityVerdict;
use App\Core\Http\HttpClient;
use App\Kernel\Definitions\ConnectionsDefinitions;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeConnectionModule;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;

/** The Jellyfin family identity check reports the other member as a mismatch and a blank product as the family. */
final class JellyfinFamilyWebIdentityTest extends TestCase
{
    public function testAJellyfinBehindAnEmbyUrlIsAMismatch(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"Id":"id","ProductName":"Jellyfin Server"}')]);
        $check = new JellyfinFamilyWebIdentity(new ConnectionHttp($fixture->http, $fixture->logger));

        self::assertSame(
            [['jellyfin', 'emby'], WebUrlIdentityVerdict::Mismatch, 'https://fixture.invalid/System/Info/Public'],
            [$check->types(), $check->check('emby', 'https://fixture.invalid', '')['verdict'], $fixture->requests[0][1]],
        );
    }

    public function testAnIdWithoutAProductConfirmsTheFamily(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"Id":"id"}')]);
        $verdict = (new JellyfinFamilyWebIdentity(new ConnectionHttp($fixture->http, $fixture->logger)))->check('emby', 'https://fixture.invalid', '');

        self::assertSame(['verdict' => WebUrlIdentityVerdict::Confirmed, 'message' => 'Answers as a Emby-compatible server.'], $verdict);
    }

    public function testMismatchMessageUsesTheCatalogLabel(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('emby', ConnectionRole::MediaServer, 'Fake Server', 1234, null, ScanRequests::Off),
            new ConnectionTypeDescriptor('jellyfin', ConnectionRole::MediaServer, 'Other Server', 1234, null, ScanRequests::Off),
        ];
        ConnectionTypes::install([FakeConnectionModule::class]);
        try {
            $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"ProductName":"Jellyfin"}')]);
            $verdict = (new JellyfinFamilyWebIdentity(new ConnectionHttp($fixture->http, $fixture->logger)))
                ->check('emby', 'https://fixture.invalid', '');
            self::assertSame('This URL answers as Other Server, not Fake Server. Links from this connection would open the wrong service.', $verdict['message']);
        } finally {
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }
    }

    public function testConfirmedMessageUsesTheCatalogLabel(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('emby', ConnectionRole::MediaServer, 'Fake Server', 1234, null, ScanRequests::Off),
            new ConnectionTypeDescriptor('jellyfin', ConnectionRole::MediaServer, 'Other Server', 1234, null, ScanRequests::Off),
        ];
        ConnectionTypes::install([FakeConnectionModule::class]);
        try {
            $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"Id":"id"}')]);
            $verdict = (new JellyfinFamilyWebIdentity(new ConnectionHttp($fixture->http, $fixture->logger)))
                ->check('emby', 'https://fixture.invalid', '');
            self::assertSame('Answers as a Fake Server-compatible server.', $verdict['message']);
        } finally {
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }
    }

    public function testUnknownMessageUsesTheCatalogLabel(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('emby', ConnectionRole::MediaServer, 'Fake Server', 1234, null, ScanRequests::Off),
            new ConnectionTypeDescriptor('jellyfin', ConnectionRole::MediaServer, 'Other Server', 1234, null, ScanRequests::Off),
        ];
        ConnectionTypes::install([FakeConnectionModule::class]);
        try {
            $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{}')]);
            $verdict = (new JellyfinFamilyWebIdentity(new ConnectionHttp($fixture->http, $fixture->logger)))
                ->check('emby', 'https://fixture.invalid', '');
            self::assertSame('Reached this URL, but it did not identify itself as Fake Server.', $verdict['message']);
        } finally {
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }
    }

}

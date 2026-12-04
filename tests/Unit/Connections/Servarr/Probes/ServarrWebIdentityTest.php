<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Probes;

use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ScanRequests;
use App\Connections\Registry\WebUrlIdentityVerdict;
use App\Connections\Servarr\Probes\ServarrWebIdentity;
use App\Core\Http\HttpClient;
use App\Kernel\Definitions\ConnectionsDefinitions;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeConnectionModule;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;

/** The Servarr identity check tells a Sonarr from a Radarr by `appName`. */
final class ServarrWebIdentityTest extends TestCase
{
    public function testARadarrBehindASonarrUrlIsAMismatch(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"appName":"Radarr"}')]);
        $check = new ServarrWebIdentity(new ConnectionHttp($fixture->http, $fixture->logger));

        self::assertSame(
            [['radarr', 'sonarr', 'lidarr'], WebUrlIdentityVerdict::Mismatch, 'https://fixture.invalid/api/v3/system/status'],
            [$check->types(), $check->check('sonarr', 'https://fixture.invalid', '')['verdict'], $fixture->requests[0][1]],
        );
    }

    public function testANameNoModuleDeclaresIsNotRepeated(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"appName":"F71echometa"}')]);
        $verdict = (new ServarrWebIdentity(new ConnectionHttp($fixture->http, $fixture->logger)))->check('sonarr', 'https://fixture.invalid', '');

        self::assertSame(WebUrlIdentityVerdict::Mismatch, $verdict['verdict']);
        self::assertSame('This URL answers as another service, not Sonarr. Links from this connection would open the wrong service.', $verdict['message']);
    }

    public function testAnAuthRefusalCountsAsReached(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{}', 401)]);
        $verdict = (new ServarrWebIdentity(new ConnectionHttp($fixture->http, $fixture->logger)))->check('lidarr', 'https://fixture.invalid', 'key');

        self::assertSame([WebUrlIdentityVerdict::Confirmed, 'https://fixture.invalid/api/v1/system/status'], [$verdict['verdict'], $fixture->requests[0][1]]);
    }

    public function testMismatchMessageUsesTheCatalogLabel(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('sonarr', ConnectionRole::MediaManager, 'Fake Server', 1234, null, ScanRequests::Off),
            new ConnectionTypeDescriptor('radarr', ConnectionRole::MediaManager, 'Other Server', 1234, null, ScanRequests::Off),
        ];
        ConnectionTypes::install([FakeConnectionModule::class]);
        try {
            $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"appName":"Radarr"}')]);
            $verdict = (new ServarrWebIdentity(new ConnectionHttp($fixture->http, $fixture->logger)))
                ->check('sonarr', 'https://fixture.invalid', '');
            self::assertSame('This URL answers as Other Server, not Fake Server. Links from this connection would open the wrong service.', $verdict['message']);
        } finally {
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }
    }

    public function testConfirmedMessageUsesTheCatalogLabel(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('sonarr', ConnectionRole::MediaManager, 'Fake Server', 1234, null, ScanRequests::Off),
            new ConnectionTypeDescriptor('radarr', ConnectionRole::MediaManager, 'Other Server', 1234, null, ScanRequests::Off),
        ];
        ConnectionTypes::install([FakeConnectionModule::class]);
        try {
            $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"appName":"Sonarr"}')]);
            $verdict = (new ServarrWebIdentity(new ConnectionHttp($fixture->http, $fixture->logger)))
                ->check('sonarr', 'https://fixture.invalid', '');
            self::assertSame('Answers as Fake Server.', $verdict['message']);
        } finally {
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }
    }

    public function testUnknownMessageUsesTheCatalogLabel(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('sonarr', ConnectionRole::MediaManager, 'Fake Server', 1234, null, ScanRequests::Off),
            new ConnectionTypeDescriptor('radarr', ConnectionRole::MediaManager, 'Other Server', 1234, null, ScanRequests::Off),
        ];
        ConnectionTypes::install([FakeConnectionModule::class]);
        try {
            $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{}')]);
            $verdict = (new ServarrWebIdentity(new ConnectionHttp($fixture->http, $fixture->logger)))
                ->check('sonarr', 'https://fixture.invalid', '');
            self::assertSame('Reached this URL, but it did not identify itself as Fake Server.', $verdict['message']);
        } finally {
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }
    }

}

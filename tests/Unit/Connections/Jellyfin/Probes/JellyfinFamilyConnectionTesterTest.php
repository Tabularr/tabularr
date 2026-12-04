<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Jellyfin\Probes;

use App\Connections\Jellyfin\Probes\JellyfinFamilyConnectionTester;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ScanRequests;
use App\Core\Http\HttpClient;
use App\Kernel\Definitions\ConnectionsDefinitions;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeConnectionModule;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;

/** The Jellyfin family tester proves a key on `/System/Info` and reads the public banner without one. */
final class JellyfinFamilyConnectionTesterTest extends TestCase
{
    public function testAKeyIsProvedOnTheAuthenticatedEndpoint(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"Version":"4.9","ServerName":"Home"}')]);
        $tester = new JellyfinFamilyConnectionTester(
            new ConnectionHttp($fixture->http, $fixture->logger),
            self::createStub(\App\MediaServer\FolderWatchStatusStore::class),
            self::createStub(\App\Core\Utils\ResultHandler::class),
        );
        $result = $tester->test('emby', ['address' => 'fixture.invalid', 'api_key' => 'key'], []);

        self::assertSame(
            [['jellyfin', 'emby'], 'Connected to Emby 4.9 (Home).', 'http://fixture.invalid/System/Info'],
            [$tester->types(), $result->getValue()->message, $fixture->requests[0][1]],
        );
    }

    public function testNoKeyReadsThePublicBannerAndSaysTheKeyIsUnverified(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"Version":"12.0"}')]);
        $result = (new JellyfinFamilyConnectionTester(
            new ConnectionHttp($fixture->http, $fixture->logger),
            self::createStub(\App\MediaServer\FolderWatchStatusStore::class),
            self::createStub(\App\Core\Utils\ResultHandler::class),
        ))->test('jellyfin', ['address' => 'fixture.invalid'], []);

        self::assertTrue($result->isSuccess());
        self::assertSame(
            ['Connected to Jellyfin 12.0. No API key was provided, so the credential is unverified.', 'http://fixture.invalid/System/Info/Public'],
            [$result->getValue()->message, $fixture->requests[0][1]],
        );
    }

    public function testConnectionMessageUsesTheCatalogLabel(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('fakeserver', ConnectionRole::MediaServer, 'Fake Server', 1234, null, ScanRequests::Off),
        ];
        ConnectionTypes::install([FakeConnectionModule::class]);
        try {
            $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{}')]);
            $result = (new JellyfinFamilyConnectionTester(
                new ConnectionHttp($fixture->http, $fixture->logger),
                self::createStub(\App\MediaServer\FolderWatchStatusStore::class),
                self::createStub(\App\Core\Utils\ResultHandler::class),
            ))
                ->test('fakeserver', ['address' => 'fixture.invalid', 'api_key' => 'key'], []);
            self::assertTrue($result->isSuccess());
            self::assertSame('Connected to Fake Server.', $result->getValue()->message);
        } finally {
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }
    }


    public function testMalformedStatusJsonOmitsTheVersionAndServerName(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{broken')]);
        $tester = new JellyfinFamilyConnectionTester(
            new ConnectionHttp($fixture->http, $fixture->logger),
            self::createStub(\App\MediaServer\FolderWatchStatusStore::class),
            self::createStub(\App\Core\Utils\ResultHandler::class),
        );
        $result = $tester->test('jellyfin', ['address' => 'fixture.invalid', 'api_key' => 'key'], []);
        self::assertTrue($result->isSuccess());
        self::assertSame('Connected to Jellyfin.', $result->getValue()->message);
    }

}

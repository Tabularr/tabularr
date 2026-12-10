<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Plex\Probes;

use App\Connections\Plex\Probes\PlexConnectionTester;
use App\Connections\Registry\ConnectionHttp;
use App\Core\Http\HttpClient;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;

/** The Plex tester reads the section list, which refuses a wrong token. */
final class PlexConnectionTesterTest extends TestCase
{
    public function testItCountsTheSectionsTheTokenReadsAndReadsTheVersionFromIdentity(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [
            Fixture::response('{"MediaContainer":{"Directory":[{"key":"1"},{"key":"2"}]}}'),
            Fixture::response('{"MediaContainer":{"size":0,"claimed":true,"version":"1.41.6.9685-d301f511a"}}'),
        ]);
        $tester = new PlexConnectionTester(
            new ConnectionHttp($fixture->http, $fixture->logger),
            self::createStub(\App\MediaServer\FolderWatchStatusStore::class),
            self::createStub(\App\Core\Utils\ResultHandler::class),
        );
        $result = $tester->test('plex', ['address' => 'fixture.invalid', 'port' => 32400, 'api_key' => 'token'], []);

        self::assertSame(
            [['plex'], 'Connected to Plex 1.41.6, with 2 libraries.', '1.41.6.9685-d301f511a', [
                ['get', 'http://fixture.invalid:32400/library/sections', ['Accept: application/json', 'X-Plex-Token: token'], ['log_failure' => false]],
                ['get', 'http://fixture.invalid:32400/identity', ['Accept: application/json'], ['log_failure' => false]],
            ]],
            [$tester->types(), $result->getValue()->message, $result->getValue()->version, $fixture->requests],
        );
    }

    public function testAFailedIdentityReadLeavesTheTestPassedWithNoVersion(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [
            Fixture::response('{"MediaContainer":{"Directory":[{"key":"1"}]}}'),
            Fixture::response('', 503),
        ]);
        $result = (new PlexConnectionTester(
            new ConnectionHttp($fixture->http, $fixture->logger),
            self::createStub(\App\MediaServer\FolderWatchStatusStore::class),
            self::createStub(\App\Core\Utils\ResultHandler::class),
        ))->test('plex', ['address' => 'fixture.invalid', 'api_key' => 'token'], []);

        self::assertTrue($result->isSuccess());
        self::assertSame(['Connected to Plex, with 1 library.', null], [$result->getValue()->message, $result->getValue()->version]);
    }

    public function testARefusedTokenNamesTheToken(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{}', 401)]);
        $result = (new PlexConnectionTester(
            new ConnectionHttp($fixture->http, $fixture->logger),
            self::createStub(\App\MediaServer\FolderWatchStatusStore::class),
            self::createStub(\App\Core\Utils\ResultHandler::class),
        ))->test('plex', ['address' => 'fixture.invalid', 'api_key' => 'token'], []);

        self::assertSame([true, 'Plex at fixture.invalid refused the token.', 'ConnectionTester'], [$result->isFailure(), $result->getMessage(), $result->getCategory()]);
    }

    public function testMalformedLibraryJsonRefusesTheConnection(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{broken')]);
        $tester = new PlexConnectionTester(
            new ConnectionHttp($fixture->http, $fixture->logger),
            self::createStub(\App\MediaServer\FolderWatchStatusStore::class),
            self::createStub(\App\Core\Utils\ResultHandler::class),
        );
        $result = $tester->test('plex', ['address' => 'fixture.invalid', 'api_key' => 'key'], []);
        self::assertTrue($result->isFailure());
        self::assertStringContainsString('not with a library list', $result->getMessage());
    }

}

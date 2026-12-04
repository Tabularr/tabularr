<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Plex\Tags;

use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Plex\Tags\PlexRemoteTagGateway;
use App\Core\Models\Result;
use App\Library\TitleTags\Remote\RemoteTagConnection;
use App\Library\TitleTags\Remote\RemoteTagIdentity;
use App\Library\TitleTags\Remote\RemoteTagSnapshot;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * The Plex read side. The catalog is one server-wide request, and membership is never asked,
 * because the Plex sync's `labels_json` stands for it.
 */
final class PlexRemoteTagGatewayTest extends TestCase
{
    private const array LABELS = [
        ['key' => '77', 'title' => 'Sci-Fi'],
        ['key' => '78', 'title' => 'Netflix'],
    ];

    public function testItServesPlex(): void
    {
        self::assertSame(['plex'], (new PlexRemoteTagGateway($this->client()))->types());
    }

    public function testMembershipComesFromTheLibrarySync(): void
    {
        self::assertTrue((new PlexRemoteTagGateway($this->client()))->membershipComesFromLibrarySync());
    }

    public function testASnapshotIsTheCatalogAloneInOneRequest(): void
    {
        $client = $this->createMock(PlexApiClient::class);
        $client->expects(self::once())->method('getLabelCatalog')->willReturn(Result::successWithArray(self::LABELS));
        $client->expects(self::never())->method('getSections');

        $snapshot = $this->read($client);

        self::assertEquals(
            [new RemoteTagIdentity('Sci-Fi', 'Sci-Fi', '77'), new RemoteTagIdentity('Netflix', 'Netflix', '78')],
            $snapshot->catalog,
        );
        self::assertSame([], $snapshot->membership);
        self::assertFalse($snapshot->complete);
    }

    public function testAFailedCatalogReadIsAFailure(): void
    {
        $client = $this->client();
        $client->method('getLabelCatalog')->willReturn(Result::runtimeFailure('HTTP 500 from plex'));

        $read = (new PlexRemoteTagGateway($client))->readSnapshot($this->target());

        self::assertTrue($read->isFailure());
    }

    /** @return PlexApiClient&Stub */
    private function client(): PlexApiClient
    {
        return self::createStub(PlexApiClient::class);
    }

    private function read(PlexApiClient $client): RemoteTagSnapshot
    {
        $read = (new PlexRemoteTagGateway($client))->readSnapshot($this->target());
        self::assertTrue($read->isSuccess(), $read->getMessage());
        $snapshot = $read->getValue();
        self::assertInstanceOf(RemoteTagSnapshot::class, $snapshot);

        return $snapshot;
    }

    private function target(): RemoteTagConnection
    {
        return new RemoteTagConnection(4, 'plex', 'Plex Main', 'plex', 'http://plex:32400', 'token');
    }
}

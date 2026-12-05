<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\ProviderSetup;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaServer\ProviderSetup\ProviderAgentLibraries;
use App\MediaServer\ProviderSetup\ProviderTextServers;
use App\MediaServer\Repositories\MediaServerTitleRepository;
use PHPUnit\Framework\TestCase;

/**
 * The servers that take a title's text from the Tabularr Metadata Provider are the enabled ones
 * whose library with the provider in its agent holds the title, each with the IDs its items hold
 * there, which say what the server matched.
 *
 * Mirrors: src/MediaServer/ProviderSetup/ProviderTextServers.php
 */
final class ProviderTextServersTest extends TestCase
{
    /** The IDs the server's items hold in those libraries come with each server, which say what it matched. */
    public function testEachServerComesWithTheIdsItsItemsHoldInTheLibrariesThatTakeTheText(): void
    {
        $servers = $this->servers(['plex' => ['7', '9']], [
            ['connection' => 'plex', 'libraryId' => '7', 'tmdbId' => '949', 'tvdbId' => ''],
            ['connection' => 'plex', 'libraryId' => '9', 'tmdbId' => '5000', 'tvdbId' => '81189'],
            ['connection' => 'plex', 'libraryId' => '4', 'tmdbId' => '77', 'tvdbId' => ''],
            ['connection' => 'jellyfin', 'libraryId' => '7', 'tmdbId' => '1', 'tvdbId' => '2'],
        ])->servers(4);

        self::assertCount(1, $servers);
        self::assertSame('Plex', $servers[0]['connection']->name);
        self::assertSame(['949', '5000'], $servers[0]['tmdbIds']);
        self::assertSame(['81189'], $servers[0]['tvdbIds']);
    }

    /** A server whose library that holds the title lacks the provider in its agent takes no text of it. */
    public function testAServerWhoseLibraryLacksTheProviderIsNotNamed(): void
    {
        self::assertSame([], $this->servers(['plex' => ['8']], [['connection' => 'plex', 'libraryId' => '7', 'tmdbId' => '949', 'tvdbId' => '']])->servers(4));
    }

    /** A server whose connection is turned off is not named, because nothing would ask it. */
    public function testATurnedOffServerIsNotNamed(): void
    {
        self::assertSame([], $this->servers(['plex' => ['7']], [['connection' => 'plex', 'libraryId' => '7', 'tmdbId' => '949', 'tvdbId' => '']], enabled: false)->servers(4));
    }

    /** A read of the title's items that failed names no server, so the notice says nothing of a refresh. */
    public function testAFailedReadNamesNoServer(): void
    {
        $titles = self::createStub(MediaServerTitleRepository::class);
        $titles->method('itemsOfTitle')->willReturn(Result::databaseFailure('locked'));

        self::assertSame([], $this->servers(['plex' => ['7']], [], titles: $titles)->servers(4));
    }

    /**
     * @param array<string, list<string>> $held The libraries with the provider in their agent, by connection key.
     * @param list<array{connection: string, libraryId: string, tmdbId: string, tvdbId: string}> $items
     */
    private function servers(array $held, array $items, bool $enabled = true, ?MediaServerTitleRepository $titles = null): ProviderTextServers
    {
        $connection = new Connection(id: 'plex', name: 'Plex', type: 'plex', enabled: $enabled, address: 'plex', port: 32400, ssl: false, baseUrl: '', apiKey: 'token', webUrl: '');
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnection')->willReturnCallback(static fn(?string $id): ?Connection => $id === 'plex' ? $connection : null);
        $agentLibraries = self::createStub(ProviderAgentLibraries::class);
        $agentLibraries->method('held')->willReturn($held);
        if ($titles === null) {
            $titles = self::createStub(MediaServerTitleRepository::class);
            $titles->method('itemsOfTitle')->willReturn(Result::successWithArray($items));
        }

        return new ProviderTextServers($agentLibraries, $registry, $titles, self::createStub(ResultHandler::class));
    }
}

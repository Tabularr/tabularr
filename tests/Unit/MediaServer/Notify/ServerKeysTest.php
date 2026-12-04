<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Notify;

use App\Connections\Registry\Connection;
use App\MediaServer\Notify\ServerKeys;
use PHPUnit\Framework\TestCase;

final class ServerKeysTest extends TestCase
{
    /** @var array<string, string> base URL by connection id */
    private array $urls = [];

    private function connection(string $id, string $url, string $type = 'plex'): Connection
    {
        $this->urls[$id] = $url;

        return new Connection($id, ucfirst($id), $type, true, 'host', 1, false, '', 'key', '');
    }

    /**
     * @param list<Connection> $connections
     * @param array<string, string> $serverIds
     * @return array<string, string> by connection id
     */
    private function keys(array $connections, array $serverIds): array
    {
        $keys = ServerKeys::group($connections, fn(Connection $connection): string => $this->urls[$connection->id], $serverIds);
        $out = [];
        foreach ($connections as $connection) {
            $out[$connection->id] = $keys->of($connection, $this->urls[$connection->id]);
        }

        return $out;
    }

    /** One Plex added by its IP address and by its plex.direct name answers one id, so it is one server. */
    public function testOneIdOnTwoAddressesIsOneServer(): void
    {
        $keys = $this->keys([
            $this->connection('ip', 'http://192.168.1.10:32400'),
            $this->connection('direct', 'https://192-168-1-10.abc123.plex.direct:32400'),
        ], ['ip' => 'abc123', 'direct' => 'ABC123']);

        self::assertSame($keys['ip'], $keys['direct']);
    }

    /** Two servers on one host with different ports have different addresses and ids, so they stay two. */
    public function testTwoServersOnOneHostStayTwo(): void
    {
        $connections = [$this->connection('one', 'http://nas:8096', 'jellyfin'), $this->connection('two', 'http://nas:8097', 'jellyfin')];

        $withIds = $this->keys($connections, ['one' => 'f00d', 'two' => 'beef']);
        $withoutIds = $this->keys($connections, []);

        self::assertNotSame($withIds['one'], $withIds['two']);
        self::assertNotSame($withoutIds['one'], $withoutIds['two']);
    }

    /** A connection whose id is not recorded yet is the server at its address. */
    public function testAConnectionWithoutAnIdJoinsTheServerAtItsAddress(): void
    {
        $keys = $this->keys([
            $this->connection('ip', 'http://192.168.1.10:32400'),
            $this->connection('direct', 'https://plex.example.com:32400'),
            $this->connection('new', 'HTTP://192.168.1.10:32400/'),
            $this->connection('other', 'http://192.168.1.11:32400'),
        ], ['ip' => 'abc123', 'direct' => 'abc123', 'other' => 'def456']);

        self::assertSame($keys['ip'], $keys['direct']);
        self::assertSame($keys['ip'], $keys['new']);
        self::assertNotSame($keys['ip'], $keys['other']);
    }

    /** Two types never share a server, even if their ids were spelled alike. */
    public function testOneIdOfTwoTypesIsTwoServers(): void
    {
        $keys = $this->keys([
            $this->connection('jellyfin', 'http://a:8096', 'jellyfin'),
            $this->connection('emby', 'http://b:8096', 'emby'),
        ], ['jellyfin' => 'f00d', 'emby' => 'f00d']);

        self::assertNotSame($keys['jellyfin'], $keys['emby']);
    }

    /**
     * The key of a server is the same whatever order the connections are listed in, because each
     * task worker reads them on its own and the gap is held only on a key they agree on.
     */
    public function testTheKeysDoNotHangOnTheOrderOfTheConnections(): void
    {
        $connections = [
            $this->connection('a', 'http://one'),
            $this->connection('b', 'http://two'),
            $this->connection('c', 'http://two'),
            $this->connection('d', 'http://three'),
            $this->connection('e', 'http://four'),
            $this->connection('f', 'http://five'),
        ];
        $ids = ['a' => 'x', 'c' => 'y', 'd' => 'y', 'e' => 'x', 'f' => 'z'];
        $expected = $this->keys($connections, $ids);
        self::assertCount(3, array_unique($expected), 'a and e share an id, b, c and d share an address and an id, and f is alone.');
        self::assertSame([$expected['a'], $expected['b'], $expected['b']], [$expected['e'], $expected['c'], $expected['d']]);

        mt_srand(7);
        for ($round = 0; $round < 50; $round++) {
            shuffle($connections);
            $keys = $this->keys($connections, $ids);
            ksort($keys);
            self::assertSame($expected, $keys);
        }
    }

    /** A connection that was not grouped is counted by its address, in any spelling of it. */
    public function testAConnectionThatWasNotGroupedIsItsAddress(): void
    {
        $connection = $this->connection('late', 'http://plex:32400');

        self::assertSame(
            ServerKeys::byAddress()->of($connection, 'http://PLEX:32400/'),
            ServerKeys::group([], static fn(): string => '', [])->of($connection, 'http://plex:32400'),
        );
    }
}

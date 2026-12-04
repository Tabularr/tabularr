<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\EarlierServers;

use App\Connections\Registry\ConnectionDataClearRepository;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionTypeChangePurge;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Utils\ResultHandler;
use App\MediaServer\EarlierServers\EarlierServerRepository;
use App\MediaServer\EarlierServers\EarlierServers;
use App\MediaServer\WatchHistory\WatchHistoryStore;
use App\MediaServer\WatchHistory\WatchItem;
use App\MediaServer\WatchHistory\WatchState;
use Tests\Support\WatchHistoryDatabaseTest;

/**
 * Forget Earlier Server: what the app keeps about a server a Plex connection reached before the
 * one it answers as now, and the forgetting of it, which leaves the server of now alone.
 */
final class EarlierServersTest extends WatchHistoryDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        foreach (RuntimeSchema::connectionChangeCursorStatements() as $statement) {
            $this->exec($statement);
        }
        $saved = $this->saver()->save($this->connection(), 'Test', ['2']);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        $log = (new WatchHistoryStore($this->logger))->writeLog('plex-1', 'server-1');
        self::assertTrue($log->isSuccess(), $log->getMessage());
        self::assertTrue($log->getValue()->begin('1', new WatchItem('5101', '5101', 'Some Show', 'Episode 1', 1, 1, ['/data/Some Show/S01E01.mkv'], new WatchState(true, 1, 100)), 100));
        $this->server->id = 'server-2';
        $this->exec("UPDATE connections SET properties_json = '{\"plex.machine_identifier\":\"server-2\"}' WHERE id = 2");
        foreach ([['server-1', '5101'], ['server-1', '5102'], ['server-2', '5101']] as [$server, $item]) {
            $this->exec("INSERT INTO mediaserver_field_locks (connection_id, server_id, show_remote_id, remote_id, kind, field, text_hash, locked_at)
                VALUES (2, '{$server}', '900', '{$item}', 'episode', 'title', 'h', '" . self::NOW . "')");
        }
        $this->exec("INSERT INTO mediaserver_order_changes (connection_id, server_id, guid, title, order_before, order_before_name, order_after, order_after_name, changed_at)
            VALUES (2, 'server-1', 'plex://show/1', 'Some Show', '', 'Library', 'tvdbDvd', 'TheTVDB DVD', '" . self::NOW . "')");
        $this->exec("INSERT INTO runtime.connection_change_cursors (connection_config_key, since, seen_json, state_json, read_at)
            VALUES ('plex-1', 100, '[]', '{\"server\":\"server-1\"}', '" . self::NOW . "')");
    }

    public function testItListsWhatIsKeptAboutTheServerOfBefore(): void
    {
        $servers = $this->earlier()->of('plex-1');

        self::assertTrue($servers->isSuccess(), $servers->getMessage());
        self::assertSame([[
            'server_id' => 'server-1', 'locks' => 2, 'order_changes' => 1, 'saves' => 1, 'cursor' => true, 'write_log' => true,
        ]], array_map(static fn($server): array => $server->toArray(), $servers->getValue()));
    }

    public function testForgettingDeletesTheRecordsOfThatServerAlone(): void
    {
        $forgotten = $this->earlier()->forget('plex-1', 'Plex', 'server-1');

        self::assertTrue($forgotten->isSuccess(), $forgotten->getMessage());
        self::assertSame([['server_id' => 'server-2']], $this->rows('SELECT server_id FROM mediaserver_field_locks'));
        self::assertSame([], $this->rows('SELECT id FROM mediaserver_order_changes'));
        self::assertSame([], $this->rows('SELECT connection_config_key FROM runtime.connection_change_cursors'));
        self::assertSame([], (new WatchHistoryStore($this->logger))->saves());
        self::assertFalse((new WatchHistoryStore($this->logger))->hasWriteLog('plex-1', 'server-1'));
        self::assertSame([], $this->server->writes, 'Nothing on a server changes.');
        self::assertSame([], $this->earlier()->of('plex-1')->getValue());
    }

    public function testTheServerOfNowAndAnUnknownOneAreRefused(): void
    {
        foreach (['server-2', 'server-9', ''] as $server) {
            $refused = $this->earlier()->forget('plex-1', 'Plex', $server);
            self::assertTrue($refused->isInvalidArgumentFailure(), $server);
        }
        self::assertCount(3, $this->rows('SELECT id FROM mediaserver_field_locks'));
    }

    /** With no server known to answer now, nothing tells which one is earlier, so none is offered. */
    public function testAConnectionWhoseServerIsNotKnownOffersNone(): void
    {
        $this->exec("UPDATE connections SET properties_json = '{}' WHERE id = 2");

        self::assertSame([], $this->earlier()->of('plex-1')->getValue());
    }

    private function earlier(): EarlierServers
    {
        $connections = new ConnectionRepository($this->main, $this->factory, $this->logger, self::createStub(ConnectionTypeChangePurge::class), self::createStub(ConnectionDataClearRepository::class));

        return new EarlierServers(
            new EarlierServerRepository($this->main, $this->logger, $this->factory),
            new WatchHistoryStore($this->logger),
            $connections,
            $this->logger,
            new ResultHandler($this->logger),
        );
    }
}

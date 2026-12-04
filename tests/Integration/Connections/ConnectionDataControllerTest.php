<?php

declare(strict_types=1);

namespace Tests\Integration\Connections;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionDataClear;
use App\Connections\Registry\ConnectionDataClearReason;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\MissingConnections;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\TitleTags\Sync\TagSyncScheduleStore;
use App\Tasks\System\ConnectionDataClearLauncher;
use App\Tasks\System\ConnectionReadCheck;
use App\Web\Controllers\ConnectionDataController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\ConnectionDataStates;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\ClearsConnectionData;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;

/** The endpoints behind the Delete Connection, Clear Data, and changed server dialogs, on a migrated database. */
final class ConnectionDataControllerTest extends TestCase
{
    use ClearsConnectionData;
    use CreatesMigratedJobDatabase;

    private int $launches = 0;
    private ?string $reader = null;

    protected function setUp(): void
    {
        $this->createJobDatabase();
        $this->db->exec("INSERT INTO connections (id, config_key, name, type, properties_json) VALUES
            (1, 'plex_a', 'Plex A', 'plex', '{\"plex.machine_identifier\":\"b\",\"mediaserver.changed_from\":\"a\"}')");
        foreach ([10, 11] as $title) {
            $this->db->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES ({$title}, '/tv/{$title}', 'series', '2026', '2026')");
            $this->db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, created_at, updated_at) VALUES ({$title}, 1, 'plex', 'r{$title}', '2026', '2026')");
        }
        $this->db->enableExceptions(false);
    }

    protected function tearDown(): void
    {
        $this->closeJobDatabase();
    }

    public function testTheDialogsReadWhatGoesAndWhatStays(): void
    {
        $body = $this->answer($this->controller()->data($this->get('plex_a')), 200);

        self::assertTrue($body['ok'] ?? null);
        self::assertSame('Plex', $body['service'] ?? null);
        self::assertSame('2 titles', $body['details'] ?? null);
        self::assertFalse($body['missing'] ?? null);
        $cleared = $body['cleared'] ?? null;
        $deleted = $body['deleted'] ?? null;
        self::assertIsArray($cleared);
        self::assertIsArray($deleted);
        self::assertContains('The details Plex supplied for 2 titles', $cleared);
        self::assertSame($cleared, array_values(array_filter($deleted, static fn(mixed $line): bool => in_array($line, $cleared, true))), 'A deletion takes everything Clear Data takes.');
        self::assertContains('Its address, port, API key, and web URL', $deleted);
        self::assertIsString($body['stays_after_clear'] ?? null);
        self::assertStringContainsString('The connection stays', $body['stays_after_clear']);
        self::assertStringContainsString('Optimize', $body['stays_after_clear']);
    }

    public function testClearDataOwesTheClearAndLaunchesTheTask(): void
    {
        $body = $this->answer($this->controller()->clear($this->post('plex_a')), 200);

        self::assertSame(['ok' => true, 'message' => 'Clear Connection Data is queued for Plex A.'], $body);
        self::assertSame(1, $this->launches);
        self::assertSame([[1, ConnectionDataClearReason::Cleared]], array_map(static fn(ConnectionDataClear $clear): array => [$clear->connectionId, $clear->reason], $this->owedClears($this->library, $this->logger)));
        $states = (new ConnectionDataStates($this->clearRepository($this->library, $this->logger), $this->repository(), $this->missing(), new ResultHandler($this->logger)))->states();
        self::assertSame(['plex_a'], array_keys($states['clearing']), 'Settings shows it as clearing.');
        self::assertSame([], $states['deleting']);
    }

    /** A connection config.json lost is counted and cleared as a deletion, and stays nowhere. */
    public function testAMissingConnectionsDataIsClearedAsADeletion(): void
    {
        self::assertTrue($this->repository()->syncFromConfig([])->isSuccess());
        $body = $this->answer($this->controller()->data($this->get('plex_a')), 200);
        self::assertTrue($body['missing'] ?? null);
        self::assertSame('2 titles', $body['details'] ?? null);
        self::assertIsString($body['stays_after_clear'] ?? null);
        self::assertStringStartsWith('Plex itself is not changed.', $body['stays_after_clear']);
        $states = (new ConnectionDataStates($this->clearRepository($this->library, $this->logger), $this->repository(), $this->missing(), new ResultHandler($this->logger)))->states();
        self::assertSame(['plex_a'], array_column($states['missing'], 'configKey'));

        $this->reader = 'Scan & Update';
        $this->answer($this->controller()->clear($this->post('plex_a')), 409);
        $this->reader = null;
        $body = $this->answer($this->controller()->clear($this->post('plex_a')), 200);
        self::assertSame('Clear Connection Data is queued for Plex A.', $body['message'] ?? null);
        self::assertSame(1, $this->launches);
        $owed = $this->owedClears($this->library, $this->logger);
        self::assertSame([[1, ConnectionDataClearReason::Deleted, true]], array_map(static fn(ConnectionDataClear $clear): array => [$clear->connectionId, $clear->reason, $clear->deleted], $owed));
        $this->answer($this->controller()->data($this->get('plex_a')), 404);
    }

    public function testClearDataIsRefusedWhileAScanReadsTheConnection(): void
    {
        $this->reader = 'Scan & Update';
        $body = $this->answer($this->controller()->clear($this->post('plex_a')), 409);

        self::assertSame('Scan & Update is reading Plex A. Cancel it or wait until it ends, then clear the data.', $body['error'] ?? null);
        self::assertSame(0, $this->launches);
        self::assertSame([], $this->owedClears($this->library, $this->logger));
    }

    /** The duty makes a failed launch again, so the clear stays owed. */
    public function testAFailedLaunchKeepsTheClearOwed(): void
    {
        $this->answer($this->controller(launch: Result::runtimeFailure('The queue is full.'))->clear($this->post('plex_a')), 200);

        self::assertCount(1, $this->owedClears($this->library, $this->logger));
    }

    public function testKeepDataUnmarksTheConnectionAndClearsNothing(): void
    {
        self::assertSame(['plex_a'], $this->repository()->serverChangedKeys()->getValue());
        self::assertSame(['ok' => true], $this->answer($this->controller()->keep($this->post('plex_a')), 200));

        self::assertSame([], $this->repository()->serverChangedKeys()->getValue());
        self::assertSame('{"plex.machine_identifier":"b"}', $this->db->querySingle('SELECT properties_json FROM connections WHERE id = 1'));
        self::assertSame([], $this->owedClears($this->library, $this->logger));
        self::assertSame(2, $this->db->querySingle('SELECT COUNT(*) FROM mediaserver_titles'));
    }

    /**
     * Forget Earlier Server lists the server the connection reached before and forgets what the app
     * keeps of it. The server of now, one it keeps nothing of, and a connection that is gone are refused.
     */
    public function testForgetEarlierServerForgetsTheServerOfBeforeAlone(): void
    {
        foreach (['a', 'b'] as $server) {
            $this->db->exec("INSERT INTO mediaserver_field_locks (connection_id, server_id, show_remote_id, remote_id, kind, field, text_hash, locked_at) VALUES (1, '{$server}', '9', '10', 'episode', 'title', 'h', '2026')");
        }

        $listed = $this->answer($this->controller()->earlierServers($this->get('plex_a')), 200);
        self::assertSame([['server_id' => 'a', 'locks' => 1, 'order_changes' => 0, 'saves' => 0, 'cursor' => false, 'write_log' => false]], $listed['servers']);
        self::assertNotSame([], $listed['lines']);

        $this->answer($this->controller()->forgetServer(new Request('POST', '/settings/connections/forget-server', [], [], ['id' => 'plex_a', 'server' => 'b'])), 422);
        $this->answer($this->controller()->forgetServer(new Request('POST', '/settings/connections/forget-server', [], [], ['id' => 'plex_a', 'server' => 'a'])), 200);
        $this->answer($this->controller()->forgetServer(new Request('POST', '/settings/connections/forget-server', [], [], ['id' => 'gone', 'server' => 'a'])), 404);

        self::assertSame('b', $this->db->querySingle('SELECT group_concat(server_id) FROM mediaserver_field_locks'));
        self::assertSame(2, $this->db->querySingle('SELECT COUNT(*) FROM mediaserver_titles'), 'What the server of now supplied stays.');
    }

    public function testAConnectionThatIsGoneIsRefused(): void
    {
        foreach (['gone', ''] as $id) {
            $this->answer($this->controller()->data($this->get($id)), 404);
            $this->answer($this->controller()->clear($this->post($id)), 404);
            $this->answer($this->controller()->keep($this->post($id)), 404);
        }
        self::assertSame(0, $this->launches);
    }

    public function testADatabaseFailureIsReported(): void
    {
        $this->db->exec('ALTER TABLE mediaserver_labels RENAME TO gone_labels');
        $this->answer($this->controller()->data($this->get('plex_a')), 500);
        $this->db->exec('ALTER TABLE connection_data_clears RENAME TO gone_clears');
        $this->answer($this->controller()->clear($this->post('plex_a')), 500);
        self::assertSame(0, $this->launches);
        $this->db->exec('ALTER TABLE connections RENAME TO gone_connections');
        $this->answer($this->controller()->keep($this->post('plex_a')), 500);
    }

    /** @param Result<bool>|null $launch */
    private function controller(?Result $launch = null): ConnectionDataController
    {
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnection')->willReturnCallback(static fn(?string $id): ?Connection => $id === 'plex_a'
            ? new Connection('plex_a', 'Plex A', 'plex', true, 'fixture.invalid', 1234, false, '', 'key', '')
            : null);
        $launcher = self::createStub(ConnectionDataClearLauncher::class);
        $launcher->method('launchIfOwed')->willReturnCallback(function () use ($launch): Result {
            $this->launches++;

            return $launch ?? Result::successWithBool(true);
        });
        $check = self::createStub(ConnectionReadCheck::class);
        $check->method('runningTask')->willReturnCallback(fn(): ?string => $this->reader);

        $earlier = new \App\MediaServer\EarlierServers\EarlierServers(
            new \App\MediaServer\EarlierServers\EarlierServerRepository($this->library, $this->logger, new \App\Core\Database\SqliteRunnerFactory()),
            new \App\MediaServer\WatchHistory\WatchHistoryStore($this->logger),
            $this->repository(),
            $this->logger,
            new ResultHandler($this->logger),
        );

        return new ConnectionDataController(
            $registry,
            $this->repository(),
            $this->dataClears($this->library, $this->logger),
            $this->clearRepository($this->library, $this->logger),
            $launcher,
            $check,
            $this->missing(),
            new ResultHandler($this->logger),
            $this->logger,
            $earlier,
        );
    }

    private function missing(): MissingConnections
    {
        $missing = $this->clearContainer($this->library, $this->logger)->get(MissingConnections::class);
        self::assertInstanceOf(MissingConnections::class, $missing);

        return $missing;
    }

    private function repository(): ConnectionRepository
    {
        $container = $this->clearContainer($this->library, $this->logger);
        $container->set(TagSyncScheduleStore::class, self::createStub(TagSyncScheduleStore::class));
        $repository = $container->get(ConnectionRepository::class);
        self::assertInstanceOf(ConnectionRepository::class, $repository);

        return $repository;
    }

    private function get(string $id): Request
    {
        return new Request('GET', '/settings/connections/data', ['id' => $id]);
    }

    private function post(string $id): Request
    {
        return new Request('POST', '/settings/connections/clear-data', [], [], ['id' => $id]);
    }

    /** @return array<mixed> */
    private function answer(Response $response, int $status): array
    {
        self::assertSame($status, $response->getStatusCode(), $response->getBody());
        $body = json_decode($response->getBody(), true);
        self::assertIsArray($body);
        self::assertSame($status === 200, $body['ok'] ?? null);

        return $body;
    }
}

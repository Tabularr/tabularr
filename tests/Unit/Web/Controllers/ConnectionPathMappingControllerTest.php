<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Config\Writing\LibrariesAndConnectionsCopy;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionDataClearRepository;
use App\Connections\Registry\ConnectionPathMappingStore;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\StoredLibrariesAndConnections;
use App\Core\Cache\VersionedCache;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaServer\Repositories\MediaServerSweepRepository;
use App\Web\Controllers\ConnectionPathMappingController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Security\CsrfService;
use App\Web\Services\ConnectionPathMappingReport;
use App\Web\Services\ConnectionRootFolderProbe;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Library\StoresLibrariesAndConnections;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The per-connection path-mapping editor's HTTP boundary.
 *
 * This layer had no test at all after the move to config.json: the previous file tested
 * a controller built on two repositories that no longer exist and was deleted with them,
 * and the services either side of it (the store and the report) were covered while the
 * seam between them was not. `save()` is the surface that matters. CSRF-gated, refusing a
 * connection it cannot name, pairing the parallel `remote[]`/`local[]` lists, and echoing
 * back what was STORED rather than what was posted.
 */
final class ConnectionPathMappingControllerTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use StoresLibrariesAndConnections;

    private CsrfService&Stub $csrf;
    private string $tempDir;

    private StoredLibrariesAndConnections $stored;

    protected function setUp(): void
    {
        $this->csrf = self::createStub(CsrfService::class);
        $this->tempDir = $this->createTemporaryDirectory('path-mapping-controller');
    }

    protected function tearDown(): void {}

    /** @param list<array{remote: string, local: string}> $mappings */
    private function connection(string $id, array $mappings = []): Connection
    {
        return new Connection($id, ucfirst($id), 'radarr', true, 'host.example.com', 7878, false, '', 'key', '', $mappings);
    }

    /** @param list<Connection> $connections */
    private function controller(array $connections, ?LibraryRegistry $libraries = null, ?ConnectionPathMappingReport $report = null, ?ConnectionRootFolderProbe $probe = null): ConnectionPathMappingController
    {
        $entries = [];
        foreach ($connections as $connection) {
            $entries[$connection->id] = $connection->toConfigArray();
        }
        $this->stored = $this->storeLibrariesAndConnections($this->tempDir, $entries, []);
        $main = $this->storedMainDatabase();
        $factory = new SqliteRunnerFactory();
        $logger = self::createStub(LoggerInterface::class);

        $config = self::createStub(Config::class);
        $config->method('getConfigJsonPath')->willReturn($this->tempDir . '/config.json');

        $cache = self::createStub(VersionedCache::class);
        $cache->method('bump')->willReturn(Result::successWithInt(1));
        $resultHandler = self::createStub(ResultHandler::class);

        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnections')->willReturn($connections);
        $registry->method('getConnection')->willReturnCallback(
            static function (?string $id) use ($connections): ?Connection {
                foreach ($connections as $connection) {
                    if ($connection->id === $id) {
                        return $connection;
                    }
                }

                return null;
            },
        );

        return new ConnectionPathMappingController(
            new ConnectionPathMappingStore(
                $registry,
                new ConnectionRepository($main, $factory, $logger, new MediaServerSweepRepository($main, $factory, $logger), new ConnectionDataClearRepository($main, $logger, $factory)),
                new LibrariesAndConnectionsCopy($config, $this->stored, $logger),
                $cache,
                $resultHandler,
            ),
            $registry,
            $probe ?? $this->rootFolderProbe(),
            $report ?? self::createStub(ConnectionPathMappingReport::class),
            $libraries ?? self::createStub(LibraryRegistry::class),
            $resultHandler,
            self::createStub(LoggerInterface::class),
        );
    }

    /** A service that reports no root folders, so the local half is all a response carries. */
    private function rootFolderProbe(): ConnectionRootFolderProbe
    {
        $probe = self::createStub(ConnectionRootFolderProbe::class);
        $probe->method('rootsFor')->willReturn(Result::successWithArray([]));

        return $probe;
    }

    /** @param array<string, mixed> $body */
    private function saveRequest(array $body): Request
    {
        return new Request('POST', '/settings/connections/path-mappings/save', [], [], $body);
    }

    /** @return array<string, mixed> */
    private function body(Response $response): array
    {
        $decoded = json_decode($response->getBody(), true);
        $out = [];
        foreach (is_array($decoded) ? $decoded : [] as $key => $value) {
            $out[(string) $key] = $value;
        }

        return $out;
    }

    /** @return list<array{remote: string, local: string}> */
    private function storedMappings(string $configKey): array
    {
        $entries = $this->stored->connectionEntries();
        self::assertTrue($entries->isSuccess(), $entries->getMessage());
        $connection = $entries->getValue()[$configKey] ?? null;
        $mappings = is_array($connection) ? ($connection['path_mappings'] ?? []) : [];

        $out = [];
        foreach (is_array($mappings) ? $mappings : [] as $mapping) {
            if (is_array($mapping)) {
                $out[] = [
                    'remote' => is_string($mapping['remote'] ?? null) ? $mapping['remote'] : '',
                    'local'  => is_string($mapping['local'] ?? null) ? $mapping['local'] : '',
                ];
            }
        }

        return $out;
    }

    /**
     * A key naming no connection is the caller's mistake to correct. And it is what a
     * dialog left open across a delete in another tab posts. A 500 would send the reader
     * looking for a broken server.
     */
    public function testSaveAnswers404ForAConnectionThatDoesNotExist(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $controller = $this->controller([$this->connection('radarr')]);

        $response = $controller->save($this->saveRequest([
            'connection_key' => 'nope',
            'remote'         => ['/remote/a'],
            'local'          => ['Z:'],
        ]));

        self::assertSame(404, $response->getStatusCode());
        self::assertFalse($this->body($response)['ok']);
    }

    public function testAHalfFilledRowIsRefusedRatherThanStoredAsHalfARule(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $controller = $this->controller([$this->connection('radarr')]);

        $response = $controller->save($this->saveRequest([
            'connection_key' => 'radarr',
            'remote'         => ['/remote/a'],
            'local'          => [''],
        ]));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame([], $this->storedMappings('radarr'));
    }

    /** A row with neither half filled is the empty starter row, not an error. */
    public function testAWhollyBlankRowIsDroppedWithoutComplaint(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $controller = $this->controller([$this->connection('radarr')]);

        $response = $controller->save($this->saveRequest([
            'connection_key' => 'radarr',
            'remote'         => ['/remote/a', ''],
            'local'          => ['Z:', ''],
        ]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([['remote' => '/remote/a', 'local' => 'Z:']], $this->storedMappings('radarr'));
    }

    /**
     * The response carries what the FILE holds. The prefixes are canonicalised and
     * duplicates collapsed on the way in, so echoing the request back would leave the
     * editor redrawing values config.json does not contain.
     */
    public function testTheResponseEchoesTheStoredRulesNotThePostedOnes(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $controller = $this->controller([$this->connection('radarr')]);

        $response = $controller->save($this->saveRequest([
            'connection_key' => 'radarr',
            'remote'         => ['/media/', '/media'],
            'local'          => ['Z:\\', 'Z:'],
        ]));

        self::assertSame(200, $response->getStatusCode());
        $body = $this->body($response);
        self::assertSame(1, $body['count']);
        self::assertSame([['remote' => '/media', 'local' => 'Z:']], $body['mappings']);
        self::assertSame([['remote' => '/media', 'local' => 'Z:']], $this->storedMappings('radarr'));
    }

    /** Clearing every row is a legitimate save: it means this connection needs no rules. */
    public function testSavingNoRowsAtAllClearsTheConnectionsRules(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $controller = $this->controller([
            $this->connection('radarr', [['remote' => '/media', 'local' => 'Z:']]),
        ]);

        $response = $controller->save($this->saveRequest(['connection_key' => 'radarr']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], $this->storedMappings('radarr'));
    }

    public function testSavingOneConnectionDoesNotDisturbAnother(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $controller = $this->controller([
            $this->connection('radarr'),
            $this->connection('sonarr', [['remote' => '/tv', 'local' => 'T:']]),
        ]);

        $controller->save($this->saveRequest([
            'connection_key' => 'radarr',
            'remote'         => ['/movies'],
            'local'          => ['M:'],
        ]));

        self::assertSame([['remote' => '/movies', 'local' => 'M:']], $this->storedMappings('radarr'));
        self::assertSame([['remote' => '/tv', 'local' => 'T:']], $this->storedMappings('sonarr'));
    }

    /** The list every dialog opens from: keyed by config key, never by a row id. */
    /**
     * The local paths offered for a mapping are the libraries and the folders above them. A
     * work folder is no library a Servarr connection serves, so it is not offered.
     */
    public function testTheLocalSuggestionsLeaveWorkFoldersOut(): void
    {
        $controller = $this->controller([$this->connection('radarr')], FixedLibraryRegistry::of([
            new Library('films', 'Films', '', [new LibraryPath('/media/films', 'movie', 1, null, false)]),
            new Library('downloads', 'Downloads', '', [new LibraryPath('/scratch/downloads', 'unknown', 1, null, false)], LibraryKind::WorkFolder),
        ]));

        $body = $this->body($controller->folders(new Request('GET', '/settings/connections/path-mappings/folders', ['connection' => 'radarr'])));

        self::assertTrue($body['ok']);
        self::assertSame(['/media/films', '/media'], $body['local_paths']);
    }

    public function testValidationAndUnknownKeysKeepTheirExactStatusAndMessage(): void
    {
        $controller = $this->controller([$this->connection('radarr')]);
        foreach ([
            [[], 404, 'Connection not found.'],
            [['connection_key' => 'absent'], 404, 'Connection not found.'],
            [['connection_key' => 'radarr', 'remote' => '/remote', 'local' => ''], 400, 'Each mapping needs both a remote path and a local path.'],
            [['connection_key' => 'radarr', 'remote' => [], 'local' => ['Z:']], 400, 'Each mapping needs both a remote path and a local path.'],
            [['connection_key' => 'radarr', 'remote' => ['/a', '/b'], 'local' => ['Z:']], 400, 'Each mapping needs both a remote path and a local path.'],
        ] as [$body, $status, $message]) {
            $response = $controller->save($this->saveRequest($body));
            self::assertSame([$status, ['ok' => false, 'error' => $message]], [$response->getStatusCode(), $this->body($response)]);
        }
        $response = $controller->folders(new Request('GET', '/folders', ['connection' => 'absent']));
        self::assertSame([404, ['ok' => false, 'error' => 'Connection not found.']], [$response->getStatusCode(), $this->body($response)]);
    }

    public function testARefusedReplacementWriteReturns500AndPreservesTheRules(): void
    {
        $controller = $this->controller([$this->connection('radarr', [['remote' => '/old', 'local' => 'O:']])]);
        $this->storedDatabase()->exec("CREATE TRIGGER refuse_connection_writes BEFORE UPDATE ON connections BEGIN SELECT RAISE(ABORT, 'refused'); END");

        $response = $controller->save($this->saveRequest([
            'connection_key' => 'radarr', 'remote' => ' /new/ ', 'local' => ' N:/ ',
        ]));
        self::assertSame([500, ['ok' => false, 'error' => 'Failed to save path mappings.']], [$response->getStatusCode(), $this->body($response)]);
        self::assertSame([['remote' => '/old', 'local' => 'O:']], $this->storedMappings('radarr'));
    }

    public function testReportAndOfflineFoldersKeepTheirResponseContracts(): void
    {
        $report = self::createStub(ConnectionPathMappingReport::class);
        $report->method('forConnection')->willReturnOnConsecutiveCalls(
            Result::invalidArgumentFailure('Unknown connection'),
            Result::successWithArray(['connection_key' => 'radarr', 'rules' => []]),
        );
        $probe = self::createStub(ConnectionRootFolderProbe::class);
        $probe->method('rootsFor')->willReturn(Result::dependencyFailure('Root service offline.'));
        $controller = $this->controller([$this->connection('radarr')], report: $report, probe: $probe);
        foreach ([
            ['absent', 404, ['ok' => false, 'error' => 'Connection not found.']],
            ['radarr', 200, ['ok' => true, 'connection_key' => 'radarr', 'rules' => []]],
        ] as [$key, $status, $expected]) {
            $response = $controller->report(new Request('GET', '/report', ['connection' => $key]));
            self::assertSame([$status, $expected], [$response->getStatusCode(), $this->body($response)]);
        }
        $response = $controller->folders(new Request('GET', '/folders', ['connection' => ' radarr ']));
        self::assertSame([200, ['ok' => true, 'remote_folders' => [], 'remote_note' => 'Root service offline.', 'local_paths' => []]], [
            $response->getStatusCode(), $this->body($response),
        ]);
        $response = $controller->index(new Request('GET', '/settings/path-mappings'));
        self::assertSame([302, '/settings/connections'], [$response->getStatusCode(), $response->getHeaders()['Location']]);
    }

    public function testDataListsConnectionsByTheirConfigKey(): void
    {
        $controller = $this->controller([
            $this->connection('radarr', [['remote' => '/media', 'local' => 'Z:']]),
            $this->connection('sonarr'),
        ]);

        $body = $this->body($controller->data(new Request('GET', '/settings/connections/path-mappings')));

        self::assertTrue($body['ok']);
        $connections = is_array($body['connections'] ?? null) ? $body['connections'] : [];
        self::assertCount(2, $connections);
        $first = is_array($connections[0] ?? null) ? $connections[0] : [];
        self::assertSame('radarr', $first['key'] ?? null);
        self::assertSame([['remote' => '/media', 'local' => 'Z:']], $first['mappings'] ?? null);
    }
}

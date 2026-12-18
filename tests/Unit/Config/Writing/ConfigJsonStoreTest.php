<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Writing;

use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Writing\ConfigJsonStore;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

#[AllowMockObjectsWithoutExpectations]
final class ConfigJsonStoreTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private string $configPath;
    private ConfigJsonStore $store;
    private VersionedCache&MockObject $versionedCache;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('jsonstore') . '/jsonstore';
        mkdir($this->tempDir . '/movies', 0777, true);
        $this->configPath = $this->tempDir . '/config.json';
        $this->versionedCache = $this->createMock(VersionedCache::class);
        $this->versionedCache->method('bump')->willReturn(Result::successWithInt(1));
        $this->store = new ConfigJsonStore(
            new ConfigDocumentLoader(),
            new ConfigNormalizer(),
            $this->versionedCache,
            self::createStub(ResultHandler::class),
        );
    }

    protected function tearDown(): void
    {
        @rmdir($this->tempDir . '/movies');
    }

    /** @param array<string, mixed> $document */
    private function writeConfig(array $document): void
    {
        file_put_contents($this->configPath, json_encode($document, JSON_PRETTY_PRINT));
    }

    /**
 * The store is the one choke point for config.json writes, so it owns the
 * CONFIG_GLOBAL bump. That is what guarantees no caller can change the file
 * without invalidating every other worker's overlay.
 */
    public function testMutateBumpsTheConfigGlobalNamespace(): void
    {
        $this->writeConfig([
            'schema_version' => 1,
            'global_config'  => ['trash_dir' => '/old'],
            'connections'    => [],
            'libraries'      => [],
        ]);

        $this->versionedCache->expects($this->once())
            ->method('bump')
            ->with(CacheNamespace::CONFIG_GLOBAL)
            ->willReturn(Result::successWithInt(2));

        $result = $this->store->mutate($this->configPath, static function (array $doc): array {
            $globalConfig = (array) ($doc['global_config'] ?? []);
            $globalConfig['trash_dir'] = '/new';
            $doc['global_config'] = $globalConfig;
            return $doc;
        });

        $this->assertTrue($result->isSuccess());
    }

    /**
 * The file always ends with a single LF, never CRLF. PHP_EOL would make a save from
 * a Windows-hosted run rewrite the trailing newline and churn config.json against a
 * Linux deployment; line endings are LF everywhere by project rule.
 */
    public function testMutateWritesAnLfTerminatedFileOnEveryPlatform(): void
    {
        $this->writeConfig([
            'schema_version' => 1,
            'global_config'  => [],
            'connections'    => [],
            'libraries'      => [],
        ]);

        $result = $this->store->mutate($this->configPath, static fn(array $doc): array => $doc);
        self::assertTrue($result->isSuccess());

        $written = (string) file_get_contents($this->configPath);
        self::assertStringEndsWith("}\n", $written);
        self::assertStringNotContainsString("\r", $written);
    }

    /** A write that never happened must not invalidate anyone's cache. */
    public function testMutateDoesNotBumpWhenTheDocumentCannotBeLoaded(): void
    {
        $this->versionedCache->expects($this->never())->method('bump');

        $result = $this->store->mutate($this->tempDir . '/missing.json', static fn(array $doc): array => $doc);

        $this->assertTrue($result->isFailure());
    }

    public function testMutateWritesEditedDocumentAndReturnsModels(): void
    {
        $this->writeConfig([
            'schema_version' => 1,
            'global_config'  => [],
            'connections'    => [],
            'libraries'      => [],
        ]);

        $result = $this->store->mutate($this->configPath, static function (array $doc): array {
            $doc['connections'] = ['radarr_main' => ['type' => 'radarr', 'address' => 'localhost']];
            return $doc;
        });

        $this->assertTrue($result->isSuccess());
        $value = $result->getValue();
        $this->assertArrayHasKey('radarr_main', $value['connections']);
        $this->assertSame(7878, $value['connections']['radarr_main']->port);

        $written = $this->readWritten();
        $this->assertSame(1, $written['schema_version'], 'A document that still holds the libraries and the connections keeps its version until a start moves them into the database.');
        $this->assertArrayHasKey('radarr_main', (array) $written['connections']);
    }

    /**
     * A config.json at schema 5 keeps only the machine's wiring, so a write drops libraries or
     * connections added to it by hand, which the database holds instead.
     */
    public function testAWriteAtSchemaFiveKeepsNoLibrariesAndNoConnections(): void
    {
        $this->writeConfig([
            'schema_version' => ConfigJsonStore::SCHEMA_VERSION,
            'global_config'  => ['trash_dir' => '/trash'],
            'connections'    => ['radarr_main' => ['type' => 'radarr', 'address' => 'localhost']],
            'libraries'      => [['id' => 'movies', 'name' => 'Movies', 'paths' => []]],
        ]);

        $result = $this->store->mutate($this->configPath, static fn(array $doc): array => $doc);

        $this->assertTrue($result->isSuccess(), $result->getMessage());
        $written = $this->readWritten();
        $this->assertSame(5, $written['schema_version']);
        $this->assertArrayNotHasKey('connections', $written);
        $this->assertArrayNotHasKey('libraries', $written);
    }

    public function testMutateStripsLegacyKeysAndServarrs(): void
    {
        $this->writeConfig([
            'schema_version' => 1,
            'servarrs'       => ['old' => 'data'],
            'global_config'  => ['videos_dir' => '/x', 'series_dir' => '/y', 'minimum_log_level' => 'info'],
            'connections'    => [],
            'libraries'      => [],
        ]);

        $result = $this->store->mutate($this->configPath, static fn(array $doc): array => $doc);
        $this->assertTrue($result->isSuccess());

        $written = $this->readWritten();
        $this->assertArrayNotHasKey('servarrs', $written);
        $globalConfig = (array) $written['global_config'];
        $this->assertArrayNotHasKey('videos_dir', $globalConfig);
        $this->assertArrayNotHasKey('series_dir', $globalConfig);
        $this->assertSame('info', $globalConfig['minimum_log_level']);
    }

    /**
 * `windows_mounts` was renamed to `client_mounts`. Nothing reads the old key, so
 * leaving it in the file would be dead weight a future reader could mistake for
 * live config. It is stripped on the next write, like the other legacy keys.
 */
    public function testMutateStripsTheLegacyWindowsMountsKey(): void
    {
        $this->writeConfig([
            'schema_version' => 1,
            'global_config'  => [],
            'path_mappings'  => [
                'windows_mounts' => ['z:' => '/media/old'],
                'client_mounts'  => ['z:' => '/srv/library/media'],
            ],
            'connections'    => [],
            'libraries'      => [],
        ]);

        $result = $this->store->mutate($this->configPath, static fn(array $doc): array => $doc);
        $this->assertTrue($result->isSuccess());

        $pathMappings = (array) $this->readWritten()['path_mappings'];
        $this->assertArrayNotHasKey('windows_mounts', $pathMappings);
        $this->assertSame('windows', $pathMappings['client_filesystem']);
        $this->assertSame(['z:' => '/srv/library/media'], $pathMappings['client_mounts']);
    }

    /** A file that predates the rename loses the stale key and keeps the rest intact. */
    public function testMutateStripsWindowsMountsEvenWhenClientMountsIsAbsent(): void
    {
        $this->writeConfig([
            'schema_version' => 1,
            'global_config'  => [],
            'path_mappings'  => ['windows_mounts' => ['z:' => '/media/old']],
            'connections'    => [],
            'libraries'      => [],
        ]);

        $result = $this->store->mutate($this->configPath, static fn(array $doc): array => $doc);
        $this->assertTrue($result->isSuccess());

        // The section survives (empty), but the dead key is gone. Config then reads an
        // absent client_mounts as ConfigNormalizer's built-in default, not an empty map.
        $written = $this->readWritten();
        $this->assertArrayHasKey('path_mappings', $written);
        $this->assertSame([], (array) $written['path_mappings']);
    }

    /** No path_mappings section at all must not synthesise one. */
    public function testMutateLeavesADocumentWithoutPathMappingsAlone(): void
    {
        $this->writeConfig([
            'schema_version' => 1,
            'global_config'  => [],
            'connections'    => [],
            'libraries'      => [],
        ]);

        $result = $this->store->mutate($this->configPath, static fn(array $doc): array => $doc);
        $this->assertTrue($result->isSuccess());

        $this->assertArrayNotHasKey('path_mappings', $this->readWritten());
    }

    public function testMutateRejectsInvalidEditWithoutWriting(): void
    {
        $original = [
            'schema_version' => 2,
            'global_config'  => [],
            'connections'    => ['radarr_main' => ['type' => 'radarr', 'address' => 'localhost']],
            'libraries'      => [],
        ];
        $this->writeConfig($original);

        $result = $this->store->mutate($this->configPath, static function (array $doc): array {
            // Invalid: a connection with an unsupported type.
            // Not a real product name, so no release can come to support it.
            $doc['connections'] = ['bad' => ['type' => 'notatype', 'address' => 'localhost']];
            return $doc;
        });

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('Invalid connection type', $result->getMessage());

        // The file must be untouched (still the original connection).
        $written = $this->readWritten();
        $connections = (array) $written['connections'];
        $this->assertArrayHasKey('radarr_main', $connections);
        $this->assertArrayNotHasKey('bad', $connections);
    }

    /** Connections a file lost are added back one at a time, and each write keeps what the paths name. */
    public function testMutateWritesAFileWhosePathsNameAMissingConnection(): void
    {
        $this->writeConfig([
            'schema_version' => 2,
            'global_config'  => [],
            'connections'    => [],
            'libraries'      => [['id' => 'movies', 'name' => 'Movies', 'paths' => [
                ['path' => $this->tempDir . '/movies', 'media_type' => 'movie', 'connection_id' => 'radarr_main', 'media_servers' => ['plex_main']],
            ]]],
        ]);
        $result = $this->store->mutate($this->configPath, static function (array $doc): array {
            $doc['connections'] = ['plex_main' => ['type' => 'plex', 'address' => 'localhost']];

            return $doc;
        });

        $this->assertTrue($result->isSuccess(), $result->getMessage());
        $this->assertStringContainsString('radarr_main', (string) file_get_contents($this->configPath));
    }

    public function testMutateFailsWhenConfigMissing(): void
    {
        $result = $this->store->mutate($this->tempDir . '/nope.json', static fn(array $doc): array => $doc);
        $this->assertTrue($result->isFailure());
    }

    /** A refused Windows replacement leaves no temporary config file. */
    public function testReadOnlyConfigWriteRemovesItsTemporaryFile(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            self::markTestSkipped('Windows refuses replacement of a read-only config file.');
        }
        $this->writeConfig(['connections' => [], 'libraries' => []]);
        $before = file_get_contents($this->configPath);
        $temporaryPath = $this->configPath . '.' . getmypid() . '.tmp';
        chmod($this->configPath, 0444);
        try {
            $result = $this->store->mutate($this->configPath, static fn(array $document): array => $document);
            self::assertTrue($result->isFailure());
            self::assertSame($before, file_get_contents($this->configPath));
            self::assertFileDoesNotExist($temporaryPath);
        } finally {
            chmod($this->configPath, 0644);
            if (is_file($temporaryPath)) {
                chmod($temporaryPath, 0600);
                unlink($temporaryPath);
            }
        }
    }

    /** Failed temporary-file cleanup logs a warning while the fallback write succeeds. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testFailedTemporaryUnlinkLogsAWarning(): void
    {
        require dirname(__DIR__, 3) . '/Support/Config/refused_config_cleanup.php';
        $this->writeConfig(['connections' => [], 'libraries' => []]);
        $temporaryPath = $this->configPath . '.' . getmypid() . '.tmp';
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('log')->with(
            LogLevel::Warning,
            'Failed removing the replacement config file: ' . PathNormalizer::forDisplay($temporaryPath),
            'ConfigJsonStore',
            ConfigJsonStore::class . '::writeAtomically',
            'FileSystemFailure',
        );
        $handler = new ResultHandler($logger);
        $store = new ConfigJsonStore(new ConfigDocumentLoader(), new ConfigNormalizer(), $this->versionedCache, $handler);

        $result = $store->mutate($this->configPath, static fn(array $document): array => $document);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileExists($temporaryPath);
    }

    /** @return array<string, mixed> */
    private function readWritten(): array
    {
        $decoded = json_decode((string) file_get_contents($this->configPath), true);
        $this->assertIsArray($decoded);
        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /** No edit through the store changes a hand-edited key, so no web path can turn one on. */
    public function testAnEditCannotTurnOnAHandEditedKey(): void
    {
        $this->writeConfig(['global_config' => ['script_tasks_enabled' => false, 'trash_dir' => '/old'], 'connections' => [], 'libraries' => []]);

        $result = $this->store->mutate($this->configPath, static function (array $doc): array {
            $doc['global_config'] = ['script_tasks_enabled' => true, 'trash_dir' => '/new'];
            return $doc;
        });

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $global = $this->writtenGlobalConfig();
        self::assertFalse($global['script_tasks_enabled']);
        self::assertSame('/new', $global['trash_dir']);
    }

    public function testAnEditCannotAddAHandEditedKeyTheFileDoesNotHold(): void
    {
        $this->writeConfig(['global_config' => ['trash_dir' => '/old'], 'connections' => [], 'libraries' => []]);

        $result = $this->store->mutate($this->configPath, static function (array $doc): array {
            $doc['global_config'] = ['script_tasks_enabled' => true, 'development_mode' => true, 'updates.feed_url' => 'http://example.test/feed'];
            return $doc;
        });

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], array_intersect_key($this->writtenGlobalConfig(), ['script_tasks_enabled' => 1, 'development_mode' => 1, 'updates.feed_url' => 1]));
    }

    /** A rollback rewrites the whole document, and still keeps what a person set since. */
    public function testAWholeDocumentRollbackKeepsTheValueAPersonSet(): void
    {
        $this->writeConfig(['global_config' => ['script_tasks_enabled' => true], 'connections' => [], 'libraries' => []]);

        $result = $this->store->mutate($this->configPath, static fn(array $doc): array => ['global_config' => ['script_tasks_enabled' => false], 'connections' => [], 'libraries' => []]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($this->writtenGlobalConfig()['script_tasks_enabled']);
    }

    /** @return array<string, mixed> */
    private function writtenGlobalConfig(): array
    {
        $document = json_decode((string) file_get_contents($this->configPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        self::assertIsArray($document['global_config']);

        /** @var array<string, mixed> $global */
        $global = $document['global_config'];

        return $global;
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Migration;

use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Migration\AppRootKeyMigration;
use App\Config\Writing\ConfigJsonStore;
use App\Core\Cache\VersionedCache;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Removing the retired `server.app_root` from config.json.
 *
 * The key leaves the document whatever it holds: the empty string every package and the
 * live server carry, and a path copied from a tree install. A document without it is a pure
 * read, so a boot past the first writes nothing.
 */
final class AppRootKeyMigrationTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $configPath;

    protected function setUp(): void
    {
        $this->configPath = $this->createTemporaryDirectory('app-root-key-migration') . '/config.json';
    }

    public function testAnEmptyKeyIsRemoved(): void
    {
        $this->writeDocument(['server.app_root' => '']);

        $result = $this->migration()->run();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($result->getValue(), 'the key was removed on this run');
        self::assertSame(LogLevel::Info, $result->getLogLevel());
        self::assertArrayNotHasKey('server.app_root', $this->readGlobalConfig());
        self::assertSame('/tmp/trash', $this->readGlobalConfig()['trash_dir'], 'the rest of global_config must survive');
        self::assertSame(7676, $this->readGlobalConfig()['server.port'], 'the other server keys must survive');
    }

    /** A path copied from another install is removed, and the notice names it. */
    public function testAKeyNamingAnotherInstallIsRemovedWithANotice(): void
    {
        $this->writeDocument(['server.app_root' => '/home/someone/scripts']);

        $result = $this->migration()->run();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($result->getValue());
        self::assertSame(LogLevel::Notice, $result->getLogLevel());
        self::assertStringContainsString('/home/someone/scripts', $result->getMessage());
        self::assertArrayNotHasKey('server.app_root', $this->readGlobalConfig());
    }

    public function testADocumentWithoutTheKeyIsNotRewritten(): void
    {
        $this->writeDocument([]);
        $before = (string) file_get_contents($this->configPath);

        $result = $this->migration()->run();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFalse($result->getValue());
        self::assertSame($before, (string) file_get_contents($this->configPath), 'a clean document is a pure read');
    }

    /** The second boot finds nothing and writes nothing. */
    public function testASecondRunIsANoOp(): void
    {
        $this->writeDocument(['server.app_root' => '']);

        self::assertTrue($this->migration()->run()->getValue());
        $afterFirst = (string) file_get_contents($this->configPath);

        self::assertFalse($this->migration()->run()->getValue());
        self::assertSame($afterFirst, (string) file_get_contents($this->configPath));
    }

    /** A document with no `global_config` has nothing to remove and is left as it is. */
    public function testADocumentWithNoGlobalConfigSectionIsLeftAlone(): void
    {
        $this->writeRawDocument(['schema_version' => 3, 'connections' => [], 'libraries' => []]);
        $before = (string) file_get_contents($this->configPath);

        self::assertFalse($this->migration()->run()->getValue());
        self::assertSame($before, (string) file_get_contents($this->configPath));
    }

    /** An unreadable document travels as a failure. It is not "already clean". */
    public function testAnUnreadableDocumentIsAFailure(): void
    {
        file_put_contents($this->configPath, '{ not json');

        self::assertTrue($this->migration()->run()->isFailure());
    }

    // helpers

    /** @param array<string, mixed> $globalConfig */
    private function writeDocument(array $globalConfig): void
    {
        $this->writeRawDocument([
            'schema_version' => 3,
            'global_config'  => array_merge(['trash_dir' => '/tmp/trash', 'server.port' => 7676], $globalConfig),
            'connections'    => [],
            'libraries'      => [],
        ]);
    }

    private function writeRawDocument(mixed $document): void
    {
        file_put_contents($this->configPath, (string) json_encode($document, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private function readGlobalConfig(): array
    {
        $result = (new ConfigDocumentLoader())->load($this->configPath);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $document = $result->getValue();
        self::assertArrayHasKey('global_config', $document);
        self::assertIsArray($document['global_config']);
        /** @var array<string, mixed> $globalConfig */
        $globalConfig = $document['global_config'];

        return $globalConfig;
    }

    private function migration(): AppRootKeyMigration
    {
        $resultHandler = self::createStub(ResultHandler::class);
        $versionedCache = self::createStub(VersionedCache::class);
        $versionedCache->method('bump')->willReturn(Result::successWithInt(1));

        $config = self::createStub(Config::class);
        $config->method('getConfigJsonPath')->willReturn($this->configPath);

        return new AppRootKeyMigration(
            new ConfigJsonStore(
                new ConfigDocumentLoader(),
                new ConfigNormalizer(),
                $versionedCache,
                $resultHandler,
            ),
            new ConfigDocumentLoader(),
            $config,
            $resultHandler,
        );
    }
}

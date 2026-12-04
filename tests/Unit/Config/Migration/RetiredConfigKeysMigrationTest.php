<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Migration;

use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Migration\RetiredConfigKeysMigration;
use App\Config\Writing\ConfigJsonStore;
use App\Core\Cache\VersionedCache;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Removing the retired `server.admin_port` and `mercure_public_host` from config.json.
 *
 * Each key leaves the document whatever it holds, and a document without them is a pure
 * read, so a boot past the first writes nothing.
 */
final class RetiredConfigKeysMigrationTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $configPath;

    protected function setUp(): void
    {
        $this->configPath = $this->createTemporaryDirectory('retired-config-keys-migration') . '/config.json';
    }

    /** The template's 7678, the retired 2019 and a digit string all leave the document. */
    #[DataProvider('storedPorts')]
    public function testTheKeyIsRemovedWhateverItHolds(int|string $stored): void
    {
        $this->writeDocument(['server.admin_port' => $stored]);

        $result = $this->migration()->run();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($result->getValue(), 'the key was removed on this run');
        self::assertSame(LogLevel::Info, $result->getLogLevel());
        self::assertArrayNotHasKey('server.admin_port', $this->readGlobalConfig());
        self::assertSame('/tmp/trash', $this->readGlobalConfig()['trash_dir'], 'the rest of global_config must survive');
        self::assertSame(7676, $this->readGlobalConfig()['server.port'], 'the other server keys must survive');
    }

    /** @return iterable<string, array{int|string}> */
    public static function storedPorts(): iterable
    {
        yield 'template default' => [7678];
        yield 'retired stock port' => [2019];
        yield 'digit string' => ['7690'];
    }

    /** The Host plumbing's key leaves with the other, and the message names both. */
    public function testBothRetiredKeysLeaveInOneWrite(): void
    {
        $this->writeDocument(['server.admin_port' => 7678, 'mercure_public_host' => '', 'mercure_jwt' => 'kept']);

        $result = $this->migration()->run();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($result->getValue());
        self::assertSame('Removed the retired server.admin_port and mercure_public_host from config.json.', $result->getMessage());
        $globalConfig = $this->readGlobalConfig();
        self::assertArrayNotHasKey('server.admin_port', $globalConfig);
        self::assertArrayNotHasKey('mercure_public_host', $globalConfig);
        self::assertSame('kept', $globalConfig['mercure_jwt'], 'the live Mercure keys must survive');
    }

    /**
     * The hub address follows server.port, so an upgrade removes the address an earlier
     * installer wrote, whichever port it names, and leaves the port and the hub keys.
     */
    public function testTheHubAddressLeavesAndThePortStays(): void
    {
        $this->writeDocument([
            'server.port' => 7777,
            'mercure_hub_url' => 'http://127.0.0.1:7676/.well-known/mercure',
            'mercure_subscribe_url' => '/.well-known/mercure',
        ]);

        $result = $this->migration()->run();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($result->getValue());
        self::assertSame('Removed the retired mercure_hub_url from config.json.', $result->getMessage());
        $globalConfig = $this->readGlobalConfig();
        self::assertArrayNotHasKey('mercure_hub_url', $globalConfig);
        self::assertSame(7777, $globalConfig['server.port']);
        self::assertSame('/.well-known/mercure', $globalConfig['mercure_subscribe_url'], 'the address the browser subscribes at must survive');
    }

    /** A new install starts from the template, so it carries none of the retired keys. */
    public function testTheTemplateCarriesNoRetiredKey(): void
    {
        $template = json_decode((string) file_get_contents(__DIR__ . '/../../../../src/Config/.config.json.template'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($template);
        self::assertIsArray($template['global_config']);

        self::assertSame([], array_values(array_intersect(RetiredConfigKeysMigration::KEYS, array_keys($template['global_config']))));
        self::assertArrayNotHasKey('mercure_hub_url', $template['global_config']);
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
        $this->writeDocument(['server.admin_port' => 7678]);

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

    private function migration(): RetiredConfigKeysMigration
    {
        $resultHandler = self::createStub(ResultHandler::class);
        $versionedCache = self::createStub(VersionedCache::class);
        $versionedCache->method('bump')->willReturn(Result::successWithInt(1));

        $config = self::createStub(Config::class);
        $config->method('getConfigJsonPath')->willReturn($this->configPath);

        return new RetiredConfigKeysMigration(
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

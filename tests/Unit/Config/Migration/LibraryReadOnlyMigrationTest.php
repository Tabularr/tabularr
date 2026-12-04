<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Migration;

use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Migration\LibraryReadOnlyMigration;
use App\Config\Writing\ConfigJsonStore;
use App\Core\Cache\VersionedCache;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Recording library access in a config.json written before the key existed.
 *
 * The registry default is read only, so an upgrade that inherited it would stop every
 * schedule that renames or converts files overnight, and the only notice would be a refusal
 * nobody is watching for. Writing "read and write" once records what the install was already
 * doing. The other direction matters as much: a document that already carries the key, in
 * either value, is the user's choice and is never rewritten.
 */
final class LibraryReadOnlyMigrationTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $configPath;

    protected function setUp(): void
    {
        $this->configPath = $this->createTemporaryDirectory('library-read-only-migration') . '/config.json';
    }

    public function testADocumentWithoutTheKeyIsRecordedAsReadAndWrite(): void
    {
        $this->writeDocument([]);

        $result = $this->migration()->run();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($result->getValue(), 'the key was written on this run');
        self::assertFalse($this->readGlobalConfig()['library_read_only']);
        self::assertSame('/tmp/trash', $this->readGlobalConfig()['trash_dir'], 'the rest of global_config must survive');
    }

    public function testAnInstallThatAlreadyChoseReadOnlyIsLeftAlone(): void
    {
        $this->writeDocument(['library_read_only' => true]);
        $before = (string) file_get_contents($this->configPath);

        $result = $this->migration()->run();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFalse($result->getValue());
        self::assertSame($before, (string) file_get_contents($this->configPath), 'a clean document is a pure read');
    }

    public function testAnInstallThatAlreadyChoseReadAndWriteIsLeftAlone(): void
    {
        $this->writeDocument(['library_read_only' => false]);
        $before = (string) file_get_contents($this->configPath);

        self::assertFalse($this->migration()->run()->getValue());
        self::assertSame($before, (string) file_get_contents($this->configPath));
    }

    /** The second boot finds the key it wrote and does nothing. */
    public function testASecondRunIsANoOp(): void
    {
        $this->writeDocument([]);

        self::assertTrue($this->migration()->run()->getValue());
        $afterFirst = (string) file_get_contents($this->configPath);

        self::assertFalse($this->migration()->run()->getValue());
        self::assertSame($afterFirst, (string) file_get_contents($this->configPath));
    }

    /**
     * The shipped template carries the key, so a fresh install is not migrated and starts
     * read only. This reads the real template rather than a copy of it, because the whole
     * decision rests on that one line being there.
     */
    public function testTheShippedTemplateIsNotMigrated(): void
    {
        $result = (new ConfigDocumentLoader())->load(__DIR__ . '/../../../../src/Config/.config.json.template');
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $document = $result->getValue();
        self::assertIsArray($document['global_config']);

        $this->writeRawDocument($document);

        self::assertFalse($this->migration()->run()->getValue(), 'a fresh install already declared its access');
        self::assertTrue($this->readGlobalConfig()['library_read_only'], 'a new install is read only');
    }

    /**
     * A hand-trimmed document with no `global_config`. It predates the key like any other
     * old document, so it is recorded rather than left to inherit the read-only default.
     */
    public function testADocumentWithNoGlobalConfigSectionIsRecorded(): void
    {
        $this->writeRawDocument(['schema_version' => 3, 'connections' => [], 'libraries' => []]);

        self::assertTrue($this->migration()->run()->getValue());
        self::assertFalse($this->readGlobalConfig()['library_read_only']);
    }

    /** An unreadable document travels as a failure. It is not "already declared". */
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
            'global_config'  => array_merge(['trash_dir' => '/tmp/trash'], $globalConfig),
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

    private function migration(): LibraryReadOnlyMigration
    {
        $resultHandler = self::createStub(ResultHandler::class);
        $versionedCache = self::createStub(VersionedCache::class);
        $versionedCache->method('bump')->willReturn(Result::successWithInt(1));

        $config = self::createStub(Config::class);
        $config->method('getConfigJsonPath')->willReturn($this->configPath);

        return new LibraryReadOnlyMigration(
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

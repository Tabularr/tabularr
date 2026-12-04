<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Writing;

use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Writing\ConfigJsonStore;
use App\Core\Cache\VersionedCache;
use App\Core\Models\Result;
use App\Core\Models\ResultSubtype;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\ConfigWriteFaults;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Verifies config write outcomes with deterministic filesystem failures. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ConfigJsonStoreWriteTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $configPath;
    private string $original;
    private string $replacement;

    protected function setUp(): void
    {
        require dirname(__DIR__, 3) . '/Support/Config/ConfigWriteFaults.php';
        $this->configPath = $this->createTemporaryDirectory('config-write') . '/config.json';
        $this->original = '{"global_config":{"trash_dir":"/old"},"connections":[],"libraries":[]}';
        file_put_contents($this->configPath, $this->original);
        ConfigWriteFaults::$configPath = $this->configPath;
        $this->replacement = (string) json_encode([
            'global_config'  => ['trash_dir' => '/café'],
            'connections'    => [],
            'libraries'      => [],
            'schema_version' => ConfigJsonStore::SCHEMA_VERSION,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    /** @return iterable<string, array{int}> */
    public static function incompleteWrites(): iterable
    {
        yield 'partial write' => [17];
        yield 'zero bytes' => [0];
        yield 'failed write' => [-1];
    }

    #[DataProvider('incompleteWrites')]
    public function testIncompleteTemporaryWritePreservesConfigAndRemovesTemporaryFile(int $bytes): void
    {
        ConfigWriteFaults::$temporaryBytes = $bytes;

        $result = $this->mutateConfig(false);

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertSame(ResultSubtype::FileSystemFailure, $result->getSubtype());
        self::assertSame($this->original, file_get_contents($this->configPath));
        self::assertFileDoesNotExist($this->configPath . '.' . getmypid() . '.tmp');
        self::assertSame(0, ConfigWriteFaults::$renameCount);
    }

    #[DataProvider('incompleteWrites')]
    public function testIncompleteInPlaceWriteReportsPossibleIncompleteConfig(int $bytes): void
    {
        ConfigWriteFaults::$refuseRename = true;
        ConfigWriteFaults::$inPlaceBytes = $bytes;

        $result = $this->mutateConfig(false);

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertSame(ResultSubtype::FileSystemFailure, $result->getSubtype());
        self::assertStringContainsString('which may now be incomplete', $result->getMessage());
        self::assertSame(
            $bytes === -1 ? $this->original : substr($this->replacement, 0, $bytes),
            file_get_contents($this->configPath),
        );
        self::assertFileDoesNotExist($this->configPath . '.' . getmypid() . '.tmp');
        self::assertSame(1, ConfigWriteFaults::$renameCount);
    }

    public function testCompleteInPlaceWriteStillSucceeds(): void
    {
        ConfigWriteFaults::$refuseRename = true;

        $result = $this->mutateConfig(true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($this->replacement, file_get_contents($this->configPath));
        self::assertFileDoesNotExist($this->configPath . '.' . getmypid() . '.tmp');
        self::assertSame(1, ConfigWriteFaults::$renameCount);
    }

    /** @return Result<array<string, mixed>> */
    private function mutateConfig(bool $succeeds): Result
    {
        $cache = $this->createMock(VersionedCache::class);
        $cache->expects($succeeds ? self::once() : self::never())
            ->method('bump')->willReturn(Result::successWithInt(1));
        $store = new ConfigJsonStore(
            new ConfigDocumentLoader(),
            new ConfigNormalizer(),
            $cache,
            self::createStub(ResultHandler::class),
        );

        return $store->mutate($this->configPath, static function (array $document): array {
            $document['global_config'] = ['trash_dir' => '/café'];

            return $document;
        });
    }
}

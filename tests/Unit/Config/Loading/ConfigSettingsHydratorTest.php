<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Loading;

use App\Config\AppSettingsRepository;
use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Loading\ConfigSettingsHydrator;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class ConfigSettingsHydratorTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private AppSettingsRepository&Stub $appSettingsRepo;
    private ResultHandler&Stub $resultHandler;
    private VersionedCache&Stub $versionedCache;
    private ConfigSettingsHydrator $hydrator;
    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        $this->appSettingsRepo = self::createStub(AppSettingsRepository::class);
        $this->resultHandler = self::createStub(ResultHandler::class);
        $this->versionedCache = self::createStub(VersionedCache::class);

        // Run each loader eagerly so both loaders are exercised, mirroring a cache
        // miss (a bumped CONFIG_GLOBAL / APP_SETTINGS namespace).
        $this->versionedCache->method('get')
            ->willReturnCallback(static fn(string $ns, string $key, callable $loader): mixed => $loader());

        // ConfigDocumentLoader is final and dependency-free, so it is used for real
        // against a temp file. The same convention as ConfigJsonStoreTest.
        $this->hydrator = new ConfigSettingsHydrator(
            $this->appSettingsRepo,
            $this->resultHandler,
            $this->versionedCache,
            new ConfigDocumentLoader(),
        );
    }

    protected function tearDown(): void
    {
        $this->tempFiles = [];
    }

    /** @param array<string, mixed> $document */
    private function writeConfigJson(array $document): string
    {
        $path = $this->createTemporaryDirectory('hydrator-test') . '/hydrator-test.json';
        file_put_contents($path, (string) json_encode($document));
        $this->tempFiles[] = $path;

        return $path;
    }

    public function testHydrateAppliesDatabaseSettingsToConfig(): void
    {
        $settings = ['general.site_name' => 'My Site'];
        $this->appSettingsRepo->method('getAll')
            ->willReturn(Result::successWithArray($settings));
        $this->resultHandler->method('log');

        $config = $this->createMock(Config::class);
        $config->method('getConfigJsonPath')->willReturn($this->writeConfigJson(['global_config' => []]));
        $config->expects($this->once())
            ->method('setDatabaseSettings')
            ->with($settings);

        $result = $this->hydrator->hydrate($config);
        self::assertTrue($result->isSuccess());
    }

    public function testHydrateFallsBackToEmptySettingsWhenGetAllFails(): void
    {
        $this->appSettingsRepo->method('getAll')
            ->willReturn(Result::databaseFailure('DB error'));
        $this->resultHandler->method('log');

        $config = $this->createMock(Config::class);
        $config->method('getConfigJsonPath')->willReturn($this->writeConfigJson(['global_config' => []]));
        // On a load failure Config is still reset to empty so it falls back to
        // its file-based defaults; hydrate() itself always succeeds.
        $config->expects($this->once())
            ->method('setDatabaseSettings')
            ->with([]);

        $result = $this->hydrator->hydrate($config);
        self::assertTrue($result->isSuccess());
    }

    /**
     * The CONFIG_GLOBAL overlay: a bumped namespace re-reads config.json and the
     * decoded document is pushed into Config. This is what makes a config.json
     * write in one FrankenPHP worker visible to every other worker.
     */
    public function testHydrateRefreshesConfigFromTheConfigJsonDocument(): void
    {
        $document = ['global_config' => ['trash_dir' => '/tmp/trash']];
        $this->appSettingsRepo->method('getAll')
            ->willReturn(Result::successWithArray([]));
        $this->resultHandler->method('log');

        $config = $this->createMock(Config::class);
        $config->method('getConfigJsonPath')->willReturn($this->writeConfigJson($document));
        $config->expects($this->once())
            ->method('refreshFromDocument')
            ->with($document);

        $result = $this->hydrator->hydrate($config);
        self::assertTrue($result->isSuccess());
    }

    /**
     * A transient config.json read failure must leave a live worker's values intact
     * rather than resetting it to defaults. The empty-array sentinel skips the refresh.
     */
    public function testHydrateSkipsConfigRefreshWhenTheDocumentFailsToLoad(): void
    {
        $this->appSettingsRepo->method('getAll')
            ->willReturn(Result::successWithArray([]));
        $this->resultHandler->method('log');

        $config = $this->createMock(Config::class);
        $config->method('getConfigJsonPath')
            ->willReturn(sys_get_temp_dir() . '/hydrator-test-does-not-exist-' . uniqid('', true) . '.json');
        $config->expects($this->never())
            ->method('refreshFromDocument');

        $result = $this->hydrator->hydrate($config);
        self::assertTrue($result->isSuccess());
    }

    /**
     * The hydrator is the one place that applies the `tasks.default_*` master defaults
     * into CliOptions (tier 2 of the option precedence chain). Pinned here because the
     * call is easy to drop and nothing else would notice: without it the settings
     * silently stop applying, and with it in the *getters* instead, the settings
     * silently start beating the Run Task panel. See RunOptions::applyMasterDefaults().
     */
    public function testHydrateAppliesTheMasterRunOptionDefaults(): void
    {
        $settings = ['tasks.default_skip_processed' => '0'];
        $this->appSettingsRepo->method('getAll')
            ->willReturn(Result::successWithArray($settings));
        $this->resultHandler->method('log');

        $config = self::createStub(Config::class);
        $config->method('getConfigJsonPath')->willReturn($this->writeConfigJson(['global_config' => []]));
        $runOptions = $this->createMock(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->expects($this->once())
            ->method('applyMasterDefaults')
            ->with($settings);

        $result = $this->hydrator->hydrate($config);
        self::assertTrue($result->isSuccess());
    }

    /** Each overlay reads through its own namespace, so the two invalidate independently. */
    public function testHydrateReadsEachOverlayThroughItsOwnCacheNamespace(): void
    {
        $this->appSettingsRepo->method('getAll')
            ->willReturn(Result::successWithArray([]));
        $this->resultHandler->method('log');

        $namespaces = [];
        $cache = self::createStub(VersionedCache::class);
        $cache->method('get')
            ->willReturnCallback(
                function (string $ns, string $key, callable $loader) use (&$namespaces): mixed {
                    $namespaces[] = $ns;
                    return $loader();
                },
            );

        $hydrator = new ConfigSettingsHydrator(
            $this->appSettingsRepo,
            $this->resultHandler,
            $cache,
            new ConfigDocumentLoader(),
        );

        $config = self::createStub(Config::class);
        $config->method('getConfigJsonPath')->willReturn($this->writeConfigJson(['global_config' => []]));

        $result = $hydrator->hydrate($config);

        self::assertTrue($result->isSuccess());
        self::assertSame([CacheNamespace::CONFIG_GLOBAL, CacheNamespace::APP_SETTINGS], $namespaces);
    }

    public function testHydrationRetainsEveryDatabaseSetting(): void
    {
        $settings = ['general.site_name' => 'Library', 'general.timezone' => 'Asia/Manila'];
        $this->appSettingsRepo->method('getAll')->willReturn(Result::successWithArray($settings));
        $config = $this->createMock(Config::class);
        $config->method('getConfigJsonPath')->willReturn($this->writeConfigJson(['global_config' => []]));
        $config->expects(self::once())->method('setDatabaseSettings')->with($settings);

        self::assertTrue($this->hydrator->hydrate($config)->isSuccess());
    }

}

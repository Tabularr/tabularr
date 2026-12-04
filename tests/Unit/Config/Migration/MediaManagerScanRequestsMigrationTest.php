<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Migration;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Migration\MediaManagerScanRequestsMigration;
use App\Config\Writing\ConfigJsonStore;
use App\Core\Cache\VersionedCache;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Media manager migration preserves choices and leaves failures retryable. */
final class MediaManagerScanRequestsMigrationTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private bool $marked = false;

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function choices(): iterable
    {
        yield 'on' => [['notify_on_changes' => true], 'all'];
        yield 'off' => [['notify_on_changes' => false], 'off'];
        yield 'absent' => [[], 'all'];
        yield 'existing app' => [['scan_requests' => 'app', 'notify_on_changes' => false], 'app'];
        yield 'existing off' => [['scan_requests' => 'off', 'notify_on_changes' => true], 'off'];
        yield 'existing all' => [['scan_requests' => 'all', 'notify_on_changes' => false], 'all'];
    }

    /** @param array<string, mixed> $choice */
    #[DataProvider('choices')]
    public function testMigratesThreeManagersAndRetiresSettingsOnce(array $choice, string $expected): void
    {
        $path = $this->createTemporaryDirectory('manager-choices') . '/config.json';
        $connections = [];
        foreach (['sonarr', 'radarr', 'lidarr'] as $type) {
            $connections[$type] = ['name' => $type, 'type' => $type, 'address' => 'host', ...$choice];
        }
        $connections['processing'] = ['type' => 'tdarr', 'address' => 'host', 'notify_on_changes' => false];
        $connections['server'] = ['type' => 'plex', 'address' => 'host', 'scan_requests' => 'app'];
        file_put_contents($path, json_encode(['connections' => $connections, 'libraries' => []], JSON_THROW_ON_ERROR));
        $settings = $this->createMock(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturnCallback(fn(): Result => Result::successWithArray($this->marked ? ['value' => '1'] : []));
        $settings->expects(self::once())->method('softDeleteKeys')->with([
            'ui.media_manager_update_on_file_ops', 'tasks.default_update_media_manager',
        ])->willReturn(Result::successWithInt(2));
        $settings->expects(self::once())->method('upsertRaw')->with('connections.migration.media_manager_scan_requests_v1', '1')
            ->willReturnCallback(function (): Result {
                $this->marked = true;
                return Result::success();
            });
        $logger = new SpyLogger();
        $migration = $this->migration($path, $settings, $logger);
        self::assertTrue($migration->run()->isSuccess());
        $after = file_get_contents($path);
        $load = (new ConfigDocumentLoader())->load($path);
        self::assertTrue($load->isSuccess());
        $document = $load->getValue();
        self::assertIsArray($document['connections']);
        foreach (['sonarr', 'radarr', 'lidarr'] as $type) {
            $connection = $document['connections'][$type];
            self::assertIsArray($connection);
            self::assertSame($expected, $connection['scan_requests']);
            self::assertArrayNotHasKey('notify_on_changes', $connection);
        }
        self::assertSame($connections['server'], $document['connections']['server']);
        self::assertIsArray($document['connections']['processing']);
        self::assertArrayNotHasKey('notify_on_changes', $document['connections']['processing']);
        self::assertCount(3, array_filter($logger->entries, static fn(array $entry): bool => $entry['level'] === LogLevel::Info));
        self::assertTrue($migration->run()->isSuccess());
        self::assertSame($after, file_get_contents($path));
        self::assertCount(3, array_filter($logger->entries, static fn(array $entry): bool => $entry['level'] === LogLevel::Info));
    }

    public function testFailedConfigValidationLeavesBytesAndSettingsUntouched(): void
    {
        $path = $this->createTemporaryDirectory('manager-invalid') . '/config.json';
        $before = '{"connections":{"manager":{"type":"sonarr","address":"","notify_on_changes":true}},"libraries":[]}';
        file_put_contents($path, $before);
        $settings = $this->createMock(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray([]));
        $settings->expects(self::never())->method('softDeleteKeys');
        $settings->expects(self::never())->method('upsertRaw');
        self::assertTrue($this->migration($path, $settings, new SpyLogger())->run()->isFailure());
        self::assertSame($before, file_get_contents($path));
    }

    public function testWriteFailureLeavesTheConfigUntouchedAndCanRetry(): void
    {
        $path = $this->createTemporaryDirectory('manager-write') . '/config.json';
        $before = '{"connections":{"manager":{"type":"sonarr","address":"host","notify_on_changes":false}},"libraries":[]}';
        file_put_contents($path, $before);
        $blockedReplacement = $path . '.' . getmypid() . '.tmp';
        mkdir($blockedReplacement);
        $settings = $this->createMock(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray([]));
        $settings->expects(self::once())->method('softDeleteKeys')->willReturn(Result::successWithInt(0));
        $settings->expects(self::once())->method('upsertRaw')->willReturn(Result::success());
        $logger = new SpyLogger();
        $migration = $this->migration($path, $settings, $logger);
        self::assertTrue($migration->run()->isFileSystemFailure());
        self::assertSame($before, file_get_contents($path));
        self::assertNotEmpty($logger->entries);
        rmdir($blockedReplacement);
        self::assertTrue($migration->run()->isSuccess());
    }

    /** @return iterable<string, array{bool}> */
    public static function retryFailures(): iterable
    {
        yield 'setting retirement' => [false];
        yield 'marker write' => [true];
    }

    #[DataProvider('retryFailures')]
    public function testRetryPreservesAnOffChoiceAfterTheConfigWrite(bool $markerFails): void
    {
        $path = $this->createTemporaryDirectory('manager-retry') . '/config.json';
        file_put_contents($path, '{"connections":{"manager":{"type":"sonarr","address":"host","notify_on_changes":false}},"libraries":[]}');
        $settings = $this->createMock(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray([]));
        $settings->method('softDeleteKeys')->willReturn(...($markerFails
            ? [Result::successWithInt(2)]
            : [Result::databaseFailure('retirement refused'), Result::successWithInt(2)]));
        $settings->expects($markerFails ? self::exactly(2) : self::once())->method('upsertRaw')->willReturn(...($markerFails
            ? [Result::databaseFailure('marker refused'), Result::success()]
            : [Result::success()]));
        $migration = $this->migration($path, $settings, new SpyLogger());
        self::assertTrue($migration->run()->isFailure());
        self::assertTrue($migration->run()->isSuccess());
        $load = (new ConfigDocumentLoader())->load($path);
        self::assertTrue($load->isSuccess());
        $document = $load->getValue();
        self::assertIsArray($document['connections']);
        self::assertIsArray($document['connections']['manager']);
        self::assertSame('off', $document['connections']['manager']['scan_requests']);
    }

    public function testMarkerReadFailureWritesNothing(): void
    {
        $settings = $this->createMock(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::databaseFailure('marker unavailable'));
        $settings->expects(self::never())->method('softDeleteKeys');
        $settings->expects(self::never())->method('upsertRaw');
        self::assertTrue($this->migration('missing.json', $settings, new SpyLogger())->run()->isDatabaseFailure());
    }

    private function migration(string $path, AppSettingsRepository $settings, SpyLogger $logger): MediaManagerScanRequestsMigration
    {
        $config = self::createStub(Config::class);
        $config->method('getConfigJsonPath')->willReturn($path);
        $cache = self::createStub(VersionedCache::class);
        $cache->method('bump')->willReturn(Result::successWithInt(1));
        $handler = new ResultHandler($logger);
        return new MediaManagerScanRequestsMigration(
            $config,
            new ConfigJsonStore(new ConfigDocumentLoader(), new ConfigNormalizer(), $cache, $handler),
            $settings,
            $cache,
            $logger,
            $handler,
        );
    }
}

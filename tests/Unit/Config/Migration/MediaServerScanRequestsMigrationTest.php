<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Migration;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Migration\MediaServerScanRequestsMigration;
use App\Config\Writing\ConfigJsonStore;
use App\Core\Cache\VersionedCache;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Migration writes preserve existing choices and leave failed writes retryable. */
final class MediaServerScanRequestsMigrationTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private bool $marked = false;

    /** @return iterable<string, array{bool, bool, string}> */
    public static function choices(): iterable
    {
        yield 'watched changes' => [true, false, 'all'];
        yield 'other scans' => [false, true, 'all'];
        yield 'neither switch' => [false, false, 'app'];
    }

    #[DataProvider('choices')]
    public function testMigratesFourServersAndRetiresSettingsOnce(bool $watch, bool $scan, string $expected): void
    {
        $path = $this->createTemporaryDirectory('scan-requests') . '/config.json';
        $connections = [];
        foreach (['plex', 'jellyfin', 'emby', 'plex'] as $index => $type) {
            $connections['server_' . $index] = ['name' => 'Server ' . $index, 'type' => $type, 'address' => 'host', 'notify_on_changes' => true];
        }
        $connections['disabled'] = ['type' => 'emby', 'address' => 'host', 'notify_on_changes' => false];
        $connections['servarr'] = ['type' => 'sonarr', 'address' => 'host', 'notify_on_changes' => false];
        file_put_contents($path, json_encode(['connections' => $connections, 'libraries' => []], JSON_THROW_ON_ERROR));
        $settings = $this->createMock(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturnCallback(function (string $key) use ($watch, $scan): Result {
            return Result::successWithArray(match ($key) {
                'library.watch_notify_media_servers' => ['value' => $watch],
                'library.scan_notify_media_servers' => ['value' => $scan],
                default => $this->marked ? ['value' => '1'] : [],
            });
        });
        $settings->expects(self::once())->method('softDeleteKeys')->with([
            'library.watch_notify_media_servers', 'library.scan_notify_media_servers',
            'tasks.default_notify_media_servers', 'ui.media_server_notify_on_file_ops',
        ])->willReturn(Result::successWithInt(4));
        $settings->expects(self::once())->method('upsertRaw')->with('connections.migration.scan_requests_v1', '1')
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
        foreach (array_slice($document['connections'], 0, 4) as $connection) {
            self::assertIsArray($connection);
            self::assertSame($expected, $connection['scan_requests']);
            self::assertArrayNotHasKey('notify_on_changes', $connection);
        }
        self::assertIsArray($document['connections']['disabled']);
        self::assertArrayNotHasKey('scan_requests', $document['connections']['disabled']);
        self::assertArrayNotHasKey('notify_on_changes', $document['connections']['disabled']);
        self::assertSame($connections['servarr'], $document['connections']['servarr']);
        self::assertCount(5, array_filter($logger->entries, static fn(array $entry): bool => $entry['level'] === \App\Core\Models\LogLevel::Info));
        self::assertTrue($migration->run()->isSuccess());
        self::assertSame($after, file_get_contents($path));
    }

    public function testFailedConfigValidationLeavesBytesAndSettingsUntouched(): void
    {
        $path = $this->createTemporaryDirectory('scan-requests-failure') . '/config.json';
        $before = '{"connections":{"server":{"type":"plex","address":"","notify_on_changes":true}},"libraries":[]}';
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
        $path = $this->createTemporaryDirectory('scan-requests-write') . '/config.json';
        $before = '{"connections":{"server":{"type":"plex","address":"host","notify_on_changes":true}},"libraries":[]}';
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

    public function testRetryAfterMarkerFailurePreservesMigratedChoice(): void
    {
        $path = $this->createTemporaryDirectory('scan-requests-retry') . '/config.json';
        file_put_contents($path, '{"connections":{"server":{"type":"plex","address":"host","notify_on_changes":true}},"libraries":[]}');
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray([]));
        $settings->method('softDeleteKeys')->willReturn(Result::successWithInt(0));
        $settings->method('upsertRaw')->willReturn(Result::databaseFailure('marker refused'), Result::success());
        $migration = $this->migration($path, $settings, new SpyLogger());
        self::assertTrue($migration->run()->isFailure());
        self::assertTrue($migration->run()->isSuccess());
        $load = (new ConfigDocumentLoader())->load($path);
        self::assertTrue($load->isSuccess());
        $document = $load->getValue();
        self::assertIsArray($document['connections']);
        self::assertIsArray($document['connections']['server']);
        self::assertSame('app', $document['connections']['server']['scan_requests']);
    }

    private function migration(string $path, AppSettingsRepository $settings, SpyLogger $logger): MediaServerScanRequestsMigration
    {
        $config = self::createStub(Config::class);
        $config->method('getConfigJsonPath')->willReturn($path);
        $cache = self::createStub(VersionedCache::class);
        $cache->method('bump')->willReturn(Result::successWithInt(1));
        $handler = new ResultHandler($logger);
        return new MediaServerScanRequestsMigration(
            $config,
            new ConfigJsonStore(new ConfigDocumentLoader(), new ConfigNormalizer(), $cache, $handler),
            $settings,
            $cache,
            $logger,
            $handler,
        );
    }
}

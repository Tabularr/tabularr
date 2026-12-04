<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\SettingsRegistry;
use App\Config\SettingsStoreReader;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Verifies setting form values from their declared stores. */
final class SettingsStoreReaderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testFileValuesDatabaseValuesAndDefaultsKeepTheirDeclaredStores(): void
    {
        $path = $this->createTemporaryDirectory('wo146-reader') . '/config.json';
        file_put_contents($path, json_encode(['global_config' => [
            'development_mode' => true, 'server.worker_mode' => false, 'minimum_log_level' => '',
            'custom.operational' => 'custom',
        ]], JSON_THROW_ON_ERROR));
        $config = self::createStub(Config::class);
        $config->method('getConfigJsonPath')->willReturn($path);
        $repository = self::createStub(AppSettingsRepository::class);
        $repository->method('getByKey')->willReturnCallback(static fn(string $key): Result => match ($key) {
            'general.theme' => Result::successWithArray(['value' => 'dark']),
            default => Result::successWithArray([]),
        });
        $reader = new SettingsStoreReader(
            $repository,
            new ConfigDocumentLoader(),
            $config,
            self::createStub(ResultHandler::class),
        );
        self::assertSame([
            'development_mode' => '1', 'server.worker_mode' => '0',
            'minimum_log_level' => SettingsRegistry::defaultFor('minimum_log_level'),
            'custom.operational' => 'custom', 'general.theme' => 'dark',
            'ui.check_file' => SettingsRegistry::defaultFor('ui.check_file'),
        ], $reader->loadForPage([
            'development_mode', 'server.worker_mode', 'minimum_log_level',
            'custom.operational', 'general.theme', 'ui.check_file',
        ]));
        self::assertTrue($reader->isFileBacked('development_mode'));
        self::assertTrue($reader->isFileBacked('custom.operational'));
        self::assertFalse($reader->isFileBacked('general.theme'));
        self::assertArrayHasKey('custom.operational', $reader->fileBackedKeyLookup());
        self::assertArrayHasKey('development_mode', $reader->fileBackedKeyLookup());

        file_put_contents($path, '{');
        self::assertSame([], $reader->loadGlobalConfig());
        self::assertSame(['development_mode' => SettingsRegistry::defaultFor('development_mode')], $reader->loadForPage(['development_mode']));
    }
}

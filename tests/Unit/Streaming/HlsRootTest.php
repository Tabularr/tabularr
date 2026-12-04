<?php

declare(strict_types=1);

namespace Tests\Unit\Streaming;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Streaming\HlsRoot;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Holds configured and default HLS locations inside a disposable data root. */
final class HlsRootTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testConfiguredDirectoryWinsOverTheRuntimeFallback(): void
    {
        $path = $this->createTemporaryDirectory('hls-root') . '/configured';
        $config = self::createStub(Config::class);
        $config->method('getTranscodeHlsDir')->willReturn($path);
        self::assertSame($path, HlsRoot::path($config));
    }

    public function testEmptyConfigurationUsesTheRuntimeDirectory(): void
    {
        $previous = getenv('TABULARR_DATA_DIR');
        $root = $this->createTemporaryDirectory('hls-fallback');
        putenv('TABULARR_DATA_DIR=' . $root);
        AppDataRoot::resetForTests();
        try {
            $config = self::createStub(Config::class);
            $config->method('getTranscodeHlsDir')->willReturn('');
            self::assertSame($root . '/runtime' . DIRECTORY_SEPARATOR . 'hls', HlsRoot::path($config));
        } finally {
            putenv($previous === false ? 'TABULARR_DATA_DIR' : 'TABULARR_DATA_DIR=' . $previous);
            AppDataRoot::resetForTests();
        }
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Config\Config;
use App\Core\Process\RuntimeProcessContext;
use App\Core\Utils\DirectoryMaker;
use App\Core\Utils\TempPathProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class TempPathProviderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempRoot;
    private string $tempDir;
    private string $seriesDir;
    private string $moviesDir;

    protected function setUp(): void
    {
        $this->tempRoot = $this->createTemporaryDirectory('temppathprovider') . '/temppathprovider';
        $this->tempDir = $this->tempRoot . '/Trash';
        $this->seriesDir = $this->tempRoot . '/Series';
        $this->moviesDir = $this->tempRoot . '/Movies';

        mkdir($this->tempDir, 0777, true);
        mkdir($this->seriesDir, 0777, true);
        mkdir($this->moviesDir, 0777, true);
    }

    /**
     *  The media-output half of this provider is gone. A processor's output now goes
     * beside the file it replaces, and {@see \Tests\Unit\Core\Files\OutputTempPathProviderTest}
     * owns that. What is left here is the app's own scratch space, whose one guarantee is
     * that two concurrent workers never share a directory.
     */
    public function testGetProcessTempDirCreatesTheDirectory(): void
    {
        $tempPathProvider = $this->tempPathProviderWithToken('worker-A');
        $dir = $tempPathProvider->getProcessTempDir();

        $this->assertDirectoryExists($dir);
        $this->assertSame(str_replace('\\', '/', $this->tempDir . '/scratch-worker-A'), str_replace('\\', '/', $dir));
    }

    public function testEachPieceOfWorkGetsAFolderOfItsOwnInTheProcessFolder(): void
    {
        $provider = $this->tempPathProviderWithToken('worker');
        $first = $provider->newWorkDirectory('track-text');
        $second = $provider->newWorkDirectory('track-text');

        self::assertNotSame($first, $second);
        foreach ([$first, $second] as $folder) {
            self::assertDirectoryExists($folder);
            self::assertSame(realpath($provider->getProcessTempDir()), realpath(dirname($folder)));
            rmdir($folder);
        }
    }

    private function tempPathProviderWithToken(string $token): TempPathProvider
    {
        $config = $this->createConfigMock();
        $config->method('getTempDir')->willReturn($this->tempDir);

        $runtimeContext = new RuntimeProcessContext();
        $runtimeContext->setProcessToken($token);

        return new TempPathProvider($config, $runtimeContext, new DirectoryMaker());
    }

    /**
     * @return Config&Stub
     */
    private function createConfigMock(): Config
    {
        return self::createStub(Config::class);
    }
}

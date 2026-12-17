<?php

declare(strict_types=1);

namespace Tests\Unit\Tools\Provisioning;

use App\Tools\Provisioning\TarExtractor;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The extractor runs the `tar` on PATH, which every Linux and macOS machine has and Windows 10
 * and later have too, so the test runs the real program on every machine.
 */
final class TarExtractorTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** A `.tar.gz` holding the program at its root, as dovi_tool's Linux builds do, is unpacked with its path. */
    public function testExtractsAGzippedTarWithItsEntryAtTheRoot(): void
    {
        $dir = $this->createTemporaryDirectory('tar-extractor');
        file_put_contents($dir . '/dovi_tool', "program\n");
        $tar = new \PharData($dir . '/build.tar');
        $tar->addFile($dir . '/dovi_tool', 'dovi_tool');
        $tar->compress(\Phar::GZ);
        unset($tar);
        mkdir($dir . '/out');

        $result = (new TarExtractor())->extract($dir . '/build.tar.gz', $dir . '/out');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame("program\n", file_get_contents($dir . '/out/dovi_tool'));
    }

    public function testAMissingArchiveIsAFailureThatNamesIt(): void
    {
        $dir = $this->createTemporaryDirectory('tar-extractor');

        $result = (new TarExtractor())->extract($dir . '/none.tar.gz', $dir);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('none.tar.gz', $result->getMessage());
    }

    public function testADamagedArchiveIsAFailureWithTarsExitCode(): void
    {
        $dir = $this->createTemporaryDirectory('tar-extractor');
        file_put_contents($dir . '/broken.tar.gz', 'not an archive');

        $result = (new TarExtractor())->extract($dir . '/broken.tar.gz', $dir);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('tar exit', $result->getMessage());
    }
}

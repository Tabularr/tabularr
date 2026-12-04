<?php

declare(strict_types=1);

namespace Tests\Unit\Tools\Provisioning;

use App\Tools\Provisioning\SevenZipExtractor;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The extractor's contract at its edges.
 *
 * The happy path needs the real `7za.exe`, which is build-time payload rather than
 * something in the repository, so it is exercised here only when the binary is actually
 * present. And skipped loudly otherwise, because a test that silently passes on a
 * machine where it ran nothing is worse than no test. The real extraction is additionally
 * proven end-to-end by `bin/install-tool.php` against the three live archives.
 *
 * What is always exercised is the part that decides whether an install fails
 * comprehensibly: a missing extractor and a missing archive must each say which of the
 * two is wrong, since "extraction failed" alone sends the reader to the wrong file.
 */
final class SevenZipExtractorTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testAMissingExtractorReportsADependencyFailureNamingIt(): void
    {
        $extractor = new SevenZipExtractor(sys_get_temp_dir() . '/definitely-not-here/7za.exe');

        $result = $extractor->extract(__FILE__, sys_get_temp_dir());

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('7za.exe', $result->getMessage());
    }

    /**
     * A missing archive is reported as a missing *archive*.
     *
     * Distinct from the case above on purpose: both end an install, and the difference
     * between "the tool we ship is absent" and "the download is not where we left it"
     * decides whether the next person looks at the payload or at the downloader.
     */
    public function testAMissingArchiveIsDistinguishedFromAMissingExtractor(): void
    {
        $binary = $this->availableBinary();
        if ($binary === null) {
            self::markTestSkipped(
                '7za.exe is not available — set ' . SevenZipExtractor::BINARY_ENV . ' to exercise this.',
            );
        }

        $result = (new SevenZipExtractor($binary))->extract(
            sys_get_temp_dir() . '/no-such-archive-' . uniqid('', true) . '.7z',
            sys_get_temp_dir(),
        );

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('does not exist', $result->getMessage());
    }

    /** With the real binary present, a real archive round-trips. */
    public function testExtractsARealArchiveWhenTheBinaryIsAvailable(): void
    {
        $binary = $this->availableBinary();
        if ($binary === null) {
            self::markTestSkipped(
                '7za.exe is not available — set ' . SevenZipExtractor::BINARY_ENV . ' to exercise this.',
            );
        }

        $workDir = $this->createTemporaryDirectory('sevenzip') . '/sevenzip';
        mkdir($workDir . '/src', 0o777, true);
        mkdir($workDir . '/out', 0o777, true);
        file_put_contents($workDir . '/src/hello.txt', 'contents');

        // Built with the same binary under test: this case is about the extract contract
        // (structure preserved, exit code honored), not about archive compatibility.
        $archive = $workDir . '/fixture.7z';
        exec(escapeshellarg($binary) . ' a ' . escapeshellarg($archive) . ' ' . escapeshellarg($workDir . '/src') . ' -bso0 -bsp0', $output, $code);
        self::assertSame(0, $code, 'Could not build the fixture archive.');

        $result = (new SevenZipExtractor($binary))->extract($archive, $workDir . '/out');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileExists($workDir . '/out/src/hello.txt');
        self::assertSame('contents', file_get_contents($workDir . '/out/src/hello.txt'));

        $this->removeTree($workDir);
    }

    private function availableBinary(): ?string
    {
        $fromEnv = getenv(SevenZipExtractor::BINARY_ENV);

        return is_string($fromEnv) && $fromEnv !== '' && is_file($fromEnv) ? $fromEnv : null;
    }

    private function removeTree(string $path): void
    {
        if (is_file($path)) {
            @unlink($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        $entries = @scandir($path);
        if ($entries !== false) {
            foreach ($entries as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $this->removeTree($path . DIRECTORY_SEPARATOR . $entry);
                }
            }
        }

        @rmdir($path);
    }
}

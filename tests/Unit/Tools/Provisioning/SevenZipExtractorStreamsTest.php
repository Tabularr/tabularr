<?php

declare(strict_types=1);

namespace Tests\Unit\Tools\Provisioning;

use App\Core\Logging\LoggerInterface;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\PhpCliCommand;
use App\Tools\Provisioning\SevenZipExtractor;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\Process\StderrFlood;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolAvailabilityFactory;

/**
 * {@see SevenZipExtractor} returns from a 7-Zip that fills stderr before it closes stdout.
 *
 * A corrupt archive makes 7-Zip print an error per entry on stderr. 300 damaged entries
 * print 10 KB, which is past the 4 KB Windows pipe buffer, and reading stdout to EOF
 * before stderr then parks the install for good.
 */
#[Group('slow')]
final class SevenZipExtractorStreamsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testExtractionReturnsForASevenZipThatFillsStderrFirst(): void
    {
        $root = $this->createTemporaryDirectory('sevenzip-streams');
        $sevenZip = StderrFlood::asExecutable($root, StderrFlood::script($root, ''));
        file_put_contents($root . '/payload.7z', 'not read by the stand-in');

        $supervisor = new CommandRunner(
            new \App\Core\Utils\SystemMonotonicClock(),
            self::createStub(LoggerInterface::class),
            ToolAvailabilityFactory::configured(),
            TempPathProviderFactory::under($root . '/outer', 'outer'),
            new \Tests\Support\Process\NoCommandDeadline(),
        );

        $report = StderrFlood::supervise($supervisor, $root, strtr(<<<'PHP'
            $result = (new \App\Tools\Provisioning\SevenZipExtractor(__BINARY__))
                ->extract(__ROOT__ . '/payload.7z', __ROOT__ . '/out');
            $report = ['returned' => true, 'success' => $result->isSuccess(), 'message' => $result->getMessage()];
            PHP, [
            '__BINARY__' => var_export($sevenZip, true),
            '__ROOT__' => var_export($root, true),
        ]));

        self::assertFileExists(StderrFlood::ranMarker($root), 'the 7-Zip stand-in never ran');
        self::assertTrue($report['returned'] ?? false);
        self::assertTrue($report['success'] ?? false, var_export($report, true));
    }

    /**
     * A failing 7-Zip's own diagnosis still reaches the failure message.
     *
     * 7-Zip runs with `-bso0`, so its errors are the only text it prints, and they are the
     * part of the failure that says which entry was damaged.
     */
    public function testAFailingSevenZipsDiagnosisReachesTheMessage(): void
    {
        $root = $this->createTemporaryDirectory('sevenzip-diagnosis');
        $script = $root . '/fail.php';
        file_put_contents($script, '<?php' . "\n"
            . 'fwrite(STDERR, "ERROR: CRC Failed : src\\\\f10.bin\n");' . "\n"
            . 'exit(2);' . "\n");
        $sevenZip = StderrFlood::asExecutable($root, $script);
        file_put_contents($root . '/payload.7z', 'not read by the stand-in');

        $result = (new SevenZipExtractor($sevenZip))->extract($root . '/payload.7z', $root . '/out');

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('7-Zip exit 2', $result->getMessage());
        self::assertStringContainsString('ERROR: CRC Failed : src\\f10.bin', $result->getMessage());
    }

    /**
     * A compressed tar is two archives to 7-Zip, so the extractor unpacks the tar beside the download
     * first, then the tar into the destination, and deletes the tar, as the speech language model's
     * `.tar.bz2` needs on Windows.
     */
    public function testACompressedTarIsUnpackedInTwoPassesAndTheTarIsDeleted(): void
    {
        $root = $this->createTemporaryDirectory('sevenzip-two-passes');
        $script = $root . '/two.php';
        file_put_contents($script, '<?php' . "\n"
            . '$archive = $argv[2]; $out = substr($argv[3], 2);' . "\n"
            . 'file_put_contents(' . var_export($root . '/calls.log', true) . ', basename($archive) . "\n", FILE_APPEND);' . "\n"
            . 'if (!is_dir($out)) { mkdir($out, 0777, true); }' . "\n"
            . 'if (str_ends_with($archive, ".bz2")) { file_put_contents($out . "/" . basename($archive, ".bz2"), "tar"); exit(0); }' . "\n"
            . 'file_put_contents($out . "/program.txt", "unpacked from " . basename($archive)); exit(0);' . "\n");
        $sevenZip = self::withArguments($root, $script);
        mkdir($root . '/download');
        file_put_contents($root . '/download/model.tar.bz2', 'not read by the stand-in');

        $result = (new SevenZipExtractor($sevenZip))->extract($root . '/download/model.tar.bz2', $root . '/out');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame("model.tar.bz2\nmodel.tar\n", (string) file_get_contents($root . '/calls.log'));
        self::assertSame('unpacked from model.tar', (string) file_get_contents($root . '/out/program.txt'));
        self::assertFileDoesNotExist($root . '/download/model.tar');
    }

    /** A program that runs `$script` with PHP and passes it every argument it was given. */
    private static function withArguments(string $directory, string $script): string
    {
        $command = CommandLine::fromPrefix(PhpCliCommand::prefix())->with($script)->render();
        if (DIRECTORY_SEPARATOR === '\\') {
            file_put_contents($directory . '/7za.cmd', '@' . $command . " %*\r\n");

            return $directory . '/7za.cmd';
        }
        file_put_contents($directory . '/7za.sh', "#!/bin/sh\nexec " . $command . ' "$@"' . "\n");
        chmod($directory . '/7za.sh', 0o755);

        return $directory . '/7za.sh';
    }
}

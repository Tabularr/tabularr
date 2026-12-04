<?php

declare(strict_types=1);

namespace Tests\Unit\Tools\Provisioning;

use App\Core\Logging\LoggerInterface;
use App\Core\Process\CommandRunner;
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
}

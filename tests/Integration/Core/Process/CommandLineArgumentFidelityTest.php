<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Process;

use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\PhpCliCommand;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolAvailabilityFactory;

/**
 * Proves that a media path reaches a real child process byte for byte, for the
 * filenames that PHP's `escapeshellarg()` destroys on Windows.
 *
 * This has to spawn actual processes. The bug it guards lives entirely below the process
 * boundary: a unit test asserting the argv array would have passed the whole time the app
 * was broken, because the array was always right. It was the *rendering* of it into a
 * shell string that deleted characters. Only a child reporting back what it actually
 * received can tell the two apart.
 *
 * The filenames are the real ones from the report: `Airplane!.srt` and `Movie 100%.mkv`.
 * Measured on Windows before the fix:
 *
 * ```
 * escapeshellarg('C:\media\Airplane!.srt') → "C:\media\Airplane.srt"
 * ```
 *
 * so subcleaner, ffmpeg, mkvmerge and mediainfo were each handed a path that does not
 * exist. Every one of them answered "file not found", the batch loop logged it and moved
 * on, and the run reported success with a few files quietly skipped.
 *
 * {@see testTheOldApproachStillFailsOnWindows} is the control. Without it this file could
 * pass on a platform where nothing was ever broken and read as proof that something was
 * fixed; it asserts that the mangling is still real, so a green run here means the argv
 * path avoided a hazard that is demonstrably present rather than absent.
 */
final class CommandLineArgumentFidelityTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir;
    private string $echoScript;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = $this->createTemporaryDirectory('argv-fidelity');

        // Reports each argument it was given and whether that path exists, one per line.
        // Written rather than fixtured so the assertion and the child stay in one file.
        $this->echoScript = $this->dir . '/echo-args.php';
        file_put_contents($this->echoScript, <<<'PHP'
            <?php
            foreach (array_slice($argv, 1) as $arg) {
                echo $arg, "\t", (file_exists($arg) ? 'EXISTS' : 'MISSING'), "\n";
            }
            PHP);
    }

    protected function tearDown(): void
    {
        foreach ((array) glob($this->dir . '/*') as $file) {
            @unlink((string) $file);
        }

        parent::tearDown();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function hostileFilenames(): array
    {
        return [
            // The two from the report. `!` is delayed expansion and `%` is variable
            // expansion to cmd.exe, which is why escapeshellarg() deletes both.
            'bang'            => ['Airplane!.srt'],
            'percent'         => ['Movie 100%.mkv'],
            // A percent pair that cmd.exe would expand rather than merely mangle.
            'percent pair'    => ['Movie %PATH% Special.mkv'],
            // Everything else this library's filenames are already known to carry.
            'brackets, space' => ['A B [1080p] & $x.mkv'],
            'quote-ish'       => ["Rock 'n' Roll.mkv"],
        ];
    }

    #[DataProvider('hostileFilenames')]
    public function testChildReceivesThePathExactlyAndCanOpenIt(string $filename): void
    {
        $path = $this->dir . DIRECTORY_SEPARATOR . $filename;
        self::assertNotFalse(file_put_contents($path, 'x'), 'could not create the fixture file');

        $logger = new SpyLogger();
        $runner = new CommandRunner(new \App\Core\Utils\SystemMonotonicClock(), $logger, ToolAvailabilityFactory::configured(), TempPathProviderFactory::under($this->createTemporaryDirectory('temp-provider')), new \Tests\Support\Process\NoCommandDeadline());

        $command = CommandLine::fromPrefix(PhpCliCommand::prefix())
            ->with($this->echoScript, $path);

        $result = $runner->run($command)->log(new ResultHandler($logger), __METHOD__);

        self::assertTrue($result->isSuccess(), 'child exited non-zero: ' . $runner->output());
        self::assertSame(
            $path . "\tEXISTS",
            trim($runner->output()),
            'the child did not receive the path byte-for-byte',
        );
    }

    /**
     * Several arguments at once, including ones that look like options.
     *
     * Argument *boundaries* are the other half of the contract: a builder that got the
     * quoting right but the splitting wrong produces a child that opens the wrong file
     * with no error anywhere. `--file=<path>` is one argument, not two, and is exactly
     * the shape `SrtFile` hands the subcleaner.
     */
    public function testArgumentBoundariesSurvive(): void
    {
        $path = $this->dir . DIRECTORY_SEPARATOR . 'Airplane! 100% [1080p].mkv';
        self::assertNotFalse(file_put_contents($path, 'x'));

        $logger = new SpyLogger();
        $runner = new CommandRunner(new \App\Core\Utils\SystemMonotonicClock(), $logger, ToolAvailabilityFactory::configured(), TempPathProviderFactory::under($this->createTemporaryDirectory('temp-provider')), new \Tests\Support\Process\NoCommandDeadline());
        $command = CommandLine::fromPrefix(PhpCliCommand::prefix())
            ->with($this->echoScript, '--run=clean-subtitle-files', '--file=' . $path, '-i', $path);

        $runner->run($command)->log(new ResultHandler($logger), __METHOD__);

        self::assertSame(
            [
                "--run=clean-subtitle-files\tMISSING",
                "--file=" . $path . "\tMISSING",   // one argument; the `--file=` prefix is not a path
                "-i\tMISSING",
                $path . "\tEXISTS",
            ],
            explode("\n", trim(str_replace("\r\n", "\n", $runner->output()))),
        );
    }

    /**
     * The control: `escapeshellarg()` really does still destroy these names on Windows.
     *
     * Without this, every assertion above would pass just as happily on a platform where
     * the hazard never existed. A green suite proving nothing. This pins the hazard
     * itself, so the tests above mean "argv avoided a real problem" rather than "no
     * problem was present". It also fails loudly if a future PHP changes the behavior,
     * at which point the comments throughout this change need revisiting.
     */
    public function testTheOldApproachStillFailsOnWindows(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            self::markTestSkipped('escapeshellarg() mangles `%` and `!` on Windows only.');
        }

        self::assertSame('"C:\media\Airplane .srt"', escapeshellarg('C:\media\Airplane!.srt'));
        self::assertSame('"Movie 100 .mkv"', escapeshellarg('Movie 100%.mkv'));

        // And the same path through CommandLine keeps both characters.
        self::assertSame('C:\media\Airplane!.srt', CommandLine::quoteFor('C:\media\Airplane!.srt', windows: true));
        self::assertSame('"Movie 100%.mkv"', CommandLine::quoteFor('Movie 100%.mkv', windows: true));
    }
}

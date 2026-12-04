<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Process\NoCommandDeadline;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolAvailabilityFactory;

/**
 * What a tool said reaches the failure message and the log.
 *
 * A stand-in program named `mkvmerge` or `ffmpeg` prints the lines it is given and exits
 * with the code it is given, so the runner sees a real process under a tool's name without
 * MKVToolNix or FFmpeg installed.
 */
final class CommandRunnerToolOutputTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $binDir = '';

    protected function setUp(): void
    {
        $this->binDir = $this->createTemporaryDirectory('tool-output');
        file_put_contents(
            $this->binDir . '/fake-tool.php',
            '<?php if (($argv[1] ?? "") === "--version") { echo "v1\n"; exit(0); }'
            . ' fwrite(STDERR, (string) base64_decode($argv[2] ?? "")); exit((int) ($argv[1] ?? 0));',
        );
    }

    /** @return array{CommandRunner, SpyLogger} */
    private function runnerFor(string $tool): array
    {
        $logger = new SpyLogger();
        $runner = new CommandRunner(
            new \App\Core\Utils\SystemMonotonicClock(),
            $logger,
            ToolAvailabilityFactory::configured([$tool => $this->fakeTool($tool)]),
            TempPathProviderFactory::under($this->createTemporaryDirectory('temp-provider')),
            new NoCommandDeadline(),
        );

        return [$runner, $logger];
    }

    private function fakeTool(string $name): string
    {
        $script = $this->binDir . '/fake-tool.php';
        if (DIRECTORY_SEPARATOR === '\\') {
            $path = $this->binDir . '/' . $name . '.cmd';
            file_put_contents($path, '@"' . PHP_BINARY . '" "' . $script . '" %*' . "\r\n@exit /b %ERRORLEVEL%\r\n");

            return $path;
        }
        $path = $this->binDir . '/' . $name;
        file_put_contents($path, "#!/bin/sh\nexec '" . PHP_BINARY . "' '" . $script . "' \"\$@\"\n");
        chmod($path, 0755);

        return $path;
    }

    /** @return Result<null> */
    private function runTool(string $tool, int $exitCode, string $output): Result
    {
        [$runner] = $this->runnerFor($tool);

        return $runner->run(CommandLine::create($this->fakeTool($tool))->with((string) $exitCode, base64_encode($output)));
    }

    /** MKVToolNix exits with 1 after a run that wrote its output with warnings. */
    public function testAnMkvToolNixWarningExitIsASuccessAndItsWarningsAreLogged(): void
    {
        [$runner, $logger] = $this->runnerFor('mkvmerge');

        $result = $runner->run(CommandLine::create($this->fakeTool('mkvmerge'))->with('1', base64_encode(
            "Progress: 100%\nWarning: The start timestamp is smaller than that of the previous entry.\n",
        )));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(
            ['mkvmerge finished with warnings: Warning: The start timestamp is smaller than that of the previous entry.'],
            $logger->messagesAt(LogLevel::Notice),
        );
    }

    /** The same exit code from a tool outside MKVToolNix is a failure. */
    public function testExitCodeOneFromFfmpegIsAFailure(): void
    {
        $result = $this->runTool('ffmpeg', 1, "Input #0, matroska\nInvalid data found when processing input\n");

        self::assertTrue($result->isCommandFailure());
        self::assertSame('ffmpeg failed with exit code 1: Invalid data found when processing input', $result->getMessage());
    }

    /** MKVToolNix's error exit carries the error, not the informational lines before it. */
    public function testAnMkvToolNixErrorCarriesItsErrorLine(): void
    {
        $result = $this->runTool('mkvmerge', 2, "'in.mkv' track 0: Using the output module for the format 'HEVC'.\nError: The file 'in.mkv' could not be opened for reading.\n");

        self::assertTrue($result->isCommandFailure());
        self::assertSame("mkvmerge failed with exit code 2: Error: The file 'in.mkv' could not be opened for reading.", $result->getMessage());
    }

    /** mkvmerge's invalid UTF-8 warning still fails, because the subtitle it names is unreadable. */
    public function testTheInvalidUtf8WarningStillFails(): void
    {
        [$runner, $logger] = $this->runnerFor('mkvmerge');
        $message = 'This text subtitle track contains invalid 8-bit characters outside valid multi-byte UTF-8 sequences.';

        $result = $runner->run(CommandLine::create($this->fakeTool('mkvmerge'))->with('1', base64_encode('Warning: ' . $message . "\n")));

        self::assertTrue($result->isCommandFailure());
        self::assertSame($message, $result->getMessage());
        self::assertSame([], $logger->messagesAt(LogLevel::Info));
    }
}

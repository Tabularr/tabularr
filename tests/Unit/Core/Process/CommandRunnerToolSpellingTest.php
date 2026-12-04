<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\WindowsLongPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Process\NoCommandDeadline;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolAvailabilityFactory;

/**
 * A media tool receives a share path past MAX_PATH in the spelling it opens, through every
 * way the runner spawns, while the logged command keeps the stored spelling.
 *
 * A stand-in program named `ffmpeg` prints the arguments it received as JSON.
 */
final class CommandRunnerToolSpellingTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string SHARE_DIR = '//nas/media/Series/Show (2020)/Season 01/';

    public function testEachSpawnHandsTheToolItsOwnSpellingAndLogsTheStoredOne(): void
    {
        $long = self::SHARE_DIR . str_repeat('n', 300 - strlen(self::SHARE_DIR)) . '.mkv';
        $expected = WindowsLongPath::forToolArgument($long);
        $ffmpeg = $this->fakeFfmpeg();
        $logger = new SpyLogger();
        $runner = new CommandRunner(
            new \App\Core\Utils\SystemMonotonicClock(),
            $logger,
            ToolAvailabilityFactory::configured(['ffmpeg' => $ffmpeg]),
            TempPathProviderFactory::under($this->createTemporaryDirectory('tool-spelling-temp')),
            new NoCommandDeadline(),
        );
        $command = CommandLine::create($ffmpeg)->with('-i', $long);

        $spawns = [
            'run' => static fn() => $runner->run($command),
            'runWithTimeout' => static fn() => $runner->runWithTimeout($command, 60),
        ];
        foreach ($spawns as $name => $spawn) {
            self::assertTrue($spawn()->isSuccess(), $name . ': ' . $runner->output());
            $received = (array) json_decode(trim($runner->output()), true);
            self::assertSame(['-i', $expected], array_slice($received, -2), $name);
            self::assertSame('-format_whitelist', $received[0] ?? null, $name . ' names the formats it may read.');
            self::assertStringContainsString($long, $runner->command(), $name . ' keeps the stored spelling.');
        }
    }

    private function fakeFfmpeg(): string
    {
        $dir = $this->createTemporaryDirectory('tool-spelling');
        $script = $dir . '/echo-args.php';
        file_put_contents($script, '<?php echo json_encode(array_slice($argv, 1)), "\n";');
        if (DIRECTORY_SEPARATOR === '\\') {
            $path = $dir . '/ffmpeg.cmd';
            file_put_contents($path, '@"' . PHP_BINARY . '" "' . $script . '" %*' . "\r\n@exit /b %ERRORLEVEL%\r\n");

            return $path;
        }
        $path = $dir . '/ffmpeg';
        file_put_contents($path, "#!/bin/sh\nexec '" . PHP_BINARY . "' '" . $script . "' \"\$@\"\n");
        chmod($path, 0755);

        return $path;
    }
}

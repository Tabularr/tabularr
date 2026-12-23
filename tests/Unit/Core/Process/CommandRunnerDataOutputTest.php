<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\SystemMonotonicClock;
use App\MediaProcessing\Subtitles\Speech\SpeechAudioTrack;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileCommand;
use App\MediaProcessing\Subtitles\Waveform\WaveformCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Process\NoCommandDeadline;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolAvailabilityFactory;

/**
 * A command whose stdout is data never writes that stdout into a log, whichever entry point of
 * {@see CommandRunner} runs it and however it ends. The log keeps the command, how it ended, how
 * many bytes it wrote, and its stderr.
 *
 * The stand-in program writes the bytes it finds in a file beside it, so a real process is read.
 */
final class CommandRunnerDataOutputTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string MARK = 'RAW-SOUND';

    private string $folder = '';
    private SpyLogger $logger;

    protected function setUp(): void
    {
        $this->folder = $this->createTemporaryDirectory('data-output');
        $this->logger = new SpyLogger();
    }

    /** @return iterable<string, array{string}> */
    public static function entryPoints(): iterable
    {
        yield 'run' => ['run'];
        yield 'run with a time limit' => ['limited'];
        yield 'runWithTimeout' => ['timeout'];
        yield 'runWatched' => ['watched'];
    }

    #[DataProvider('entryPoints')]
    public function testTheLogNamesTheBytesAndKeepsStderrWithoutTheData(string $entryPoint): void
    {
        $data = str_repeat("\x00" . self::MARK . "\xFF\r\n", 5000);
        $runner = $this->runner();

        $ran = $this->start($runner, $entryPoint, $this->command($data, 'frame stats on stderr', 0)->with('-f', 'f32le', 'pipe:1'));

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertStringContainsString(self::MARK, $runner->stdout(), 'The caller still reads the data.');
        $log = $this->log();
        self::assertStringNotContainsString(self::MARK, $log);
        self::assertStringContainsString('pipe:1', $log, 'The command is in the log.');
        self::assertStringContainsString(
            'FFmpeg ended with exit code 0 after it wrote ' . strlen($data) . ' bytes of data to its output, which the log leaves out.',
            $log,
        );
        self::assertStringContainsString('frame stats on stderr', $log);
    }

    /** A failed read keeps its error, in the log and in the message a person is shown. */
    #[DataProvider('entryPoints')]
    public function testAFailureQuotesStderrAndNeverTheData(string $entryPoint): void
    {
        $runner = $this->runner();

        $ran = $this->start($runner, $entryPoint, $this->command('error ' . self::MARK, "Invalid data found when processing input\n", 1)->with('-f', 'srt', 'pipe:1'));

        self::assertTrue($ran->isFailure());
        self::assertSame('ffmpeg failed with exit code 1: Invalid data found when processing input', $ran->getMessage());
        self::assertStringNotContainsString(self::MARK, $this->log());
    }

    /** A program the app knows nothing about, as a script task runs one, is judged by its bytes. */
    #[DataProvider('entryPoints')]
    public function testBytesThatAreNotTextStayOutForAnyProgram(string $entryPoint): void
    {
        $runner = $this->runner();

        $ran = $this->start($runner, $entryPoint, $this->command("\x89P\x00\x01" . self::MARK, 'said on stderr', 3, 'my-tool'));

        self::assertTrue($ran->isFailure());
        self::assertStringEndsWith('failed with exit code 3: said on stderr', $ran->getMessage());
        self::assertStringNotContainsString(self::MARK, $this->log());
        self::assertStringContainsString('ended with exit code 3 after it wrote 13 bytes of data', $this->log());
    }

    /** A command ended for writing too much quotes the start of its output, which is data as well. */
    #[TestWith(['limited'])]
    #[TestWith(['timeout'])]
    public function testACommandEndedForWritingTooMuchKeepsItsDataOut(string $entryPoint): void
    {
        $runner = $this->runner();

        $ran = $this->start($runner, $entryPoint, $this->command(str_repeat("\x89P\x00\x01" . self::MARK, 1000), '', 0, 'my-tool'), 1000);

        self::assertTrue($ran->isFailure());
        self::assertStringNotContainsString(self::MARK, $this->log());
    }

    /** Tesseract prints the text of a subtitle's pictures, so a read that fails partway quotes none of it. */
    #[DataProvider('entryPoints')]
    public function testTheTextReadFromASubtitlesPicturesStaysOut(string $entryPoint): void
    {
        $runner = $this->runner();

        $ran = $this->start($runner, $entryPoint, $this->command('He said an error ' . self::MARK, 'Error, could not read 012.pgm', 1, 'tesseract')->with('stdout', '-l', 'eng'));

        self::assertTrue($ran->isFailure());
        self::assertSame('tesseract failed with exit code 1: Error, could not read 012.pgm', $ran->getMessage());
        self::assertStringNotContainsString(self::MARK, $this->log());
    }

    /** A script task's program that rings the bell, or writes UTF-16 as some of Windows' own do, keeps its words. */
    #[DataProvider('entryPoints')]
    public function testTextWithAControlCharacterOrInUtf16KeepsItsWords(string $entryPoint): void
    {
        $belled = $this->start($this->runner(), $entryPoint, $this->command("Copied 3 files.\x07\nThe disk is full, error 112.\n", '', 1, 'my-tool'));
        self::assertTrue($belled->isFailure());
        self::assertStringContainsString('The disk is full, error 112.', $belled->getMessage());

        $wide = mb_convert_encoding("There is no distribution with the supplied name.\r\nError code: 4\r\n", 'UTF-16LE', 'UTF-8');
        $ran = $this->start($this->runner(), $entryPoint, $this->command($wide, '', 1, 'my-tool'));
        self::assertTrue($ran->isFailure());
        self::assertStringEndsWith("failed with exit code 1: Error code: 4", $ran->getMessage());
        self::assertStringContainsString('There is no distribution with the supplied name.', $this->log());
        self::assertStringNotContainsString('bytes of data', $this->log());
    }

    #[DataProvider('entryPoints')]
    public function testTextIsLoggedInFull(string $entryPoint): void
    {
        $runner = $this->runner();

        $ran = $this->start($runner, $entryPoint, $this->command('a report in words', 'and its stderr', 0)->with('-f', 'null', '-'));

        self::assertTrue($ran->isSuccess());
        self::assertStringContainsString('a report in words', $this->log());
        self::assertStringContainsString('and its stderr', $this->log());
    }

    /** The two reads of a video's sound, with the commands the app builds for them. */
    public function testTheWaveformAndTheSpeechProfileKeepTheirSoundOut(): void
    {
        $track = SpeechAudioTrack::fromFfprobeStream(['channels' => 2, 'tags' => ['language' => 'eng']], 0, new \App\Core\Utils\LanguageUtils());
        foreach ([WaveformCommand::build(...), SpeechProfileCommand::build(...)] as $build) {
            $this->logger = new SpyLogger();
            $command = $build($this->command(self::MARK, '', 0), 'film.mkv', $track, 0.0);

            $ran = $this->runner()->runWatched($command, null, static function (): void {}, static fn(): bool => false);

            self::assertTrue($ran->isSuccess());
            self::assertStringNotContainsString(self::MARK, $this->log());
            self::assertStringContainsString('after it wrote 9 bytes of data', $this->log());
        }
    }

    private function runner(): CommandRunner
    {
        return new CommandRunner(
            new SystemMonotonicClock(),
            $this->logger,
            ToolAvailabilityFactory::configured(['ffmpeg' => $this->program('ffmpeg'), 'tesseract' => $this->program('tesseract')]),
            TempPathProviderFactory::under($this->createTemporaryDirectory('data-output-temp')),
            new NoCommandDeadline(),
        );
    }

    /** @return Result<null> */
    private function start(CommandRunner $runner, string $entryPoint, CommandLine $command, int $maxOutputBytes = 1_000_000): Result
    {
        return match ($entryPoint) {
            'run' => $runner->run($command),
            'limited' => $runner->run($command, timeoutSeconds: 30, maxOutputBytes: $maxOutputBytes),
            'timeout' => $runner->runWithTimeout($command, 30, maxOutputBytes: $maxOutputBytes),
            'watched' => $runner->runWatched($command, 30, static function (): void {}, static fn(): bool => false),
            default => self::fail('No such entry point.'),
        };
    }

    private function command(string $stdout, string $stderr, int $exitCode, string $program = 'ffmpeg'): CommandLine
    {
        file_put_contents($this->folder . '/stdout.bin', $stdout);
        file_put_contents($this->folder . '/stderr.txt', $stderr);
        file_put_contents($this->folder . '/exit.txt', (string) $exitCode);

        return CommandLine::create($this->program($program));
    }

    private function program(string $name): string
    {
        $script = $this->folder . '/write.php';
        file_put_contents($script, '<?php if (($argv[1] ?? "") === "-version") { echo "ffmpeg version 8"; exit(0); }'
            . ' fwrite(STDOUT, file_get_contents(__DIR__ . "/stdout.bin")); fwrite(STDERR, file_get_contents(__DIR__ . "/stderr.txt"));'
            . ' exit((int) file_get_contents(__DIR__ . "/exit.txt"));');
        if (DIRECTORY_SEPARATOR === '\\') {
            $path = $this->folder . '/' . $name . '.cmd';
            file_put_contents($path, '@"' . PHP_BINARY . '" "' . $script . '" %*' . "\r\n@exit /b %ERRORLEVEL%\r\n");

            return $path;
        }
        $path = $this->folder . '/' . $name;
        file_put_contents($path, "#!/bin/sh\nexec '" . PHP_BINARY . "' '" . $script . "' \"\$@\"\n");
        chmod($path, 0755);

        return $path;
    }

    private function log(): string
    {
        return implode("\n", array_map(
            static fn(string|array $message): string => is_array($message) ? implode(' ', array_map('strval', $message)) : $message,
            $this->logger->messagesAt(LogLevel::Debug),
        ));
    }
}

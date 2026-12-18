<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Models\LogLevel;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolInputFormats;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\ToolProgressDetail;
use App\Core\Process\WindowsLongPath;
use App\MediaProcessing\Pipeline\Services\FfmpegStreamMap;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Process\NoCommandDeadline;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolAvailabilityFactory;
use Tests\Support\ToolPaths;

/** A custom executable is treated as the tool its setting is for, whatever the file is named. */
final class WrapperScriptToolTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @return iterable<string, array{string}> */
    public static function wrapperNames(): iterable
    {
        foreach (['ffmpeg-nightly', 'my-ffmpeg', 'ffmpeg-in-docker', 'encoder', 'mkvmerge'] as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('wrapperNames')]
    public function testAWrapperOfAnyNameIsTheToolItsSettingIsFor(string $name): void
    {
        $wrapper = $this->wrapper($name, "exit 0\n", '@exit /b 0');
        $command = ToolPaths::configured(['ffmpeg' => $wrapper])->commandLine(ExternalTool::Ffmpeg);

        self::assertSame(realpath($wrapper), $command->program());
        self::assertSame(ExternalTool::Ffmpeg, $command->tool());
        self::assertSame(
            [realpath($wrapper), '-y', '-format_whitelist', ToolInputFormats::MEDIA . ',image2', '-i', 'a.mkv', 'b.mkv'],
            $command->with('-y')->withAll(['-i', 'a.mkv'])->withWhen(true, 'b.mkv')->spawnArgv(false),
        );
    }

    /** Each of the rebuilders starts over from the command it was given. */
    public function testACommandThatIsRebuiltStaysTheSameTool(): void
    {
        $command = CommandLine::forTool(ExternalTool::Ffmpeg, '/opt/encode.py')->with('-i', 'a.mkv', 'b.mkv');

        self::assertSame(['/opt/encode.py'], $command->withoutArguments()->argv());
        self::assertSame(ExternalTool::Ffmpeg, $command->withoutArguments()->tool());
        self::assertSame(ExternalTool::Ffmpeg, FfmpegStreamMap::withOutputOptions($command, ['-dn'])->tool());
    }

    public function testAWrapperReceivesTheSpellingOfALongPathOnWindows(): void
    {
        $long = '//nas/media/' . str_repeat('n', 300) . '.mkv';

        self::assertSame(
            ['C:/tools/extract.ps1', 'tracks', WindowsLongPath::forToolArgument($long, true), '2:' . WindowsLongPath::forToolArgument($long, true)],
            CommandLine::forTool(ExternalTool::MkvExtract, 'C:/tools/extract.ps1')->with('tracks', $long, '2:' . $long)->spawnArgv(true),
        );
    }

    public function testAWrapperReportsItsProgressInAJob(): void
    {
        self::assertNotNull(ToolProgressDetail::forCommand(CommandLine::forTool(ExternalTool::MkvMerge, '/opt/mux.py'), new SpyLogger(), jobId: 5));
    }

    /** MKVToolNix exits with 1 after a run that wrote its output with warnings. */
    public function testAWrapperOfMkvmergeThatFinishesWithWarningsIsASuccess(): void
    {
        $wrapper = $this->wrapper('mux', "echo 'Warning: a gap'; exit 1\n", "@echo Warning: a gap\r\n@exit /b 1");
        $logger = new SpyLogger();

        $result = $this->runner(['mkvmerge' => $wrapper], $logger)
            ->run(ToolPaths::configured(['mkvmerge' => $wrapper])->commandLine(ExternalTool::MkvMerge)->with('-o', 'out.mkv'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['mkvmerge finished with warnings: Warning: a gap'], $logger->messagesAt(LogLevel::Notice));
    }

    /** The runner supervises a command with a time limit on a path of its own. */
    public function testAWrapperOfFfmpegReceivesItsFormatsWithAndWithoutATimeLimit(): void
    {
        $wrapper = $this->wrapper('encode', 'echo "$@"' . "\n", '@echo %*');
        $runner = $this->runner(['ffmpeg' => $wrapper], new SpyLogger());
        $command = ToolPaths::configured(['ffmpeg' => $wrapper])->commandLine(ExternalTool::Ffmpeg)->with('-i', 'a.mkv');

        foreach ([static fn() => $runner->run($command), static fn() => $runner->runWithTimeout($command, 60)] as $spawn) {
            $result = $spawn();
            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertStringContainsString('-format_whitelist', $runner->output());
        }
    }

    /** @return iterable<string, array{string, ?ExternalTool}> */
    public static function programs(): iterable
    {
        yield 'a script' => ['/opt/bin/ffmpeg.sh', ExternalTool::Ffmpeg];
        yield 'a Python script' => ['C:\\tools\\mkvmerge.py', ExternalTool::MkvMerge];
        yield 'a version' => ['/usr/bin/ffmpeg-7.1', ExternalTool::Ffmpeg];
        yield 'a version and an extension' => ['D:\\ffprobe-n7.1.5.exe', ExternalTool::Ffprobe];
        yield 'a version with no separator' => ['/usr/bin/ffmpeg7', ExternalTool::Ffmpeg];
        yield 'a name of hyphenated words' => ['/data/tools/speech_language_model/bin/sherpa-onnx-vad', ExternalTool::SherpaVad];
        yield 'a name of hyphenated words with an extension' => ['C:\\tools\\sherpa-onnx-offline-language-identification.exe', ExternalTool::SherpaLanguageId];
        yield 'a snap' => ['/snap/bin/ffmpeg', ExternalTool::Ffmpeg];
        yield 'a folder with a space' => ['C:\\Program Files\\MediaInfo\\MediaInfo.exe', ExternalTool::MediaInfo];
        yield 'a line break in the folder' => ["/opt/a\nb/ffmpeg", ExternalTool::Ffmpeg];
        yield 'another program' => ['/usr/bin/ffmpeg2theora', null];
        yield 'a word after the name' => ['/opt/bin/ffmpeg-nightly', null];
        yield 'a word before the name' => ['/opt/bin/my-ffmpeg.py', null];
        yield 'a folder of the name' => ['/opt/ffmpeg/encode', null];
        yield 'a line break after the name' => ["/opt/ffmpeg\n/encode", null];
    }

    /** A command built without a setting has only its file name to go by. */
    #[DataProvider('programs')]
    public function testAProgramWithNoSettingIsKnownByItsFileName(string $program, ?ExternalTool $expected): void
    {
        self::assertSame($expected, CommandLine::create($program)->tool());
    }

    /** A command started from the raw path forgets which setting it came from. */
    public function testEveryToolCommandStartsFromTheResolver(): void
    {
        $source = dirname(__DIR__, 4) . '/src';
        $started = 0;
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS)) as $file) {
            self::assertInstanceOf(SplFileInfo::class, $file);
            $code = $file->getExtension() === 'php' ? (string) file_get_contents($file->getPathname()) : '';
            $started += substr_count($code, '->commandLine(ExternalTool::');
            self::assertDoesNotMatchRegularExpression(
                '/CommandLine::create\([^;\n]*->(?:path|program)\(/',
                $code,
                $file->getPathname() . ' starts a tool from its raw path. ' . ToolPathResolver::class . '::commandLine() keeps which tool it is.',
            );
        }
        self::assertGreaterThan(50, $started, 'The search found no command, so it proves nothing.');
    }

    /** @param array<string, string> $paths */
    private function runner(array $paths, SpyLogger $logger): CommandRunner
    {
        return new CommandRunner(
            new \App\Core\Utils\SystemMonotonicClock(),
            $logger,
            ToolAvailabilityFactory::configured($paths),
            TempPathProviderFactory::under($this->createTemporaryDirectory('wrapper-temp')),
            new NoCommandDeadline(),
        );
    }

    private function wrapper(string $name, string $posix, string $windows): string
    {
        $path = $this->createTemporaryDirectory('wrapper') . DIRECTORY_SEPARATOR . $name;
        if (DIRECTORY_SEPARATOR === '\\') {
            file_put_contents($path . '.cmd', $windows . "\r\n");

            return $path . '.cmd';
        }
        file_put_contents($path, "#!/bin/sh\n" . $posix);
        chmod($path, 0o755);

        return $path;
    }
}

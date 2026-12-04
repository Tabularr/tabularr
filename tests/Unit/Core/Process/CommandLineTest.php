<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\CommandLine;
use App\Core\Process\ToolInputFormats;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see CommandLine}. The argv builder, and the two quoting algorithms behind
 * {@see CommandLine::render()}.
 *
 * Both platforms are exercised from either one, via `quoteFor()`. That is the only way
 * they stay covered: production is Linux and the development host is Windows, so a test that let
 * the host decide would leave whichever half it is not running on completely untested.
 * and an unexercised quoting rule is invisible until something on the far side of a
 * process boundary mis-parses an argument.
 *
 * The end-to-end proof that a real child receives these paths intact is
 * {@see \Tests\Integration\Core\Process\CommandLineArgumentFidelityTest}; this file pins
 * the algorithm, that one pins the outcome.
 */
final class CommandLineTest extends TestCase
{
    //  building

    public function testArgvKeepsProgramFirstAndArgumentsInOrder(): void
    {
        $command = CommandLine::create('ffmpeg')->with('-i', 'in.mkv')->with('-c', 'copy', 'out.mkv');

        self::assertSame(['ffmpeg', '-i', 'in.mkv', '-c', 'copy', 'out.mkv'], $command->argv());
        self::assertSame('ffmpeg', $command->program());
    }

    public function testWithReturnsANewInstance(): void
    {
        $base = CommandLine::create('ffmpeg')->with('-i', 'in.mkv');
        $derived = $base->with('-f', 'matroska');

        self::assertSame(['ffmpeg', '-i', 'in.mkv'], $base->argv(), 'the original was mutated');
        self::assertSame(['ffmpeg', '-i', 'in.mkv', '-f', 'matroska'], $derived->argv());
    }

    public function testWithWhenAppendsOnlyWhenTheConditionHolds(): void
    {
        $base = CommandLine::create('ffmpeg')->with('-i', 'in.mkv');

        self::assertSame(['ffmpeg', '-i', 'in.mkv'], $base->withWhen(false, '-f', 'mp4')->argv());
        self::assertSame(['ffmpeg', '-i', 'in.mkv', '-f', 'mp4'], $base->withWhen(true, '-f', 'mp4')->argv());
    }

    public function testEmptyAppendsAreNoOps(): void
    {
        $base = CommandLine::create('ffmpeg');

        self::assertSame(['ffmpeg'], $base->withAll([])->argv());
        self::assertSame(['ffmpeg'], $base->with()->argv());
    }

    public function testFromPrefixCarriesAMultiTokenProgram(): void
    {
        // How FrankenPHP names a CLI run. See PhpCliCommand.
        $command = CommandLine::fromPrefix(['frankenphp', 'php-cli'])->with('bin/run.php');

        self::assertSame(['frankenphp', 'php-cli', 'bin/run.php'], $command->argv());
        self::assertSame('frankenphp', $command->program());
    }

    //  Windows quoting (CommandLineToArgvW)

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function windowsQuoting(): array
    {
        return [
            // The whole point: neither is quoted away, unlike escapeshellarg().
            'bang is left alone'        => ['C:\media\Airplane!.srt', 'C:\media\Airplane!.srt'],
            'percent is left alone'     => ['seg_%05d.ts', 'seg_%05d.ts'],
            'percent pair is literal'   => ['%PATH%', '%PATH%'],
            // Quoted only when a separator would otherwise split the argument.
            'space forces quotes'       => ['Movie 100%.mkv', '"Movie 100%.mkv"'],
            'tab forces quotes'         => ["a\tb", "\"a\tb\""],
            'empty is an empty pair'    => ['', '""'],
            // Backslashes are literal except before a quote; a trailing run must be
            // doubled or it escapes the closing quote and swallows the next argument.
            'plain backslashes'         => ['C:\Media\Season 1', '"C:\Media\Season 1"'],
            'trailing backslash'        => ['C:\Media\Season 1\\', '"C:\Media\Season 1\\\\"'],
            'embedded quote'            => ['say "hi"', '"say \"hi\""'],
            'backslash before a quote'  => ['a\\"b c', '"a\\\\\"b c"'],
            // Nothing to separate, nothing to quote.
            'bare token'                => ['-map', '-map'],
        ];
    }

    #[DataProvider('windowsQuoting')]
    public function testWindowsQuoting(string $argument, string $expected): void
    {
        self::assertSame($expected, CommandLine::quoteFor($argument, windows: true));
    }

    //  POSIX quoting

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function posixQuoting(): array
    {
        return [
            // Ordinary tokens stay bare so a logged command is readable and pasteable.
            'bare option'          => ['-map', '-map'],
            'bare value'           => ['0:a:1', '0:a:1'],
            'bare path'            => ['/mnt/media/a.mkv', '/mnt/media/a.mkv'],
            // `%` means nothing to sh, so it needs no quoting there.
            'percent is bare'      => ['seg_%05d.ts', 'seg_%05d.ts'],
            // Everything a shell would act on gets escapeshellarg's single quotes.
            'space'                => ['Movie 100%.mkv', "'Movie 100%.mkv'"],
            'bang'                 => ['Airplane!.srt', "'Airplane!.srt'"],
            'command substitution' => ['$(rm -rf /)', "'\$(rm -rf /)'"],
            'tilde is not bare'    => ['~/media', "'~/media'"],
            'single quote'         => ["Rock 'n' Roll", "'Rock '\\''n'\\'' Roll'"],
        ];
    }

    #[DataProvider('posixQuoting')]
    public function testPosixQuoting(string $argument, string $expected): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            // quotePosix() delegates to escapeshellarg(), whose output IS the Windows
            // form on a Windows host. There is no way to ask PHP for the POSIX one.
            // Skipping keeps this honest rather than asserting a rewritten expectation
            // that no longer describes what production does.
            self::markTestSkipped('escapeshellarg() is platform-native; POSIX output is unavailable here.');
        }

        self::assertSame($expected, CommandLine::quoteFor($argument, windows: false));
    }

    /**
     * The bare/quoted split is a rendering choice, so pin which side of it each token
     * lands on independently of `escapeshellarg()`'s output. This half runs everywhere.
     */
    #[DataProvider('posixQuoting')]
    public function testPosixLeavesOnlySafeTokensBare(string $argument, string $expected): void
    {
        self::assertSame(
            $argument === $expected,
            CommandLine::quoteFor($argument, windows: false) === $argument,
            'a token changed sides of the bare/quoted split',
        );
    }

    //  spawning a media tool past MAX_PATH

    private const string SHARE_DIR = '//nas/media/Series/Show (2020)/Season 01/';

    private static function longSharePath(): string
    {
        return self::SHARE_DIR . str_repeat('n', 300 - strlen(self::SHARE_DIR)) . '.mkv';
    }

    private static function toolSpelling(string $sharePath): string
    {
        return '\\\\?\\UNC\\' . str_replace('/', '\\', substr($sharePath, 2));
    }

    public function testAMediaToolGetsEachLongPathInTheSpellingItOpensOnWindows(): void
    {
        $long = self::longSharePath();
        $drive = 'D:/media/' . str_repeat('d', 280) . '.mkv';
        $command = CommandLine::create('C:\\Tools\\ffmpeg.exe')->with('-i', $long, '-c', 'copy', $drive, 'short.mkv');

        self::assertSame(
            ['C:\\Tools\\ffmpeg.exe', '-format_whitelist', ToolInputFormats::MEDIA . ',image2', '-i', self::toolSpelling($long), '-c', 'copy', '\\\\?\\' . str_replace('/', '\\', $drive), 'short.mkv'],
            $command->spawnArgv(true),
        );
        self::assertSame(array_slice($command->argv(), 1), array_slice($command->spawnArgv(false), 3), 'A POSIX host passes every argument as given.');
        self::assertSame(['C:\\Tools\\ffmpeg.exe', '-i', $long], CommandLine::create('C:\\Tools\\ffmpeg.exe')->with('-i', $long)->argv(), 'argv() keeps the stored spelling for the log.');
    }

    public function testAPathInPhpsLongSpellingReachesTheToolInItsOwn(): void
    {
        $long = self::longSharePath();
        $phpSpelling = '//./UNC/' . substr($long, 2);

        self::assertSame(
            ['mkvmerge', '-o', self::toolSpelling($long)],
            CommandLine::create('mkvmerge')->with('-o', $phpSpelling)->spawnArgv(true),
        );
    }

    public function testMkvextractHasThePathOfATrackTargetRewritten(): void
    {
        $long = self::longSharePath();

        self::assertSame(
            ['mkvextract', self::toolSpelling($long), 'tracks', '2:' . self::toolSpelling($long . '.srt'), '3:short.srt'],
            CommandLine::create('mkvextract')->with($long, 'tracks', '2:' . $long . '.srt', '3:short.srt')->spawnArgv(true),
        );
        self::assertSame(
            ['ffmpeg', '-map', '0:' . $long],
            CommandLine::create('ffmpeg')->with('-map', '0:' . $long)->spawnArgv(true),
            'Only mkvextract reads a track prefix in front of a path.',
        );
    }

    public function testAProgramThatIsNotAMediaToolGetsItsArgumentsAsGiven(): void
    {
        $long = self::longSharePath();
        $command = CommandLine::create('C:\\php\\php.exe')->with('bin/run.php', $long);

        self::assertSame($command->argv(), $command->spawnArgv(true), 'PHP opens no \\\\?\\UNC\\ path.');
    }

    //  rendering

    public function testRenderJoinsQuotedArguments(): void
    {
        $rendered = CommandLine::create('ffmpeg')->with('-i', 'A B.mkv', '-c', 'copy')->render();

        self::assertSame(
            DIRECTORY_SEPARATOR === '\\' ? 'ffmpeg -i "A B.mkv" -c copy' : "ffmpeg -i 'A B.mkv' -c copy",
            $rendered,
        );
    }
}

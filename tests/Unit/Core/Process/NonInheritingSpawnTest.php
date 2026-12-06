<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Config\AppDataRoot;
use App\Core\Process\NonInheritingSpawn;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Covers the two decisions inside the spawn script that fail silently.
 *
 * Neither is observable from the Result: a spawn whose environment was dropped succeeds
 * and starts a healthy child that resolves the wrong data root, and a spawn that took the
 * redirecting branch when it should not have succeeds too. It just quietly hands the
 * child a listening socket again. So the script text is asserted directly, rather than
 * inferred from a process that started.
 *
 * The spawn itself is exercised for real by
 * {@see \Tests\Integration\Core\Process\ListenSocketInheritanceTest}.
 */
final class NonInheritingSpawnTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string|false $originalDataDir = false;

    protected function setUp(): void
    {
        $this->originalDataDir = getenv(AppDataRoot::ENV_VAR);
        putenv(AppDataRoot::ENV_VAR . '=' . $this->createTemporaryDirectory('noninheriting-spawn'));
        AppDataRoot::resetForTests();
    }

    protected function tearDown(): void
    {
        putenv($this->originalDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->originalDataDir);
        AppDataRoot::resetForTests();
    }

    /**
     * A real log path must route through cmd.exe. This is the whole mechanism: PowerShell
     * inherited our handles, so anything it redirects itself is redirected with
     * `bInheritHandles = TRUE` and the socket comes along. cmd.exe is started by
     * ShellExecuteEx with no handles at all and opens the log on the far side.
     */
    public function testARealLogFileIsRedirectedByCmdOnTheFarSideOfTheBoundary(): void
    {
        $script = NonInheritingSpawn::buildScript('"C:\php\php.exe" -f "C:\app\bin\scheduler.php"', 'C:\logs\scheduler.log');

        self::assertStringContainsString("-FilePath 'cmd.exe'", $script);
        self::assertStringContainsString('> "!TABULARR_SPAWN_OUTPUT!" 2>&1', $script);
        self::assertStringContainsString('type "!TABULARR_SPAWN_OUTPUT!" >> "!TABULARR_SPAWN_LOG!"', $script);
        self::assertStringContainsString("\$env:TABULARR_SPAWN_LOG = 'C:\logs\scheduler.log'\n", $script);
        self::assertStringNotContainsString(
            '-RedirectStandard',
            $script,
            'Start-Process redirection flips .NET to UseShellExecute=false, which inherits every '
            . 'handle again — including the listening socket this class exists to withhold.',
        );
    }

    /**
     * `cmd.exe` expands `%NAME%` and drops a `^` in the command line it is started with, so the
     * program, its arguments, and the log path are in variables, and the line `cmd.exe` reads
     * holds only their names, which it expands after it has read the line.
     */
    public function testTheLineCmdReadsHoldsNoPartOfTheCommandOrTheLogPath(): void
    {
        $script = NonInheritingSpawn::buildScript('"C:\Médias 100%\php.exe" "C:\a^b\%TEMP%\worker.php" 7', 'C:\Médias 100%\%OS%\worker.log');

        self::assertStringContainsString(
            "-ArgumentList '/v:on /c \"\"!TABULARR_SPAWN_PROGRAM!\" !TABULARR_SPAWN_ARGUMENTS! > \"!TABULARR_SPAWN_OUTPUT!\" 2>&1"
            . ' & for /l %i in (1,1,60) do @(type "!TABULARR_SPAWN_OUTPUT!" >> "!TABULARR_SPAWN_LOG!" 2>nul && (del "!TABULARR_SPAWN_OUTPUT!" & exit)'
            . " & ping -n 2 127.0.0.1 >nul)\"'",
            $script,
        );
        self::assertStringContainsString("\$env:TABULARR_SPAWN_PROGRAM = 'C:\Médias 100%\php.exe'\n", $script);
        self::assertStringContainsString("\$env:TABULARR_SPAWN_ARGUMENTS = '\"C:\a^b\%TEMP%\worker.php\" 7'\n", $script);
        self::assertStringContainsString("\$env:TABULARR_SPAWN_LOG = 'C:\Médias 100%\%OS%\worker.log'\n", $script);
    }

    /**
     * Each spawn of the log form names a file of its own for the child's output, beside the
     * log and with backslashes only, so two children that share a log never write one file,
     * and `type` and `del` read no part of its path as a switch.
     */
    public function testEachSpawnOfTheLogFormWritesTheChildsOutputToAFileOfItsOwn(): void
    {
        $first = NonInheritingSpawn::outputFileFor('C:/data/runtime/setup-webhook-job.log');
        $second = NonInheritingSpawn::outputFileFor('C:/data/runtime/setup-webhook-job.log');

        $pattern = '/^C:\\\\data\\\\runtime\\\\setup-webhook-job\.log\.[0-9a-f]{16}\.part$/';
        self::assertMatchesRegularExpression($pattern, $first);
        self::assertMatchesRegularExpression($pattern, $second);
        self::assertNotSame($first, $second, 'Two spawns that share a log write their output to two files.');

        $script = NonInheritingSpawn::buildScript('"C:\php\php.exe" "C:\app\bin\setup-webhook-job.php" move a1 0', 'C:/data/runtime/setup-webhook-job.log');
        self::assertMatchesRegularExpression("/^\\\$env:TABULARR_SPAWN_OUTPUT = 'C:\\\\data\\\\runtime\\\\setup-webhook-job\.log\.[0-9a-f]{16}\.part'$/m", $script);
    }

    /**
     * `NUL` means there is nothing to capture, so the child is started directly and
     * `-PassThru` reports *its* pid rather than cmd's. HlsProcessSupervisor records that
     * pid in a lock file and later uses it to check liveness and to kill the transcode;
     * cmd's pid exits immediately and would leave ffmpeg unaddressable.
     */
    public function testANulLogStartsTheChildDirectlySoThePidIsTheChildsOwn(): void
    {
        $script = NonInheritingSpawn::buildScript('"C:\ffmpeg.exe" -i "in.mkv" "out.m3u8"', 'NUL');

        self::assertStringContainsString('-FilePath \'C:\ffmpeg.exe\'', $script);
        self::assertStringContainsString('-ArgumentList \'-i "in.mkv" "out.m3u8"\'', $script);
        self::assertStringNotContainsString(
            'cmd.exe',
            $script,
            'A NUL log has nothing to redirect, so the cmd.exe hop would only cost the real pid.',
        );
    }

    /**
     * ShellExecuteEx passes a NULL environment block, so the child inherits PowerShell's.
     * which makes assigning to `$env:` in the script the only hand-off route that survives
     * the boundary. Measured: WMI's Win32_Process.Create drops it instead, and the child
     * then re-resolves the data root to `<app>/data` and works against an empty database.
     */
    public function testEveryForwardedVariableIsSetOnPowerShellItself(): void
    {
        $script = NonInheritingSpawn::buildScript(
            '"C:\php\php.exe" -f "run.php"',
            'NUL',
            ['TABULARR_DATA_DIR' => 'C:/data', 'MERCURE_JWT' => 'a-token'],
        );

        self::assertStringContainsString("\$env:TABULARR_DATA_DIR = 'C:/data'\n", $script);
        self::assertStringContainsString("\$env:MERCURE_JWT = 'a-token'\n", $script);
    }

    /**
     * Single quotes are what stop PowerShell expanding a media filename. This library's
     * filenames carry `$`, `&`, `[`, `]` and quotes, and a double-quoted literal would let
     * PowerShell interpolate `$(…)` out of one. The same class of hole as
     * file-metadata-reaches-the-shell-unescaped.
     */
    public function testAValueContainingQuotesAndSigilsStaysLiteral(): void
    {
        $script = NonInheritingSpawn::buildScript('"C:\php\php.exe"', 'NUL', ['V' => "it's $(whoami) & `stuff`"]);

        self::assertStringContainsString("\$env:V = 'it''s \$(whoami) & `stuff`'\n", $script);
    }

    /**
     * `-ArgumentList` carries `[ValidateNotNullOrEmpty]`, so passing it an empty string
     * throws (measured on PowerShell 5.1). Meaning a command with no arguments would
     * spawn fine on the direct proc_open path and fail only under the hop, the kind of
     * branch-only breakage nothing else would surface. The parameter has to be omitted.
     */
    public function testACommandWithNoArgumentsOmitsTheArgumentListParameter(): void
    {
        $script = NonInheritingSpawn::buildScript('"C:\php\php.exe"', 'NUL');

        self::assertStringContainsString('-FilePath \'C:\php\php.exe\'', $script);
        self::assertStringNotContainsString(
            '-ArgumentList',
            $script,
            "Start-Process rejects -ArgumentList '' outright, so an argument-less command must not pass it.",
        );
    }

    /**
     * Values are single-quoted literals, but names interpolate into the script bare.
     * `$env:<name> = …`. So a name is PowerShell syntax, not data. Every current caller
     * uses compile-time constants; this pins the guard for the one that some day forwards
     * names out of config.
     */
    public function testAnEnvironmentNameThatWouldBeParsedAsPowerShellIsRefused(): void
    {
        $result = NonInheritingSpawn::spawn(
            '"C:\php\php.exe"',
            'NUL',
            ["X = 'y'; Remove-Item C:\\ -Recurse #" => 'value'],
        );

        self::assertTrue($result->isFailure(), 'A hostile environment NAME must never reach the script.');
        self::assertStringContainsString('environment variable', $result->getMessage());
    }

    /**
     *  The guard is anchored at BOTH ends, and the front one is the half that matters.
     *
     * `2FOO` and `PATH-EXT` are refused because a name has to be a name from its first
     * character. An unanchored pattern finds a legal-looking tail inside a hostile
     * string (`FOO` in `2FOO`, `EXT` in `PATH-EXT`) and reports a match, so the whole
     * name goes into the script as `$env:2FOO = …`, which is PowerShell and not data.
     * The existing hostile-name case cannot show this: it ends in `#`, so nothing
     * matches at any offset and the guard holds by accident.
     *
     * @return iterable<string, array{string}>
     */
    public static function namesThatAreNotNames(): iterable
    {
        yield 'starts with a digit' => ['2FOO'];
        yield 'carries a hyphen' => ['PATH-EXT'];
        yield 'a statement with a legal-looking tail' => ["x'; Remove-Item C:\\ -Recurse; \$y='TABULARR_DATA_DIR"];
        yield 'empty' => [''];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('namesThatAreNotNames')]
    public function testAnEnvironmentNameIsRefusedUnlessItIsANameFromEndToEnd(string $name): void
    {
        $result = NonInheritingSpawn::spawn('"C:\php\php.exe"', 'NUL', [$name => 'value']);

        self::assertTrue($result->isFailure(), 'a hostile environment NAME must never reach the script');
        self::assertStringContainsString('environment variable', $result->getMessage());
    }

    /** And a name that IS one from end to end is not refused by the guard. */
    public function testALegalEnvironmentNameIsNotRefused(): void
    {
        $script = NonInheritingSpawn::buildScript('"C:\php\php.exe"', 'NUL', ['TABULARR_DATA_DIR' => 'C:\app\data']);

        self::assertStringContainsString('$env:TABULARR_DATA_DIR', $script);
    }

    /**
     * Start-Process will not split a combined command line, and the executable is the only
     * token that needs parsing. A Windows path cannot contain a quote, so the arguments
     * are handed on exactly as the caller quoted them.
     *
     * @param array{0: string, 1: string} $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('commandLines')]
    public function testTheExecutableIsSplitFromItsArgumentsWithoutRequotingThem(string $command, array $expected): void
    {
        self::assertSame($expected, NonInheritingSpawn::splitCommandLine($command));
    }

    /** @return array<string, array{0: string, 1: array{0: string, 1: string}}> */
    public static function commandLines(): array
    {
        return [
            'quoted exe with a space in its path' => [
                '"C:\Program Files\php\php.exe" -f "script.php"',
                ['C:\Program Files\php\php.exe', '-f "script.php"'],
            ],
            'unquoted exe' => ['php.exe -f script.php', ['php.exe', '-f script.php']],
            'exe with no arguments' => ['"C:\php\php.exe"', ['C:\php\php.exe', '']],
            'quoted arguments are passed through untouched' => [
                '"C:\ffmpeg.exe" -i "A B [1080p] & more.mkv"',
                ['C:\ffmpeg.exe', '-i "A B [1080p] & more.mkv"'],
            ],
            // Start-Process takes the executable as a path, so a leading space would make
            // it the empty string and hand the whole real command line to -ArgumentList.
            'leading whitespace is not part of the executable' => [
                '   php.exe -f script.php',
                ['php.exe', '-f script.php'],
            ],
            // ...and the gap between the two is not part of the arguments either. A
            // -ArgumentList that starts with a space is a first argument of "".
            'a wide gap after the executable is not an argument' => [
                'php.exe    -f script.php',
                ['php.exe', '-f script.php'],
            ],
        ];
    }
}

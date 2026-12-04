<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use App\Core\Process\MacProcessPath;
use App\Core\Process\PhpCliCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Which program runs a `bin/*.php` child, per host.
 *
 * The case that matters is FrankenPHP. `PHP_BINARY` there is `frankenphp`, whose
 * arguments belong to Caddy, and every launcher used to hand it a script path. Measured
 * on Windows, a task worker died with `Error: unknown command "26011" for "frankenphp"`
 * while the launcher reported a successful spawn and the job stayed at `starting`
 * forever. The old guard was `PHP_BINARY !== '' ? PHP_BINARY : 'php'`, which is a
 * question about emptiness and cannot answer one about identity: on Linux `PHP_BINARY`
 * happens to come back empty under FrankenPHP, so production was saved by an accident
 * that does not hold on Windows.
 */
final class PhpCliCommandTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** A stand-in for an installed FrankenPHP runtime directory. */
    private string $bundleDir;

    protected function setUp(): void
    {
        $this->bundleDir = $this->createTemporaryDirectory('php-cli-bundle') . '/php-cli-bundle';
        if (!mkdir($this->bundleDir, 0777, true) && !is_dir($this->bundleDir)) {
            self::fail("Could not create temp dir: {$this->bundleDir}");
        }
    }

    protected function tearDown(): void
    {
        if (!isset($this->bundleDir)) {
            return;
        }
    }

    /** Create an empty file standing in for a binary, and return its path. */
    private function bundleFile(string $name): string
    {
        $path = $this->bundleDir . '/' . $name;
        file_put_contents($path, '');

        return $path;
    }

    /** @return list<array{string, list<string>, string}> */
    public static function binaries(): array
    {
        return [
            ['/usr/bin/php', ['/usr/bin/php'], 'a real CLI is used directly'],
            ['C:\\php\\php.exe', ['C:\\php\\php.exe'], 'Windows CLI, extension ignored'],
            ['C:\\php\\PHP.EXE', ['C:\\php\\PHP.EXE'], 'case is not significant'],
            ['C:\\php\\php-win.exe', ['C:\\php\\php-win.exe'], 'the windowless CLI counts too'],
            ['', ['php'], 'empty falls back to PATH — the pre-existing Linux behavior'],
            ['   ', ['php'], 'whitespace is empty'],
            [
                'C:\\Users\\Administrator\\.frankenphp\\frankenphp.exe',
                ['C:\\Users\\Administrator\\.frankenphp\\frankenphp.exe', 'php-cli'],
                'FrankenPHP needs its own CLI subcommand',
            ],
            ['/usr/local/bin/frankenphp', ['/usr/local/bin/frankenphp', 'php-cli'], 'same on POSIX'],
            ['/opt/weird/host-binary', ['php'], 'an unknown host falls back rather than guessing a subcommand'],
            ['/usr/bin/php8.2', ['/usr/bin/php8.2'], 'Debian-style versioned CLI is a real CLI'],
            ['/usr/bin/php8', ['/usr/bin/php8'], 'major-only version suffix too'],
            ['C:\\tools\\php83\\php83.exe', ['C:\\tools\\php83\\php83.exe'], 'undotted version suffix (Chocolatey shim style)'],
            ['/usr/sbin/php-fpm8.2', ['php'], 'php-fpm cannot run CLI scripts — fall back'],
            ['/usr/bin/php-cgi', ['php'], 'php-cgi is not a CLI — fall back'],
            ['/usr/bin/phpdbg', ['php'], 'phpdbg is not the CLI — fall back'],
        ];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('binaries')]
    public function testResolvesTheInterpreterForEachHost(string $binary, array $expected, string $why): void
    {
        // Answered as a POSIX host on purpose. Classification is OS-independent, but the
        // sibling-CLI rule below is not, and leaving the family to the running box would
        // make these rows depend on whether a php.exe happens to sit beside a path named
        // here. A test that passes or fails on the state of the developer's disk.
        self::assertSame($expected, PhpCliCommand::forBinary($binary, HostPlatform::Linux), $why);
    }

    /**
     * Every token is quoted the way the launcher's target parser reads it.
     *
     * Not `escapeshellarg()`: on Windows a launcher's string is handed to CreateProcess
     * through proc_open's `bypass_shell`, and escapeshellarg() quotes for cmd.exe. It
     * deletes `%` and `!` and does not double a trailing backslash, so an install under
     * `C:\Users\Bob!\…` produced a command that launched nothing. CommandLine::quote()
     * is the matching quoter; see its docblock.
     */
    public function testShellPrefixQuotesEveryTokenForItsTargetParser(): void
    {
        $prefix = PhpCliCommand::shellPrefix();

        self::assertNotSame('', $prefix);
        foreach (PhpCliCommand::prefix() as $token) {
            self::assertStringContainsString(CommandLine::quote($token), $prefix);
        }
    }

    /**
     * The script path must follow the prefix positionally. Never after `-f`.
     *
     * `frankenphp php-cli -f <script>` does not run the script: it reports "Failed to
     * open stream" and exits. `php <script>` and `frankenphp php-cli <script>` are the
     * one form both hosts accept. The prefix itself can never contain `-f`, so the
     * regression risk lives entirely in the call sites that append the script. This
     * scans them. The floor assertion keeps the gate from passing by scanning nothing.
     */
    public function testNoConsumerAppendsTheScriptWithDashF(): void
    {
        $root = dirname(__DIR__, 4);
        $consumers = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root . '/src', \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (!str_contains($source, 'PhpCliCommand::')) {
                continue;
            }
            $consumers[] = $file->getPathname();
            self::assertDoesNotMatchRegularExpression(
                '/(?:shellPrefix|prefix)\(\)\s*[.,]\s*[\'"][^\'"]*-f\b/',
                $source,
                basename($file->getPathname()) . ' appends -f after the interpreter prefix; the script must be positional.',
            );
        }

        self::assertGreaterThanOrEqual(5, count($consumers), 'the launcher consumers went missing — this gate is scanning nothing');
    }

    /** Whatever the host, there is always something to run. */
    public function testPrefixIsNeverEmpty(): void
    {
        self::assertNotSame([], PhpCliCommand::prefix());
        self::assertNotSame('', PhpCliCommand::prefix()[0]);
    }

    /**
     * The other half of the same bug: an EMPTY `PHP_BINARY` is not an answer either.
     *
     * FrankenPHP on Linux leaves it empty, so the bare-`php` fallback fired and the .deb
     *, which bundles FrankenPHP and deliberately installs no PHP. Answered every
     * background spawn with `sh: 1: php: not found`, leaving the job at `starting`
     * forever. The kernel knows what is running even when the SAPI will not say, so the
     * running executable is consulted and classified by the same rules.
     *
     * @param list<string> $expected
     */
    #[DataProvider('hosts')]
    public function testFallsBackToTheRunningExecutableWhenPhpBinaryIsEmpty(
        string $phpBinary,
        string $runningExecutable,
        array $expected,
        string $why,
    ): void {
        // 'Linux' for the same reason as the classification rows above.
        self::assertSame($expected, PhpCliCommand::forHost($phpBinary, $runningExecutable, HostPlatform::Linux), $why);
    }

    /** @return list<array{string, string, list<string>, string}> */
    public static function hosts(): array
    {
        return [
            [
                '',
                '/opt/tabularr/runtime/frankenphp/frankenphp',
                ['/opt/tabularr/runtime/frankenphp/frankenphp', 'php-cli'],
                'the .deb case: empty PHP_BINARY, and the kernel says frankenphp',
            ],
            [
                '',
                '/usr/bin/php8.2',
                ['/usr/bin/php8.2'],
                'a CLI host identifies itself the same way',
            ],
            [
                '',
                '/usr/sbin/php-fpm8.2',
                ['php'],
                'a host that cannot run CLI scripts still falls back rather than being named',
            ],
            [
                '',
                '',
                ['php'],
                'nothing to ask (every non-Linux host) keeps the pre-existing fallback',
            ],
            [
                '/usr/bin/php',
                '/opt/tabularr/runtime/frankenphp/frankenphp',
                ['/usr/bin/php'],
                'PHP_BINARY is the SAPI own claim and wins when it makes one',
            ],
            [
                '   ',
                '/usr/local/bin/frankenphp',
                ['/usr/local/bin/frankenphp', 'php-cli'],
                'whitespace is empty here too',
            ],
        ];
    }

    /**
     * The Windows bundle ships a real CLI beside frankenphp.exe, and it is used.
     *
     * Not a micro-optimization: measured 2026-08-22, `frankenphp php-cli` idles at 68 MB
     * of private memory against 9.8 MB for the php.exe in the same runtime folder, and
     * the scheduler pays that for the entire uptime of a server-mode install. The two
     * are the same build (PHP 8.5.9 ZTS, same php8ts.dll, same ext/, same PHPRC ini), so
     * the parity argument for php-cli does not apply to its own bundled sibling.
     */
    public function testPrefersARealCliShippedInsideTheFrankenPhpBundleOnWindows(): void
    {
        $host = $this->bundleFile('frankenphp.exe');
        $sibling = $this->bundleFile('php.exe');

        self::assertSame([$sibling], PhpCliCommand::forBinary($host, HostPlatform::Windows));
    }

    /**
     * PHP on Windows reports PHP_BINARY in the ANSI code page, with a `?` for each letter that
     * page cannot write, so in a program folder such as "Tabularr Médias Фильмы 東京 😀" it
     * names no file. The binary of the same name in the program folder's own runtime is the
     * one running, spelled in UTF-8 as every other path is, and every worker Tabularr starts
     * runs it. Without this, Library Statistics stayed at "starting" in such a folder.
     */
    public function testAWindowsBinaryReportedInTheAnsiCodePageIsFoundInTheProgramFolder(): void
    {
        $root = $this->createTemporaryDirectory('php-cli-root') . '/Tabularr Médias Фильмы 東京 😀 %TEMP%';
        mkdir($root . '/runtime/frankenphp', 0o777, true);
        file_put_contents($root . '/runtime/frankenphp/frankenphp.exe', '');
        file_put_contents($root . '/runtime/frankenphp/php.exe', '');
        $reported = 'C:\Program Files\Tabularr M' . "\xE9" . 'dias ?????? ?? ?? %TEMP%\runtime\frankenphp\frankenphp.exe';

        $binary = PhpCliCommand::readableBinary($reported, $root, HostPlatform::Windows);

        $windowsRoot = str_replace('/', '\\', $root);
        self::assertSame($windowsRoot . '\runtime\frankenphp\frankenphp.exe', $binary);
        if (PHP_OS_FAMILY === 'Windows') {
            // Only Windows reads a backslash as a separator, so only there is the sibling found.
            self::assertSame([$windowsRoot . '\runtime\frankenphp\php.exe'], PhpCliCommand::forBinary($binary, HostPlatform::Windows));
        }
    }

    /**
     * In a program folder whose letters the ANSI code page can write, such as "Tabularr Фильмы"
     * on a Windows set to Russian, PHP_BINARY holds those letters as that code page's bytes. PHP's
     * own file functions accept that spelling as well as UTF-8, so the reported path is a file to
     * them, but a worker's command line joins it to the worker script's path, which is UTF-8, and
     * the joined line names no file in either spelling. Library Statistics then stayed at
     * "starting". The binary comes back in UTF-8, whether it lies in the program folder or not.
     */
    public function testAWindowsBinaryWrittenInTheAnsiCodePageComesBackInUtf8(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('Only Windows writes PHP_BINARY in the ANSI code page.');
        }
        $ansi = sapi_windows_cp_get('ansi');
        $letter = '';
        $written = '';
        foreach (['é', 'Ф', '東', 'ü', 'ж'] as $candidate) {
            $bytes = sapi_windows_cp_conv(65001, $ansi, $candidate);
            if (is_string($bytes) && $bytes !== '?' && preg_match('//u', $bytes) !== 1 && sapi_windows_cp_conv($ansi, 65001, $bytes) === $candidate) {
                $letter = $candidate;
                $written = $bytes;
                break;
            }
        }
        if ($letter === '') {
            self::markTestSkipped('The ANSI code page ' . $ansi . ' writes none of the letters this test tries.');
        }

        $base = str_replace('/', '\\', $this->createTemporaryDirectory('php-cli-ansi'));
        $root = $base . '\Tabularr ' . $letter;
        mkdir($root . '\runtime\frankenphp', 0o777, true);
        file_put_contents($root . '\runtime\frankenphp\frankenphp.exe', '');
        $reported = $base . '\Tabularr ' . $written . '\runtime\frankenphp\frankenphp.exe';
        self::assertTrue(@is_file($reported), 'PHP reads the ANSI spelling as a file, which is what kept it before.');

        $inside = PhpCliCommand::readableBinary($reported, $root, HostPlatform::Windows);
        $outside = PhpCliCommand::readableBinary($reported, $base . '\elsewhere', HostPlatform::Windows);

        self::assertSame($root . '\runtime\frankenphp\frankenphp.exe', $inside);
        self::assertSame($root . '\runtime\frankenphp\frankenphp.exe', $outside, 'A binary outside the program folder is spelled in UTF-8 too.');
    }

    /**
     * A reported binary that is a file stays as it is, and so does one with no namesake in the
     * program folder's runtime, or one on a POSIX host, which reports its paths as they are.
     */
    public function testABinaryThatIsAFileOrHasNoNamesakeStaysAsReported(): void
    {
        $root = $this->createTemporaryDirectory('php-cli-root');
        mkdir($root . '/runtime/frankenphp', 0o777, true);
        file_put_contents($root . '/runtime/frankenphp/php.exe', '');
        $real = $this->bundleFile('php.exe');

        self::assertSame($real, PhpCliCommand::readableBinary($real, $root, HostPlatform::Windows));
        self::assertSame('C:\nowhere\frankenphp.exe', PhpCliCommand::readableBinary('C:\nowhere\frankenphp.exe', $root, HostPlatform::Windows));
        self::assertSame('/nowhere/php.exe', PhpCliCommand::readableBinary('/nowhere/php.exe', $root, HostPlatform::Linux));
        self::assertSame('', PhpCliCommand::readableBinary('', $root, HostPlatform::Windows));
    }

    /**
     * No sibling in the runtime folder means the answer is exactly what it was before.
     *
     * This is the whole safety case for the change: absence falls straight through to
     * `php-cli`, so a bundle that ships only the host binary. Every Linux package, and
     * any future Windows layout that drops the CLI. Cannot change shape.
     */
    public function testFallsBackToPhpCliWhenTheBundleShipsNoSibling(): void
    {
        $host = $this->bundleFile('frankenphp.exe');

        self::assertSame([$host, 'php-cli'], PhpCliCommand::forBinary($host, HostPlatform::Windows));
    }

    /**
     *  On POSIX a neighboring `php` is NOT claimed, even when one is right there.
     *
     * The sibling rule rests on the host's directory being a private bundle directory.
     * Windows guarantees that (our installer owns `<install>\runtime\frankenphp\`); a
     * POSIX frankenphp may sit in a shared bindir like /usr/local/bin, where the `php`
     * next to it is an unrelated install of an unrelated version. Running this app's
     * code and its SQLite database under a mismatched interpreter is the exact silent
     * failure PhpCliCommand exists to prevent, so POSIX keeps php-cli.
     */
    public function testDoesNotClaimANeighboringPhpOnPosix(): void
    {
        $host = $this->bundleFile('frankenphp');
        $this->bundleFile('php.exe');
        $this->bundleFile('php');

        self::assertSame([$host, 'php-cli'], PhpCliCommand::forBinary($host, HostPlatform::Linux));
    }

    /** A host resolved off PATH has no directory to look beside, and must not crash trying. */
    public function testABareHostNameHasNoSiblingToFind(): void
    {
        self::assertSame(['frankenphp', 'php-cli'], PhpCliCommand::forBinary('frankenphp', HostPlatform::Windows));
    }

    /**
     * The sibling is named with the separator style the caller used.
     *
     * A launcher's command line is matched by string elsewhere. `Stop-DetachedChildren`
     * in `deploy/run-app.ps1` sweeps detached children that way. And silently
     * re-spelling half a path is how such a matcher comes to find nothing.
     */
    public function testTheSiblingKeepsTheCallersSeparatorStyle(): void
    {
        if (stripos(PHP_OS, 'WIN') !== 0) {
            // The assertion needs a backslash-spelled path that really resolves, which
            // only Windows gives. Separator handling itself is covered on every platform
            // by the forward-slash fixtures in the tests above.
            self::markTestSkipped('backslash paths only resolve on Windows');
        }

        $this->bundleFile('frankenphp.exe');
        $this->bundleFile('php.exe');
        $backslashed = str_replace('/', '\\', $this->bundleDir) . '\\frankenphp.exe';

        $prefix = PhpCliCommand::forBinary($backslashed, HostPlatform::Windows);

        self::assertSame([str_replace('/', '\\', $this->bundleDir) . '\\php.exe'], $prefix);
        self::assertStringNotContainsString('/', $prefix[0], 'a backslash path must not come back half-rewritten');
    }

    /**
     * On Linux the kernel can always be asked, and its answer is this very process.
     *
     * Skipped elsewhere rather than asserted empty: what matters is that the resolver
     * reads `/proc/self/exe` where it exists, and the platforms without it are already
     * covered by the `''` row above.
     */
    public function testRunningExecutableIsThisProcessOnLinux(): void
    {
        if (!is_link('/proc/self/exe')) {
            self::markTestSkipped('no /proc/self/exe on this platform');
        }

        $exe = PhpCliCommand::runningExecutable();

        self::assertNotSame('', $exe, 'Linux always has an answer here');
        self::assertFileExists($exe, 'a path naming a deleted binary is refused, not returned');
    }

    /**
     * macOS answers through `lsof`, whose first text segment is the executable, captured on
     * macOS 27 on 2026-11-10 from the agent's `frankenphp run`. `dyld` and the libraries follow.
     */
    public function testTheMacExecutableIsTheFirstTextSegmentLsofReports(): void
    {
        $lsof = "p19604\nftxt\nn/opt/homebrew/Cellar/tabularr/0.1.0.10233-beta/libexec/runtime/frankenphp/frankenphp\n"
            . "ftxt\nn/usr/lib/dyld\nftxt\nn/usr/lib/libSystem.B.dylib\n";

        self::assertSame(
            '/opt/homebrew/Cellar/tabularr/0.1.0.10233-beta/libexec/runtime/frankenphp/frankenphp',
            PhpCliCommand::firstTextSegment($lsof),
        );
        self::assertSame('', PhpCliCommand::firstTextSegment(''));
        self::assertSame('', PhpCliCommand::firstTextSegment("p19604\nftxt\n"));
    }

    /** `frankenphp run` leaves `PHP_BINARY` empty on macOS, so the lsof answer is what names the CLI. */
    public function testAnEmptyPhpBinaryOnAMacUsesTheExecutableLsofNamed(): void
    {
        $exe = '/opt/homebrew/Cellar/tabularr/0.1.0.10233-beta/libexec/runtime/frankenphp/frankenphp';

        self::assertSame([$exe, 'php-cli'], PhpCliCommand::forHost('', $exe, HostPlatform::MacOs));
    }

    /**
     * On a Mac the kernel names the executable through libproc, and `lsof` is asked only where
     * PHP has no FFI. `lsof` reads every open file of the account, so a file on a share whose
     * server has gone silent held it in the kernel, and the server's first task worker with it,
     * until macOS unmounted the share, measured on macOS 27 with the Server of 2026-12-03.
     */
    public function testAMacAsksTheKernelForTheExecutableBeforeLsof(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Core/Process/PhpCliCommand.php');
        $start = strpos($source, 'private static function macExecutable(');
        self::assertIsInt($start);
        $body = substr($source, $start, (int) strpos($source, "\n    }\n", $start) - $start);

        $kernel = strpos($body, 'MacProcessPath::of($pid)');
        $lsof = strpos($body, "CommandLine::create('lsof')");
        self::assertIsInt($kernel, 'The kernel is asked.');
        self::assertIsInt($lsof);
        self::assertLessThan($lsof, $kernel, 'The kernel is asked before lsof.');
        self::assertSame('', MacProcessPath::of(-1), 'No process has a negative pid.');
        if (HostPlatform::current() !== HostPlatform::MacOs) {
            self::assertSame('', MacProcessPath::of((int) getmypid()), 'Only a Mac has libproc.');
        }
    }
}

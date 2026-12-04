<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The Windows installer build refuses a FrankenPHP the installed app could not run on.
 *
 * `deploy/windows/installer/build-installer.ps1` applies the gates the `.deb` and `.rpm` builds
 * apply: the argument check `check-php-cli-argv.php`, and the render
 * through the bundled binary that refuses a Mercure it cannot serve. The behavioral half runs the
 * script's own gate functions under Windows PowerShell, cut out of the file, against `.cmd`
 * stand-ins for `frankenphp.exe`. The wiring half reads where the build calls them.
 */
final class InstallerRuntimeGatesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string BUILD = 'deploy/windows/installer/build-installer.ps1';
    private const string ARGV_CHECK = 'deploy/linux/check-php-cli-argv.php';

    /**
     * @return iterable<string, array{string, bool, string}>
     */
    public static function argumentHandovers(): iterable
    {
        yield 'in place, as 1.12.7 and 1.13.1' => ['"%PHP%" %2 %3 %4', true, 'OK, php-cli hands a script its arguments from $argv[1]'];
        yield 'shifted, as 1.13.0' => ['"%PHP%" %2 frankenphp %3 %4', false, 'cannot be bundled, because its php-cli does not pass a script its arguments in place (exit 1)'];
    }

    #[DataProvider('argumentHandovers')]
    public function testTheArgumentGateRunsTheSharedCheckThroughTheBundledBinary(string $command, bool $passes, string $said): void
    {
        $dir = $this->windowsDirectory();
        $output = $this->runGate($dir, $command, 'Assert-PhpCliPassesArgumentsInPlace $exe $dir $dir "' . $this->path(self::ARGV_CHECK) . '"');

        self::assertSame($passes ? 'passed' : 'refused', $output['verdict'], $output['text']);
        self::assertStringContainsString($said, $output['text']);
    }

    public function testThePinGateRefusesAnExecutableThePinDoesNotName(): void
    {
        $dir = $this->windowsDirectory();
        // cmd splits arguments at `=`, so each named option arrives as two and is joined back.
        $output = $this->runGate($dir, '"%PHP%" %2 %3=%4 %5=%6', 'Assert-FrankenPhpIsPinned $exe $dir $dir "' . $this->path('deploy/check-frankenphp-pin.php') . '"');

        self::assertSame('refused', $output['verdict'], $output['text']);
        self::assertStringContainsString('cannot be bundled, because it is not the pinned FrankenPHP (exit 1)', $output['text']);
        self::assertStringContainsString('expected sha256 ', $output['text']);
    }

    /**
     * @return iterable<string, array{string, bool, string}>
     */
    public static function renders(): iterable
    {
        yield 'a Mercure the render serves' => [
            'echo   mercure: 1.1.4 from %0 & exit /b 0',
            true,
            'Mercure: 1.1.4 from',
        ];
        yield 'a Mercure the render refuses' => [
            'echo The FrankenPHP carries Mercure 0.24.2. 1>&2 & exit /b 78',
            false,
            'the render refuses its Mercure (exit 78). The FrankenPHP carries Mercure 0.24.2.',
        ];
        yield 'a build-info the render could not read' => [
            'echo   mercure: not read, so not checked. & exit /b 0',
            false,
            'could not read',
        ];
    }

    #[DataProvider('renders')]
    public function testTheMercureGateRefusesWhatTheRenderRefuses(string $render, bool $passes, string $said): void
    {
        $dir = $this->windowsDirectory();
        $command = 'if /i not "%~nx2"=="render-caddyfile.php" exit /b 0' . "\r\n" . $render;
        $output = $this->runGate($dir, $command, 'Assert-RenderServesBundledMercure $exe $dir $dir $dir');

        self::assertSame($passes ? 'passed' : 'refused', $output['verdict'], $output['text']);
        self::assertStringContainsString($said, $output['text']);
    }

    /** Every program the installer bundles that somebody else built is compared with a pinned SHA-256. */
    public function testTheServiceWrapperIsPinned(): void
    {
        $build = $this->read(self::BUILD);

        self::assertMatchesRegularExpression('/\$winSwSha256 = \'[0-9a-f]{64}\'\R/', $build);
        $check = strpos($build, "Assert-FileHash (Join-Path \$runtimeDir 'winsw\\winsw.exe') \$winSwSha256");
        $copy = strpos($build, "Copy-Item -LiteralPath \$WinSw -Destination (Join-Path \$runtimeDir 'winsw\\winsw.exe')");
        self::assertIsInt($check, 'The staged winsw.exe is no longer compared with its pin.');
        self::assertIsInt($copy);
        self::assertGreaterThan($copy, $check);
    }

    /** @return iterable<string, array{string, bool, string}> */
    public static function bundles(): iterable
    {
        yield 'every file' => ['', true, 'the 21 files of the pinned FrankenPHP bundle are in'];
        yield 'a changed library' => ['Set-Content (Join-Path $dir "bundle\php8ts.dll") "other"', false, 'php8ts.dll is not the file of the pinned FrankenPHP bundle'];
        yield 'a changed extension' => ['Set-Content (Join-Path $dir "bundle\ext\php_openssl.dll") "other"', false, 'php_openssl.dll is not the file of the pinned FrankenPHP bundle'];
        yield 'a missing library' => ['Remove-Item (Join-Path $dir "bundle\php8ts.dll")', false, 'php8ts.dll is missing from the FrankenPHP bundle'];
        yield 'a list that names almost nothing' => ['Set-Content (Join-Path $dir "list.json") (\'{"files":{"php8ts.dll":"\' + ("0" * 64) + \'"}}\')', false, 'names 1 files, fewer than any bundle holds'];
    }

    /** Nothing but the pinned zip's own files ships, and a file that is not its own stops the build. */
    #[DataProvider('bundles')]
    public function testTheBundleIsThePinnedZipsFiles(string $change, bool $passes, string $said): void
    {
        $dir = $this->windowsDirectory();
        mkdir($dir . '/bundle/ext', recursive: true);
        $files = [];
        foreach (['php8ts.dll', 'ext/php_openssl.dll', ...array_map(static fn(int $n): string => "lib{$n}.dll", range(1, 19))] as $name) {
            file_put_contents($dir . '/bundle/' . $name, $name);
            $files[$name] = hash('sha256', $name);
        }
        file_put_contents($dir . '/bundle/php-gate.ini', 'a file of this machine');
        file_put_contents($dir . '/list.json', json_encode(['files' => $files], JSON_THROW_ON_ERROR));

        $output = $this->runGate($dir, '', $change . '
            Assert-BundleFiles (Join-Path $dir "bundle") (Join-Path $dir "list.json")
            Copy-BundleFiles (Join-Path $dir "bundle") (Join-Path $dir "staged") (Join-Path $dir "list.json")');

        self::assertSame($passes ? 'passed' : 'refused', $output['verdict'], $output['text']);
        self::assertStringContainsString($said, (string) preg_replace('/\s+/', ' ', $output['text']));
        self::assertSame($passes, is_file($dir . '/staged/ext/php_openssl.dll'));
        self::assertFileDoesNotExist($dir . '/staged/php-gate.ini');
    }

    /** @return iterable<string, array{string, bool, string}> */
    public static function stagedRuntimes(): iterable
    {
        yield 'the listed files and the added one' => ['', true, ''];
        yield 'a listed file that was removed' => ['Remove-Item (Join-Path $dir "staged\lib2.dll")', true, ''];
        yield 'a changed file' => ['Set-Content (Join-Path $dir "staged\ext\php_openssl.dll") "other"', false, 'php_openssl.dll changed after it was staged'];
        yield 'a changed added file' => ['Set-Content (Join-Path $dir "staged\cacert.pem") "other"', false, 'cacert.pem changed after it was staged'];
        yield 'an extra file' => ['Set-Content (Join-Path $dir "staged\ext\version.dll") "other"', false, 'version.dll is no file of the pinned FrankenPHP bundle'];
        yield 'a hidden extra file' => ['Set-Content (Join-Path $dir "staged\extra.dll") "other"; (Get-Item (Join-Path $dir "staged\extra.dll")).Attributes = "Hidden"', false, 'extra.dll is no file of the pinned FrankenPHP bundle'];
    }

    /** What is compiled into the installer is what was pinned and what the build added, and nothing else. */
    #[DataProvider('stagedRuntimes')]
    public function testTheStagedRuntimeHoldsNothingElse(string $change, bool $passes, string $said): void
    {
        $dir = $this->windowsDirectory();
        mkdir($dir . '/staged/ext', recursive: true);
        $files = [];
        foreach (['lib1.dll', 'lib2.dll', 'ext/php_openssl.dll'] as $name) {
            file_put_contents($dir . '/staged/' . $name, $name);
            $files[$name] = hash('sha256', $name);
        }
        file_put_contents($dir . '/staged/cacert.pem', 'certificates');
        file_put_contents($dir . '/list.json', json_encode(['files' => $files], JSON_THROW_ON_ERROR));

        $output = $this->runGate($dir, '', $change . '
            Assert-StagedRuntime (Join-Path $dir "staged") (Join-Path $dir "list.json") @{ "cacert.pem" = "' . hash('sha256', 'certificates') . '" }');

        self::assertSame($passes ? 'passed' : 'refused', $output['verdict'], $output['text']);
        self::assertStringContainsString($said, (string) preg_replace('/\s+/', ' ', $output['text']));
    }

    /** The C++ runtime is Microsoft's own, whatever folder it is taken from. */
    public function testTheVcRuntimeIsMicrosoftsAlone(): void
    {
        $dir = $this->windowsDirectory();
        mkdir($dir . '/redist');
        mkdir($dir . '/staged');
        $signed = (string) getenv('SystemRoot') . '\\System32\\msvcp140.dll';
        if (is_file($signed)) {
            copy($signed, $dir . '/redist/msvcp140.dll');
        }
        file_put_contents($dir . '/redist/php8ts.dll', 'not a part of the C++ runtime');
        $call = 'Write-Output ("copied: " + (@(Copy-VcRuntime (Join-Path $dir "redist") (Join-Path $dir "staged")) -join ","))';

        $output = $this->runGate($dir, '', $call);
        self::assertSame('passed', $output['verdict'], $output['text']);
        self::assertStringContainsString('copied: ' . (is_file($signed) ? 'msvcp140.dll' : ''), $output['text']);
        self::assertFileDoesNotExist($dir . '/staged/php8ts.dll');

        file_put_contents($dir . '/redist/vcruntime140_1.dll', 'unsigned');
        $output = $this->runGate($dir, '', $call);
        self::assertSame('refused', $output['verdict'], $output['text']);
        self::assertStringContainsString("does not carry Microsoft's signature", (string) preg_replace('/\s+/', ' ', $output['text']));
    }

    /**
     * The newest C++ runtime is taken by its version, because Visual Studio 2026 installs into a
     * folder named 18, which sorts before the 2022 folder of the older one.
     */
    public function testTheNewestVcRuntimeIsTakenWhateverItsFolderIsNamed(): void
    {
        $dir = $this->windowsDirectory();
        $signed = $this->systemVcRuntime();
        $newer = $dir . '\vs\18\BuildTools\VC\Redist\MSVC\14.50.35700\x64\Microsoft.VC145.CRT';
        $older = $dir . '\vs\2022\BuildTools\VC\Redist\MSVC\14.44.35112\x64\Microsoft.VC143.CRT';
        mkdir($newer, 0777, true);
        mkdir($older, 0777, true);
        copy($signed, $newer . '\vcruntime140.dll');
        file_put_contents($older . '\vcruntime140.dll', 'a library that carries no version');
        mkdir($dir . '\vs\2022\BuildTools\VC\Redist\MSVC\14.44.35112\onecore\x64\Microsoft.VC143.CRT', 0777, true);

        $output = $this->runGate($dir, '', 'Write-Output ("found: " + (Find-VcRedistDir @((Join-Path $dir "vs"), (Join-Path $dir "missing"))))');

        self::assertSame('passed', $output['verdict'], $output['text']);
        self::assertStringContainsString('found: ' . $newer, $output['text']);
    }

    /**
     * @return iterable<string, array{int, int, bool, string}>
     */
    public static function linkerVersions(): iterable
    {
        yield 'a bundle linked by an older toolset' => [14, 40, true, 'covers'];
        yield 'a bundle linked by a newer toolset' => [14, 99, false, 'is older than the toolset 14.99 that linked php8ts.dll, and Microsoft supports a C++ runtime only at the version of that toolset or a later one'];
        yield 'a file another linker wrote' => [2, 99, true, 'covers'];
    }

    /** A C++ runtime older than the toolset that linked a file of the bundle stops the build. */
    #[DataProvider('linkerVersions')]
    public function testTheVcRuntimeIsAsNewAsTheToolsetThatLinkedTheBundle(int $major, int $minor, bool $passes, string $said): void
    {
        $dir = $this->windowsDirectory();
        mkdir($dir . '\staged\ext', 0777, true);
        copy($this->systemVcRuntime(), $dir . '\staged\vcruntime140.dll');
        file_put_contents($dir . '\staged\php8ts.dll', $this->portableExecutable($major, $minor));
        file_put_contents($dir . '\staged\ext\php_gd.dll', $this->portableExecutable(14, 0));
        file_put_contents($dir . '\staged\README.md', 'not a program');

        $output = $this->runGate($dir, '', 'Assert-VcRuntimeCoversBundle (Join-Path $dir "staged"); Write-Output "covers"');

        self::assertSame($passes ? 'passed' : 'refused', $output['verdict'], $output['text']);
        self::assertStringContainsString($said, (string) preg_replace('/\s+/', ' ', $output['text']));
    }

    /** The C++ runtime Windows keeps for every program, which Microsoft signs, as a library with a real version. */
    private function systemVcRuntime(): string
    {
        $signed = (string) getenv('SystemRoot') . '\System32\vcruntime140.dll';
        if (!is_file($signed)) {
            self::markTestSkipped('This Windows has no C++ runtime in System32 to stand in for a redistributable.');
        }

        return $signed;
    }

    /** The first bytes of a PE file whose optional header names the linker version given. */
    private function portableExecutable(int $major, int $minor): string
    {
        $dos = 'MZ' . str_repeat("\0", 0x3A) . pack('V', 0x80) . str_repeat("\0", 0x80 - 0x40);
        $coff = 'PE' . "\0\0" . pack('vvVVVvv', 0x8664, 0, 0, 0, 0, 0xF0, 0x2022);

        return $dos . $coff . pack('vCC', 0x20B, $major, $minor) . str_repeat("\0", 0xEC);
    }

    /** @return iterable<string, array{string, bool, string}> */
    public static function certificateLists(): iterable
    {
        yield 'the pinned list' => ['', true, 'certificates: 60'];
        yield 'another list of as many certificates' => ['(Get-Content $list -Raw).Replace("line 7", "line 8") | Set-Content $list', false, 'The certificate list cacert-2026-01-31.pem does not match its pinned SHA-256.'];
        yield 'a list cut off' => ['Set-Content $list ((Get-Content $list -Raw).Substring(0, 900))', false, 'does not match its pinned SHA-256.'];
        yield 'a pinned page that is no list' => ['Set-Content $list "<html>"; $pin.Sha256 = (Get-FileHash $list).Hash.ToLowerInvariant()', false, 'holds only 0 certificates'];
    }

    /** A list that is not the pinned one stops the build, however many certificates it holds. */
    #[DataProvider('certificateLists')]
    public function testTheCertificateListIsThePinnedOne(string $change, bool $passes, string $said): void
    {
        $dir = $this->windowsDirectory();
        $text = '';
        for ($i = 1; $i <= 60; $i++) {
            $text .= "-----BEGIN CERTIFICATE-----\nline {$i}\n-----END CERTIFICATE-----\n";
        }
        file_put_contents($dir . '/cacert-2026-01-31.pem', $text);
        $this->writePin($dir, '2026-01-31', hash('sha256', $text));

        $output = $this->runGate($dir, '', '$pin = Read-CaListPin (Join-Path $dir "cacert.json")
            $list = Join-Path $dir $pin.Name
            ' . $change . '
            Write-Output ("certificates: " + (Assert-CaList $list $pin) + " from " + $pin.Url)');

        self::assertSame($passes ? 'passed' : 'refused', $output['verdict'], $output['text']);
        self::assertStringContainsString($said, (string) preg_replace('/\s+/', ' ', $output['text']));
        self::assertSame($passes, str_contains($output['text'], 'from https://curl.se/ca/cacert-2026-01-31.pem'));
    }

    /** @return iterable<string, array{string}> */
    public static function badPins(): iterable
    {
        $hash = str_repeat('a', 64);
        yield 'no date' => ['{"sha256":"' . $hash . '","release_days":90}'];
        yield 'no day' => ['{"date":"2026-02-30","sha256":"' . $hash . '","release_days":90}'];
        yield 'another address' => ['{"date":"2026-02-03/../x","sha256":"' . $hash . '","release_days":90}'];
        yield 'no hash' => ['{"date":"2026-02-03","sha256":"","release_days":90}'];
        yield 'no limit' => ['{"date":"2026-02-03","sha256":"' . $hash . '"}'];
    }

    #[DataProvider('badPins')]
    public function testAPinThatNamesNoListStopsTheBuild(string $pin): void
    {
        $dir = $this->windowsDirectory();
        file_put_contents($dir . '/cacert.json', $pin);

        $output = $this->runGate($dir, '', '$pin = Read-CaListPin (Join-Path $dir "cacert.json")');

        self::assertSame('refused', $output['verdict'], $output['text']);
        self::assertStringContainsString('does not pin a certificate list', (string) preg_replace('/\s+/', ' ', $output['text']));
    }

    /** A build warns about an old list and passes, however old it is. */
    public function testABuildOnlyWarnsAboutAnOldList(): void
    {
        $dir = $this->windowsDirectory();
        $this->writePin($dir, '2026-01-31', str_repeat('a', 64));

        $output = $this->runGate($dir, '', '$pin = Read-CaListPin (Join-Path $dir "cacert.json")
            foreach ($day in @("2026-01-30", "2026-05-01", "2026-05-02", "2036-01-31")) {
                $said = Write-CaListAge $pin ([datetime]::ParseExact("$day 23:59", "yyyy-MM-dd HH:mm", [cultureinfo]::InvariantCulture)) 3>&1
                Write-Output "${day}: $said;"
            }');

        self::assertSame('passed', $output['verdict'], $output['text']);
        $said = (string) preg_replace('/\s+/', ' ', $output['text']);
        self::assertStringContainsString('2026-01-30: ; 2026-05-01: ; 2026-05-02: The certificate list cacert-2026-01-31.pem is 91 days old, and a release takes one of at most 90.', $said);
        self::assertStringContainsString('pin-cacert.py', $said);
        self::assertStringContainsString('2036-01-31: The certificate list cacert-2026-01-31.pem is 3652 days old', $said);
    }

    private function writePin(string $dir, string $date, string $sha256): void
    {
        file_put_contents($dir . '/cacert.json', json_encode(['date' => $date, 'sha256' => $sha256, 'release_days' => 90], JSON_THROW_ON_ERROR));
    }

    /** The argument gate runs before anything is staged, and the Mercure gate once vendor\ is there to render with. */
    public function testTheBuildRunsBothGatesBeforeTheRuntimeIsBundled(): void
    {
        $build = $this->read(self::BUILD);

        $pin = strpos($build, "\nAssert-FrankenPhpIsPinned \$frankenPhpExe \$runtimeCheckIni \$runtimeCheckRoot (Join-Path \$appRoot 'deploy\\check-frankenphp-pin.php')");
        $argv = strpos($build, "\nAssert-PhpCliPassesArgumentsInPlace \$frankenPhpExe \$runtimeCheckIni \$runtimeCheckRoot (Join-Path \$appRoot 'deploy\\linux\\check-php-cli-argv.php')");
        $stage = strpos($build, "\n# Stage.\n");
        $autoload = strpos($build, "throw 'Staged vendor/ has no autoloader - the app would not boot.'");
        $mercure = strpos($build, "\nAssert-RenderServesBundledMercure \$frankenPhpExe \$runtimeCheckIni \$runtimeCheckRoot \$stageDir");
        $bundle = strpos($build, "\nCopy-BundleFiles \$bundleDir (Join-Path \$runtimeDir 'frankenphp') \$bundleFiles");
        $files = strpos($build, "\nAssert-BundleFiles \$FrankenPhpDir \$bundleFiles");
        self::assertIsInt($files, 'The build no longer compares the bundle with the pinned zip.');
        self::assertLessThan($pin, $files, 'A file of the bundle runs before the bundle is compared.');
        self::assertStringNotContainsString("Join-Path \$FrankenPhpDir '*'", $build, 'A file the pinned zip does not hold would ship.');
        $own = strpos($build, "\n\$frankenPhpExe = Join-Path \$bundleDir 'frankenphp.exe'");
        self::assertIsInt($own, 'The checks run the bundle beside files the pinned zip does not hold.');
        self::assertGreaterThan($files, $own);
        self::assertLessThan($pin, $own);
        self::assertSame(1, substr_count(substr($build, $own), '$FrankenPhpDir'), 'The bundle folder is read again after it was copied, apart from the message that names it.');
        $last = strpos($build, "\nAssert-StagedRuntime \$stagedRuntime \$bundleFiles \$addedFiles");
        self::assertIsInt($last, 'The build no longer compares the runtime it is about to compile.');
        self::assertLessThan(strpos($build, "\n& \$Iscc "), $last);
        self::assertStringNotContainsString("Join-Path \$VcRedistDir '*", $build, 'A library Microsoft did not sign would ship.');

        self::assertIsInt($pin, 'The build no longer checks frankenphp.exe against deploy\frankenphp.json.');
        self::assertLessThan($argv, $pin);
        self::assertIsInt($argv, 'The build no longer runs the shared argument check.');
        self::assertIsInt($stage);
        self::assertIsInt($autoload);
        self::assertIsInt($mercure, 'The build no longer renders through the runtime it bundles.');
        self::assertIsInt($bundle);
        self::assertLessThan($stage, $argv);
        self::assertLessThan($mercure, $autoload);
        self::assertLessThan($bundle, $mercure);
        self::assertStringContainsString("'--write', '--details', \"--frankenphp=\$frankenPhpExe\"", $build);
    }

    /**
     * Runs one gate function cut out of the build script, with `$exe` a `.cmd` stand-in whose
     * body is `$command`, and reports whether it threw.
     *
     * @return array{verdict: string, text: string}
     */
    private function runGate(string $dir, string $command, string $call): array
    {
        file_put_contents($dir . '\frankenphp.cmd', "@echo off\r\nset \"PHP=" . PHP_BINARY . "\"\r\n" . $command . "\r\n");
        file_put_contents($dir . '\gates.ps1', $this->gateFunctions());
        file_put_contents($dir . '\probe.ps1', implode("\n", [
            '$ErrorActionPreference = "Stop"',
            '$dir = $PSScriptRoot',
            '$exe = Join-Path $dir "frankenphp.cmd"',
            'function Write-Log([string] $message) { Write-Output "[build-installer] $message" }',
            '. "' . $this->path('deploy/windows/installer/vc-runtime.ps1') . '"',
            '. (Join-Path $dir "gates.ps1")',
            'try { ' . $call . '; Write-Output "verdict: passed" } catch { Write-Output $_.Exception.Message; Write-Output "verdict: refused" }',
            '',
        ]));

        $process = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $dir . '\probe.ps1']);
        $process->setTimeout(null);
        $process->run();
        $text = $process->getOutput() . $process->getErrorOutput();
        self::assertSame(0, $process->getExitCode(), $text);
        preg_match('/verdict: (passed|refused)/', $text, $verdict);

        return ['verdict' => $verdict[1] ?? 'missing', 'text' => $text];
    }

    /** The gate functions as the build script defines them. */
    private function gateFunctions(): string
    {
        $build = $this->read(self::BUILD);
        $start = strpos($build, '# Runs `frankenphp php-cli` with $arguments');
        $end = strpos($build, "\n# The work root lives outside the tree being staged.");
        self::assertIsInt($start, 'build-installer.ps1 no longer defines Invoke-BundledPhpCli.');
        self::assertIsInt($end);

        return substr($build, $start, $end - $start);
    }

    private function windowsDirectory(): string
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('build-installer.ps1 runs under Windows PowerShell.');
        }

        return str_replace('/', '\\', $this->createTemporaryDirectory('installer-runtime-gates'));
    }

    private function path(string $relative): string
    {
        return str_replace('/', '\\', dirname(__DIR__, 3) . '/' . $relative);
    }

    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }
}

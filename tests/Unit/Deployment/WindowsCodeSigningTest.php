<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The Windows build signs Tabularr's programs and Setup through Artifact Signing without the
 * App Registration's values ever leaving signtool's own process.
 *
 * `deploy/windows/installer/sign-file.ps1` runs here against a `.cmd` stand-in for signtool and a
 * made-up 64-bit library, with made-up values in the signing file, so no test signs anything or
 * holds a real credential. The stand-in records the command line and the environment it was
 * given, and writes the values back the way an Azure error message can. The pin check of a signed
 * `frankenphp.exe` runs cut out of `build-installer.ps1` against made-up program files, and the
 * wiring half reads where the build calls each part.
 */
final class WindowsCodeSigningTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string SIGN = 'deploy/windows/installer/sign-file.ps1';
    private const string BUILD = 'deploy/windows/installer/build-installer.ps1';
    private const string SETUP = 'deploy/windows/installer/tabularr.iss';
    private const string SQLITE = 'deploy/windows/sqlite/build-sqlite.ps1';
    private const string VERIFY = 'deploy/windows/installer/verify-install.ps1';

    /** The bundle's files Tabularr never runs, which the install leaves out. */
    private const array UNUSED = ['deplister.exe', 'php-cgi.exe', 'php-win.exe', 'phpdbg.exe', 'php8apache2_4.dll', 'php8phpdbg.dll', 'phar.phar.bat', 'pharcommand.phar', 'lib\enchant\libenchant2_hunspell.dll'];

    private const string TENANT = 'made-up-tenant-0a1b2c3d';
    private const string CLIENT = 'made-up-client-4e5f6a7b';
    private const string SECRET = 'made-up-secret~8c9d.0e_1f-2a3b';

    /** The values reach signtool's environment, and neither its command line nor anything printed. */
    public function testTheValuesReachSigntoolsEnvironmentAloneAndArePrintedHidden(): void
    {
        $dir = $this->windowsDirectory();
        $run = $this->sign($dir, 'fail');

        self::assertSame(1, $run['status'], $run['text']);
        self::assertStringContainsString('signtool verify /pa refuses', $run['text']);
        self::assertStringContainsString("Application with identifier '[hidden]' was not found in the directory '[hidden]'. Secret [hidden].", $run['text']);
        foreach ([self::TENANT, self::CLIENT, self::SECRET] as $value) {
            self::assertStringNotContainsString($value, $run['text']);
        }

        $record = (string) file_get_contents($dir . '\record.txt');
        self::assertStringContainsString('tenant=' . self::TENANT . ';client=' . self::CLIENT . ';secret=' . self::SECRET . ';', $record);
        preg_match_all('/^args: (.*?)\r?$/m', $record, $lines);
        self::assertCount(2, $lines[1], $record);
        foreach ($lines[1] as $arguments) {
            foreach ([self::TENANT, self::CLIENT, self::SECRET] as $value) {
                self::assertStringNotContainsString($value, $arguments);
            }
        }
        self::assertStringStartsWith('sign /fd SHA256 /tr http://timestamp.acs.microsoft.com /td SHA256 /dlib ' . $dir . '\Azure.CodeSigning.Dlib.dll /dmdf ', $lines[1][0]);
        self::assertStringEndsWith(' ' . $dir . '\program.exe', $lines[1][0]);
        self::assertSame('verify /pa ' . $dir . '\program.exe', $lines[1][1]);
    }

    /** The library reads only the account and the profile, and every other Azure credential is excluded. */
    public function testTheMetadataHoldsNoSecretAndExcludesEveryOtherCredential(): void
    {
        $dir = $this->windowsDirectory();
        $this->sign($dir, 'fail');

        $metadata = json_decode((string) file_get_contents($dir . '\metadata-copy.json'), true);
        self::assertSame([
            'Endpoint'               => 'https://wus2.codesigning.azure.net/',
            'CodeSigningAccountName' => 'Example',
            'CertificateProfileName' => 'example-public',
            'ExcludeCredentials'     => [
                'ManagedIdentityCredential', 'WorkloadIdentityCredential', 'SharedTokenCacheCredential',
                'VisualStudioCredential', 'VisualStudioCodeCredential', 'AzureCliCredential',
                'AzurePowerShellCredential', 'AzureDeveloperCliCredential', 'InteractiveBrowserCredential',
            ],
        ], $metadata);
        self::assertSame([], glob($dir . '\temp\tabularr-signing-*.json') ?: [], 'The metadata file is left behind.');
    }

    /** A file Windows does not call validly signed stops the script, whatever signtool answered. */
    public function testAFileThatIsNotValidlySignedAfterwardsStopsTheScript(): void
    {
        $dir = $this->windowsDirectory();
        $run = $this->sign($dir, 'pass');

        self::assertSame(1, $run['status'], $run['text']);
        self::assertStringContainsString('program.exe is not validly signed after signtool signed it: Windows calls its signature ', $run['text']);
    }

    /**
     * powershell.exe -File passes a list as separate arguments, and a second file once took the
     * place of -SignTool. Every parameter is named, so an argument without a name stops the script
     * before signtool starts.
     */
    public function testAnArgumentWithoutANameIsRefused(): void
    {
        $dir = $this->windowsDirectory();
        $run = $this->sign($dir, 'pass', [], ['-Path', $dir . '\program.exe', $dir . '\signtool.cmd', $dir . '\Azure.CodeSigning.Dlib.dll'], named: false);

        self::assertNotSame(0, $run['status'], $run['text']);
        self::assertStringContainsString('A positional parameter cannot be found that accepts argument', $run['text']);
        self::assertFileDoesNotExist($dir . '\record.txt');
    }

    /** @return iterable<string, array{array<string, string>|null, string}> */
    public static function signingFiles(): iterable
    {
        yield 'no file' => [null, "The signing file '"];
        yield 'an empty secret' => [['client_secret' => ''], 'The field client_secret of the signing file'];
        yield 'an empty tenant' => [['tenant_id' => ' '], 'The field tenant_id of the signing file'];
        yield 'an endpoint of another service' => [['endpoint' => 'https://example.com/'], 'is not an Artifact Signing endpoint'];
        yield 'a profile with a path in it' => [['profile' => '../profile'], 'The field profile of the signing file'];
    }

    /**
     * A signing file that misses a value stops the script before signtool starts, and its message
     * names the field and none of the values.
     *
     * @param array<string, string>|null $change
     */
    #[DataProvider('signingFiles')]
    public function testASigningFileThatCannotSignIsRefused(?array $change, string $said): void
    {
        $dir = $this->windowsDirectory();
        $run = $this->sign($dir, 'pass', $change, ['-CheckOnly']);

        self::assertSame(1, $run['status'], $run['text']);
        self::assertStringContainsString($said, $run['text']);
        self::assertFileDoesNotExist($dir . '\record.txt');
        foreach ([self::CLIENT, self::SECRET] as $value) {
            self::assertStringNotContainsString($value, $run['text']);
        }
    }

    /** The 64-bit signtool loads only the 64-bit library, and the check says so before anything is signed. */
    public function testOnlyTheSixtyFourBitLibraryIsTaken(): void
    {
        $dir = $this->windowsDirectory();
        $run = $this->sign($dir, 'pass', [], ['-CheckOnly']);
        self::assertSame(0, $run['status'], $run['text']);
        self::assertStringContainsString('signing with the certificate profile example-public of the account Example', $run['text']);

        file_put_contents($dir . '\Azure.CodeSigning.Dlib.dll', self::program(0x014C));
        $run = $this->sign($dir, 'pass', [], ['-CheckOnly']);
        self::assertSame(1, $run['status'], $run['text']);
        self::assertStringContainsString('is not a 64-bit program file (machine 0x014c)', $run['text']);
    }

    /** @return iterable<string, array{string, bool, string}> */
    public static function signedCopies(): iterable
    {
        yield 'the pinned file with a signature' => ['', true, ''];
        yield 'a 32-bit program with a signature' => ['$magic = 0x10B', true, ''];
        yield 'a byte of the program changed' => ['$signed[0x300] = 0x41', false, 'is not the pinned file with a signature added'];
        yield 'bytes added before the signature' => ['$extra = 16', false, 'holds more than the pinned file and a signature at its end'];
        yield 'a padding byte that is not zero' => ['$pad = 0x41', false, 'holds more than the pinned file and a signature at its end'];
        yield 'bytes after the signature' => ['$after = 4', false, 'holds more than the pinned file and a signature at its end'];
        yield 'another unsigned file' => ['$pinned = "0" * 64', false, 'is not the pinned file, so its signed copy cannot be compared with the pin'];
    }

    /**
     * Signing frankenphp.exe keeps the pin honest: the signed copy passes only when it is the pinned
     * bytes with the checksum, the certificate table's entry, and the table changed, and nothing else.
     */
    #[DataProvider('signedCopies')]
    public function testASignedFrankenPhpIsThePinnedFileWithASignatureAdded(string $change, bool $passes, string $said): void
    {
        $dir = $this->windowsDirectory();
        $build = $this->read(self::BUILD);
        $start = strpos($build, '# Refuses a signed frankenphp.exe that is anything but');
        $end = strpos($build, "\n# The work root lives outside the tree being staged.");
        self::assertIsInt($start, 'build-installer.ps1 no longer defines Assert-SignedCopyOfPinned.');
        self::assertIsInt($end);
        file_put_contents($dir . '\gates.ps1', substr($build, $start, $end - $start));
        file_put_contents($dir . '\probe.ps1', implode("\n", [
            '$ErrorActionPreference = "Stop"',
            '$dir = $PSScriptRoot',
            '. (Join-Path $dir "gates.ps1")',
            '$magic = 0x20B; $extra = 0; $pad = 0; $after = 0',
            $change === '' || str_starts_with($change, '$signed') || str_starts_with($change, '$pinned') ? '' : $change,
            // An unsigned program: a PE header, a body that is not a multiple of eight bytes long, and no certificate table.
            '$unsigned = New-Object byte[] 0x405',
            '[Array]::Copy([byte[]](0x4D, 0x5A), $unsigned, 2)',
            '[Array]::Copy([BitConverter]::GetBytes([int] 0x40), 0, $unsigned, 0x3C, 4)',
            '[Array]::Copy([byte[]](0x50, 0x45, 0, 0), 0, $unsigned, 0x40, 4)',
            '[Array]::Copy([BitConverter]::GetBytes([uint16] $magic), 0, $unsigned, 0x58, 2)',
            'for ($i = 0x200; $i -lt $unsigned.Length; $i++) { $unsigned[$i] = [byte] ($i % 251) }',
            '[IO.File]::WriteAllBytes((Join-Path $dir "unsigned.exe"), $unsigned)',
            '$pinned = (Get-FileHash (Join-Path $dir "unsigned.exe") -Algorithm SHA256).Hash.ToLowerInvariant()',
            // What signtool makes of it: a new checksum, the table entry, zero bytes to an eight-byte boundary, and the table.
            '$table = 0x408 + $extra',
            '$signed = New-Object byte[] ($table + 64 + $after)',
            '[Array]::Copy($unsigned, $signed, $unsigned.Length)',
            'for ($i = $unsigned.Length; $i -lt $table; $i++) { $signed[$i] = [byte] $pad }',
            'for ($i = $table; $i -lt $signed.Length; $i++) { $signed[$i] = 0x63 }',
            '$directory = 0x58 + $(if ($magic -eq 0x20B) { 144 } else { 128 })',
            '[Array]::Copy([BitConverter]::GetBytes([uint32] 0x1234ABCD), 0, $signed, 0x58 + 64, 4)',
            '[Array]::Copy([BitConverter]::GetBytes([uint32] $table), 0, $signed, $directory, 4)',
            '[Array]::Copy([BitConverter]::GetBytes([uint32] 64), 0, $signed, $directory + 4, 4)',
            str_starts_with($change, '$signed') || str_starts_with($change, '$pinned') ? $change : '',
            '[IO.File]::WriteAllBytes((Join-Path $dir "signed.exe"), $signed)',
            'try { Assert-SignedCopyOfPinned (Join-Path $dir "signed.exe") (Join-Path $dir "unsigned.exe") $pinned; Write-Output "verdict: passed" } catch { Write-Output $_.Exception.Message; Write-Output "verdict: refused" }',
            '',
        ]));

        $process = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $dir . '\probe.ps1']);
        $process->setTimeout(null);
        $process->run();
        $text = $process->getOutput() . $process->getErrorOutput();

        self::assertStringContainsString($passes ? 'verdict: passed' : 'verdict: refused', $text);
        self::assertStringContainsString($said, (string) preg_replace('/\s+/', ' ', $text));
    }

    /** Each program is signed before the stage copies it, and Setup's digest is taken from the signed file. */
    public function testTheBuildSignsEachProgramBeforeItShips(): void
    {
        $build = $this->read(self::BUILD);

        self::assertStringContainsString('[string] $WindowsSigning = $env:TABULARR_WINDOWS_SIGNING', $build);
        $check = strpos($build, "Invoke-SignScript \$signScript \$WindowsSigning @('-CheckOnly')");
        $stage = strpos($build, "\n# Stage.\n");
        self::assertIsInt($check, 'The build no longer checks the signing file before it stages.');
        self::assertLessThan($stage, $check);
        self::assertStringContainsString('TABULARR_WINDOWS_SIGNING is not set, so this Setup and the programs in it are unsigned.', $build);

        $built = strpos($build, '& $shellBuilder -OutputDir $shellDist -Version $version');
        $programs = strpos($build, "foreach (\$program in @(\$shellExe, (Join-Path \$shellDist 'TabularrRun.exe'), (Join-Path \$shellDist 'TabularrTray.exe'))) {\n        Invoke-SignScript \$signScript \$WindowsSigning @('-Path', \$program)");
        $copied = strpos($build, "Copy-Item -Path (Join-Path \$shellDist '*') -Destination \$shellStage -Force");
        self::assertIsInt($programs, 'The build no longer signs TabularrShell.exe, TabularrRun.exe, and TabularrTray.exe.');
        self::assertGreaterThan($built, $programs);
        self::assertLessThan($copied, $programs);

        $sqlite = strpos($build, "\$addedFiles = @{ 'cacert.pem' = \$caPin.Sha256 }");
        $runtime = strpos($build, '$signedBundle = Invoke-SignBundle $stagedRuntime $bundleDir $bundleFiles @($addedFiles.Keys) $signScript $WindowsSigning');
        $added = strpos($build, 'foreach ($name in $signedBundle.Keys) { $addedFiles[$name] = $signedBundle[$name] }');
        $trim = strpos($build, '$trimCheck = Invoke-BundledPhpCli $stagedExe');
        $last = strpos($build, "\nAssert-StagedRuntime \$stagedRuntime \$bundleFiles \$addedFiles");
        self::assertIsInt($runtime, 'The build no longer signs the programs and libraries of the bundle.');
        self::assertIsInt($added, 'The signed copies are no longer what the staged runtime is checked against.');
        self::assertLessThan($runtime, $sqlite, 'The bundle is signed before the build knows which files it put there itself.');
        self::assertLessThan($added, $runtime);
        self::assertLessThan($trim, $added, 'The checks no longer run the signed programs and libraries.');
        self::assertLessThan($last, $trim);

        foreach (['winsw' => ["(Join-Path \$runtimeDir 'winsw\\winsw.exe') \$WinSw \$winSwSha256", "(Join-Path \$runtimeDir 'winsw\\winsw.exe') \$winSwShipped"],
            '7za' => ["(Join-Path \$sevenZipDir '7za.exe') \$sevenZa \$sevenZaSha256", "(Join-Path \$sevenZipDir '7za.exe') \$sevenZaShipped"]] as $program => [$signed, $checked]) {
            $sign = strpos($build, "Shipped = Invoke-SignPinnedCopy {$signed} \$signScript \$WindowsSigning");
            $check = strpos($build, "\nAssert-FileHash {$checked} ");
            self::assertIsInt($sign, "The build no longer signs {$program} as the pinned file with a signature added.");
            self::assertIsInt($check, "The shipped {$program} is no longer checked against its signed copy.");
            self::assertLessThan($check, $sign);
        }

        self::assertStringContainsString("-WorkDir (Join-Path \$workRoot 'sqlite-build') -WindowsSigning \$sqliteSigning", $build, 'The build no longer has build-sqlite.ps1 sign libsqlite3.dll.');
        self::assertStringContainsString("\$sqliteSigning = \$(if (\$signing) { \$WindowsSigning } else { '' })", $build);

        $compile = strpos($build, '& $Iscc @isccArguments');
        $tool = strpos($build, "'/DSignSetup', ('/Stabularr=powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File '");
        $verified = strpos($build, 'is not validly signed with a timestamp after ISCC signed it');
        self::assertIsInt($tool, 'ISCC no longer signs Setup and the uninstaller.');
        self::assertLessThan($compile, $tool);
        self::assertGreaterThan($compile, $verified);
        self::assertStringContainsString("' -Path \$f'", $build);

        $setup = $this->read(self::SETUP);
        self::assertMatchesRegularExpression('/^#ifdef SignSetup\RSignTool=tabularr\RSignedUninstaller=yes\R#endif$/m', $setup);
        self::assertSame(1, substr_count($setup, 'SignTool='));
    }

    /**
     * build-sqlite.ps1 signs the DLL before its probe loads it and before the record takes its
     * SHA-256, so verify-install.ps1 compares the installed DLL with the signed file.
     */
    public function testLibsqliteIsSignedBeforeItsRecordIsWritten(): void
    {
        $sqlite = $this->read(self::SQLITE);

        self::assertStringContainsString('[string] $WindowsSigning,', $sqlite);
        $sign = strpos($sqlite, '-File $signScript -Config $WindowsSigning -Path $dll');
        $probe = strpos($sqlite, "\$probeDir = Join-Path \$work 'probe'");
        $record = strpos($sqlite, 'Copy-Item -LiteralPath $dll -Destination $OutputDir -Force');
        $hash = strpos($sqlite, 'sha256                 = (Get-FileHash -LiteralPath $dll -Algorithm SHA256)');
        self::assertIsInt($sign, 'build-sqlite.ps1 no longer signs libsqlite3.dll.');
        self::assertIsInt($probe);
        self::assertLessThan($probe, $sign, 'The probe no longer loads the signed DLL.');
        self::assertLessThan($record, $sign);
        self::assertLessThan($hash, $sign, "The record no longer holds the signed DLL's SHA-256.");
        self::assertStringContainsString("Join-Path (Split-Path -Parent \$PSScriptRoot) 'installer\\sign-file.ps1'", $sqlite);
        self::assertStringContainsString('if ($signExit -ne 0) { throw', $sqlite);
    }

    /**
     * The bundle's programs Tabularr never runs are left out of the staged runtime, with the folders
     * that leaves empty, and php.exe and frankenphp.exe, which it runs, stay.
     */
    public function testTheProgramsTabularrNeverRunsAreLeftOut(): void
    {
        $dir = $this->windowsDirectory();
        $runtime = $dir . '\runtime';
        foreach ([...self::UNUSED, 'php.exe', 'frankenphp.exe', 'php8ts.dll', 'ext\php_curl.dll'] as $name) {
            if (!is_dir(dirname($runtime . '\\' . $name))) {
                mkdir(dirname($runtime . '\\' . $name), 0o777, true);
            }
            file_put_contents($runtime . '\\' . $name, $name);
        }

        $run = $this->runGates($dir, 'Remove-UnusedBundleFiles (Join-Path $dir "runtime"); Write-Output "verdict: passed"');
        self::assertStringContainsString('verdict: passed', $run);
        foreach (self::UNUSED as $name) {
            self::assertFileDoesNotExist($runtime . '\\' . $name);
        }
        self::assertDirectoryDoesNotExist($runtime . '\lib', 'A folder left empty stays behind.');
        foreach (['php.exe', 'frankenphp.exe', 'php8ts.dll', 'ext\php_curl.dll'] as $kept) {
            self::assertFileExists($runtime . '\\' . $kept);
        }

        $run = $this->runGates($dir, 'Remove-UnusedBundleFiles (Join-Path $dir "runtime"); Write-Output "verdict: passed"');
        self::assertStringContainsString('verdict: refused', $run);
        self::assertStringContainsString("deplister.exe is not in the FrankenPHP bundle, so the list of the bundle's files Tabularr never runs, in build-installer.ps1, has to be read again.", (string) preg_replace('/\s+/', ' ', $run));
    }

    /** The build leaves them out before it signs, and verify-install.ps1 checks the same list. */
    public function testTheLeftOutProgramsAreLeftOutBeforeSigningAndCheckedAfterInstalling(): void
    {
        $build = $this->read(self::BUILD);
        preg_match('/function Get-UnusedBundleFiles \{\s*return @\(([^)]*)\)/', $build, $listed);
        self::assertSame(self::UNUSED, array_map(static fn(string $name): string => trim($name, " '\r\n"), explode(',', $listed[1] ?? '')));

        $removed = strpos($build, "\nRemove-UnusedBundleFiles \$stagedRuntime\n");
        $signed = strpos($build, '$signedBundle = Invoke-SignBundle');
        $checked = strpos($build, "\nAssert-StagedRuntime \$stagedRuntime");
        self::assertIsInt($removed, 'The build no longer leaves out the programs Tabularr never runs.');
        self::assertLessThan($signed, $removed);
        self::assertLessThan($checked, $removed);

        $verify = $this->read(self::VERIFY);
        preg_match('/foreach \(\$unused in @\(([^)]*)\)\)/', $verify, $checkedNames);
        self::assertSame(self::UNUSED, array_map(static fn(string $name): string => trim($name, " '"), explode(',', $checkedNames[1] ?? '')));
        self::assertStringContainsString("Check 'every program, library, and script a signed Setup installs is signed'", $verify);
        self::assertStringContainsString("\$_.Extension -in @('.exe', '.dll', '.ps1', '.psm1', '.psd1')", $verify);
    }

    /** @return iterable<string, array{string, bool, string}> */
    public static function bundleSignings(): iterable
    {
        yield 'a signature added to each file' => ['sign', true, ''];
        yield 'a signer that changes a byte of the program' => ['change', false, 'is not the pinned file with a signature added'];
        yield 'a signer that fails' => ['fail', false, 'Signing failed (exit 1), and sign-file.ps1 said why above.'];
    }

    /**
     * Every program and library of the pinned bundle that the runtime still holds is signed, and
     * each signed copy has to be the pinned file with a signature added. Files that are no program,
     * and files the build put there itself, are left as they are.
     */
    #[DataProvider('bundleSignings')]
    public function testEveryProgramOfTheBundleIsSignedAsThePinnedFileWithASignature(string $mode, bool $passes, string $said): void
    {
        $dir = $this->windowsDirectory();
        $files = ['frankenphp.exe' => 0x20B, 'php8ts.dll' => 0x20B, 'ext\php_curl.dll' => 0x20B, 'old32.dll' => 0x10B, 'libsqlite3.dll' => 0x20B, 'README.md' => 0];
        $pins = [];
        foreach ($files as $name => $magic) {
            $bytes = $magic === 0 ? 'the readme' : self::unsignedProgram($magic, $name);
            foreach (['bundle', 'runtime'] as $folder) {
                if (!is_dir(dirname($dir . '\\' . $folder . '\\' . $name))) {
                    mkdir(dirname($dir . '\\' . $folder . '\\' . $name), 0o777, true);
                }
                file_put_contents($dir . '\\' . $folder . '\\' . $name, $bytes);
            }
            $pins[str_replace('\\', '/', $name)] = hash('sha256', $bytes);
        }
        file_put_contents($dir . '\runtime\libsqlite3.dll', "the build's own SQLite");
        file_put_contents($dir . '\list.json', json_encode(['files' => $pins], JSON_THROW_ON_ERROR));
        file_put_contents($dir . '\stand-in-sign.ps1', self::standInSigner());

        $run = $this->runGates($dir, implode("\n", [
            '$signed = Invoke-SignBundle (Join-Path $dir "runtime") (Join-Path $dir "bundle") (Join-Path $dir "list.json") @("libsqlite3.dll", "cacert.pem") (Join-Path $dir "stand-in-sign.ps1") (Join-Path $dir "signing.json")',
            'foreach ($name in @($signed.Keys | Sort-Object)) { Write-Output "signed: $name $($signed[$name])" }',
            'Write-Output "verdict: passed"',
        ]), ['STUBSIGN' => $mode]);

        self::assertStringContainsString($passes ? 'verdict: passed' : 'verdict: refused', $run);
        self::assertStringContainsString($said, (string) preg_replace('/\s+/', ' ', $run));
        if (!$passes) {
            return;
        }
        preg_match_all('/^signed: (\S+) ([0-9a-f]{64})\r?$/m', $run, $signed, PREG_SET_ORDER);
        self::assertSame(['ext\php_curl.dll', 'frankenphp.exe', 'old32.dll', 'php8ts.dll'], array_column($signed, 1));
        foreach ($signed as [, $name, $hash]) {
            self::assertSame($hash, hash_file('sha256', $dir . '\runtime\\' . $name), "{$name} is not answered by its signed SHA-256.");
            self::assertNotSame($pins[str_replace('\\', '/', $name)], $hash, "{$name} was not signed.");
        }
        self::assertSame("the build's own SQLite", file_get_contents($dir . '\runtime\libsqlite3.dll'));
        self::assertSame('the readme', file_get_contents($dir . '\runtime\README.md'));
    }

    /** @return iterable<string, array{string, bool, string}> */
    public static function scriptSignings(): iterable
    {
        yield 'a signature block added to each script' => ['sign', true, ''];
        yield 'a signer that leaves a script as it was' => ['skip', false, 'carries no signature block after sign-file.ps1 signed it'];
        yield 'a signer that fails' => ['fail', false, 'Signing failed (exit 1), and sign-file.ps1 said why above.'];
    }

    /**
     * Every PowerShell script in the stage is signed, whatever folder it is in, and the build answers
     * the scripts it signed, by their paths below the stage, for the build record. A file that is no
     * script stays as it is.
     */
    #[DataProvider('scriptSignings')]
    public function testEveryStagedScriptIsSigned(string $mode, bool $passes, string $said): void
    {
        $dir = $this->windowsDirectory();
        $scripts = ['bin\windows\data.psd1', 'bin\windows\module.psm1', 'deploy\run-app.ps1', 'deploy\windows\installer\post-install.ps1'];
        foreach ([...$scripts, 'README.md'] as $name) {
            if (!is_dir(dirname($dir . '\stage\\' . $name))) {
                mkdir(dirname($dir . '\stage\\' . $name), 0o777, true);
            }
            file_put_contents($dir . '\stage\\' . $name, "Write-Output 'unsigned'\n");
        }
        file_put_contents($dir . '\stand-in-sign.ps1', self::standInScriptSigner());

        $run = $this->runGates($dir, implode("\n", [
            'Write-Output ("listed: " + ((Get-StagedScripts (Join-Path $dir "stage")) -join ";"))',
            '$signed = @(Invoke-SignStagedScripts (Join-Path $dir "stage") (Join-Path $dir "stand-in-sign.ps1") (Join-Path $dir "signing.json"))',
            'foreach ($name in $signed) { Write-Output "signed: $name" }',
            'Write-Output "verdict: passed"',
        ]), ['STUBSIGN' => $mode]);

        self::assertStringContainsString('listed: ' . implode(';', $scripts), $run);
        self::assertStringContainsString($passes ? 'verdict: passed' : 'verdict: refused', $run);
        self::assertStringContainsString($said, (string) preg_replace('/\s+/', ' ', $run));
        self::assertSame("Write-Output 'unsigned'\n", file_get_contents($dir . '\stage\README.md'));
        if (!$passes) {
            return;
        }
        preg_match_all('/^signed: (\S+)\r?$/m', $run, $signed);
        self::assertSame($scripts, $signed[1]);
        foreach ($scripts as $name) {
            self::assertStringEndsWith("# SIG # End signature block\r\n", (string) file_get_contents($dir . '\stage\\' . $name), "{$name} was not signed.");
        }
    }

    /**
     * A signed build signs the scripts once the stage holds everything Setup installs, and records
     * which scripts Setup holds and which of them are signed beside Setup, where build.ps1 copies
     * both lists into the build record that prepare-release.php reads.
     */
    public function testTheBuildSignsTheScriptsLastAndRecordsThem(): void
    {
        $build = $this->read(self::BUILD);

        $staged = strpos($build, "Write-Log 'app window, task launcher, and tray icon staged'");
        $listed = strpos($build, "\n\$stagedScripts = @(Get-StagedScripts \$stageDir)");
        $signed = strpos($build, "    \$signedScripts = @(Invoke-SignStagedScripts \$stageDir \$signScript \$WindowsSigning)");
        $programFiles = strpos($build, '$programFilesList = ');
        $compile = strpos($build, '& $Iscc @isccArguments');
        $record = strpos($build, 'Write-ScriptRecord $setup.FullName $stagedScripts $signedScripts');
        self::assertIsInt($listed, 'The build no longer lists the scripts Setup holds.');
        self::assertIsInt($signed, 'The build no longer signs the scripts Setup holds.');
        self::assertIsInt($record, 'The build no longer records which scripts it signed.');
        self::assertGreaterThan($staged, $listed, 'A script staged after the signing would ship unsigned.');
        self::assertGreaterThan($listed, $signed);
        self::assertLessThan($programFiles, $signed);
        self::assertGreaterThan($compile, $record, "The record has to name Setup's final SHA-256.");

        $wrapper = $this->read('deploy/build.ps1');
        self::assertStringContainsString("Write-BuildRecord 'windows' \$exe.FullName (Read-ScriptRecord \$exe.FullName)", $wrapper);
    }

    /** @return iterable<string, array{string|null, string}> */
    public static function scriptRecords(): iterable
    {
        yield 'a record of this Setup' => ['this', 'scripts: deploy\run-app.ps1;deploy\windows\start-app.ps1 signed: deploy\run-app.ps1'];
        yield 'a record of another Setup' => ['other', 'is not the Setup the scripts record'];
        yield 'no record' => [null, 'scripts: none signed: none'];
    }

    /**
     * build.ps1 copies the lists of scripts that build-installer.ps1 wrote beside Setup into the
     * build record, only when the lists name that very Setup, and copies nothing when there is none,
     * which prepare-release.php then refuses.
     */
    #[DataProvider('scriptRecords')]
    public function testTheBuildRecordTakesTheScriptsOfItsOwnSetup(?string $record, string $said): void
    {
        $dir = $this->windowsDirectory();
        file_put_contents($dir . '\Setup.exe', 'a Setup');
        if ($record !== null) {
            file_put_contents($dir . '\Setup.exe.scripts.json', json_encode([
                'setup_sha256'   => hash('sha256', $record === 'this' ? 'a Setup' : 'another Setup'),
                'scripts'        => ['deploy\run-app.ps1', 'deploy\windows\start-app.ps1'],
                'signed_scripts' => ['deploy\run-app.ps1'],
            ], JSON_THROW_ON_ERROR));
        }
        $wrapper = $this->read('deploy/build.ps1');
        $start = strpos($wrapper, '# The lists of PowerShell scripts that build-installer.ps1 wrote beside');
        $end = strpos($wrapper, "\nfunction Invoke-WindowsBuild");
        self::assertIsInt($start, 'build.ps1 no longer defines Read-ScriptRecord.');
        self::assertIsInt($end);
        file_put_contents($dir . '\read.ps1', implode("\n", [
            '$ErrorActionPreference = "Stop"',
            substr($wrapper, $start, $end - $start),
            'try {',
            '$r = Read-ScriptRecord (Join-Path $PSScriptRoot "Setup.exe")',
            '$scripts = @($r["scripts"] | Where-Object { $_ }); $signed = @($r["signed_scripts"] | Where-Object { $_ })',
            'Write-Output ("scripts: " + $(if ($scripts.Count -gt 0) { $scripts -join ";" } else { "none" }) + " signed: " + $(if ($signed.Count -gt 0) { $signed -join ";" } else { "none" }))',
            '} catch { Write-Output $_.Exception.Message }',
            '',
        ]));
        $process = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $dir . '\read.ps1']);
        $process->run();

        self::assertStringContainsString($said, (string) preg_replace('/\s+/', ' ', $process->getOutput() . $process->getErrorOutput()));
    }

    /** sign-file.ps1 is build tooling and stays out of the installer, as the rest of its folder does. */
    public function testTheSigningScriptDoesNotShip(): void
    {
        $build = $this->read(self::BUILD);

        self::assertMatchesRegularExpression("/Where-Object \\{ \\\$_\\.Name -notin @\\('post-install\\.ps1'[^)]*\\) \\}/", $build);
        preg_match("/Where-Object \\{ \\\$_\\.Name -notin @\\(([^)]*)\\) \\}/", $build, $kept);
        self::assertStringNotContainsString('sign-file.ps1', $kept[1] ?? '');
    }

    /**
     * Runs `$script` after the functions that build-installer.ps1 runs sign-file.ps1 with, proves a
     * signed copy with, leaves out unused files with, and signs the bundle with, which are cut out
     * of it, and answers what it printed. An error thrown ends the output with "verdict: refused".
     *
     * @param array<string, string> $environment
     */
    private function runGates(string $dir, string $script, array $environment = []): string
    {
        $build = $this->read(self::BUILD);
        $start = strpos($build, '# Runs sign-file.ps1 with the signing file and $arguments');
        $end = strpos($build, "\n# The work root lives outside the tree being staged.");
        self::assertIsInt($start, 'build-installer.ps1 no longer defines Invoke-SignScript.');
        self::assertIsInt($end);
        file_put_contents($dir . '\gates.ps1', substr($build, $start, $end - $start));
        file_put_contents($dir . '\probe.ps1', implode("\n", [
            '$ErrorActionPreference = "Stop"',
            '$dir = $PSScriptRoot',
            '. (Join-Path $dir "gates.ps1")',
            'try {', $script, '} catch { Write-Output $_.Exception.Message; Write-Output "verdict: refused" }',
            '',
        ]));
        $process = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $dir . '\probe.ps1'], null, $environment);
        $process->setTimeout(300);
        $process->run();

        return $process->getOutput() . $process->getErrorOutput();
    }

    /** An unsigned program file: a PE header with the given magic and a body that ends off an eight-byte boundary. */
    private static function unsignedProgram(int $magic, string $name): string
    {
        $bytes = str_pad('MZ', 0x3C, "\0") . pack('V', 0x40) . "PE\0\0" . str_repeat("\0", 20) . pack('v', $magic);
        $bytes = str_pad($bytes, 0x200, "\0") . str_repeat($name, 16);

        return strlen($bytes) % 8 === 0 ? $bytes . 'x' : $bytes;
    }

    /**
     * A stand-in for sign-file.ps1 that does to a program file what signtool does: a new checksum,
     * the certificate table's entry, zero bytes to an eight-byte boundary, and the table. STUBSIGN
     * set to `change` also changes a byte of the program, and set to `fail` signs nothing and exits 1.
     */
    private static function standInSigner(): string
    {
        return implode("\n", [
            '[CmdletBinding(PositionalBinding = $false)]',
            'param([string] $Config, [string] $Path)',
            'if ($env:STUBSIGN -eq "fail") { [Console]::Error.WriteLine("[sign-file] the stand-in refuses"); exit 1 }',
            '$b = [IO.File]::ReadAllBytes($Path)',
            '$optional = [BitConverter]::ToInt32($b, 0x3C) + 24',
            '$directory = $optional + $(if ([BitConverter]::ToUInt16($b, $optional) -eq 0x20B) { 144 } else { 128 })',
            '$table = ($b.Length + 7) -band -8',
            '$out = New-Object byte[] ($table + 64)',
            '[Array]::Copy($b, $out, $b.Length)',
            'for ($i = $table; $i -lt $out.Length; $i++) { $out[$i] = 0x63 }',
            '[Array]::Copy([BitConverter]::GetBytes([uint32] 0x1234ABCD), 0, $out, $optional + 64, 4)',
            '[Array]::Copy([BitConverter]::GetBytes([uint32] $table), 0, $out, $directory, 4)',
            '[Array]::Copy([BitConverter]::GetBytes([uint32] 64), 0, $out, $directory + 4, 4)',
            'if ($env:STUBSIGN -eq "change") { $out[0x210] = 0x41 }',
            '[IO.File]::WriteAllBytes($Path, $out)',
            'Write-Host "[sign-file] signed $(Split-Path -Leaf $Path)"',
            'exit 0',
            '',
        ]);
    }

    /**
     * A stand-in for sign-file.ps1 that does to a script what signtool does, which is to append a
     * signature block. STUBSIGN set to `skip` leaves the script as it was and still exits 0, and set
     * to `fail` signs nothing and exits 1.
     */
    private static function standInScriptSigner(): string
    {
        return implode("\n", [
            '[CmdletBinding(PositionalBinding = $false)]',
            'param([string] $Config, [string] $Path)',
            'if ($env:STUBSIGN -eq "fail") { [Console]::Error.WriteLine("[sign-file] the stand-in refuses"); exit 1 }',
            'if ($env:STUBSIGN -ne "skip") { [IO.File]::AppendAllText($Path, "`r`n# SIG # Begin signature block`r`n# MIIstandin`r`n# SIG # End signature block`r`n") }',
            'Write-Host "[sign-file] signed $(Split-Path -Leaf $Path)"',
            'exit 0',
            '',
        ]);
    }

    /**
     * Runs sign-file.ps1 on program.exe with the stand-ins. `$verify` says whether the stand-in's
     * verify passes or fails, and it fails by printing the values as an Azure error message would.
     *
     * @param array<string, string>|null $change The fields of the signing file to change, or null for no file.
     * @param list<string> $extra    The arguments after the stand-ins, or in place of -Path.
     * @param bool $named              Whether the stand-ins are passed by name, as the build passes nothing by position.
     * @return array{status: int|null, text: string}
     */
    private function sign(string $dir, string $verify, ?array $change = [], array $extra = [], bool $named = true): array
    {
        if (!is_dir($dir . '\temp')) {
            mkdir($dir . '\temp');
        }
        if (!is_file($dir . '\Azure.CodeSigning.Dlib.dll')) {
            file_put_contents($dir . '\Azure.CodeSigning.Dlib.dll', self::program(0x8664));
        }
        file_put_contents($dir . '\program.exe', 'a program');
        file_put_contents($dir . '\signtool.cmd', implode("\r\n", [
            '@echo off',
            '>>"%RECORD%" echo args: %*',
            '>>"%RECORD%" echo tenant=%AZURE_TENANT_ID%;client=%AZURE_CLIENT_ID%;secret=%AZURE_CLIENT_SECRET%;',
            'if "%1"=="sign" copy /y /b "%TEMP%\tabularr-signing-*.json" "%RECORDDIR%\metadata-copy.json" >nul',
            'if "%1"=="sign" exit /b 0',
            'if "%STUBVERIFY%"=="pass" exit /b 0',
            "echo AADSTS700016: Application with identifier '%AZURE_CLIENT_ID%' was not found in the directory '%AZURE_TENANT_ID%'. Secret %AZURE_CLIENT_SECRET%. 1>&2",
            'exit /b 1',
            '',
        ]));
        $config = $dir . '\signing.json';
        if ($change !== null) {
            file_put_contents($config, json_encode([
                'endpoint' => 'https://wus2.codesigning.azure.net/', 'account' => 'Example', 'profile' => 'example-public',
                'tenant_id' => self::TENANT, 'client_id' => self::CLIENT, 'client_secret' => self::SECRET, ...$change,
            ], JSON_THROW_ON_ERROR));
        }

        $process = new Process(
            ['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $this->path(self::SIGN),
                '-Config', $config, ...($named ? ['-SignTool', $dir . '\signtool.cmd', '-Dlib', $dir . '\Azure.CodeSigning.Dlib.dll'] : []),
                ...($extra === [] ? ['-Path', $dir . '\program.exe'] : $extra)],
            null,
            ['RECORD' => $dir . '\record.txt', 'RECORDDIR' => $dir, 'STUBVERIFY' => $verify, 'TEMP' => $dir . '\temp', 'TMP' => $dir . '\temp'],
        );
        $process->setTimeout(120);
        $process->run();

        return ['status' => $process->getExitCode(), 'text' => (string) preg_replace('/\s+/', ' ', $process->getOutput() . $process->getErrorOutput())];
    }

    /** The first bytes of a program file for the given machine, as far as its PE header. */
    private static function program(int $machine): string
    {
        return str_pad('MZ', 0x3C, "\0") . pack('V', 0x40) . "PE\0\0" . pack('v', $machine) . str_repeat("\0", 64);
    }

    private function windowsDirectory(): string
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('sign-file.ps1 and build-installer.ps1 run under Windows PowerShell.');
        }

        return str_replace('/', '\\', $this->createTemporaryDirectory('windows-code-signing'));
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

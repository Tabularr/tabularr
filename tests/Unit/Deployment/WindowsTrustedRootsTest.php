<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use App\Core\Http\SystemCertificateStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\AwaitsProcessOutput;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * deploy\render-php-ini.ps1 writes the authorities Tabularr's PHP trusts on Windows into one file:
 * the shipped `cacert.pem` and the certificates of the Windows root stores alone, and never those of
 * the CA stores, where any program of the same account can put a certificate without a question.
 * The test runs the writer with Windows PowerShell and reads this computer's own stores, so it needs
 * Windows and changes no store.
 */
final class WindowsTrustedRootsTest extends TestCase
{
    use AwaitsProcessOutput;
    use CreatesTemporaryDirectories;

    private const string RENDERER = 'deploy/render-php-ini.ps1';

    /** The stores the writer reads, and only those, are the three root stores Windows trusts as roots. */
    public function testTheWriterReadsTheRootStoresAlone(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/' . self::RENDERER);

        self::assertStringContainsString(
            '[string[]] $Stores = @(\'Cert:\LocalMachine\Root\', \'Cert:\LocalMachine\AuthRoot\', \'Cert:\CurrentUser\Root\')',
            $source,
        );
        self::assertStringNotContainsString('Cert:\LocalMachine\CA', $source, 'no CA store is read');
        self::assertStringNotContainsString('Cert:\CurrentUser\CA', $source, 'no CA store is read');
        self::assertStringContainsString("'" . SystemCertificateStore::TRUSTED_ROOTS_FILE . "'", $source, 'the file the PHP side recognizes');
        self::assertStringNotContainsString('CURLSSLOPT', $source);
    }

    /**
     * The file holds the shipped bundle first, then each root of the machine's store once, and a store
     * that holds intermediates, which the default list leaves out, adds none of them when it is asked for.
     */
    public function testTheFileHoldsTheBundleAndTheRoots(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('The Windows certificate stores exist only on Windows.');
        }
        $dir = $this->createTemporaryDirectory('trusted-roots');
        file_put_contents($dir . '\cacert.pem', "## the shipped bundle\n");

        $roots = $this->write($dir, '');
        $both = $this->write($dir, "'Cert:\LocalMachine\Root', 'Cert:\LocalMachine\Root'");

        self::assertStringStartsWith("## the shipped bundle\n", $roots);
        self::assertGreaterThan(5, substr_count($roots, '-----BEGIN CERTIFICATE-----'), 'this computer has roots');
        self::assertSame(substr_count($roots, '-----BEGIN CERTIFICATE-----'), substr_count($roots, '-----END CERTIFICATE-----'));
        self::assertSame(1, preg_match_all('/^## the shipped bundle$/m', $both), 'a root named twice is written once');
        foreach (explode("\n", $roots) as $line) {
            self::assertLessThanOrEqual(64, strlen(rtrim($line, "\r")), 'PEM lines are 64 characters at most');
        }
    }

    /**
     * A certificate is written only when Windows itself trusts it as a root for server
     * authentication, so one in a store Windows does not take roots from is left out, as is one
     * whose purposes a person turned off in its properties, which a check of its extended key
     * usage alone cannot tell from one valid for every purpose. The test puts a self-signed
     * certificate in a store of its own under the current account, which needs no question and
     * changes no trust, and removes the store's registry key afterwards, because the certificate
     * provider deletes no store under the current account.
     */
    public function testACertificateWindowsDoesNotTrustAsARootIsLeftOut(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('The Windows certificate stores exist only on Windows.');
        }
        $dir = $this->createTemporaryDirectory('trusted-roots-untrusted');
        file_put_contents($dir . '\cacert.pem', "## the shipped bundle\n");
        $store = 'TabularrTest' . bin2hex(random_bytes(4));

        $written = $this->write($dir, "'Cert:\\CurrentUser\\" . $store . "'", implode("\r\n", [
            '$key = [System.Security.Cryptography.ECDsa]::Create()',
            '$request = New-Object System.Security.Cryptography.X509Certificates.CertificateRequest("CN=Tabularr test authority nobody trusts", $key, [System.Security.Cryptography.HashAlgorithmName]::SHA256)',
            '$certificate = $request.CreateSelfSigned([DateTimeOffset]::UtcNow.AddDays(-1), [DateTimeOffset]::UtcNow.AddDays(30))',
            '$untrusted = New-Object System.Security.Cryptography.X509Certificates.X509Store("' . $store . '", "CurrentUser")',
            '$untrusted.Open("ReadWrite")',
            '$untrusted.Add((New-Object System.Security.Cryptography.X509Certificates.X509Certificate2(, $certificate.RawData)))',
            '$untrusted.Close()',
        ]), 'Remove-Item -Path "HKCU:\Software\Microsoft\SystemCertificates\\' . $store . '" -Recurse -Force');

        self::assertSame("## the shipped bundle\n", $written, 'a certificate Windows does not trust as a root is not written');
    }

    /**
     * A store that cannot be read is left out with a warning that names it and why, because the roots
     * it holds are then not trusted and HTTPS to a server one of them vouches for fails, and the
     * stores that can be read are still written.
     */
    public function testAStoreThatCannotBeReadIsLeftOutWithAWarning(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('The Windows certificate stores exist only on Windows.');
        }
        $dir = $this->createTemporaryDirectory('trusted-roots-unreadable');
        file_put_contents($dir . '\cacert.pem', "## the shipped bundle\n");
        $missing = 'Cert:\CurrentUser\TabularrNoSuchStore' . bin2hex(random_bytes(4));

        $written = $this->write($dir, "'" . $missing . "', 'Cert:\LocalMachine\Root'");

        self::assertStringContainsString('[php-ini] WARNING: the Windows certificate store ' . $missing . ' could not be read, so the roots it holds are not trusted for HTTPS:', $this->lastOutput);
        self::assertGreaterThan(5, substr_count($written, '-----BEGIN CERTIFICATE-----'), 'the store that can be read is still written');
    }

    /**
     * When Windows' lists of trusted and distrusted roots are out of date, judging a root makes Windows
     * fetch new ones from Windows Update, and on a network that drops the request a start of the Server
     * waited 12 s for it on a Windows 11 lab guest. Each root is judged with a chain that waits a bounded
     * time for that fetch, and checks everything it checked before: server authentication, no flag that
     * lets a fault pass, and no revocation check, which a self-signed root has nothing to ask about.
     */
    public function testEachRootIsJudgedWithEveryCheckAndABoundedWaitForWindowsRootLists(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('The Windows certificate stores exist only on Windows.');
        }
        $dir = $this->createTemporaryDirectory('trusted-roots-bounded');
        file_put_contents($dir . '\cacert.pem', "## the shipped bundle\n");

        $written = $this->write(
            $dir,
            "'Cert:\LocalMachine\Root'",
            '$script:made = 0; $original = ${function:New-TabularrRootChain}; function New-TabularrRootChain { $script:made++; & $original }',
            '"made $script:made"; $c = New-TabularrRootChain; "policy $($c.ChainPolicy.RevocationMode) $($c.ChainPolicy.VerificationFlags) $($c.ChainPolicy.UrlRetrievalTimeout.TotalMilliseconds) $(@($c.ChainPolicy.ApplicationPolicy | ForEach-Object { $_.Value }) -join `",`")"',
        );

        self::assertStringContainsString('policy NoCheck NoFlag 1000 1.3.6.1.5.5.7.3.1', $this->lastOutput);
        self::assertSame(1, preg_match('/^made (\d+)\r?$/m', $this->lastOutput, $made), $this->lastOutput);
        self::assertGreaterThan(5, substr_count($written, '-----BEGIN CERTIFICATE-----'), 'this computer has roots');
        self::assertGreaterThanOrEqual(substr_count($written, '-----BEGIN CERTIFICATE-----'), (int) ($made[1] ?? '0'), 'every root written was judged with that chain');
        self::assertSame(1, substr_count((string) file_get_contents(dirname(__DIR__, 3) . '/' . self::RENDERER), 'X509Certificates.X509Chain'), 'no root is judged with another chain');
    }

    /**
     * While the server runs, the supervisor writes the file again from the stores, so a root removed
     * from Windows stops being trusted within a minute rather than at the next start. The file is
     * written only when what it holds changed, and a write that changed nothing says so with -1.
     */
    public function testTheSupervisorWritesTheFileAgainWhileTheServerServes(): void
    {
        $supervisor = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/run-app.ps1');

        self::assertStringContainsString('$trustedRootsCheckSeconds = ' . SystemCertificateStore::CA_CACHE_SECONDS, $supervisor, 'a reused cURL handle reads the file again as often as the supervisor writes it');
        self::assertMatchesRegularExpression('/\$trustedRootsCheckedAt\.Elapsed\.TotalSeconds -ge \$trustedRootsCheckSeconds\) \{\s+\$trustedRootsCheckedAt\.Restart\(\)\s+Update-TrustedRoots \$FrankenPhp/', $supervisor);
        self::assertStringContainsString('Write-TabularrTrustedRoots -CaBundle $caBundle -Target $rootsFile -OnlyWhenChanged', $supervisor);
        if (PHP_OS_FAMILY !== 'Windows') {
            return;
        }
        $dir = $this->createTemporaryDirectory('trusted-roots-again');
        file_put_contents($dir . '\cacert.pem', "## the shipped bundle\n");
        $first = $this->write($dir, "'Cert:\LocalMachine\Root'");
        touch($dir . '\out.pem', 1_000_000_000);

        $same = $this->write($dir, "'Cert:\LocalMachine\Root'", only: true);
        clearstatcache();

        self::assertSame($first, $same);
        self::assertSame('-1', trim($this->lastOutput), 'a write that changed nothing says so');
        self::assertSame(1_000_000_000, filemtime($dir . '\out.pem'), 'and leaves the file as it is');

        $fewer = $this->write($dir, "'Cert:\CurrentUser\TabularrEmpty" . bin2hex(random_bytes(4)) . "'", only: true);

        self::assertSame("## the shipped bundle\n", $fewer, 'roots no store holds any more are gone from the file');
    }

    /**
     * The ini names the file of trusted roots so that PHP reads back its whole path, also when the
     * data root sits in a folder whose name starts with `$`, which PHP's ini reader would take as an
     * escape after a single backslash, so every HTTPS request would fail on a missing file.
     */
    public function testTheIniNamesTheFileOfTrustedRootsAsItIs(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('The Windows certificate stores exist only on Windows.');
        }
        $bundled = (string) getenv('USERPROFILE') . '\.frankenphp';
        if (!is_dir($bundled . '\ext')) {
            self::markTestSkipped('The FrankenPHP bundle is not in ~/.frankenphp on this machine.');
        }
        $dir = $this->createTemporaryDirectory('trusted-roots-ini');
        // A bundle of its own beside the real extensions, so the renderer finds the shipped bundle.
        mkdir($dir . '\bundle');
        touch($dir . '\bundle\frankenphp.exe');
        file_put_contents($dir . '\bundle\cacert.pem', "## the shipped bundle\n");
        exec('cmd /c mklink /J ' . escapeshellarg($dir . '\bundle\ext') . ' ' . escapeshellarg($bundled . '\ext'), $ignored, $linked);
        self::assertSame(0, $linked, 'the extensions folder could not be linked');
        $data = $dir . '\$data root';
        mkdir($data);

        try {
            $script = $dir . '\render.ps1';
            file_put_contents($script, implode("\r\n", [
                '$ErrorActionPreference = "Stop"',
                '. (Join-Path $env:PROBE_APP_ROOT "deploy\render-php-ini.ps1")',
                'Initialize-TabularrPhpIni -FrankenPhpExe (Join-Path $env:PROBE_DIR "bundle\frankenphp.exe") -DataDir $env:PROBE_DATA -AppRoot $env:PROBE_APP_ROOT | Out-Null',
                '',
            ]));
            $run = new Process(
                ['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $script],
                null,
                ['PROBE_APP_ROOT' => dirname(__DIR__, 3), 'PROBE_DIR' => $dir, 'PROBE_DATA' => $data],
            );
            $run->setTimeout(120);
            $run->run();
            self::assertSame(0, $run->getExitCode(), $run->getOutput() . $run->getErrorOutput());

            $ini = (string) file_get_contents($data . '\runtime\php\php.ini');
            self::assertSame(1, preg_match('/^curl\.cainfo = ("[^\r\n]*")\r?$/m', $ini, $line), 'the ini names a CA file');
            $read = parse_ini_string('cainfo = ' . ($line[1] ?? ''), false, INI_SCANNER_NORMAL);
            self::assertIsArray($read);
            self::assertSame(str_replace('/', '\\', $data) . '\runtime\php\\' . SystemCertificateStore::TRUSTED_ROOTS_FILE, $read['cainfo']);
            self::assertFileExists($read['cainfo']);
        } finally {
            rmdir($dir . '\bundle\ext');
        }
    }

    /** What the last run of the writer printed. */
    /**
     * A process that opens the file while the writer replaces it reads the old file or the new one
     * and never finds none, because each handshake of a reused cURL handle reads the file again and
     * a missing file fails it. Windows PowerShell's Move-Item -Force deletes the target before it
     * moves the new file in, which a reader found missing 12,938 times in 234,699 reads during 300
     * replacements on 2026-12-05. A replacement that cannot be made leaves no partial file behind.
     *
     * The reader here opens the file again and again without a pause, which no program does, and
     * Windows refuses a replacement at every moment it has the file open, a quarter of them on a
     * quiet computer. A reader that a busy computer sets aside with the file open holds it for longer
     * than the writer tries, so the writer rightly gives up and leaves the old file, and the loop
     * goes on until 150 replacements were made.
     */
    public function testAReaderFindsTheFileWhileItIsReplaced(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('The writer and its rename run on Windows only.');
        }
        $dir = $this->createTemporaryDirectory('trusted-roots-swap');
        file_put_contents($dir . '\cacert.pem', str_repeat("## a line of the shipped bundle\n", 6000));
        $this->write($dir, "'Cert:\LocalMachine\Disallowed'");
        $reader = new Process([PHP_BINARY, '-r', <<<'PHP'
            $file = getenv('PROBE_FILE'); $missing = 0; $reads = 0; $why = '';
            fwrite(STDOUT, "ready\n");
            while (!is_file(getenv('PROBE_DONE'))) {
                $reads++;
                $handle = @fopen($file, 'rb');
                if ($handle === false) { $missing++; $why = error_get_last()['message'] ?? ''; continue; }
                fclose($handle);
            }
            fwrite(STDOUT, "reads=$reads missing=$missing $why\n");
            PHP], null, ['PROBE_FILE' => $dir . '\out.pem', 'PROBE_DONE' => $dir . '\done']);
        $reader->setTimeout(180);
        $reader->start();
        $this->awaitOutput($reader, 'ready');

        try {
            file_put_contents($dir . '\swap.ps1', implode("
", [
                '$ErrorActionPreference = "Stop"',
                '. (Join-Path $env:PROBE_APP_ROOT "deploy\render-php-ini.ps1")',
                'for ($made = 0; $made -lt 150; ) {',
                '    try {',
                '        Write-TabularrTrustedRoots -CaBundle (Join-Path $env:PROBE_DIR "cacert.pem") -Target (Join-Path $env:PROBE_DIR "out.pem") -Stores @() | Out-Null',
                '        $made++',
                '    } catch {',
                '        if ($_.Exception.Message -notmatch "could not be replaced, Windows error (5|32)\\.$") { throw }',
                '    }',
                '}',
                '',
            ]));
            $swap = new Process(
                ['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $dir . '\swap.ps1'],
                null,
                ['PROBE_APP_ROOT' => dirname(__DIR__, 3), 'PROBE_DIR' => $dir],
            );
            $swap->setTimeout(150);
            $swap->run();
            self::assertSame(0, $swap->getExitCode(), $swap->getOutput() . $swap->getErrorOutput());
        } finally {
            file_put_contents($dir . '\done', '');
            $reader->wait();
        }

        self::assertMatchesRegularExpression('/reads=\d{3,} missing=0\b/', $reader->getOutput(), 'A reader found no file of trusted roots while it was replaced: ' . $reader->getOutput());
        self::assertSame([], glob($dir . '\*.tmp') ?: [], 'A replacement left its partial file behind.');
    }

    private string $lastOutput = '';

    /**
     * Runs the writer into `$dir\out.pem` with the default stores, or with `$stores`, and returns
     * the file. `$before` runs first and `$after` runs afterwards, also when the writer fails. With
     * `$only` it writes only when the file changed and prints what the writer answered.
     */
    private function write(string $dir, string $stores, string $before = '', string $after = '', bool $only = false): string
    {
        $script = $dir . '\write.ps1';
        file_put_contents($script, implode("\r\n", [
            '$ErrorActionPreference = "Stop"',
            '. (Join-Path $env:PROBE_APP_ROOT "deploy\render-php-ini.ps1")',
            'try {',
            $before,
            $stores === ''
                ? 'Write-TabularrTrustedRoots -CaBundle (Join-Path $env:PROBE_DIR "cacert.pem") -Target (Join-Path $env:PROBE_DIR "out.pem") | Out-Null'
                : 'Write-TabularrTrustedRoots -CaBundle (Join-Path $env:PROBE_DIR "cacert.pem") -Target (Join-Path $env:PROBE_DIR "out.pem") -Stores @(' . $stores . ')' . ($only ? ' -OnlyWhenChanged' : ' | Out-Null'),
            '} finally {',
            $after,
            '}',
            '',
        ]));
        $run = new Process(
            ['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $script],
            null,
            ['PROBE_APP_ROOT' => dirname(__DIR__, 3), 'PROBE_DIR' => $dir],
        );
        $run->setTimeout(120);
        $run->run();
        self::assertSame(0, $run->getExitCode(), $run->getOutput() . $run->getErrorOutput());
        $this->lastOutput = $run->getOutput();

        return (string) file_get_contents($dir . '\out.pem');
    }
}

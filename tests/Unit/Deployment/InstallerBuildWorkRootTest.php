<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Each checkout builds its installer in a folder of its own, one build of a checkout runs at a
 * time, and a stage whose paths would pass MAX_PATH is refused before ISCC or Copy-Item fails.
 *
 * The behavioral half runs the script's own functions under Windows PowerShell. The wiring half
 * reads the script, because the folders and the checks only matter where the build uses them.
 */
final class InstallerBuildWorkRootTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string SCRIPT = 'deploy/windows/installer/build-installer.ps1';

    private const string SQLITE_SCRIPT = 'deploy/windows/sqlite/build-sqlite.ps1';

    /** @var list<string> */
    private const array FUNCTIONS = ['Get-BuildWorkRoot', 'Lock-BuildWorkRoot', 'Measure-CopiedPaths', 'Assert-FitsUnderMaxPath'];

    public function testTwoCheckoutsGetTwoFoldersAndOneCheckoutAlwaysTheSame(): void
    {
        $output = $this->runProbe([
            '$a = Get-BuildWorkRoot "C:\\src\\one" "C:\\base"',
            '$b = Get-BuildWorkRoot "C:\\src\\two" "C:\\base"',
            '$c = Get-BuildWorkRoot "c:\\SRC\\One\\" "C:\\base"',
            '[Console]::Out.Write($a + "|" + $b + "|" + $c)',
        ]);

        [$one, $two, $oneAgain] = explode('|', $output);
        self::assertMatchesRegularExpression('/^C:\\\\base\\\\[0-9a-f]{8}$/', $one);
        self::assertNotSame($one, $two);
        self::assertSame($one, $oneAgain, 'Case and a trailing separator do not make a second folder for one checkout.');
    }

    public function testASecondBuildOfOneCheckoutIsRefusedWhileTheFirstRuns(): void
    {
        $root = $this->createTemporaryDirectory('installer-work-root') . '\\work';
        $output = $this->runProbe([
            '$first = Lock-BuildWorkRoot ' . $this->quote($root),
            'try { $null = Lock-BuildWorkRoot ' . $this->quote($root) . '; [Console]::Out.Write("second|") }',
            'catch { [Console]::Out.Write("refused:" + $_.Exception.Message + "|") }',
            '$first.Dispose()',
            '$again = Lock-BuildWorkRoot ' . $this->quote($root),
            '$again.Dispose()',
            '[Console]::Out.Write("again")',
        ]);

        self::assertStringStartsWith('refused:Another installer build of this checkout is running', $output);
        self::assertStringEndsWith('|again', $output, 'The folder is free again once the first build lets go.');
    }

    public function testAStagedPathPastMaxPathIsRefusedNamingTheFile(): void
    {
        $source = $this->createTemporaryDirectory('installer-max-path');
        $name = str_repeat('f', 20) . '.php';
        file_put_contents($source . '/' . $name, '<?php');
        $fits = 'C:\\' . str_repeat('s', 259 - 3 - 1 - strlen($name));
        $tooLong = $fits . 'x';

        $output = $this->runProbe([
            'Assert-FitsUnderMaxPath (Measure-CopiedPaths ' . $this->quote($source) . ' ' . $this->quote($fits) . ')',
            '[Console]::Out.Write("fits|")',
            'try { Assert-FitsUnderMaxPath (Measure-CopiedPaths ' . $this->quote($source) . ' ' . $this->quote($tooLong) . ') }',
            'catch { [Console]::Out.Write($_.Exception.Message) }',
        ]);

        self::assertSame(
            'fits|' . $tooLong . '\\' . $name . ' is 260 characters, past the 259 Windows allows Copy-Item and ISCC. '
            . 'Pass -WorkDir with a shorter folder.',
            $output,
        );
    }

    public function testAStagedFolderPastItsLimitIsRefusedNamingTheFolder(): void
    {
        $source = $this->createTemporaryDirectory('installer-max-folder');
        mkdir($source . '/d');
        file_put_contents($source . '/d/a', '');
        $folder = 'C:\\' . str_repeat('s', 248 - 3 - 2);

        $output = $this->runProbe([
            'try { Assert-FitsUnderMaxPath (Measure-CopiedPaths ' . $this->quote($source) . ' ' . $this->quote($folder) . ') }',
            'catch { [Console]::Out.Write($_.Exception.Message) }',
        ]);

        self::assertSame(
            $folder . '\\d is 248 characters, past the 247 Windows allows a folder. Pass -WorkDir with a shorter folder.',
            $output,
        );
    }

    public function testTheBuildStagesAndCompilesInsideItsOwnWorkRoot(): void
    {
        $source = $this->source(self::SCRIPT);

        self::assertStringNotContainsString('GetTempPath', $source, 'The stage must not depend on a TEMP a session can lengthen.');
        foreach ([
            "\$stageDir = Join-Path \$workRoot 'stage'",
            "\$sqliteDist = Join-Path \$workRoot 'sqlite'",
            "-WorkDir (Join-Path \$workRoot 'sqlite-build')",
            "\$shellDist = Join-Path \$workRoot 'shell'",
        ] as $line) {
            self::assertStringContainsString($line, $source);
        }

        $sqlite = $this->source(self::SQLITE_SCRIPT);
        self::assertStringContainsString('$work = $WorkDir', $sqlite, 'build-sqlite.ps1 must build where it is told.');
    }

    public function testTheLockAndBothChecksComeBeforeWhatTheyGuard(): void
    {
        $source = $this->source(self::SCRIPT);

        $lockAt = strpos($source, '$buildLock = Lock-BuildWorkRoot $workRoot');
        $checkoutCheckAt = strpos($source, "Assert-FitsUnderMaxPath (Measure-CopiedPaths \$source (Join-Path \$stageDir \$item))");
        $removeAt = strpos($source, 'Remove-Item -LiteralPath $stageDir -Recurse -Force');
        $stageCheckAt = strpos($source, 'Assert-FitsUnderMaxPath (Measure-CopiedPaths $stageDir $stageDir)');
        $isccAt = strpos($source, '& $Iscc ');
        $releaseAt = strrpos($source, '$buildLock.Dispose()');

        self::assertIsInt($lockAt, 'build-installer.ps1 must lock its work root.');
        self::assertIsInt($checkoutCheckAt, "build-installer.ps1 must measure the checkout's files before copying them.");
        self::assertIsInt($removeAt);
        self::assertIsInt($stageCheckAt, 'build-installer.ps1 must measure the whole stage before ISCC.');
        self::assertIsInt($isccAt);
        self::assertIsInt($releaseAt);
        self::assertLessThan($removeAt, $lockAt, 'The lock is taken before the stage is deleted.');
        self::assertLessThan($removeAt, $checkoutCheckAt);
        self::assertLessThan($isccAt, $stageCheckAt);
        self::assertGreaterThan($isccAt, $releaseAt);
        self::assertMatchesRegularExpression('/^trap \{\n\s+if \(\$null -ne \$buildLock\) \{ \$buildLock\.Dispose\(\) \}\n\s+break\n\}$/m', $source);
    }

    /** @param list<string> $lines */
    private function runProbe(array $lines): string
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('build-installer.ps1 runs under Windows PowerShell.');
        }

        $dir = $this->createTemporaryDirectory('installer-work-root-probe');
        file_put_contents($dir . '/functions.ps1', $this->functions());
        file_put_contents($dir . '/probe.ps1', implode("\n", [
            '$ErrorActionPreference = "Stop"',
            '. (Join-Path $PSScriptRoot "functions.ps1")',
            ...$lines,
            '',
        ]));

        $process = new Process([
            'powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass',
            '-File', $dir . '/probe.ps1',
        ]);
        $process->setTimeout(null);
        $process->run();

        self::assertTrue($process->isSuccessful(), $process->getErrorOutput() . $process->getOutput());

        return $process->getOutput();
    }

    private function quote(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }

    private function source(string $script): string
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/' . $script);
        self::assertIsString($source);

        return $source;
    }

    private function functions(): string
    {
        $source = $this->source(self::SCRIPT);
        $functions = '';
        foreach (self::FUNCTIONS as $name) {
            $start = strpos($source, 'function ' . $name);
            self::assertIsInt($start, 'build-installer.ps1 no longer defines ' . $name . '.');
            $end = strpos($source, "\n}\n", $start);
            self::assertIsInt($end);
            $functions .= substr($source, $start, $end - $start + 3) . "\n";
        }

        return $functions;
    }
}

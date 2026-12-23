<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * On Windows, Tabularr does not start PHP when an extension file the shipped php.ini loads is
 * missing from the bundle's `ext` folder, and it says which file is missing and what to do.
 *
 * The renderer, `deploy\render-php-ini.ps1`, throws the sentence before it writes a php.ini,
 * the supervisor, `deploy\run-app.ps1`, refuses the start with it, and Setup's
 * `post-install.ps1` stops with it. Each test builds a stand-in bundle, a `frankenphp.exe` that
 * is never run and an `ext` folder of empty files, because only the files' presence is checked.
 */
final class WindowsMissingPhpExtensionStopsTheStartTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testTheRendererNamesTheMissingFileAndWritesNoIni(): void
    {
        $root = $this->windowsRoot('render-missing-extension');
        $bundle = $this->standInBundle($root, ['php_gd.dll']);

        $output = $this->renderIn($root, $bundle);

        $missing = $bundle . '\ext\php_gd.dll';
        self::assertStringContainsString(
            'Tabularr was not started, because its PHP runtime is missing the file ' . $missing . '.',
            $output,
        );
        self::assertStringContainsString('exclude ' . $this->repository() . '.', $output);
        self::assertFileDoesNotExist($root . '\data\runtime\php\php.ini');
    }

    public function testTheRendererNamesEveryMissingFile(): void
    {
        $root = $this->windowsRoot('render-two-missing');
        $bundle = $this->standInBundle($root, ['php_gd.dll', 'php_intl.dll']);

        $output = $this->renderIn($root, $bundle);

        self::assertStringContainsString(
            'missing the files ' . $bundle . '\ext\php_intl.dll, ' . $bundle . '\ext\php_gd.dll.',
            $output,
        );
        self::assertStringContainsString('Antivirus may have quarantined them', $output);
    }

    public function testTheRendererWritesTheIniWhenEveryFileIsThere(): void
    {
        $root = $this->windowsRoot('render-every-extension');
        $bundle = $this->standInBundle($root, []);

        $output = $this->renderIn($root, $bundle);

        self::assertStringNotContainsString('was not started', $output);
        self::assertFileExists($root . '\data\runtime\php\php.ini', $output);
    }

    /**
     * A name the template writes without its file name, `extension=gd`, and an extension folder
     * given as an absolute path, are both looked for where PHP looks for them.
     */
    public function testTheCheckFollowsTheTemplatesOwnSpelling(): void
    {
        $root = $this->windowsRoot('render-spelling');
        $bundle = $this->standInBundle($root, []);
        $elsewhere = $root . '\elsewhere';
        mkdir($elsewhere);
        $appRoot = $root . '\app';
        mkdir($appRoot . '\deploy', 0777, true);
        file_put_contents($appRoot . '\deploy\php.windows.ini', implode("\n", [
            '; extension=php_commented.dll',
            'extension_dir = "' . $elsewhere . '"',
            'extension=gd',
            'extension = "php_sqlite3.dll" ; the datastore',
            '',
        ]));
        touch($elsewhere . '\php_sqlite3.dll');

        $output = $this->runPowerShell($root, [
            '. (Join-Path $env:PROBE_REPOSITORY "deploy\render-php-ini.ps1")',
            'Get-TabularrPhpExtensionFiles -FrankenPhpExe (Join-Path $env:PROBE_BUNDLE "frankenphp.exe") -Template (Join-Path $env:PROBE_APP "deploy\php.windows.ini")',
            '"problem: " + (Get-TabularrPhpExtensionProblem -FrankenPhpExe (Join-Path $env:PROBE_BUNDLE "frankenphp.exe") -AppRoot $env:PROBE_APP)',
        ], ['PROBE_BUNDLE' => $bundle, 'PROBE_APP' => $appRoot]);

        $lines = array_values(array_filter(array_map('trim', explode("\n", $output))));
        self::assertSame($elsewhere . '\php_gd.dll', $lines[0], $output);
        self::assertSame($elsewhere . '\php_sqlite3.dll', $lines[1], $output);
        self::assertStringContainsString('missing the file ' . $elsewhere . '\php_gd.dll.', $lines[2], $output);
    }

    public function testTheSupervisorRefusesTheStartWithTheSentence(): void
    {
        $root = $this->windowsRoot('run-app-missing-extension');
        $repository = $this->repository();
        $appRoot = $root . '\app';
        foreach (['deploy/run-app.ps1', 'deploy/render-php-ini.ps1', 'deploy/php.windows.ini', 'deploy/windows/startup-issue.ps1', 'deploy/windows/app-processes.ps1'] as $file) {
            $target = $appRoot . '\\' . str_replace('/', '\\', $file);
            if (!is_dir(dirname($target))) {
                mkdir(dirname($target), 0777, true);
            }
            copy($repository . '/' . $file, $target);
        }
        $bundle = $this->standInBundle($root, ['php_gd.dll']);
        mkdir($root . '\data\runtime', 0777, true);

        $output = $this->runPowerShell($root, [
            '& (Join-Path $env:PROBE_APP "deploy\run-app.ps1") -Port 1 -DataDir (Join-Path $env:PROBE_ROOT "data") -FrankenPhp (Join-Path $env:PROBE_BUNDLE "frankenphp.exe") -Caddyfile (Join-Path $env:PROBE_ROOT "Caddyfile")',
            '"supervisor exit $LASTEXITCODE"',
        ], ['PROBE_BUNDLE' => $bundle, 'PROBE_APP' => $appRoot, 'PROBE_ROOT' => $root]);

        self::assertStringContainsString('supervisor exit 78', $output);
        $issue = (string) file_get_contents($root . '\data\runtime\startup\startup-issue.txt');
        self::assertStringContainsString(
            'Tabularr was not started, because its PHP runtime is missing the file ' . $bundle . '\ext\php_gd.dll.',
            $issue,
            $output,
        );
        self::assertFileDoesNotExist($root . '\data\runtime\php\php.ini');
    }

    /**
     * Setup's last step stops on the sentence before it renders the ini, because its own
     * failures reach Setup's dialog through the startup issue its trap writes.
     */
    public function testSetupsLastStepStopsOnTheSentenceBeforeItRenders(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/windows/installer/post-install.ps1');
        $check = strpos($script, '$extensionProblem = Get-TabularrPhpExtensionProblem -FrankenPhpExe $frankenPhp -AppRoot $AppDir');
        $throw = strpos($script, 'throw $extensionProblem');
        $render = strpos($script, 'Initialize-TabularrPhpIni -FrankenPhpExe $frankenPhp');
        $trap = strpos($script, 'Write-StartupIssue $DataDir $_.Exception.Message');
        $ready = strpos($script, '$script:issueFolderReady = $true');

        self::assertNotFalse($check);
        self::assertNotFalse($throw);
        self::assertNotFalse($render);
        self::assertNotFalse($trap);
        self::assertNotFalse($ready);
        self::assertLessThan($throw, $check);
        self::assertLessThan($render, $throw);
        self::assertLessThan($check, $ready, 'The startup issue folder is ready before the check, so the sentence reaches Setup.');
    }

    private function windowsRoot(string $name): string
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('The Windows renderer runs under Windows PowerShell.');
        }

        return str_replace('/', '\\', $this->createTemporaryDirectory($name));
    }

    private function repository(): string
    {
        return str_replace('/', '\\', dirname(__DIR__, 3));
    }

    /**
     * A bundle folder holding a stand-in `frankenphp.exe` and an empty file for every extension
     * the shipped template loads, except those in $missing.
     *
     * @param list<string> $missing
     */
    private function standInBundle(string $root, array $missing): string
    {
        $bundle = $root . '\bundle';
        mkdir($bundle . '\ext', 0777, true);
        touch($bundle . '\frankenphp.exe');
        $template = (string) file_get_contents($this->repository() . '\deploy\php.windows.ini');
        preg_match_all('/^extension=(\S+)$/m', $template, $names);
        self::assertNotEmpty($names[1]);
        foreach ($names[1] as $name) {
            if (!in_array($name, $missing, true)) {
                touch($bundle . '\ext\\' . $name);
            }
        }

        return $bundle;
    }

    private function renderIn(string $root, string $bundle): string
    {
        return $this->runPowerShell($root, [
            '. (Join-Path $env:PROBE_REPOSITORY "deploy\render-php-ini.ps1")',
            'try {',
            '    Initialize-TabularrPhpIni -FrankenPhpExe (Join-Path $env:PROBE_BUNDLE "frankenphp.exe") -DataDir (Join-Path $env:PROBE_ROOT "data") -AppRoot $env:PROBE_REPOSITORY | Out-Null',
            '    "rendered"',
            '} catch {',
            '    "refused: " + $_.Exception.Message',
            '}',
        ], ['PROBE_BUNDLE' => $bundle, 'PROBE_ROOT' => $root]);
    }

    /**
     * Runs the lines as a script with a UTF-8 mark, because Windows PowerShell 5.1 reads a
     * script without one in the ANSI code page, and returns what it wrote.
     *
     * @param list<string> $lines
     * @param array<string, string> $environment
     */
    private function runPowerShell(string $root, array $lines, array $environment): string
    {
        $script = $root . '\probe.ps1';
        file_put_contents($script, "\u{FEFF}" . implode("\r\n", array_merge(['$ErrorActionPreference = "Stop"'], $lines, [''])));
        $process = new Process(
            ['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $script],
            null,
            $environment + ['PROBE_REPOSITORY' => $this->repository(), 'PROBE_ROOT' => $root, 'PHPRC' => false],
        );
        $process->setTimeout(120);
        $process->run();

        return str_replace("\r\n", "\n", $process->getOutput() . $process->getErrorOutput());
    }
}

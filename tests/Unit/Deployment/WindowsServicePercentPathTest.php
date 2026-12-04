<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * `deploy\windows\install-service.ps1` refuses a path with two percent signs in its name before
 * it changes anything, because WinSW reads the text between them, such as %TEMP%, as the name of
 * an environment variable and puts its value in its place.
 *
 * A lab guest measured what happens without the refusal: given the data root `C:\lab\root %TEMP%
 * x`, the script removed the working service registration, and WinSW then failed on the log
 * folder `C:\lab\root C:\WINDOWS\TEMP x\logs`, so no service was left. Setup refuses such a
 * program folder on its own and always uses `%ProgramData%\Tabularr` as the data root, so only a
 * person who runs the script by hand with `-DataDir`, `-FrankenPhp`, `-Caddyfile`, or
 * `-ServiceDir` reaches this.
 *
 * Each test gives a `-WinSw` path that does not exist, so a script that lets the path through
 * stops at its next check, "winsw.exe not found", and nothing is registered on the host.
 */
final class WindowsServicePercentPathTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testADataRootWithTwoPercentSignsIsRefusedBeforeAnythingChanges(): void
    {
        $root = $this->windowsRoot('service-percent-data-root');
        $dataRoot = $root . '\root %TEMP% x';

        $output = $this->installService($root, ['-DataDir', $dataRoot]);

        self::assertStringContainsString(
            'The data root ' . $dataRoot . ' has two percent signs in its name.',
            $output,
        );
        self::assertStringContainsString('Choose a folder whose name has no more than one percent sign.', $output);
        self::assertStringNotContainsString('winsw.exe not found', $output);
        self::assertDirectoryDoesNotExist($dataRoot);
        self::assertFileDoesNotExist($root . '\service\tabularr.xml');
    }

    public function testAFrankenPhpPathWithTwoPercentSignsIsRefused(): void
    {
        $root = $this->windowsRoot('service-percent-frankenphp');
        $frankenPhp = $root . '\%A% and %B%\frankenphp.exe';

        $output = $this->installService($root, ['-DataDir', $root . '\data', '-FrankenPhp', $frankenPhp]);

        self::assertStringContainsString('The file ' . $frankenPhp . ' has two percent signs in its name.', $output);
    }

    public function testAServiceFolderWithTwoPercentSignsIsRefused(): void
    {
        $root = $this->windowsRoot('service-percent-service-folder');
        $serviceDir = $root . '\svc %TEMP%';

        $output = $this->installService($root, ['-DataDir', $root . '\data', '-ServiceDir', $serviceDir]);

        self::assertStringContainsString('The folder ' . $serviceDir . ' has two percent signs in its name.', $output);
    }

    public function testASinglePercentSignReachesTheNextCheck(): void
    {
        $root = $this->windowsRoot('service-one-percent');

        $output = $this->installService($root, ['-DataDir', $root . '\100% done']);

        self::assertStringNotContainsString('two percent signs', $output);
        self::assertStringContainsString('winsw.exe not found', $output);
    }

    private function windowsRoot(string $name): string
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('install-service.ps1 runs under Windows PowerShell.');
        }

        return str_replace('/', '\\', $this->createTemporaryDirectory($name));
    }

    /**
     * Runs install-service.ps1 from this repository with a WinSW that does not exist, a stand-in
     * frankenphp.exe, and a service folder under $root unless the arguments name others, and
     * returns what it wrote.
     *
     * @param list<string> $arguments
     */
    private function installService(string $root, array $arguments): string
    {
        $frankenPhp = $root . '\frankenphp.exe';
        touch($frankenPhp);
        $defaults = [
            '-WinSw' => $root . '\no-winsw.exe',
            '-FrankenPhp' => $frankenPhp,
            '-ServiceDir' => $root . '\service',
        ];
        $given = [];
        for ($i = 0; $i < count($arguments); $i += 2) {
            $given[$arguments[$i]] = $arguments[$i + 1];
        }
        $installService = str_replace('/', '\\', dirname(__DIR__, 3) . '/deploy/windows/install-service.ps1');
        $call = "& '" . $installService . "'";
        foreach ($given + $defaults as $name => $value) {
            $call .= ' ' . $name . " '" . str_replace("'", "''", $value) . "'";
        }
        // The exception's message is printed whole, because PowerShell wraps an error record at
        // the console's width.
        $script = $root . '\probe.ps1';
        file_put_contents($script, "\u{FEFF}" . implode("\r\n", ['try {', '    ' . $call, '} catch {', '    "refused: " + $_.Exception.Message', '}', '']));
        $process = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $script], null, ['PHPRC' => false]);
        $process->setTimeout(120);
        $process->run();

        return str_replace("\r\n", "\n", $process->getOutput() . $process->getErrorOutput());
    }
}

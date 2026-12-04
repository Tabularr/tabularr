<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Process\Process;

/**
 * Every PowerShell script under `deploy/` parses under Windows PowerShell 5.1.
 *
 * A script that does not parse runs no line at all. `verify-install.ps1` carried an unclosed
 * string and a carriage return inside a comment, and the Windows column of the lab sweep found
 * it only when the harness refused to start on a clean guest.
 */
final class PowerShellScriptsParseTest extends TestCase
{
    public function testEveryDeployScriptParses(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('The parser is Windows PowerShell\'s own.');
        }

        $scripts = $this->scripts();
        self::assertNotEmpty($scripts, 'No .ps1 file was found under deploy/.');

        $process = new Process([
            'powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-Command',
            '$input | ForEach-Object { $e = $null; '
            . '[void][System.Management.Automation.Language.Parser]::ParseFile($_, [ref]$null, [ref]$e); '
            . 'foreach ($x in $e) { "{0}:{1}: {2}" -f $_, $x.Extent.StartLineNumber, $x.Message } }',
        ]);
        $process->setInput(implode("\n", $scripts) . "\n");
        $process->setTimeout(null);
        $process->run();

        self::assertTrue($process->isSuccessful(), $process->getErrorOutput());
        self::assertSame('', trim($process->getOutput()), 'A deploy script does not parse.');
    }

    /**
     * @return list<string>
     */
    private function scripts(): array
    {
        $root = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'deploy';
        $found = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && strtolower($file->getExtension()) === 'ps1') {
                $found[] = $file->getPathname();
            }
        }
        sort($found);

        return $found;
    }
}

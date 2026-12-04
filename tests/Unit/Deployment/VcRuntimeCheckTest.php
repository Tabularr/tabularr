<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * `deploy\build.ps1 -CheckOnly` finds the C++ runtime the installer build refuses.
 *
 * On 2026-12-03 the check reported nothing missing while the build refused the runtime 14.44 of
 * Visual Studio 2022, because the pinned FrankenPHP 1.14.1 was linked by the toolset 14.52 and only
 * the build read the staged files. The check now judges the runtime the build would take against
 * the toolset `deploy/windows/frankenphp-files.json` pins, through `vc-runtime.ps1`, which both
 * dot-source.
 */
final class VcRuntimeCheckTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string SHARED = 'deploy/windows/installer/vc-runtime.ps1';

    /** @return iterable<string, array{string, string}> */
    public static function toolsets(): iterable
    {
        yield 'a runtime older than the toolset, as 14.44 against 14.52' => ['14.99', 'is older than the toolset 14.99 that linked the pinned FrankenPHP bundle, so the installer build would refuse it.'];
        yield 'a runtime as new as the toolset' => ['14.0', 'no problem'];
    }

    #[DataProvider('toolsets')]
    public function testTheCheckJudgesTheRuntimeTheBuildWouldTake(string $toolset, string $said): void
    {
        $dir = $this->windowsDirectory();
        $redist = $dir . '\vs\18\BuildTools\VC\Redist\MSVC\14.52.37025\x64\Microsoft.VC145.CRT';
        mkdir($redist, 0777, true);
        copy($this->systemVcRuntime(), $redist . '\vcruntime140.dll');

        $text = $this->askShared($dir, '$p = Get-VcRuntimeProblem (Find-VcRedistDir @((Join-Path $dir "vs"))) ([version] "' . $toolset . '"); if ($p) { $p } else { "no problem" }');

        self::assertStringContainsString($said, $text);
    }

    public function testNoRuntimeAtAllIsAProblemToo(): void
    {
        $dir = $this->windowsDirectory();

        $text = $this->askShared($dir, 'Get-VcRuntimeProblem (Find-VcRedistDir @((Join-Path $dir "missing"))) ([version] "14.52")');

        self::assertStringContainsString('No Microsoft C++ redistributable was found', $text);
    }

    /** The check reads the toolset the pin names, and the build and the check share one finder. */
    public function testTheCheckAndTheBuildReadThePinnedToolsetThroughOneFile(): void
    {
        $list = json_decode($this->read('deploy/windows/frankenphp-files.json'), true);
        self::assertIsArray($list);
        self::assertIsString($list['vc_toolset'] ?? null, 'frankenphp-files.json names no vc_toolset. Run deploy/windows/pin-frankenphp-files.py on the pinned zip.');
        self::assertMatchesRegularExpression('/^14\.[0-9]+$/', $list['vc_toolset']);

        $check = $this->read('deploy/build.ps1');
        self::assertStringContainsString("windows\\installer\\vc-runtime.ps1", $check);
        self::assertStringContainsString('Get-VcRuntimeProblem (Find-VcRedistDir (Get-VcRedistRoots))', $check);
        self::assertStringContainsString('.vc_toolset', $check);

        $build = $this->read('deploy/windows/installer/build-installer.ps1');
        self::assertStringContainsString("(Join-Path \$installerDir 'vc-runtime.ps1')", $build);
        self::assertStringContainsString('Find-VcRedistDir (Get-VcRedistRoots)', $build);
        self::assertStringNotContainsString('function Find-VcRedistDir', $build, 'The build keeps a finder of its own beside the shared one.');
        self::assertStringContainsString('vc_toolset', $this->read('deploy/windows/pin-frankenphp-files.py'));
    }

    private function askShared(string $dir, string $call): string
    {
        file_put_contents($dir . '\probe.ps1', implode("\n", [
            '$ErrorActionPreference = "Stop"',
            '$dir = $PSScriptRoot',
            '. "' . $this->path(self::SHARED) . '"',
            $call,
            '',
        ]));
        $process = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $dir . '\probe.ps1']);
        $process->setTimeout(null);
        $process->run();
        $text = $process->getOutput() . $process->getErrorOutput();
        self::assertSame(0, $process->getExitCode(), $text);

        return (string) preg_replace('/\s+/', ' ', $text);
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

    private function windowsDirectory(): string
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('vc-runtime.ps1 runs under Windows PowerShell.');
        }

        return str_replace('/', '\\', $this->createTemporaryDirectory('vc-runtime-check'));
    }

    private function read(string $relative): string
    {
        $text = file_get_contents(dirname(__DIR__, 3) . '/' . $relative);
        self::assertIsString($text, $relative);

        return $text;
    }

    private function path(string $relative): string
    {
        return str_replace('/', '\\', dirname(__DIR__, 3) . '/' . $relative);
    }
}

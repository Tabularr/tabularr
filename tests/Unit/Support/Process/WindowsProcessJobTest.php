<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Process;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Process\LeakedProcessGuardExtension;
use Tests\Support\Process\WindowsProcessJob;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The job object the leaked process guard reads, against a real Git for Windows bash script
 * whose parent exited, which is the process a tree kill misses.
 */
final class WindowsProcessJobTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testTheRunnerHasAGuardWhereverItCanHaveOne(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\' || !extension_loaded('ffi')) {
            self::markTestSkipped('The guard needs Windows and the FFI extension.');
        }

        self::assertSame('armed', LeakedProcessGuardExtension::state());
    }

    public function testAScriptWhoseParentExitedIsListedAndEnded(): void
    {
        $bash = self::gitBash();
        $job = WindowsProcessJob::forThisProcess();
        self::assertInstanceOf(WindowsProcessJob::class, $job, is_string($job) ? $job : '');

        $dir = $this->createTemporaryDirectory('process-job');
        $pidFile = $dir . '/fake.pid';
        // The fake ends itself after a minute, so a broken case leaves nothing for long.
        file_put_contents($dir . '/fake.sh', "#!/bin/bash\ncat /proc/\$\$/winpid > " . escapeshellarg($pidFile) . "\nn=0; while [ \$n -lt 600 ]; do sleep 0.1; n=\$((n + 1)); done\n");
        file_put_contents($dir . '/outer.sh', "#!/bin/bash\n" . escapeshellarg($dir . '/fake.sh') . " < /dev/null > /dev/null 2>&1 &\nexit 0\n");

        $outer = new Process([$bash, $dir . '/outer.sh']);
        $outer->setTimeout(30);
        $outer->run();
        self::assertTrue($outer->isSuccessful(), $outer->getErrorOutput());
        $fake = self::awaitPid($pidFile);

        self::assertContains($fake, $job->members());
        self::assertStringEndsWith('bash.exe', (string) $job->end($fake));
        self::assertNotContains($fake, $job->members());
        // The fake's own `sleep` is still the test's, so the case ends what it started.
        foreach ($job->members() as $member) {
            $job->end($member);
        }
    }

    private static function gitBash(): string
    {
        if (DIRECTORY_SEPARATOR !== '\\' || !extension_loaded('ffi')) {
            self::markTestSkipped('A job object needs Windows and the FFI extension.');
        }
        $git = new Process(['git', '--exec-path']);
        $git->run();
        // <git>/mingw64/libexec/git-core, three levels below the install.
        $bash = $git->isSuccessful() ? dirname(trim($git->getOutput()), 3) . '/bin/bash.exe' : '';
        if (!is_file($bash)) {
            self::markTestSkipped('Git for Windows bash is not installed.');
        }

        return $bash;
    }

    private static function awaitPid(string $pidFile): int
    {
        $deadline = microtime(true) + 30;
        while (microtime(true) < $deadline) {
            $pid = is_file($pidFile) ? (int) trim((string) file_get_contents($pidFile)) : 0;
            if ($pid > 0) {
                return $pid;
            }
            usleep(50_000);
        }

        self::fail('The fake never wrote its pid.');
    }
}

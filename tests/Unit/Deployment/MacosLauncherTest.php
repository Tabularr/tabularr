<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Compiles `deploy/macos/launcher.c`, the Mac app's server agent launcher, and runs it where the
 * shell launcher it replaces runs, which RunAppSupervisorTest covers. Whether macOS takes the
 * responsibility it disclaims is measured on a Mac, not here.
 *
 * It needs a C compiler in bash, so it runs on a Mac and on the Linux build rig and skips on
 * Windows, where Git for Windows ships none.
 */
final class MacosLauncherTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $bash;
    private string $root;
    private string $launcher;

    protected function setUp(): void
    {
        $bash = self::findBash();
        if ($bash === null) {
            self::markTestSkipped('No bash on this host.');
        }
        $this->bash = $bash;
        $this->root = $this->createTemporaryDirectory('macos-launcher');

        $compile = new Process([
            $this->bash,
            '-c',
            'cc=$(command -v cc || command -v clang || command -v gcc) || exit 127; "$cc" -O2 -Wall -Wextra -Werror -o "$1" "$2"',
            $this->bash,
            $this->root . '/Tabularr',
            dirname(__DIR__, 3) . '/deploy/macos/launcher.c',
        ]);
        $compile->run();
        if ($compile->getExitCode() === 127) {
            self::markTestSkipped('No C compiler in this bash to build deploy/macos/launcher.c with.');
        }
        self::assertTrue($compile->isSuccessful(), $compile->getErrorOutput());
        $this->launcher = $this->root . '/Tabularr';
    }

    /** launchd starts it by its full path, and run-app.sh runs as its child, with every argument. */
    public function testItRunsRunAppAsAChildLeadingItsOwnGroup(): void
    {
        $program = $this->program('opt/libexec');

        $process = new Process([$this->bash, '-c', 'echo "$$"; exec "$1" frankenphp run "a b"', $this->bash, $program . '/deploy/macos/Tabularr']);
        $process->run();
        [$pid, $line] = array_pad(explode("\n", trim($process->getOutput())), 2, '');
        [$script, $runPid, $parent, $group, $arguments] = array_pad(explode('|', $line), 5, '');

        self::assertSame($program . '/deploy/run-app.sh', $script, $process->getErrorOutput());
        self::assertSame($pid, $parent, 'The launcher stays as the process launchd started.');
        self::assertSame($runPid, $group, 'run-app.sh leads a process group of its own.');
        self::assertSame('frankenphp run a b', $arguments);
        self::assertSame(0, $process->getExitCode());
    }

    public function testItEndsWithRunAppsExitStatus(): void
    {
        $program = $this->program('libexec', 'exit 69');

        $process = new Process([$program . '/deploy/macos/Tabularr']);
        $process->run();

        self::assertSame(69, $process->getExitCode(), $process->getErrorOutput());
    }

    /** launchd's SIGTERM reaches run-app.sh, whose polite stop decides the status. */
    public function testAStopSignalReachesRunApp(): void
    {
        $program = $this->program('libexec', 'trap \'echo stopped; exit 7\' TERM; touch "$0.ready"; while :; do sleep 0.1; done');

        $process = new Process([$program . '/deploy/macos/Tabularr']);
        $process->start();
        $ready = $program . '/deploy/run-app.sh.ready';
        for ($i = 0; $i < 100 && !is_file($ready); $i++) {
            usleep(50_000);
        }
        self::assertFileExists($ready, $process->getErrorOutput());
        $process->signal(15);
        $process->wait();

        self::assertSame(7, $process->getExitCode(), $process->getErrorOutput());
        self::assertStringContainsString('stopped', $process->getOutput());
    }

    /** A run-app.sh killed by a signal ends the launcher by the same signal, as launchd would have seen it. */
    public function testARunAppKilledByASignalEndsTheLauncherTheSameWay(): void
    {
        $program = $this->program('libexec', 'kill -KILL $$');

        $process = new Process([$this->bash, '-c', '"$1"; echo "status=$?"', $this->bash, $program . '/deploy/macos/Tabularr']);
        $process->run();

        self::assertStringContainsString('status=137', $process->getOutput(), $process->getErrorOutput());
    }

    /** The folder before the last /macos/ is the program, as the script's ${0%/macos/*} reads it. */
    public function testAPathWithMacosTwiceResolvesFromTheLastOne(): void
    {
        $program = $this->program('macos/deploy-root');

        $process = new Process([$program . '/deploy/macos/Tabularr', 'run']);
        $process->run();

        self::assertStringStartsWith($program . '/deploy/run-app.sh|', trim($process->getOutput()), $process->getErrorOutput());
    }

    /** A start from a shell in the launcher's own folder still reaches run-app.sh. */
    public function testARelativeStartReachesRunApp(): void
    {
        $program = $this->program('libexec');

        $process = new Process([$this->bash, '-c', 'exec ./Tabularr frankenphp run'], $program . '/deploy/macos');
        $process->run();

        self::assertStringStartsWith('./../run-app.sh|', trim($process->getOutput()), $process->getErrorOutput());
        self::assertStringEndsWith('|frankenphp run', trim($process->getOutput()));
    }

    public function testAMissingRunAppIsReportedWithItsPath(): void
    {
        $program = $this->program('libexec');
        unlink($program . '/deploy/run-app.sh');

        $process = new Process([$program . '/deploy/macos/Tabularr']);
        $process->run();

        self::assertSame(126, $process->getExitCode());
        self::assertStringContainsString("Tabularr: could not run {$program}/deploy/run-app.sh: ", $process->getErrorOutput());
    }

    /** A program folder holding the compiled launcher and a run-app.sh that reports how it ran, then runs `$then`. */
    private function program(string $relative, string $then = ''): string
    {
        $program = $this->root . '/' . $relative;
        mkdir($program . '/deploy/macos', 0o777, true);
        copy($this->launcher, $program . '/deploy/macos/Tabularr');
        chmod($program . '/deploy/macos/Tabularr', 0o755);
        $report = 'echo "$0|$$|$PPID|$(ps -o pgid= -p $$ | tr -d \' \')|$*"';
        file_put_contents($program . '/deploy/run-app.sh', "#!/bin/sh\n{$report}\n{$then}\n");
        chmod($program . '/deploy/run-app.sh', 0o755);

        return $program;
    }

    /** bash, which on Windows is Git for Windows' own, never the WSL launcher in System32. */
    private static function findBash(): ?string
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            foreach (['/bin/bash', '/usr/bin/bash'] as $candidate) {
                if (is_executable($candidate)) {
                    return $candidate;
                }
            }

            return null;
        }
        $git = new Process(['git', '--exec-path']);
        $git->run();
        if (!$git->isSuccessful()) {
            return null;
        }
        // <git>/mingw64/libexec/git-core, three levels below the install.
        $candidate = dirname(trim($git->getOutput()), 3) . '/bin/bash.exe';

        return is_file($candidate) ? $candidate : null;
    }
}

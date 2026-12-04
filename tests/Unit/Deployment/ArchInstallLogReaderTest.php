<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Runs `arch_install_log` of `deploy/linux/verify-install.sh` under bash against pacman logs.
 *
 * T3 and T17 read the install script's lines from it. The fixture is the 13346 package's
 * fresh install on an arch-tpl lab clone, cut from that guest's `/var/log/pacman.log`, with its
 * claim code replaced. The later runs are appended here. On Windows the bash is Git for Windows'.
 */
final class ArchInstallLogReaderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string FIXTURE = __DIR__ . '/../../Fixtures/ArchInstallLog/fresh-install.log';

    private string $bash;

    protected function setUp(): void
    {
        $bash = self::bash();
        if ($bash === null) {
            self::markTestSkipped('No bash on this host to run verify-install.sh\'s functions with.');
        }
        $this->bash = $bash;
    }

    public function testAFreshInstallReadsItsReportAndItsEnableLine(): void
    {
        $lines = $this->read((string) file_get_contents(self::FIXTURE));

        self::assertContains('[tabularr] created the data folder /var/lib/tabularr', $lines);
        self::assertContains('    sudo pacman -Syu --needed ffmpeg mediainfo mkvtoolnix-cli inotify-tools', $lines);
        self::assertContains('    sudo systemctl enable --now tabularr', $lines);
    }

    /** A later run whose script stopped early must not pass on the earlier run's lines. */
    public function testOnlyTheNewestRunIsRead(): void
    {
        $lines = $this->read((string) file_get_contents(self::FIXTURE) . implode("\n", [
            '[2026-11-04T12:00:00+0000] [ALPM] transaction started',
            '[2026-11-04T12:00:00+0000] [ALPM] upgraded tabularr (0.1.0.13346beta-1 -> 0.1.0.13347beta-1)',
            '[2026-11-04T12:00:00+0000] [ALPM-SCRIPTLET] [tabularr] created the data folder /var/lib/tabularr',
            '[2026-11-04T12:00:01+0000] [ALPM-SCRIPTLET] Tabularr is installed but not set up, and it will not start.',
            '[2026-11-04T12:00:01+0000] [ALPM] error: command failed to execute correctly',
            '[2026-11-04T12:00:01+0000] [ALPM] transaction completed',
            '[2026-11-04T12:05:00+0000] [ALPM] transaction started',
            '[2026-11-04T12:05:00+0000] [ALPM] installed nano (8.6-1)',
            '[2026-11-04T12:05:00+0000] [ALPM] transaction completed',
            '',
        ]));

        self::assertSame([
            '[tabularr] created the data folder /var/lib/tabularr',
            'Tabularr is installed but not set up, and it will not start.',
        ], $lines);
    }

    public function testAReinstallThatPrintedNothingReadsAsEmpty(): void
    {
        $lines = $this->read((string) file_get_contents(self::FIXTURE)
            . "[2026-11-04T12:00:00+0000] [ALPM] reinstalled tabularr (0.1.0.13346beta-1)\n");

        self::assertSame([], $lines);
    }

    /** @return list<string> */
    private function read(string $log): array
    {
        $harness = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/linux/verify-install.sh');
        self::assertSame(
            1,
            preg_match('/^arch_install_log\(\) \{\n.*?^\}\n/ms', $harness, $match),
            'verify-install.sh no longer defines arch_install_log().',
        );

        $directory = $this->createTemporaryDirectory('arch-install-log');
        file_put_contents($directory . '/pacman.log', $log);
        file_put_contents($directory . '/probe.sh', "set -u\n" . ($match[0] ?? '') . "arch_install_log\n");

        $process = new Process(
            [$this->bash, $directory . '/probe.sh'],
            null,
            ['PACMAN_LOG' => str_replace('\\', '/', (string) realpath($directory . '/pacman.log'))],
        );
        $process->setTimeout(30);
        $process->run();
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        $output = rtrim($process->getOutput(), "\n");

        return $output === '' ? [] : explode("\n", $output);
    }

    /** Git for Windows' bash on Windows, and the system bash elsewhere. */
    private static function bash(): ?string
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
        $candidate = dirname(trim($git->getOutput()), 3) . '/bin/bash.exe';

        return is_file($candidate) ? $candidate : null;
    }
}

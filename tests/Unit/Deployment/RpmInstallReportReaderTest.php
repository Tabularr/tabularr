<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Runs the `.rpm` install report reader of `deploy/linux/verify-install.sh` T17 under bash
 * against dnf logs.
 *
 * The Fedora fixtures are dnf 5's own `dnf5.log` from two installs of 0.1.0.13346 on Fedora 44
 * in a lab, cut to the transaction, with the guest's address and its claim code replaced. Both
 * logs split a report line across two entries. On Windows the bash is Git for Windows'.
 */
final class RpmInstallReportReaderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string FIXTURES = __DIR__ . '/../../Fixtures/RpmInstallReport';

    /** The harness functions the probe loads, in the order they are defined. */
    private const array FUNCTIONS = [
        'rpm_is_el',
        'rpm_dnf_logs',
        'rpm_dnf5_posttrans_output',
        'media_tools_report',
        'report_names_tool',
        'rpm_install_report',
        'rpm_install_arguments',
        'rpm_weak_dependencies_off',
        'rpm_unnamed_tools',
    ];

    private string $bash;

    protected function setUp(): void
    {
        $bash = self::bash();
        if ($bash === null) {
            self::markTestSkipped('No bash on this host to run verify-install.sh\'s functions with.');
        }
        $this->bash = $bash;
    }

    public function testALineDnf5SplitAcrossTwoEntriesIsReadWhole(): void
    {
        $log = (string) file_get_contents(self::FIXTURES . '/fedora-default/dnf5.log');
        self::assertStringContainsString("Settings → Media Too\n", $log, 'The fixture no longer holds a split line.');

        $report = $this->probe('fedora-default', 'rpm_install_report');

        self::assertStringStartsWith("  A media tool is missing. Tabularr runs without it, and this waits:\n", $report);
        self::assertStringContainsString("\n    sudo dnf install --allowerasing ffmpeg\n", $report);
        self::assertStringEndsWith("\n  To use copies kept elsewhere, set their paths in Settings → Media Tools,\n  under Custom Executable Paths.\n\n", $report);
        self::assertSame('', $this->probe('fedora-default', 'rpm_unnamed_tools "ffmpeg " "$(rpm_install_report)"'));
    }

    /** A continuation that starts with a dot is neither a new line nor lost. */
    public function testASplitInsideACommandIsReadWhole(): void
    {
        self::assertStringContainsString(
            "\n    sudo dnf install https://mirrors.rpmfusion.org/free/fedora/rpmfusion-free-release-$(rpm -E %fedora).noarch.rpm\n",
            $this->probe('fedora-no-weak-deps', 'rpm_install_report'),
        );
    }

    /** The rotated log holds an earlier install whose report named FFmpeg alone. */
    public function testTheNewestTransactionsReportAndArgumentsAreRead(): void
    {
        $report = $this->probe('fedora-no-weak-deps', 'rpm_install_report');

        self::assertStringStartsWith("  Some media tools are missing. Tabularr runs without them, and these wait:\n", $report);
        self::assertStringContainsString("\n    sudo dnf install --allowerasing ffmpeg mediainfo mkvtoolnix inotify-tools\n", $report);
        self::assertSame('', $this->probe(
            'fedora-no-weak-deps',
            'rpm_unnamed_tools "ffmpeg mediainfo mkvmerge inotifywait " "$(rpm_install_report)"',
        ));
        self::assertStringContainsString(
            '--setopt=install_weak_deps=False',
            $this->probe('fedora-no-weak-deps', 'rpm_install_arguments'),
        );
    }

    public function testWeakDependenciesAreOffByTheInstallsSetoptOrByDnfsConfiguration(): void
    {
        self::assertStringContainsString(
            'the install ran with --setopt=install_weak_deps off',
            $this->probe('fedora-no-weak-deps', 'rpm_weak_dependencies_off', '1'),
        );
        self::assertSame('', $this->probe('fedora-default', 'rpm_weak_dependencies_off', '1'));
        self::assertSame(
            "dnf's configuration sets install_weak_deps=0\n",
            $this->probe('fedora-default', 'rpm_weak_dependencies_off', '0'),
        );
    }

    public function testAToolTheReportDoesNotNameIsReturned(): void
    {
        self::assertSame(
            'mediainfo mkvmerge ',
            $this->probe('fedora-default', 'rpm_unnamed_tools "ffmpeg mediainfo mkvmerge " "$(rpm_install_report)"'),
        );
    }

    public function testDnf4sWholeLinesAreRead(): void
    {
        $directory = $this->createTemporaryDirectory('rpm-install-report-dnf4');
        file_put_contents($directory . '/dnf.rpm.log', implode("\n", [
            '2026-10-11T10:00:00+0000 INFO   A media tool is missing. Tabularr runs without it, and this waits:',
            '2026-10-11T10:00:00+0000 INFO ',
            '2026-10-11T10:00:00+0000 INFO     mediainfo    reading what is inside each file',
            '2026-10-11T10:00:00+0000 INFO ',
            '2026-10-11T10:00:00+0000 INFO     sudo dnf install mediainfo',
            '2026-10-11T10:00:00+0000 INFO ',
            '2026-10-11T10:00:00+0000 INFO ' . str_repeat('-', 74),
            '',
        ]));

        self::assertSame(
            "  A media tool is missing. Tabularr runs without it, and this waits:\n\n"
            . "    mediainfo    reading what is inside each file\n\n    sudo dnf install mediainfo\n\n",
            $this->probe($directory, 'rpm_install_report'),
        );
        self::assertSame('', $this->probe($directory, 'rpm_unnamed_tools "mediainfo " "$(rpm_install_report)"'));
        self::assertSame("\n", $this->probe($directory, 'rpm_install_arguments'));
    }

    /** @return array<string, array{string, string}> */
    public static function osReleaseProvider(): array
    {
        return [
            'Rocky 8.10' => ["ID=\"rocky\"\nID_LIKE=\"rhel centos fedora\"\nVERSION_ID=\"8.10\"\n", 'el'],
            'AlmaLinux 8.10' => ["ID=\"almalinux\"\nID_LIKE=\"rhel centos fedora\"\nVERSION_ID=\"8.10\"\n", 'el'],
            'RHEL 8.10' => ["ID=\"rhel\"\nID_LIKE=\"fedora\"\nVERSION_ID=\"8.10\"\n", 'el'],
            'Rocky 9.8' => ["ID=\"rocky\"\nID_LIKE=\"rhel centos fedora\"\nVERSION_ID=\"9.8\"\n", 'el'],
            'Rocky 10.0' => ["ID=\"rocky\"\nID_LIKE=\"rhel centos fedora\"\nVERSION_ID=\"10.0\"\n", 'other'],
            'Fedora 44' => ["ID=fedora\nVERSION_ID=44\n", 'other'],
            'Oracle Linux 8' => ["ID=\"ol\"\nID_LIKE=\"fedora\"\nVERSION_ID=\"8.10\"\n", 'other'],
        ];
    }

    /** T17's EL branch takes the hosts HostDistribution reads as EL8 or EL9, and no other. */
    #[DataProvider('osReleaseProvider')]
    public function testTheEnterpriseLinuxBranchTakesEl8AndEl9Only(string $osRelease, string $expected): void
    {
        $directory = $this->createTemporaryDirectory('rpm-install-report-os-release');
        file_put_contents($directory . '/os-release', $osRelease);
        $file = str_replace('\\', '/', $directory . '/os-release');

        self::assertSame(
            $expected . "\n",
            $this->probe($directory, "OS_RELEASE_FILE='" . $file . "' rpm_is_el && echo el || echo other"),
        );
    }

    /**
     * Runs one call against a fixture folder, or an absolute folder, with `dnf --dump-main-config`
     * answering `install_weak_deps = $weakDependencies`.
     */
    private function probe(string $fixture, string $call, string $weakDependencies = '1'): string
    {
        $harness = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/linux/verify-install.sh');
        $functions = '';
        foreach (self::FUNCTIONS as $name) {
            self::assertSame(
                1,
                preg_match('/^' . $name . '\(\) \{\n.*?^\}\n/ms', $harness, $match),
                "verify-install.sh no longer defines {$name}().",
            );
            $functions .= $match[0] ?? '';
        }

        $directory = is_dir($fixture) ? $fixture : self::FIXTURES . '/' . $fixture;
        $script = $this->createTemporaryDirectory('rpm-install-report-probe') . '/probe.sh';
        file_put_contents($script, "set -u\n" . $functions
            . "dnf() { printf 'install_weak_deps = %s\\n' \"\$FAKE_WEAK_DEPS\"; }\n"
            . $call . "\n");

        $process = new Process(
            [$this->bash, $script],
            null,
            ['DNF_LOG_DIR' => str_replace('\\', '/', (string) realpath($directory)), 'FAKE_WEAK_DEPS' => $weakDependencies],
        );
        $process->setTimeout(30);
        $process->run();
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        return $process->getOutput();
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

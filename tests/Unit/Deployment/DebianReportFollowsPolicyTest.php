<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * What the `.deb`'s closing report and its removal say when `/usr/sbin/policy-rc.d` refuses a
 * service action, run with stand-ins for systemctl, policy-rc.d, and dpkg's tools.
 *
 * deb-systemd-invoke does nothing when policy-rc.d refuses, so an upgrade under such a policy
 * leaves the earlier version's server running from files dpkg has replaced, and a removal leaves
 * it running from files dpkg has deleted. On guest 815 the report then said the new version was
 * "installed and running" while the old server answered, and the removal said nothing of the
 * server at all. A service that an administrator turned off is reported as turned off whatever
 * policy-rc.d says, because it would stay stopped without the policy too.
 */
final class DebianReportFollowsPolicyTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @return iterable<string, array{string, bool, bool, int, string}> */
    public static function reports(): iterable
    {
        yield 'a server started before the upgrade, which the policy kept from restarting' => ['active', true, true, -600, '--state=not-restarted'];
        yield 'a server the upgrade restarted' => ['active', true, false, 600, '--startup-issue='];
        yield 'a server started before the upgrade, which did not restart for another reason' => ['active', true, false, -600, '--state=restart-failed'];
        yield 'a service the administrator turned off, under a refusing policy' => ['inactive', false, true, 0, '--state=turned-off'];
        yield 'an enabled service the policy kept from starting' => ['inactive', true, true, 0, '--state=not-allowed'];
        yield 'an enabled service with no policy' => ['inactive', true, false, 0, '--state=stopped'];
    }

    /**
     * @param string $active  What `systemctl is-active` answers.
     * @param int    $started When the server started, in seconds from the moment the package's files were written.
     */
    #[DataProvider('reports')]
    public function testTheClosingReportSaysWhatTheServiceDoes(string $active, bool $enabled, bool $refuses, int $started, string $expected): void
    {
        $said = $this->runScript('deploy/debian/postinst', ['triggered', 'tabularr-installed'], $active, $enabled, $refuses, $started);

        self::assertStringContainsString($expected, $said);
    }

    /** @return iterable<string, array{string, bool, bool}> */
    public static function removals(): iterable
    {
        yield 'remove, and the policy kept the server running' => ['remove', true, true];
        yield 'purge, and the policy kept the server running' => ['purge', true, true];
        yield 'remove, and the server stopped' => ['remove', false, false];
    }

    #[DataProvider('removals')]
    public function testARemovalSaysWhenTheServerStillRuns(string $action, bool $runs, bool $refuses): void
    {
        $said = $this->runScript('deploy/debian/postrm', [$action], $runs ? 'active' : 'inactive', false, $refuses, 0);

        self::assertStringContainsString('Tabularr was removed.', $said);
        if (!$runs) {
            self::assertStringNotContainsString('still runs', $said);
            return;
        }
        self::assertStringContainsString(
            'Tabularr Server still runs from the files that were removed, because /usr/sbin/policy-rc.d on this computer allowed no service to stop. This command stops it:',
            str_replace("\n", ' ', $said),
        );
        self::assertStringContainsString("\n    sudo systemctl stop tabularr\n", $said);
    }

    /**
     * Runs a maintainer script with stand-ins, and answers what it printed.
     *
     * @param list<string> $arguments
     */
    private function runScript(string $relative, array $arguments, string $active, bool $enabled, bool $refuses, int $started): string
    {
        $bash = self::bash();
        if ($bash === null) {
            self::markTestSkipped('No bash on this host to run the script with.');
        }
        $root = str_replace('\\', '/', $this->createTemporaryDirectory('deb-policy-report'));
        mkdir($root . '/bin');
        mkdir($root . '/data');
        $startedAt = time() + $started;
        $tools = [
            'frankenphp'        => "#!/bin/sh\necho \"summary \$*\"\n",
            'policy-rc.d'       => "#!/bin/sh\nexit " . ($refuses ? '101' : '0') . "\n",
            'bin/systemctl'     => "#!/bin/sh\ncase \"\$*\" in\n"
                . "*--quiet*is-active*|*is-active*--quiet*) [ {$active} = active ] ;;\n"
                . "*is-active*) echo {$active}; [ {$active} = active ] ;;\n"
                . '*is-enabled*) ' . ($enabled ? 'exit 0' : 'exit 1') . " ;;\n"
                . "*ActiveEnterTimestamp*) echo @{$startedAt} ;;\n"
                . "*) exit 0 ;;\nesac\n",
            'bin/dpkg-query'    => "#!/bin/sh\nexit 0\n",
            'bin/dpkg-trigger'  => "#!/bin/sh\nexit 0\n",
            'bin/deb-systemd-helper' => "#!/bin/sh\nexit 0\n",
        ];
        foreach ($tools as $name => $source) {
            file_put_contents($root . '/' . $name, $source);
            chmod($root . '/' . $name, 0755);
        }
        file_put_contents($root . '/summary.php', '');
        $source = $this->read($relative);
        $script = strtr($source, [
            'FRANKENPHP="$APP_DIR/runtime/frankenphp/frankenphp"' . "\n" => "FRANKENPHP='{$root}/frankenphp'\n",
            'SUMMARY="$APP_DIR/bin/install-summary.php"' . "\n"          => "SUMMARY='{$root}/summary.php'\n",
            'TOOL_REPORT="$APP_DIR/bin/tool-report.php"' . "\n"          => "TOOL_REPORT='{$root}/no-tool-report.php'\n",
            'POLICY=/usr/sbin/policy-rc.d' . "\n"                        => "POLICY='{$root}/policy-rc.d'\n",
            'DATA_ROOT=/var/lib/tabularr' . "\n"                         => "DATA_ROOT='{$root}/data'\n",
            '[ ! -d /run/systemd/system ]'                               => 'false',
            '[ -d /run/systemd/system ]'                                 => 'true',
            '[ -x /usr/bin/deb-systemd-helper ]'                         => 'false',
        ]);
        self::assertStringContainsString("POLICY='{$root}/policy-rc.d'", $script, "{$relative} no longer names policy-rc.d in POLICY, so this test checks nothing.");
        $process = new Process(
            [$bash, '-c', 'PATH="$FAKE_BIN:$PATH" "$BASH" -s -- "$@"', 'postinst', ...$arguments],
            null,
            ['FAKE_BIN' => ContainerEntrypointRefusalTest::posixPath($root . '/bin')],
        );
        $process->setInput($script);
        $process->setTimeout(30);
        $process->run();
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        return $process->getOutput();
    }

    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        self::assertFileExists($path, "{$relative} has moved, so this test checks nothing.");

        return str_replace("\r\n", "\n", (string) file_get_contents($path));
    }

    /** Git's own bash on Windows, because the `bash` on its PATH may be the one of WSL. */
    private static function bash(): ?string
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return is_executable('/bin/bash') ? '/bin/bash' : null;
        }
        $git = new Process(['git', '--exec-path']);
        $git->run();
        $candidate = dirname(trim($git->getOutput()), 3) . '/bin/bash.exe';

        return $git->isSuccessful() && is_file($candidate) ? $candidate : null;
    }
}

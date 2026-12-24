<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * What an update of a Linux package leaves running when its last script fails, run with stand-ins for
 * systemctl, journalctl, policy-rc.d, and the bundled runtime.
 *
 * The files are the new version's by then, and the old server went on with its own program file
 * replaced, so its pages opened and every run ended with "exec: php: not found".
 */
final class FailedSetupRestartsTheServiceTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root;

    protected function setUp(): void
    {
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('failed-setup'));
        foreach (['bin', 'app/deploy', 'app/bin', 'app/runtime/frankenphp', 'data', 'systemd'] as $folder) {
            mkdir($this->root . '/' . $folder, recursive: true);
        }
        file_put_contents($this->root . '/app/bin/install-summary.php', '');
        file_put_contents($this->root . '/pid', '100');
        file_put_contents($this->root . '/active', '1');
    }

    /** @return iterable<string, array{string}> */
    public static function packages(): iterable
    {
        yield 'the .deb' => ['deb'];
        yield 'the .rpm' => ['rpm'];
        yield 'Arch' => ['arch'];
    }

    #[DataProvider('packages')]
    public function testTheNewVersionRunsAndTheScriptSaysSo(string $package): void
    {
        $said = $this->restart($package);

        self::assertStringContainsString('[tabularr] the service was restarted and runs the new version', $said);
        self::assertSame('200', trim((string) file_get_contents($this->root . '/pid')));
    }

    /** The service says in its log why it cannot start, and the package manager's output gives that line and the commands. */
    public function testAServiceThatCannotStartIsNamedWithItsReasonAndTheCommands(): void
    {
        $said = $this->restart('rpm', startFails: true);

        self::assertStringContainsString('Tabularr Server was restarted to run the new version, but it does not answer. Its log says:', $said);
        self::assertStringContainsString("\n    [run-app] Tabularr cannot use this data folder for the reason above (exit 78), so the server is not started\n", $said);
        self::assertStringNotContainsString('a-secret', $said, 'What the server prints can quote a setting.');
        self::assertStringContainsString("\n    sudo journalctl -u tabularr -n 50 --no-pager\n", $said);
        self::assertStringContainsString("\n    sudo systemctl restart tabularr\n", $said);
    }

    /** @return iterable<string, array{string, bool, string}> the package, whether policy-rc.d refuses, and the reason */
    public static function refusals(): iterable
    {
        yield 'policy-rc.d on Debian' => ['deb', true, '/usr/sbin/policy-rc.d on this computer allows no service to restart now.'];
        yield 'a unit the system does not restart' => ['rpm', false, 'its service did not restart.'];
    }

    #[DataProvider('refusals')]
    public function testARestartTheSystemForbidsIsNamedWithTheCommand(string $package, bool $policy, string $reason): void
    {
        $said = $this->restart($package, restartRefused: true, policyRefuses: $policy);

        self::assertStringContainsString("Tabularr Server still runs the version that was installed before, because\n" . $reason, $said);
        self::assertStringContainsString("This command restarts it:\n    sudo systemctl restart tabularr\n", $said);
    }

    public function testAStoppedServiceStaysStopped(): void
    {
        file_put_contents($this->root . '/active', '');

        self::assertSame('', $this->restart('deb'));
    }

    /**
     * The .deb's own script, ended by a step that fails: the restart comes, the sign that holds new
     * runs is taken back, and the error stays the script's.
     */
    public function testTheDebsLastScriptRestartsTheServiceAndStillFails(): void
    {
        [$status, $said] = $this->bash($this->withStandIns((string) file_get_contents(dirname(__DIR__, 3) . '/deploy/debian/postinst')), ['configure', '0.2.0'], provisionFails: true);

        self::assertSame(1, $status, $said);
        self::assertStringContainsString('sudo dpkg --configure tabularr', $said);
        self::assertStringContainsString('the service was restarted and runs the new version', $said);
        self::assertSame(1, substr_count($said, 'restarting the service'));
        self::assertFileDoesNotExist($this->root . '/replacing');
    }

    /**
     * An update leaves a service alone that a person stopped, as the .rpm and the Arch package do. One that runs is
     * restarted, and one that never ran, because its first setup failed, is started, as is one installed again after a
     * removal.
     */
    #[DataProvider('servicesBeforeAnUpdate')]
    public function testAServiceThatAPersonStoppedIsNotedBeforeTheUpdate(string $unpacks, bool $runs, bool $ran, bool $noted): void
    {
        file_put_contents($this->root . '/active', $runs ? '1' : '');
        if ($ran) {
            touch($this->root . '/ran');
        }
        $debian = dirname(__DIR__, 3) . '/deploy/debian/';

        [$status, $said] = $this->bash($this->withStandIns((string) file_get_contents($debian . 'preinst')), [$unpacks, '0.3.0']);

        self::assertSame([0, $noted], [$status, is_file($this->root . '/was-stopped')], $said);
        $postinst = (string) file_get_contents($debian . 'postinst');
        self::assertMatchesRegularExpression('~elif \[ "\$SHOULD_RUN" = 1 \] && \[ -f /run/tabularr-was-stopped \]; then\n(?:\s+#[^\n]*\n)*\s+log "[^"]+"\n\s+elif \[ "\$SHOULD_RUN" = 1 \]; then~', $postinst);
        self::assertStringContainsString("    rm -f /run/tabularr-was-stopped\n    rm -f /run/tabularr-replacing\n    exit \"\$STATUS\"", $postinst);
    }

    /** @return iterable<string, array{string, bool, bool, bool}> */
    public static function servicesBeforeAnUpdate(): iterable
    {
        yield 'an update of a stopped one' => ['upgrade', false, true, true];
        yield 'an update of one whose first setup failed' => ['upgrade', false, false, false];
        yield 'an update of one that runs' => ['upgrade', true, true, false];
        yield 'an install over a removed package' => ['install', false, true, false];
    }

    /** The other two run the same script on a failure, before the sign is taken back. */
    public function testTheRpmAndArchScriptsRunItOnAFailure(): void
    {
        $rpm = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/rpm/tabularr.spec');
        self::assertMatchesRegularExpression('/^at_the_end\(\) \{\n    STATUS=\$\?\n    if \[ "\$STATUS" != 0 \]; then\n        sh "\$APP_DIR\/deploy\/restart-after-failed-setup\.sh" rpm \|\| true\n    fi\n    rm -f \/run\/tabularr-replacing\n    exit "\$STATUS"\n\}\ntrap at_the_end EXIT$/m', $rpm);

        $arch = (string) preg_replace('/^\s*#.*\n/m', '', (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/arch/tabularr.install'));
        self::assertMatchesRegularExpression('/^post_upgrade\(\) \{.*?tabularr_configure \|\| \{\n\s+tabularr_configure_failed\n\s+sh "\$APP_DIR\/deploy\/restart-after-failed-setup\.sh" arch \|\| true\n\s+return 1\n/ms', $arch);
    }

    private function restart(string $package, bool $startFails = false, bool $restartRefused = false, bool $policyRefuses = false): string
    {
        [$status, $said] = $this->bash(
            $this->withStandIns((string) file_get_contents(dirname(__DIR__, 3) . '/deploy/restart-after-failed-setup.sh')),
            [$package],
            startFails: $startFails,
            restartRefused: $restartRefused,
            policyRefuses: $policyRefuses,
        );
        self::assertSame(0, $status, $said);

        return $said;
    }

    /** The script with its fixed paths under the test's folder. */
    private function withStandIns(string $script): string
    {
        $root = $this->root;

        return strtr(str_replace("\r\n", "\n", $script), [
            "APP_DIR=/opt/tabularr\n"           => "APP_DIR='{$root}/app'\n",
            "DATA_ROOT=/var/lib/tabularr\n"     => "DATA_ROOT='{$root}/data'\n",
            "POLICY=/usr/sbin/policy-rc.d\n"    => "POLICY='{$root}/bin/policy-rc.d'\n",
            '/run/systemd/system'               => "{$root}/systemd",
            '/run/tabularr-replacing'           => "{$root}/replacing",
            '/run/tabularr-was-stopped'         => "{$root}/was-stopped",
            '/run/tabularr-put-back'            => "{$root}/put-back",
            '/var/lib/tabularr-removed'         => "{$root}/removed",
        ]);
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string} the script's status and all it printed
     */
    private function bash(string $script, array $arguments, bool $startFails = false, bool $restartRefused = false, bool $policyRefuses = false, bool $provisionFails = false): array
    {
        $bash = self::bashPath();
        if ($bash === null) {
            self::markTestSkipped('No bash on this host to run the script with.');
        }
        $root = $this->root;
        $restart = $restartRefused ? 'exit 1' : "echo 200 > '{$root}/pid'" . ($startFails ? "; : > '{$root}/active'" : '');
        $tools = [
            'app/runtime/frankenphp/frankenphp' => "#!/bin/sh\ncase \"\$*\" in\n*provision.php*) " . ($provisionFails ? "echo 'config.json is broken' >&2; exit 1" : 'exit 0') . " ;;\nesac\nexit 0\n",
            'bin/systemctl' => "#!/bin/sh\ncase \"\$*\" in\n*is-active*--quiet*) [ -s '{$root}/active' ] ;;\n*InactiveEnterTimestampMonotonic*) if [ -e '{$root}/ran' ]; then echo 4200; else echo 0; fi ;;\n*is-active*) if [ -s '{$root}/active' ]; then echo active; else echo inactive; exit 3; fi ;;\n*MainPID*) cat '{$root}/pid' ;;\n*try-restart*) {$restart} ;;\nesac\n",
            'bin/deb-systemd-invoke' => "#!/bin/sh\n" . ($policyRefuses ? "exit 0\n" : "exec systemctl \"\$@\"\n"),
            'bin/policy-rc.d' => "#!/bin/sh\nexit " . ($policyRefuses ? '101' : '0') . "\n",
            'bin/journalctl' => "#!/bin/sh\necho 'the setting a-secret'\necho '[run-app] Tabularr cannot use this data folder for the reason above (exit 78), so the server is not started'\necho 'later a-secret'\n",
            'bin/sleep' => "#!/bin/sh\nexit 0\n",
            'bin/install' => "#!/bin/sh\nexit 0\n",
            'bin/getent' => "#!/bin/sh\nexit 0\n",
            'bin/runuser' => "#!/bin/sh\nshift 3\nexec \"\$@\"\n",
        ];
        foreach ($tools as $name => $source) {
            file_put_contents($root . '/' . $name, $source);
            chmod($root . '/' . $name, 0755);
        }
        file_put_contents($root . '/replacing', '1 0');
        file_put_contents(
            $root . '/app/deploy/restart-after-failed-setup.sh',
            $this->withStandIns((string) file_get_contents(dirname(__DIR__, 3) . '/deploy/restart-after-failed-setup.sh')),
        );
        $process = new Process(
            [$bash, '-c', 'PATH="$FAKE_BIN:$PATH" "$BASH" -s -- "$@"', 'script', ...$arguments],
            null,
            ['FAKE_BIN' => ContainerEntrypointRefusalTest::posixPath($root . '/bin')],
        );
        $process->setInput($script);
        $process->setTimeout(60);
        $process->run();

        return [(int) $process->getExitCode(), $process->getOutput() . $process->getErrorOutput()];
    }

    /** Git's own bash on Windows, because the `bash` on its PATH may be the one of WSL. */
    private static function bashPath(): ?string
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

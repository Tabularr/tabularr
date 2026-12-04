<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * Two invariants of the packaged systemd unit, both of them findings of lab runs:
 *
 * 1. A unit that is green serves. `provision.php`'s refusals are FATAL by design. A database
 * directory on SMB is the corruption class the database directory preflight exists to stop. A
 * leading `-` on its `ExecStartPre=` made systemd discard that exit code, and the measurement on an
 * SMB data root was `active (running)`, `ExecMainStatus=0`, `NRestarts=0` and nothing listening on
 * 7676. The render step keeps its `-`. It has a previous config to fall back on and provision does
 * not. 2. `TABULARR_DATA_DIR` is the unit's single input. A hardcoded serve path beside an overridable
 * provision root is how the unit came to provision one data root and serve another; a lab run on
 * NFS caught it. Every data-root path the unit names is written `${TABULARR_DATA_DIR}/…` so the mismatch is
 * inexpressible rather than merely documented.
 *
 * The `.deb` and the `.rpm` install the SAME file (`deploy/linux/tabularr.service`,
 * staged by both `deploy/debian/build-deb.sh` and `deploy/rpm/build-rpm.sh`), so
 * these assertions cover both shapes. Which is itself asserted below, because a
 * future split into two units would silently halve this test's reach.
 */
final class SystemdUnitHonestyTest extends TestCase
{
    private const string UNIT = 'deploy/linux/tabularr.service';

    private function repoPath(string $relative): string
    {
        return dirname(__DIR__, 3) . '/' . $relative;
    }

    private function unit(): string
    {
        $path = $this->repoPath(self::UNIT);
        self::assertFileExists($path, 'The packaged systemd unit is missing.');
        $contents = file_get_contents($path);
        self::assertIsString($contents);

        return $contents;
    }

    /**
 * @return list<string> the unit's directive lines, comments and blanks removed
 */
    private function directives(): array
    {
        $lines = [];
        foreach (explode("\n", $this->unit()) as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            $lines[] = $trimmed;
        }

        return $lines;
    }

    /**
 * provision runs in the MAIN process, and the unit must not put it back in an
 * ExecStartPre.
 *
 * The first attempt at this fix dropped the leading `-` from
 * `ExecStartPre=...provision.php`, which does make the unit fail. It is not enough:
 * `RestartPreventExitStatus=` applies only to the main process, so the refusal was
 * retried anyway, and `systemctl status` prints the journal of the CURRENT invocation
 *. After a retry that is the rate-limited attempt, which never ran provision. Measured
 * on a fresh Debian guest at 0.1.0.2402-beta: the FATAL was in `journalctl` every ten
 * seconds and never once in `systemctl status`. run-app.sh runs it now, exactly as
 * run-app.ps1 does on Windows.
 */
    public function testProvisionRunsInTheMainProcessNotAnExecStartPre(): void
    {
        foreach ($this->directives() as $line) {
            if (!str_starts_with($line, 'ExecStartPre=')) {
                continue;
            }
            self::assertStringNotContainsString(
                'bin/provision.php',
                $line,
                'provision is back in an ExecStartPre. systemd applies RestartPreventExitStatus= '
                . 'only to the main process, so its refusal will be retried and its words will '
                . 'never reach systemctl status. Line: ' . $line,
            );
        }

        $runApp = file_get_contents($this->repoPath('deploy/run-app.sh'));
        self::assertIsString($runApp);
        self::assertStringContainsString(
            'bin/provision.php',
            $runApp,
            'run-app.sh does not run provision, so nothing does at service start and a data '
            . 'root that became unusable after install is never refused.',
        );
    }

    /**
     * A provisioning refusal stops the launch with 78, and the self-heal runs before the first
     * launch. {@see RunAppSupervisorTest} runs both paths.
     */
    public function testRunAppExitsWithProvisionsRefusalInsteadOfStartingTheServer(): void
    {
        $runApp = file_get_contents($this->repoPath('deploy/run-app.sh'));
        self::assertIsString($runApp);

        self::assertStringContainsString('EXIT_CONFIG=78', $runApp);
        // stay_down exits with the status it is given unless the macOS agent sets the override.
        self::assertStringContainsString('exit "${APP_LIFECYCLE_STAY_DOWN_EXIT:-$1}"', $runApp);
        self::assertMatchesRegularExpression(
            '/if \[ "\$status" -eq "\$EXIT_CONFIG" \]; then\s+log "Tabularr cannot use this data folder[^"]*"\s+stay_down "\$EXIT_CONFIG"/',
            $runApp,
            'run-app.sh does not exit 78 when provision refuses, so the refusal reaches systemd as '
            . 'something else and RestartPreventExitStatus=78 matches nothing.',
        );
        self::assertStringContainsString(
            'until self_heal "${SERVER_COMMAND[0]}" "$CADDYFILE"; do',
            $runApp,
            'The self-heal is defined but never called before the supervision loop.',
        );
    }

    /**
     * A failed render falls back to the previous Caddyfile only while that file serves this
     * install's web folder. A data root copied from another install carries that install's
     * Caddyfile, and a lab sweep measured the fallback serving it. Exit 78 from
     * the render stops the start too, because no previous config serves a Mercure the app
     * cannot use. {@see RunAppSupervisorTest} runs each case.
     */
    public function testTheCaddyfileRenderFallsBackOnlyToThisInstallsCaddyfile(): void
    {
        $runApp = file_get_contents($this->repoPath('deploy/run-app.sh'));
        self::assertIsString($runApp);

        $renderAt = strpos($runApp, '"$frankenphp" php-cli "$APP_ROOT/bin/render-caddyfile.php"');
        self::assertIsInt($renderAt, 'run-app.sh no longer renders the Caddyfile.');
        $fiAt = strpos($runApp, "\n    fi\n", $renderAt);
        self::assertIsInt($fiAt);
        $block = substr($runApp, $renderAt, $fiAt - $renderAt);

        $checkAt = strpos($block, 'served="$(foreign_root_in "$caddyfile")"');
        $fallbackAt = strpos($block, 'starting on the previous ones at $caddyfile');
        self::assertIsInt($checkAt, 'A failed render no longer checks which folder the previous Caddyfile serves.');
        self::assertIsInt($fallbackAt, 'A failed render no longer falls back to this install\'s own Caddyfile.');
        self::assertLessThan($fallbackAt, $checkAt);
        self::assertMatchesRegularExpression(
            '/if \[ -n "\$served" \]; then\s+log "[^"]*serve \$served rather than this install\'s \$APP_ROOT\/web[^"]*The render said: [^"]*"\s+stay_down "\$EXIT_CONFIG"/',
            $block,
            'A previous Caddyfile that serves another folder must stop the start with a message naming '
            . 'both folders and the render error.',
        );
        self::assertMatchesRegularExpression(
            '/if \[ "\$status" -eq "\$EXIT_CONFIG" \]; then\s+log "[^"]*"\s+stay_down "\$EXIT_CONFIG"\s+fi/',
            $block,
            'A render that refuses this FrankenPHP\'s Mercure (78) must stop the start with its own '
            . 'message, or Caddy\'s parse error is the only thing an operator sees.',
        );
        self::assertSame(2, substr_count($block, 'stay_down "$EXIT_CONFIG"'), 'Only the two refusals may stop the start.');
    }

    /**
 * provision must run BEFORE the render: the render reads config.json, which provision
     * is what creates. This ordering must not be expressed by two ExecStartPre lines.
 */
    public function testProvisionRunsBeforeTheCaddyfileRender(): void
    {
        $runApp = file_get_contents($this->repoPath('deploy/run-app.sh'));
        self::assertIsString($runApp);

        $provisionAt = strpos($runApp, 'bin/provision.php');
        $renderAt = strpos($runApp, 'bin/render-caddyfile.php');
        self::assertIsInt($provisionAt);
        self::assertIsInt($renderAt);
        self::assertLessThan(
            $renderAt,
            $provisionAt,
            'The Caddyfile render runs before provision, so on a data root with no config.json '
            . 'it renders nothing and the server starts on a Caddyfile that does not exist.',
        );
    }

    public function testEveryDataRootPathTheUnitNamesIsDerivedFromDataDir(): void
    {
        foreach ($this->directives() as $line) {
            if (!str_starts_with($line, 'Exec')) {
                continue;
            }
            self::assertStringNotContainsString(
                '/var/lib/tabularr',
                $line,
                'A data-root path is hardcoded in an Exec directive instead of being derived from '
                . '${TABULARR_DATA_DIR}. An operator override then reaches some steps and not others, and the '
                . 'unit provisions one data root while serving another. Line: ' . $line,
            );
        }
    }

    public function testTheServerAndTheReloadReadTheSameDataRootCaddyfile(): void
    {
        $unit = $this->unit();

        self::assertStringContainsString(
            'run --config ${TABULARR_DATA_DIR}/runtime/Caddyfile',
            $unit,
            'The server must start on the Caddyfile under the live data root.',
        );
        self::assertStringContainsString(
            'reload --config ${TABULARR_DATA_DIR}/runtime/Caddyfile --force',
            $unit,
            'A reload reading a different file from the start would apply a config the running server '
            . 'was never given.',
        );
    }

    public function testAnOperatorCanOverrideDataDirWithoutEditingTheUnit(): void
    {
        $directives = $this->directives();

        self::assertContains(
            'Environment="TABULARR_DATA_DIR=/var/lib/tabularr"',
            $directives,
            'The unit must carry the packaged default data root.',
        );

        $environmentFiles = array_values(array_filter(
            $directives,
            static fn(string $line): bool => str_starts_with($line, 'EnvironmentFile='),
        ));
        self::assertNotSame(
            [],
            $environmentFiles,
            'Without an EnvironmentFile= the only way to move the data root is editing a packaged unit, '
            . 'which the next upgrade overwrites.',
        );
        foreach ($environmentFiles as $line) {
            self::assertStringStartsWith(
                'EnvironmentFile=-',
                $line,
                'The defaults file must be optional ("-"), or an install without one fails to start. '
                . 'Line: ' . $line,
            );
        }

        // systemd applies EnvironmentFile= after Environment=, so the override wins only
        // if it is listed later. Both orderings parse; only one of them overrides.
        $defaultAt = array_search('Environment="TABULARR_DATA_DIR=/var/lib/tabularr"', $directives, true);
        self::assertIsInt($defaultAt);
        foreach ($environmentFiles as $line) {
            $fileAt = array_search($line, $directives, true);
            self::assertIsInt($fileAt);
            self::assertGreaterThan(
                $defaultAt,
                $fileAt,
                'EnvironmentFile= is listed before the packaged Environment="TABULARR_DATA_DIR=…", so the '
                . 'packaged default overwrites the operator override instead of the other way round.',
            );
        }
    }

    /**
     * An operator's restarts are never refused, and a start that keeps failing still settles
     * into `failed` rather than looping.
     *
     * systemd counts `systemctl restart` toward StartLimitBurst=, and a lab sweep measured
     * the sixth restart in five minutes failing with `start-limit-hit`. systemd
     * 252 has no RestartSteps=, so the unit sets no start limit and run-app.sh owns the
     * retries: it gives up with 69 after a doubling wait, which RestartPreventExitStatus= keeps
     * down. {@see RunAppSupervisorTest} runs the give-up.
     */
    public function testAFailingStartSettlesIntoFailedWithoutAStartLimit(): void
    {
        $directives = $this->directives();

        self::assertContains(
            'StartLimitIntervalSec=0',
            $directives,
            'The unit has a start limit, and systemd counts an operator\'s restarts toward it.',
        );
        foreach ($directives as $line) {
            self::assertStringStartsNotWith('StartLimitBurst=', $line, 'A burst with no interval limits nothing and reads as a limit.');
        }
        self::assertContains('69', $this->restartPreventExitStatuses(), 'run-app.sh giving up would be restarted into the same retries forever.');

        $runApp = file_get_contents($this->repoPath('deploy/run-app.sh'));
        self::assertIsString($runApp);
        self::assertStringContainsString('EXIT_GAVE_UP=69', $runApp);
        self::assertSame(1, preg_match('/FAILED_START_LIMIT="\$\{APP_LIFECYCLE_FAILED_START_LIMIT:-(\d+)\}"/', $runApp, $limit));
        self::assertSame(1, preg_match('/FAILED_START_WAIT_SECONDS="\$\{APP_LIFECYCLE_FAILED_START_WAIT:-(\d+)\}"/', $runApp, $wait));

        // The waits double, and the last failed start gives up rather than waiting.
        $retrySeconds = (int) ($wait[1] ?? 0) * ((2 ** ((int) ($limit[1] ?? 0) - 1)) - 1);
        self::assertGreaterThanOrEqual(
            50,
            $retrySeconds,
            'run-app.sh retries for less than the 50 s the unit\'s old start limit allowed, which is '
            . 'what covers a port still held by the previous process or a mount arriving late.',
        );
        self::assertLessThanOrEqual(300, $retrySeconds, 'A permanent fault has to stop pretending it might recover.');
    }

    /**
 * A configuration refusal must not be retried, or its words never reach the operator.
 *
 * Measured on a fresh Debian guest at 0.1.0.2400-beta: with the '-' gone the unit
 * correctly refused an SMB database directory and the port stayed shut, but
 * `Restart=on-failure` retried it, and `systemctl status` prints the journal of the
 * CURRENT invocation only (systemd 254+). So the FATAL appeared in `journalctl` every
 * ten seconds and never once in `systemctl status`. The unit failed honestly and
 * still could not say why. `provision.php` exits 78 (sysexits.h EX_CONFIG) for a
 * refusal, which this names so the very first attempt is the last one.
 */
    public function testAConfigurationRefusalIsNotRetried(): void
    {
        self::assertContains(
            '78',
            $this->restartPreventExitStatuses(),
            'The unit retries a configuration refusal. Retrying cannot fix it — a database '
            . 'directory on an SMB share does not stop being one — and the retry loop is what '
            . 'keeps the refusal out of systemctl status.',
        );

        $provision = file_get_contents(dirname(__DIR__, 3) . '/bin/provision.php');
        self::assertIsString($provision);
        self::assertStringContainsString(
            'exit(78);',
            $provision,
            'provision.php no longer exits 78 for a refusal, so RestartPreventExitStatus=78 in '
            . 'the unit matches nothing and the restart loop is back.',
        );
    }

    /** @return list<string> the statuses RestartPreventExitStatus= names */
    private function restartPreventExitStatuses(): array
    {
        $statuses = [];
        foreach ($this->directives() as $line) {
            if (str_starts_with($line, 'RestartPreventExitStatus=')) {
                $value = substr($line, strlen('RestartPreventExitStatus='));
                $statuses = [...$statuses, ...(preg_split('/\s+/', trim($value), -1, PREG_SPLIT_NO_EMPTY) ?: [])];
            }
        }

        return $statuses;
    }

    /**
 * The .deb and the .rpm stage the same unit file. If that ever stops being
 * true, every assertion above silently covers only one of the two shapes.
 */
    public function testBothLinuxPackagesInstallThisSameUnitFile(): void
    {
        foreach (['deploy/debian/build-deb.sh', 'deploy/rpm/build-rpm.sh'] as $builder) {
            $path = $this->repoPath($builder);
            self::assertFileExists($path);
            $contents = file_get_contents($path);
            self::assertIsString($contents);
            self::assertStringContainsString(
                'deploy/linux/tabularr.service',
                $contents,
                $builder . ' no longer stages the shared unit, so this test covers only the other '
                . 'package and the two can drift apart.',
            );
        }
    }
}

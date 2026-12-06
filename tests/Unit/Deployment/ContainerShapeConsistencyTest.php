<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Five files, one set of lifecycle decisions.
 *
 * The stop budget and the restart policy are properties of how this app SHUTS DOWN, and that
 * behavior lives in `deploy/run-app.sh`. One supervisor, shared by every shape. But each
 * service manager needs the numbers spelled in its own vocabulary, so the same two decisions
 * are written out four times:
 *
 * | Decision | systemd unit | compose | quadlet |
 * |-----------------------|-----------------------|-----------------------|---------------------|
 * | drain budget | `TimeoutStopSec=45s` | `stop_grace_period` | `TimeoutStopSec=45` |
 * | crash, not shutdown | `Restart=on-failure` | `restart: on-failure` | `Restart=on-failure`|
 *
 * Both fail SILENTLY and LATE, which is why they are worth a gate rather than a comment.
 * A stop budget shortened to the manager's default SIGKILLs the app mid-drain: the stop looks
 * clean, and the damage surfaces later as a half-finished job nobody can trace to a restart.
 * A restart policy of `always` turns the in-app Shut down button into a no-op. The app comes
 * straight back, and the operator concludes the button is broken rather than the unit.
 *
 * Every file here explains its own decision in prose that quotes the directive, so EVERY
 * ASSERTION PARSES DIRECTIVES AND IGNORES COMMENTS. The quadlet's comment for its restart
 * policy contains the literal string `restart: on-failure`. A raw search would find the
 * compose file's spelling inside the podman file's commentary and be satisfied by a file
 * whose actual directive said `always`. That is the trap {@see DockerPayloadTest} hit for
 * real, in the same week, on a list in `.dockerignore`.
 */
final class ContainerShapeConsistencyTest extends TestCase
{
    /** The supervisor's own patience, which every budget here has to outlast. */
    private const int DRAIN_BUDGET_SECONDS = 45;

    /**
 * The floor under the quadlet's first-start budget.
 *
 * Measured materialization of this image on a lab guest was 58s and 71s; systemd's own
 * default is 45s. 180 sits far enough above all three that a budget passing this gate is
 * a deliberate one rather than a number that happens to work on fast hardware.
 */
    private const int MINIMUM_START_BUDGET_SECONDS = 180;

    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        self::assertFileExists($path, "{$relative} has moved; this gate is now checking nothing.");

        return (string) file_get_contents($path);
    }

    /**
 * The `Key=Value` lines of a systemd unit or a quadlet, comments dropped.
 *
 * Both formats take `#` and `;` at the start of a line as a comment. Section headers
 * (`[Service]`) are dropped too. Nothing here is ambiguous between sections, and keeping
 * them would only complicate the match.
 *
 * @return list<string>
 */
    private function unitDirectives(string $relative): array
    {
        $directives = [];

        foreach (explode("\n", $this->read($relative)) as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#') || str_starts_with($line, ';')) {
                continue;
            }
            if (str_starts_with($line, '[')) {
                continue;
            }

            $directives[] = $line;
        }

        self::assertNotEmpty($directives, "{$relative} yielded no directives at all; this gate is blind.");

        return $directives;
    }

    /**
 * The same, for the compose file: `key: value`, comments dropped, indentation dropped.
 *
 * @return list<string>
 */
    private function composeDirectives(): array
    {
        $directives = [];

        foreach (explode("\n", $this->read('deploy/docker/compose.yaml')) as $line) {
            // A '#' only starts a comment at the beginning of the (trimmed) line here. None
            // of this file's values contain one, so nothing more careful is warranted. And
            // a half-written YAML parser would be worse than none.
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $directives[] = $line;
        }

        self::assertNotEmpty($directives, 'compose.yaml yielded no directives; this gate is blind.');

        return $directives;
    }

    /**
 * Every shape's drain budget, in that shape's own spelling.
 *
 * @return array<string, array{file: string, directive: string}>
 */
    public static function stopBudgetProvider(): array
    {
        return [
            'systemd unit'   => ['file' => 'deploy/linux/tabularr.service', 'directive' => 'TimeoutStopSec=45s'],
            'podman quadlet' => ['file' => 'deploy/podman/tabularr.container', 'directive' => 'TimeoutStopSec=45'],
        ];
    }

    #[DataProvider('stopBudgetProvider')]
    public function testEverySystemdShapeKeepsTheDrainBudget(string $file, string $directive): void
    {
        self::assertContains(
            $directive,
            $this->unitDirectives($file),
            sprintf(
                '%s must carry `%s` as a directive. run-app.sh waits up to 30s for FrankenPHP to '
                . 'drain in-flight requests; a shorter budget SIGKILLs it mid-drain, which looks '
                . 'exactly like a clean stop until a half-finished job turns up later. All four '
                . 'shapes carry the same %d seconds for the same reason.',
                $file,
                $directive,
                self::DRAIN_BUDGET_SECONDS,
            ),
        );
    }

    public function testComposeKeepsTheDrainBudget(): void
    {
        self::assertContains(
            'stop_grace_period: 45s',
            $this->composeDirectives(),
            'deploy/docker/compose.yaml must carry `stop_grace_period: 45s`. Docker\'s default is '
            . '10s, which SIGKILLs the container while run-app.sh is still draining.',
        );
    }

    /**
 * The Dockerfile cannot set it, and that is worth stating out loud.
 *
 * There is no image-level stop timeout in Docker. `STOPSIGNAL` is all an image gets, and
 * the budget belongs to whoever RUNS it. compose sets `stop_grace_period`; a hand-run
 * container needs `--stop-timeout 45` on the command line, which is why the hint in
 * `deploy/build.ps1` carries it. This asserts the one half the image does own.
 */
    public function testTheImageAsksForAPoliteStop(): void
    {
        self::assertMatchesRegularExpression(
            '/^STOPSIGNAL SIGTERM$/m',
            $this->read('deploy/docker/Dockerfile'),
            'The image must declare STOPSIGNAL SIGTERM. SIGTERM is what run-app.sh traps to begin '
            . 'a graceful drain; any other signal skips the drain entirely.',
        );
    }

    /**
     * The image runs everything under the UTF-8 locale, because Debian's image sets none and a
     * media tool under the POSIX locale reads nothing from a file whose path holds a character
     * outside ASCII. Tabularr gives the tools it starts the same locale, and this covers what
     * starts past it, such as a command run with `docker exec`.
     */
    public function testTheImageSetsTheUtf8Locale(): void
    {
        $dockerfile = $this->read('deploy/docker/Dockerfile');
        // The ENV line and each line its trailing backslash continues.
        self::assertSame(1, preg_match('/^ENV (?:.*\\\\\n)*.*$/m', $dockerfile, $block), 'The Dockerfile has no ENV block.');
        self::assertMatchesRegularExpression('/(?<=\s)LANG=C\.UTF-8(?=\s|$)/', $block[0] ?? '', 'The image must set LANG=C.UTF-8 in its ENV block.');
    }

    /**
 * Nothing restarts the app after a deliberate shutdown.
 *
 * @return array<string, array{file: string, directive: string}>
 */
    public static function restartPolicyProvider(): array
    {
        return [
            'systemd unit'   => ['file' => 'deploy/linux/tabularr.service', 'directive' => 'Restart=on-failure'],
            'podman quadlet' => ['file' => 'deploy/podman/tabularr.container', 'directive' => 'Restart=on-failure'],
        ];
    }

    #[DataProvider('restartPolicyProvider')]
    public function testEverySystemdShapeRestartsOnlyOnFailure(string $file, string $directive): void
    {
        $directives = $this->unitDirectives($file);

        self::assertContains(
            $directive,
            $directives,
            sprintf(
                '%s must carry `%s`. The in-app Shut down button makes the supervisor exit 0, which '
                . 'ends the service deliberately; `Restart=always` would bring it straight back and '
                . 'turn that button into a no-op with extra steps. A crash exits non-zero and still '
                . 'restarts, which is the whole point.',
                $file,
                $directive,
            ),
        );
        self::assertNotContains(
            'Restart=always',
            $directives,
            sprintf('%s sets Restart=always, which defeats the in-app Shut down button.', $file),
        );
    }

    /**
     * A refused start stays down under the quadlet as under the unit. The entrypoint exits 78
     * for a refusal and run-app.sh 69 after its retries, and without both statuses named the
     * quadlet restarts a refusal every 10 s.
     */
    public function testTheQuadletKeepsARefusedStartDownAsTheUnitDoes(): void
    {
        $prevented = function (string $file): array {
            $lines = array_values(array_filter(
                $this->unitDirectives($file),
                static fn(string $line): bool => str_starts_with($line, 'RestartPreventExitStatus='),
            ));
            self::assertCount(1, $lines, "{$file} must name the statuses it does not restart, once.");
            $statuses = preg_split('/\s+/', trim(substr($lines[0], strlen('RestartPreventExitStatus='))));
            self::assertIsArray($statuses);
            sort($statuses);

            return $statuses;
        };

        $unit = $prevented('deploy/linux/tabularr.service');
        self::assertSame(['69', '78'], $unit);
        self::assertSame($unit, $prevented('deploy/podman/tabularr.container'));
        self::assertMatchesRegularExpression(
            '/^EXIT_REFUSED=78$/m',
            $this->read('deploy/docker/entrypoint.sh'),
            'The entrypoint must refuse with the status the quadlet does not restart.',
        );
    }

    /**
 * A restart policy that resurrects an exited container and the flag that keeps the
 * Shut down button honest are ONE decision. Either alone is a defect.
 *
 * The compose file needs a policy that starts the container when the Docker daemon
 * starts, because `on-failure` never does and neither NAS has an autostart of its own
 *. Measured on OpenMediaVault and TrueNAS SCALE, where the app simply never came back
 * after a reboot. But that same policy also brings back a container that exited on its
 * own, which is exactly what the in-app Shut down button causes.
 *
 * `TABULARR_STAY_DOWN` is what closes that: the entrypoint consumes the
 * supervisor's shutdown record once and parks instead of serving. Ship the policy
 * without the flag and Shut down becomes a no-op with extra steps; ship the flag
 * without the policy and the first explicit start after a shutdown is spent on a park
 * nothing asked for. This test refuses both halves separately.
 */
    public function testComposePairsAResurrectingPolicyWithTheStayDownFlag(): void
    {
        $directives = $this->composeDirectives();

        self::assertContains(
            'restart: unless-stopped',
            $directives,
            'deploy/docker/compose.yaml must carry `restart: unless-stopped` — `on-failure` '
            . 'does not start a container at daemon start, so the app never returns after a '
            . 'host reboot (measured on OpenMediaVault and TrueNAS SCALE).',
        );

        self::assertNotContains(
            'restart: always',
            $directives,
            'deploy/docker/compose.yaml sets `restart: always`, which also resurrects a '
            . 'container the operator stopped on purpose. `unless-stopped` starts at boot '
            . 'without overruling an explicit stop.',
        );

        self::assertContains(
            'TABULARR_STAY_DOWN: "1"',
            $directives,
            'deploy/docker/compose.yaml sets a restart policy that resurrects an exited '
            . 'container but not TABULARR_STAY_DOWN, so the in-app Shut down button is '
            . 'undone by the platform seconds later.',
        );
    }

    /**
 * The entrypoint is the only reader of that flag, and the supervisor is the only writer
 * of the record it acts on. A rename on one side and not the other is silent. The
 * button stops working and nothing fails.
 */
    public function testTheStayDownContractIsSpelledTheSameOnBothSides(): void
    {
        $entrypoint = $this->read('deploy/docker/entrypoint.sh');
        $supervisor = $this->read('deploy/run-app.sh');
        $healthcheck = $this->read('deploy/docker/healthcheck.php');

        // The filenames rather than whole paths: the supervisor builds its own from
        // $RUNTIME_DIR and the entrypoint from $TABULARR_DATA_DIR, so the name is the shared token.
        self::assertStringContainsString('TABULARR_STAY_DOWN', $entrypoint);
        self::assertStringContainsString('shutdown-intent', $supervisor);
        self::assertStringContainsString('shutdown-intent', $entrypoint);
        // The park's own arguments are what the healthcheck reads.
        self::assertStringContainsString('exec /bin/sh "$0" parked "$1"', $entrypoint);
        self::assertStringContainsString('park shutdown', $entrypoint);
        self::assertStringContainsString('park refused', $entrypoint);
        self::assertStringContainsString("array_search('parked'", $healthcheck);
        self::assertStringContainsString("=== 'shutdown'", $healthcheck);
    }

    /**
 * The two quadlet lines that fail silently on someone else's machine.
 *
 * Both are invisible here and expensive there:
 *
 * - `UserNS=keep-id:uid=1000,gid=1000`. Without it, rootless podman maps the host user
 * to container uid 0 and the image's uid 1000 to something out of the subuid range, so
 * bind-mounted media appears owned by a stranger. The app cannot write it, and the
 * failure surfaces inside a rename or a subtitle write rather than as anything
 * mentioning namespaces. Plain `keep-id` is not equivalent: it maps the host user to
 * their OWN uid inside the container, which is right only if they happen to be 1000.
 * - `WantedBy=default.target`. A USER manager has no `multi-user.target`. Pointing at
 * one produces a unit that reports itself enabled and never starts.
 *
 * Neither can be caught by any test that runs on the development host, and both would be found by a
 * person on a Fedora guest wondering why an install that says it worked has not.
 */
    public function testTheQuadletKeepsItsRootlessWiring(): void
    {
        $directives = $this->unitDirectives('deploy/podman/tabularr.container');

        self::assertContains(
            'UserNS=keep-id:uid=1000,gid=1000',
            $directives,
            'The quadlet must pin UserNS=keep-id:uid=1000,gid=1000. Without the explicit uid/gid, '
            . "rootless podman maps the host user to container uid 0 and the image's own uid 1000 "
            . 'to an unrelated subuid — so the operator\'s media files appear owned by a stranger '
            . 'inside the container and every write fails, deep inside a rename or a subtitle '
            . 'write, with nothing naming user namespaces.',
        );

        self::assertContains(
            'WantedBy=default.target',
            $directives,
            'The quadlet must be WantedBy=default.target. This is a USER unit and a user manager '
            . 'has no multi-user.target — pointing at one yields a unit that reports itself enabled '
            . 'and never starts.',
        );
        self::assertNotContains(
            'WantedBy=multi-user.target',
            $directives,
            'The quadlet is WantedBy=multi-user.target, which does not exist in a user manager. It '
            . 'would enable cleanly and never start.',
        );
    }

    /**
     * Every network line the quadlet, the guide and the README give keeps the container on IPv4.
     *
     * Podman 5's pasta handed the app `127.0.0.1` for a visitor over IPv6, which the app counts
     * as this computer. Podman drops the address from `PublishPort`, so only pasta's `-4` keeps
     * the IPv6 listener closed.
     */
    public function testEveryQuadletNetworkLineKeepsTheContainerOnIpv4(): void
    {
        $sources = [
            'deploy/podman/tabularr.container',
            'deploy/podman/README.md',
            'site/content/guides/getting-started/install-with-rootless-podman.md',
        ];
        $lines = 0;
        foreach ($sources as $source) {
            preg_match_all('/Network=pasta:([^\s`|,]+(?:,[^\s`|,]+)*)/', $this->read($source), $matches);
            foreach ($matches[1] as $options) {
                $lines++;
                self::assertContains('-4', explode(',', $options), "{$source}: Network=pasta:{$options} leaves an IPv6 listener.");
            }
        }
        self::assertGreaterThanOrEqual(5, $lines, 'The sources no longer spell the network lines this gate reads.');
    }

    /**
 * The quadlet's network line, as shipped, as the guide pastes it, and as Podman 4 takes it.
 *
 * Ubuntu 24.04's passt refuses `--host-lo-to-ns-lo`, so a guide that drops the Podman 4 line
 * leaves that host with a unit that never starts.
 */
    public function testTheQuadletNetworkLineMatchesTheGuide(): void
    {
        $shipped = 'Network=pasta:--host-lo-to-ns-lo,-4';
        $podman4 = 'Network=pasta:--map-gw,-4';

        self::assertContains($shipped, $this->unitDirectives('deploy/podman/tabularr.container'));

        $guide = $this->read('site/content/guides/getting-started/install-with-rootless-podman.md');
        if (preg_match('/```ini title="tabularr\.container"\n(.*?)```/s', $guide, $block) !== 1) {
            self::fail('The guide no longer holds the quadlet block this gate compares.');
        }
        self::assertContains(
            $shipped,
            array_map(trim(...), explode("\n", $block[1])),
            'The quadlet the guide pastes must carry the shipped network line.',
        );

        foreach (['site/content/guides/getting-started/install-with-rootless-podman.md', 'deploy/podman/README.md'] as $doc) {
            self::assertStringContainsString(
                "`{$podman4}`",
                $this->read($doc),
                "{$doc} must give Podman 4 its own network line, because its passt refuses the shipped one.",
            );
        }
    }

    /**
 * The quadlet must state its own START budget, because the default is too short.
 *
 * The first `podman run` of a freshly `podman load`ed image pays a one-time cost while
 * podman materializes it into the overlay store, and this image is 1.22 GB. Measured on a
 * Fedora guest in the test lab: 58s and 71s on two separate first runs, against 0.5s for
 * every run after. Fedora's `DefaultTimeoutStartSec` is 45s. So an inherited budget kills
 * the start before the container is ever created, and the documented last step of the
 * install answers "Job for tabularr.service failed because a timeout was exceeded".
 *
 * What makes this worth a gate rather than a comment is that it does not stay failed.
 * `Restart=on-failure` covers result=timeout, so systemd retries 10s later, the
 * materialization is finished by then, and the service comes up in 0.2s. Anyone deleting
 * this line sees a passing install with one confusing red error. And the machine where
 * it genuinely breaks, a slow disk whose retries also miss the window until systemd's
 * start rate limit gives up on the unit, is someone else's.
 *
 * The floor is well below the shipped 300s on purpose: this asserts the DECISION to
 * out-budget the materialization, not the exact number, which is free to track image size.
 */
    public function testTheQuadletOutBudgetsTheFirstRunMaterialization(): void
    {
        $directives = $this->unitDirectives('deploy/podman/tabularr.container');

        $declared = null;
        foreach ($directives as $directive) {
            if (preg_match('/^TimeoutStartSec\s*=\s*(\d+)(s|sec)?$/', $directive, $m) === 1) {
                $declared = (int) $m[1];
            }
        }

        self::assertNotNull(
            $declared,
            'The quadlet declares no TimeoutStartSec, so it inherits DefaultTimeoutStartSec — 45s on '
            . 'Fedora. The first start of a freshly loaded 1.22 GB image spends ~60s materializing it '
            . 'before the container exists, so the documented `systemctl --user start` fails. It then '
            . 'self-heals via Restart=on-failure, which hides the defect everywhere except on a disk '
            . 'slow enough for the retries to trip systemd\'s start rate limit.',
        );

        self::assertGreaterThanOrEqual(
            self::MINIMUM_START_BUDGET_SECONDS,
            $declared,
            sprintf(
                'The quadlet allows only %ds for its first start. The one-time image materialization '
                . 'was measured at 58s and 71s on a lab guest, and scales with image size and disk '
                . 'speed, so anything near those numbers is a budget that works here and fails on a '
                . 'slower machine.',
                $declared,
            ),
        );
    }

    /**
 * The Docker shape's boot-start unit, which exists because a restart policy is not one.
 *
 * `docker run --restart on-failure` never starts a container at boot. Docker auto-starts
 * only `always`/`unless-stopped` containers when the daemon starts, and a clean host
 * shutdown SIGTERMs this one into a clean exit 0, which `on-failure` ignores by
 * definition. Measured in the test lab: after a reboot the container's `StartedAt`
 * PREDATED the boot, with `RestartCount 0`. It was never started.
 *
 * Switching policy is not the fix and that is the whole reason this file exists: `always`
 * and `unless-stopped` both restart a container that exited on its own, which is exactly
 * what the in-app Shut down button causes. systemd is the only thing here that can hold
 * both halves. Enablement starts it at boot, the restart policy covers crashes. Which is
 * how the .deb, the .rpm and the quadlet already behave.
 *
 * Four properties, each of which silently un-fixes it:
 *
 * - `docker start`, never `docker run`. A `run` would create a SECOND container at every
 * boot, orphaning the volume-bearing one and answering on nothing.
 * - `WantedBy=multi-user.target`. This is a SYSTEM unit. `default.target` is the user
 * manager's spelling and belongs to the quadlet; here it would enable and never start.
 * - `--timeout 45` on the stop. `docker stop`'s default of 10s SIGKILLs mid-drain.
 * - a `TimeoutStopSec` LARGER than that 45, or systemd kills the `docker stop` that is
 * doing the waiting, and the drain budget is decorative.
 */
    public function testTheDockerShapeHasABootStartUnitThatCannotDriftIntoADoubleSupervisor(): void
    {
        $relative = 'deploy/docker/tabularr-docker.service';
        $directives = $this->unitDirectives($relative);
        $text = implode("\n", $directives);

        self::assertMatchesRegularExpression(
            '/^ExecStart=\S*docker start /m',
            $text,
            'The Docker boot unit must ExecStart `docker start`, which starts the container the '
            . 'operator already created. A `docker run` here would create a second container on '
            . 'every boot — a fresh one without the named volume, answering on nothing while the '
            . 'real install sits stopped.',
        );

        self::assertContains(
            'WantedBy=multi-user.target',
            $directives,
            'The Docker boot unit must be WantedBy=multi-user.target. It is a SYSTEM unit — '
            . 'default.target is the user manager\'s spelling, which the podman quadlet needs and '
            . 'this does not; pointing at it yields a unit that enables cleanly and never starts, '
            . 'which is the very failure this unit was added to fix.',
        );

        self::assertMatchesRegularExpression(
            sprintf('/^ExecStop=\S*docker stop --timeout %d /m', self::DRAIN_BUDGET_SECONDS),
            $text,
            sprintf(
                'The Docker boot unit must stop the container with `--timeout %d`. `docker stop` '
                . 'defaults to 10s, which SIGKILLs run-app.sh mid-drain — a stop that looks clean '
                . 'until a half-finished job turns up later.',
                self::DRAIN_BUDGET_SECONDS,
            ),
        );

        $systemdBudget = null;
        foreach ($directives as $directive) {
            if (preg_match('/^TimeoutStopSec\s*=\s*(\d+)(s|sec)?$/', $directive, $m) === 1) {
                $systemdBudget = (int) $m[1];
            }
        }

        self::assertNotNull(
            $systemdBudget,
            'The Docker boot unit declares no TimeoutStopSec, so systemd applies its own default '
            . 'to a `docker stop` that is allowed to take 45s. On a distribution whose default is '
            . 'shorter — Fedora ships 45s — systemd kills the waiting and the drain budget below '
            . 'it never gets spent.',
        );
        self::assertGreaterThan(
            self::DRAIN_BUDGET_SECONDS,
            $systemdBudget,
            sprintf(
                'The Docker boot unit gives systemd %ds to run a `docker stop` that may itself take '
                . '%ds. The outer budget has to be the larger of the two, or systemd kills the thing '
                . 'doing the waiting.',
                $systemdBudget,
                self::DRAIN_BUDGET_SECONDS,
            ),
        );
    }

    /**
 * The image and the quadlet run the SAME health check, with the same numbers.
 *
 * The quadlet does not inherit the image's `HEALTHCHECK`. The published image is an OCI image,
 * whose health check Podman does not read, and the quadlet's own `Health*` keys would override
 * it anyway, so the two are independent statements of one decision. Divergence is silent in the most tiresome way: the container is healthy by
 * one definition and unhealthy by the other, on the same image.
 */
    public function testTheQuadletHealthCheckMatchesTheImages(): void
    {
        $dockerfile = $this->read('deploy/docker/Dockerfile');
        $directives = $this->unitDirectives('deploy/podman/tabularr.container');

        $script = '/app/deploy/docker/healthcheck.php';
        self::assertStringContainsString(
            $script,
            $dockerfile,
            "The Dockerfile's HEALTHCHECK no longer runs {$script}; this gate cannot compare them.",
        );

        $healthCmd = null;
        foreach ($directives as $directive) {
            if (str_starts_with($directive, 'HealthCmd=')) {
                $healthCmd = $directive;
            }
        }

        self::assertNotNull($healthCmd, 'The quadlet has no HealthCmd=, so podman would fall back to the image\'s and the two could not be compared.');
        self::assertStringContainsString(
            $script,
            $healthCmd,
            sprintf(
                'The quadlet\'s HealthCmd runs something other than %s, which the image\'s '
                . 'HEALTHCHECK runs. One image, two verdicts on whether it is healthy.',
                $script,
            ),
        );

        // The numbers, in each file's spelling. Divergence here is the same defect, quieter.
        $intervals = [
            'HealthInterval=30s'    => '--interval=30s',
            'HealthTimeout=90s'     => '--timeout=90s',
            'HealthStartPeriod=1s'  => '--start-period=1s',
            'HealthRetries=1'       => '--retries=1',
        ];
        foreach ($intervals as $quadletKey => $dockerFlag) {
            self::assertContains(
                $quadletKey,
                $directives,
                sprintf(
                    'The quadlet no longer carries `%s`, but the image\'s HEALTHCHECK still says '
                    . '`%s`. The same container would then be judged healthy on one runtime and not '
                    . 'on the other.',
                    $quadletKey,
                    $dockerFlag,
                ),
            );
            self::assertStringContainsString(
                $dockerFlag,
                $dockerfile,
                sprintf('The image\'s HEALTHCHECK no longer says `%s`, so it has drifted from the quadlet\'s `%s`.', $dockerFlag, $quadletKey),
            );
        }
    }

    /**
     * Every `podman run` command a page gives carries the quadlet's health check, because Podman
     * reads no health check from the published OCI image, so a container started without the
     * options never shows as healthy in `podman ps`.
     */
    public function testEveryPodmanRunCommandCarriesTheQuadletHealthCheck(): void
    {
        $flags = [
            'HealthCmd=/usr/local/bin/frankenphp php-cli /app/deploy/docker/healthcheck.php' => "--health-cmd '/usr/local/bin/frankenphp php-cli /app/deploy/docker/healthcheck.php'",
            'HealthInterval=30s' => '--health-interval 30s',
            'HealthTimeout=90s' => '--health-timeout 90s',
            'HealthStartPeriod=1s' => '--health-start-period 1s',
            'HealthRetries=1' => '--health-retries 1',
        ];
        $directives = $this->unitDirectives('deploy/podman/tabularr.container');
        $commands = 0;
        foreach (['deploy/podman/README.md', 'site/content/guides/getting-started/install-with-rootless-podman.md'] as $doc) {
            preg_match_all('/^`?podman run (?:[^\n]*\\\\\n)*[^\n]*/m', $this->read($doc), $found);
            foreach ($found[0] as $command) {
                $commands++;
                foreach ($flags as $directive => $flag) {
                    self::assertContains($directive, $directives, "The quadlet no longer carries `{$directive}`, so the podman run commands cannot be compared with it.");
                    self::assertStringContainsString($flag, $command, "A podman run command in {$doc} lacks `{$flag}`, so the container it starts never shows as healthy.");
                }
            }
        }
        self::assertGreaterThan(0, $commands, 'No page gives a podman run command, so this check compares nothing.');
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use App\Config\AppDataRoot;
use PHPUnit\Framework\TestCase;

/**
 * Nothing generated at runtime is written into the program directory. On any shape.
 *
 * The rendered Caddyfile is the only file that ever broke this rule, and it broke it on
 * all four shapes at once: `/opt/tabularr/Caddyfile`, `/app/Caddyfile`,
 * `%ProgramFiles%\Tabularr\Caddyfile`. Each shape then paid for it with a workaround
 * that looked local and reasonable. The .deb and the .rpm chown'd that one file inside
 * their otherwise root-owned tree so the service account could rewrite it, and the
 * container image chown'd the whole of `/app` to uid 1000.
 *
 * That last workaround is what made the container refuse to be anything but uid 1000.
 * TrueNAS SCALE's app convention is uid 568 and its UI offers a "run as" field; a
 * `user: 568:568` container died at the render step, and because the reference compose
 * carries `restart: on-failure`, what the operator actually saw was a container repeating
 * one FATAL line forever rather than stopping at a configuration error. Measured on
 * 2026-08-29, when the decision was *not* to add a PUID/PGID remap: run as the user that
 * owns the data instead.
 *
 * That last decision was reversed on 2026-09-01. The image supports PUID/PGID as well
 * now ({@see ContainerUidRemapTest}). And this rule is the reason the reversal was cheap:
 * the remap has to chown the data root and nothing else, which is only a small promise
 * because nothing generated lands outside it. Running as an arbitrary uid still works and
 * is still gated below; the two answers coexist.
 *
 * Why this is a test and not a comment.
 *
 * Every one of those chowns reads as correct in the file it lives in. Nothing about
 * `chown -R tabularr:tabularr /app` looks wrong next to a renderer that writes
 * there; the cost is only visible from the other end, on a NAS, months later. So the rule
 * is asserted from outside all four shapes at once: the program directory is for the
 * program, the data root is for everything generated.
 *
 * Asserted against source rather than a built artifact, for the reason
 * {@see DebianPayloadTest} gives. Building a `.deb` needs Linux and dpkg, and a gate that
 * skips itself when a tool is absent is a gate that reports clean while checking nothing.
 */
final class ProgramDirectoryIsReadOnlyAtRuntimeTest extends TestCase
{
    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        self::assertFileExists($path, "{$relative} has moved; this gate is now checking nothing.");

        return (string) file_get_contents($path);
    }

    public function testTheRenderedCaddyfileResolvesInsideTheDataRoot(): void
    {
        AppDataRoot::resetForTests();

        $caddyfile = AppDataRoot::caddyfilePath();

        self::assertStringStartsWith(
            AppDataRoot::runtimeDir() . '/',
            $caddyfile,
            'The rendered Caddyfile no longer resolves inside the data root. Everything '
            . 'generated per machine belongs there — the program directory has to stay '
            . 'read-only at runtime or the container can only run as the uid that owns it.',
        );
        self::assertStringEndsWith('/Caddyfile', $caddyfile);
    }

    public function testTheRendererAsksTheDataRootRatherThanItsOwnDirectory(): void
    {
        $renderer = $this->read('bin/render-caddyfile.php');

        self::assertStringContainsString(
            'AppDataRoot::caddyfilePath()',
            $renderer,
            'bin/render-caddyfile.php no longer asks AppDataRoot where to write. That '
            . 'method is the single authority for the location; a path spelled out here '
            . 'instead is a second one, and the two will drift.',
        );
        self::assertStringNotContainsString(
            "\$repoRoot . '/Caddyfile'",
            $renderer,
            'bin/render-caddyfile.php is writing next to its own template again. That puts '
            . 'a runtime-generated file inside the program directory on every shape.',
        );
    }

    /**
 * The specific line that made uid 1000 mandatory. `/data` still changes hands. It
 * has to, it is the volume. But `/app` must not, because the moment it does, the
 * image works only for whoever it was handed to.
 */
    public function testTheImageDoesNotHandTheProgramDirectoryToTheRuntimeUser(): void
    {
        $dockerfile = $this->read('deploy/docker/Dockerfile');

        foreach (explode("\n", $dockerfile) as $number => $line) {
            $trimmed = ltrim($line);
            if (str_starts_with($trimmed, '#') || !str_contains($trimmed, 'chown')) {
                continue;
            }

            self::assertStringNotContainsString(
                '/app',
                $trimmed,
                sprintf(
                    'deploy/docker/Dockerfile line %d chowns /app. That is what limited this '
                    . 'image to uid 1000 and made a TrueNAS-convention `user: 568:568` '
                    . 'container crash-loop at startup: %s',
                    $number + 1,
                    trim($trimmed),
                ),
            );
        }
    }

    /**
     * The final stage copies the build context with mode 755, and the build fails when anything
     * under /app is writable by group or others. A context on a Windows folder reads as 0777
     * in WSL, and a plain COPY kept that, so the app's own account could rewrite its code.
     */
    public function testTheImageCopiesTheProgramWithNoWriteBitForOthers(): void
    {
        $dockerfile = $this->read('deploy/docker/Dockerfile');
        $final = substr($dockerfile, (int) strrpos($dockerfile, "\nFROM "));

        preg_match_all('/^COPY (?!--from=)(.*)$/m', $final, $copies);
        self::assertNotEmpty($copies[1]);
        foreach ($copies[1] as $copy) {
            self::assertStringStartsWith('--chmod=755 ', $copy, "The image's COPY $copy keeps the build context's modes.");
        }
        self::assertStringContainsString('find /app -perm /022', $final, 'Nothing fails the image build when a file under /app is writable by group or others.');
    }

    public function testTheEntrypointRunsTheSupervisorOnADataRootCaddyfile(): void
    {
        $entrypoint = $this->read('deploy/docker/entrypoint.sh');

        self::assertStringContainsString(
            '--config "$TABULARR_DATA_DIR/runtime/Caddyfile"',
            $entrypoint,
            'The container entrypoint is not pointing the supervisor at the data root\'s '
            . 'Caddyfile. If it points into /app, the render that produced it wrote there '
            . 'too — and only the uid that owns /app can start the container.',
        );
        self::assertStringNotContainsString(
            '--config "$APP_DIR/Caddyfile"',
            $entrypoint,
            'The container entrypoint is back to running on /app/Caddyfile.',
        );
    }

    /**
 * Keyed, so a failure names the shape rather than a data-set number.
 *
 * @return array<string, array{string, string, string}> file, needle it must contain, why
 */
    public static function packagedShapeProvider(): array
    {
        return [
            'systemd unit start' => [
                'deploy/linux/tabularr.service',
                'run --config ${TABULARR_DATA_DIR}/runtime/Caddyfile',
                'the unit would start the server on a Caddyfile inside /opt, which the '
                . 'service account then has to be able to rewrite at every start',
            ],
            'systemd unit reload' => [
                'deploy/linux/tabularr.service',
                'reload --config ${TABULARR_DATA_DIR}/runtime/Caddyfile',
                'a reload reading a different file from the start would apply a config the '
                . 'running server was never given',
            ],
            'debian postinst' => [
                'deploy/debian/postinst',
                'CADDYFILE="$DATA_ROOT/runtime/Caddyfile"',
                'postinst would verify and chmod a file the renderer no longer writes, so '
                . 'the install fails on a Caddyfile that was in fact produced correctly',
            ],
            'rpm spec' => [
                'deploy/rpm/tabularr.spec',
                'CADDYFILE="$DATA_ROOT/runtime/Caddyfile"',
                'same as the .deb: the spec would check the wrong path and fail a good install',
            ],
        ];
    }

    /**
 * @param string $file
 * @param string $needle
 * @param string $why
 */
    #[\PHPUnit\Framework\Attributes\DataProvider('packagedShapeProvider')]
    public function testEachPackagedShapePointsAtTheDataRoot(string $file, string $needle, string $why): void
    {
        self::assertStringContainsString(
            $needle,
            $this->read($file),
            sprintf('%s no longer names the data root\'s Caddyfile — %s.', $file, $why),
        );
    }

    /**
 * The harness has to actually run the scenario the decision turns on, or the decision
 * is a comment. T21 is the only row that starts the image as a foreign uid.
 */
    public function testTheContainerHarnessProbesRunningAsAForeignUid(): void
    {
        $harness = $this->read('deploy/linux/verify-install.sh');

        self::assertStringContainsString(
            'if row T21; then',
            $harness,
            'verify-install.sh has lost its T21 row. Nothing else in the harness starts '
            . 'the image as a uid other than the one it was built with, so the promise '
            . 'that a NAS can "run as the dataset owner" would go untested.',
        );
        self::assertStringContainsString(
            '--user 568:568',
            $harness,
            'T21 no longer runs the probe container as 568:568 — the TrueNAS convention '
            . 'the row exists to prove.',
        );
    }
}

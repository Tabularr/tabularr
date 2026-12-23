<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * What the Linux packages are allowed to carry under `deploy/`.
 *
 * The Linux stage copies `deploy/` wholesale and then trims it back, which is the inverse
 * of the Windows installer's allowlist and has the failure mode you would expect: anything
 * *new* under `deploy/` ships by default, silently, and only a human re-reading the trim
 * list would notice. `stage-payload.sh` says as much in a comment. "re-check this list
 * whenever a file is added to deploy/". And that is precisely the kind of
 * promise-to-remember this repo gates instead of trusting.
 *
 * One list, two packages. The trim lives in
 * `deploy/linux/stage-payload.sh` because both packagers install
 * the same staged tree and a second copy of the list would be a second thing to forget.
 * So this gate now covers the `.rpm` as well, and `rpm -qlp` is as much its subject as
 * `dpkg -c` is.
 *
 * It has already failed twice. `run-app.ps1` and `php.windows.ini`. The Windows supervisor
 * pair. Shipped inside the `.deb` and the container image until someone read a `dpkg -c`
 * listing. They were trimmed; then `render-php-ini.ps1` (another Windows script) and
 * `git-hooks/` (developer tooling for this repository, of no use whatsoever on an installed
 * machine) arrived later and shipped exactly the same way, caught only because lintian
 * happened to complain that two of the hooks were not executable.
 *
 * The contract, from docs/PACKAGING.md "The payload", is that a Debian install needs
 * `run-app.sh`, the supervisor the unit executes, the `php.posix.ini` it names,
 * `check-runtime-extensions.php`, `notify-status.php`, which `run-app.sh` runs to set the
 * unit's status line on a systemd older than 246, `tabularr-update.php`, the root updater
 * that `tabularr-update.service` runs, `put-back-settings.php`, which the package scripts run
 * when an older version replaces this one, and `restart-after-failed-setup.sh`, which they run
 * when a step of theirs failed. Anything
 * else under `deploy/` in `dpkg -c` is a leak rather than a feature.
 *
 * This asserts against the build script's source rather than against a built package,
 * deliberately: building a `.deb` needs Linux and dpkg, and a gate that skips itself when a
 * tool is absent is a gate that reports clean while checking nothing.
 */
final class DebianPayloadTest extends TestCase
{
    /** The only things a Debian install has any use for. */
    private const array SHIPS = ['run-app.sh', 'php.posix.ini', 'check-runtime-extensions.php', 'notify-status.php', 'tabularr-update.php', 'put-back-settings.php', 'restart-after-failed-setup.sh', 'delete-data-root.sh'];

    private function buildScript(): string
    {
        $path = dirname(__DIR__, 3) . '/deploy/linux/stage-payload.sh';
        self::assertFileExists($path, 'stage-payload.sh has moved; this gate is now checking nothing.');

        return (string) file_get_contents($path);
    }

    /**
 * Everything the script *deletes* from the staged `deploy/`.
 *
 * Scoped to the `rm -rf` block rather than grepping the whole file for
 * `"$APP_STAGE/deploy/…"`, because the script legitimately names paths there for other
 * reasons. `chmod 0755 … "$APP_STAGE/deploy/run-app.sh"` being the one that matters,
 * since a whole-file match reads the thing that must SHIP as a thing that is REMOVED.
 * The first draft of this test did exactly that and failed on its own contract.
 *
 * @return list<string>
 */
    private function trimmed(): array
    {
        $lines = explode("\n", $this->buildScript());
        $paths = [];
        $inBlock = false;

        foreach ($lines as $line) {
            $trimmedLine = trim($line);
            if (!$inBlock) {
                // The block opens with `rm -rf \` and continues while lines end in a backslash.
                $inBlock = str_starts_with($trimmedLine, 'rm -rf');
                if (!$inBlock) {
                    continue;
                }
            }

            if (preg_match('/"\$APP_STAGE\/deploy\/([^"]+)"/', $trimmedLine, $match) === 1) {
                $paths[] = rtrim($match[1], '/');
            }

            // A line without a trailing continuation ends the command.
            if (!str_ends_with($trimmedLine, '\\')) {
                $inBlock = false;
            }
        }

        return $paths;
    }

    /** @return list<string> */
    private function deployEntries(): array
    {
        $dir = dirname(__DIR__, 3) . '/deploy';
        $entries = scandir($dir);
        self::assertNotFalse($entries, 'deploy/ could not be read; this gate is now checking nothing.');

        $names = array_values(array_filter(
            $entries,
            static fn(string $name): bool => $name !== '.' && $name !== '..',
        ));
        self::assertNotEmpty($names, 'deploy/ is empty, which cannot be right.');
        sort($names);

        return $names;
    }

    /**
 * The packages carry no `docs/`, as the Windows installer carries none.
 *
 * Nothing in the installed tree opens a file under it. Until 2026-10-10 both packages
 * installed about 360 engineering documents in `/opt/tabularr/docs`.
 */
    public function testThePackagesDoNotShipTheEngineeringDocs(): void
    {
        $matched = preg_match('/^for item in ([^;]+); do$/m', $this->buildScript(), $match);
        self::assertSame(1, $matched, 'stage-payload.sh no longer declares its payload as one `for item in` line.');
        $items = preg_split('/\s+/', trim($match[1])) ?: [];

        self::assertNotContains('docs', $items, 'stage-payload.sh stages docs/ again.');
        foreach (['src', 'bin', 'deploy', 'web'] as $required) {
            self::assertContains($required, $items, sprintf('stage-payload.sh no longer stages %s/.', $required));
        }
    }

    public function testTheTrimListIsActuallyBeingRead(): void
    {
        // Without this, a renamed variable would make every assertion below iterate an
        // empty list and pass while checking nothing.
        self::assertGreaterThanOrEqual(
            5,
            count($this->trimmed()),
            'stage-payload.sh yielded almost no "$APP_STAGE/deploy/..." removals. Either the trim '
            . 'block was restructured or the staging variable was renamed, and this gate can no '
            . 'longer see what the packages ship.',
        );
    }

    public function testEveryDeployEntryEitherShipsOrIsTrimmed(): void
    {
        $trimmed = $this->trimmed();

        foreach ($this->deployEntries() as $entry) {
            if (in_array($entry, self::SHIPS, true)) {
                continue;
            }

            self::assertContains(
                $entry,
                $trimmed,
                sprintf(
                    'deploy/%s would ship inside the .deb AND the .rpm. A Linux install needs '
                    . 'exactly %s; everything else under deploy/ is build-time or other-platform '
                    . 'material and belongs in stage-payload.sh\'s rm -rf list. If it genuinely '
                    . 'has to ship, add it to this test\'s SHIPS list and say why in the commit.',
                    $entry,
                    implode(' and ', self::SHIPS),
                ),
            );
        }
    }

    /**
     * The .rpm and Arch builds read the built package back, and warn about every other entry, and
     * verify-install.sh's artifact-hygiene row fails a package with any other. A file that starts to
     * ship and is missing from one of the lists makes a correct package read as a leak, as
     * tabularr-update.php and put-back-settings.php did in the row until 2026-12-21.
     */
    public function testTheBuildsExpectExactlyWhatShips(): void
    {
        foreach (['rpm/build-rpm.sh', 'arch/build-arch.sh', 'linux/verify-install.sh'] as $script) {
            $source = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/' . $script);
            $filters = preg_match("/grep -Ev '([^']*\\/deploy\\/[^']*)'/", $source, $match);
            self::assertSame(1, $filters, $script . ' no longer filters the entries it expects.');
            preg_match_all('/\/deploy\/([^|$?]+)\$/', $match[1] ?? '', $expected);

            self::assertSame(self::SHIPS, array_map(stripslashes(...), $expected[1]), $script . ' warns about a file the packages ship, or expects one they do not.');
        }
    }

    /**
     * Every file under `deploy/` that a script on an installed machine runs or reads is one the
     * packages ship. The supervisor, the package scripts, and the launchers name them through
     * `$APP_ROOT/deploy/` or `$APP_DIR/deploy/`, and the unit names them by the install path
     * `/opt/tabularr/deploy/`. A name the trim removes fails only on an installed machine, where
     * nothing reports it, as the status sender for systemd 239 did when it first sat in
     * `deploy/linux/`. The supervisor's `deploy/macos/server-bundle` is left out, because only a
     * macOS install runs that line, and its payload is built apart from this one. A script of the
     * list that has moved fails the test rather than leave its names unread.
     * DockerPayloadTest and InstallerPayloadTest hold the image and Windows Setup to the same rule.
     */
    public function testEveryDeployFileAnInstalledScriptNamesShips(): void
    {
        $root = dirname(__DIR__, 3) . '/deploy/';
        $scripts = [
            'run-app.sh', 'rpm/tabularr.spec', 'debian/postinst', 'debian/prerm', 'debian/postrm',
            'arch/tabularr.install', 'linux/tabularr-ui.sh', 'linux/tabularr-claim.sh', 'linux/tabularr-service.sh',
            'linux/tabularr-update.service', 'linux/tabularr.service',
        ];
        $named = [];
        foreach ($scripts as $script) {
            self::assertFileExists($root . $script, "deploy/{$script} has moved, so this test no longer reads the files it names.");
            preg_match_all('#(?:\$\{?APP_(?:ROOT|DIR)\}?|/opt/tabularr)/deploy/([A-Za-z0-9._/-]+)#', (string) file_get_contents($root . $script), $found);
            foreach ($found[1] as $path) {
                if (!str_starts_with($path, 'macos/')) {
                    $named[$path] = $script;
                }
            }
        }
        self::assertArrayHasKey('run-app.sh', $named, 'The scripts no longer name deploy/run-app.sh, so this test reads nothing.');
        self::assertSame('linux/tabularr.service', $named['php.posix.ini'] ?? null, 'The unit no longer names its php.ini by the install path, so this test no longer reads the unit.');

        foreach ($named as $path => $script) {
            self::assertContains(
                $path,
                self::SHIPS,
                sprintf('deploy/%s names deploy/%s, which the Linux packages do not ship.', $script, $path),
            );
        }
    }

    public function testTheTwoThingsThatMustShipAreNotTrimmed(): void
    {
        $trimmed = $this->trimmed();

        foreach (self::SHIPS as $required) {
            self::assertNotContains(
                $required,
                $trimmed,
                sprintf(
                    'stage-payload.sh removes deploy/%s from the stage, but the systemd unit runs '
                    . 'it. Both packages would install and fail to start.',
                    $required,
                ),
            );
        }
    }
    /**
 * The build-output directories are kept OUT of the stage, not deleted after it.
 *
 * The trim above runs on a tree that has already been copied. `$STAGE` is under
 * `/tmp`, which is a tmpfs on the WSL rig that builds both Linux packages, and
 * each packager's own `dist` directory accumulates one artifact per build forever. On 2026-09-05 that was
 * 16 GB against a 16 GB tmpfs and the stage died with "No space left on device" while
 * writing a Debian control file, naming the last thing it touched and nothing about
 * the cause. A trim cannot help with a copy that never finishes.
 */
    public function testBuildOutputIsExcludedFromTheCopyRatherThanTrimmedAfterIt(): void
    {
        $script = $this->buildScript();

        self::assertMatchesRegularExpression(
            '/DEPLOY_BUILD_OUTPUT="[^"]*\bdist\b[^"]*"/',
            $script,
            'stage-payload.sh no longer names dist/ as build output, so every artifact ever '
            . 'built here is copied into the staging tmpfs before being deleted again.',
        );

        self::assertStringContainsString(
            'stage_deploy_tree "$APP_ROOT/$item" "$APP_STAGE/deploy"',
            $script,
            'deploy/ is being copied with plain cp again. The exclusions only apply during '
            . 'the walk, which is the whole point of staging it through tar.',
        );

        foreach (['--exclude=$_name', 'tar -cf - $_excludes .'] as $fragment) {
            self::assertStringContainsString(
                $fragment,
                $script,
                'stage_deploy_tree no longer excludes anything during the copy.',
            );
        }
    }

    /**
     * The packages ship `help/`, built by `tools/build-help.php` once the staged `--no-dev`
     * vendor exists, because the build takes that autoloader for the `App\` classes it links with.
     */
    public function testThePackagesShipTheHelpPagesBuiltAfterTheNoDevInstall(): void
    {
        $script = $this->buildScript();

        $vendor = strpos($script, 'run_composer install --no-dev');
        $autoloader = strpos($script, '[ -f "$APP_STAGE/vendor/autoload.php" ]');
        $build = strpos($script, '"$FRANKENPHP" php-cli "$APP_ROOT/tools/build-help.php" "--out=$APP_STAGE/help"');

        self::assertIsInt($vendor, 'the vendor install has moved');
        self::assertIsInt($autoloader, 'the staged autoloader check has moved');
        self::assertIsInt($build, 'stage-payload.sh no longer builds help/ into the stage');
        self::assertGreaterThan($autoloader, $build, 'the help build runs before the staged vendor/ exists');
        self::assertStringContainsString('"--autoload=$APP_STAGE/vendor/autoload.php"', $script);
    }

    /**
     * The help build's copy of `site/` and its packages live outside the stage and are removed,
     * so no website file and no site `vendor/` reaches a `.deb` or an `.rpm`.
     */
    public function testNoSiteFileAndNoSiteVendorReachThePackages(): void
    {
        $script = $this->buildScript();

        preg_match('/^for item in ([^;]+); do$/m', $script, $match);
        self::assertNotContains('site', preg_split('/\s+/', trim($match[1] ?? '')) ?: [], 'stage-payload.sh stages site/.');
        self::assertStringNotContainsString('$APP_STAGE/site', $script, 'stage-payload.sh writes site/ into the stage.');

        self::assertMatchesRegularExpression('~^HELP_SITE="\$\(mktemp -d /tmp/[^"$]+\)"$~m', $script, 'the help build\'s site copy is not a scratch folder outside the stage');
        self::assertStringContainsString('run_composer install "--working-dir=$HELP_SITE" --no-dev --no-scripts', $script, 'the site\'s packages are not installed into the scratch copy');
        self::assertStringContainsString('"--site=$HELP_SITE"', $script);
        self::assertStringContainsString('"--autoload=$HELP_SITE/vendor/autoload.php"', $script);
        self::assertSame(3, substr_count($script, 'rm -rf "$HELP_SITE"'), 'every way out of the help build removes the scratch copy');
    }
}

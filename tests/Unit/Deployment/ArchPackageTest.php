<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * The Arch package's load-bearing lines, read from `deploy/arch/` rather than from a built
 * package, because makepkg runs on no machine that runs this suite. The data root test is
 * the one that matters: a package that owns `/var/lib/tabularr` deletes the library on
 * `pacman -R`. `deploy/arch/build-arch.sh` checks the same thing against the package it built.
 */
final class ArchPackageTest extends TestCase
{
    private const string MEDIA_TOOLS = '/^(ffmpeg|mediainfo|mkvtoolnix-cli|inotify-tools|tesseract|webkit2gtk-4\.1)$/';

    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        self::assertFileExists($path, "$relative has moved; this gate is now checking nothing.");

        return (string) file_get_contents($path);
    }

    /** A file with its comment lines removed, because the comments name what the code must not do. */
    private function code(string $relative): string
    {
        return (string) preg_replace('/^\s*#.*$/m', '', $this->read($relative));
    }

    /**
     * The names in one PKGBUILD array, each without its quotes or its description.
     *
     * @return list<string>
     */
    private function arrayNames(string $name): array
    {
        $matched = preg_match('/^' . $name . '=\(([^)]*)\)/m', $this->code('deploy/arch/PKGBUILD'), $match);
        self::assertSame(1, $matched, "The PKGBUILD no longer declares $name as an array.");
        preg_match_all("/'([^':]+)(?::[^']*)?'/", $match[1], $names);

        return $names[1];
    }

    /** One function of the install script, from its opening line to the brace that closes it. */
    private function installFunction(string $name): string
    {
        $matched = preg_match('/^' . $name . '\(\) \{\n(.*?)^\}/ms', $this->code('deploy/arch/tabularr.install'), $match);
        self::assertSame(1, $matched, "tabularr.install no longer defines $name().");

        return $match[1];
    }

    public function testNothingThePackageInstallsLivesUnderTheDataRoot(): void
    {
        $build = $this->code('deploy/arch/build-arch.sh');

        self::assertSame(0, preg_match('/"\$STAGE\/var\//', $build), 'build-arch.sh stages a file under /var, which pacman would then own.');
        self::assertStringContainsString('cp -a "${TABULARR_STAGE:?', $this->code('deploy/arch/PKGBUILD'));
        self::assertStringContainsString("grep -q '^/var/lib/tabularr' \"\$OUT/files.txt\"", $build);
    }

    public function testMakepkgLeavesThePayloadAsTheStagerBuiltIt(): void
    {
        // staticlibs and libtool name what makepkg keeps, so the bare word is the one that
        // leaves the payload alone.
        foreach (['!strip', '!debug', '!lto', '!purge', '!zipman', 'staticlibs', 'libtool'] as $option) {
            self::assertContains($option, $this->arrayNames('options'), "The PKGBUILD lets makepkg rewrite the payload, because $option is missing.");
        }
    }

    /** pacman installs no optional dependency, so a media tool in depends would force it on every server. */
    public function testTheMediaToolsAndTheWindowEngineAreOptional(): void
    {
        $optional = $this->arrayNames('optdepends');
        foreach (['ffmpeg', 'mediainfo', 'mkvtoolnix-cli', 'inotify-tools', 'tesseract', 'webkit2gtk-4.1'] as $package) {
            self::assertContains($package, $optional);
        }

        $required = $this->arrayNames('depends');
        self::assertSame([], preg_grep(self::MEDIA_TOOLS, $required), 'A media tool or WebKitGTK is a hard dependency.');
        foreach (['glibc', 'libgcc', 'bash', 'systemd', 'ca-certificates', 'util-linux'] as $package) {
            self::assertContains($package, $required);
        }
    }

    /** vercmp sorts 0.1.0.9177beta before 0.1.0.9177, and sorts 0.1.0.9177~beta after it. */
    public function testThePackageVersionJoinsTheChannelToTheBuildNumber(): void
    {
        $stager = $this->code('deploy/linux/stage-payload.sh');

        self::assertStringContainsString('PKG_VERSION="${NUMERIC}${CHANNEL}"', $stager);
        self::assertStringContainsString("printf 'PKG_VERSION=%s\\n' \"\$PKG_VERSION\"", $stager);
        self::assertStringContainsString('pkgver="${TABULARR_PKGVER:?', $this->code('deploy/arch/PKGBUILD'));
        self::assertStringContainsString('TABULARR_PKGVER=$PKG_VERSION', $this->code('deploy/arch/build-arch.sh'));
    }

    /** The files the install script applies are the ones the build installs, at the paths the hooks read. */
    public function testTheAccountAndDataRootExistBeforeProvisioning(): void
    {
        $build = $this->code('deploy/arch/build-arch.sh');
        self::assertStringContainsString('"$ARCH_DIR/tabularr.sysusers" "$STAGE/usr/lib/sysusers.d/tabularr.conf"', $build);
        self::assertStringContainsString('"$ARCH_DIR/tabularr.tmpfiles" "$STAGE/usr/lib/tmpfiles.d/tabularr.conf"', $build);

        $configure = $this->installFunction('tabularr_configure');
        $sysusers = strpos($configure, 'systemd-sysusers /usr/lib/sysusers.d/tabularr.conf');
        $tmpfiles = strpos($configure, 'systemd-tmpfiles --create /usr/lib/tmpfiles.d/tabularr.conf');
        $provision = strpos($configure, 'bin/provision.php');
        self::assertNotFalse($sysusers);
        self::assertNotFalse($tmpfiles);
        self::assertNotFalse($provision);
        self::assertLessThan($provision, $sysusers);
        self::assertLessThan($provision, $tmpfiles);

        self::assertMatchesRegularExpression('/^u tabularr - "[^"]+" \/var\/lib\/tabularr$/m', $this->code('deploy/arch/tabularr.sysusers'));
    }

    /** A tmpfiles line with an age would have systemd-tmpfiles clean the library. */
    public function testTheDataRootIsPrivateAndNeverCleaned(): void
    {
        $lines = array_values(array_filter(
            explode("\n", $this->code('deploy/arch/tabularr.tmpfiles')),
            static fn(string $line): bool => trim($line) !== '',
        ));

        self::assertCount(3, $lines);
        foreach ($lines as $line) {
            self::assertMatchesRegularExpression('/^d \/var\/lib\/tabularr(\/logs|\/runtime)?\s+0750 tabularr tabularr -$/', $line);
        }
    }

    /** An Arch package never enables or starts a service, and says how to instead. */
    public function testAFreshInstallLeavesTheServiceStoppedAndSaysHowToStartIt(): void
    {
        $install = $this->installFunction('post_install');

        // The root updater's watch starts with the package, because it runs nothing until the app asks.
        self::assertDoesNotMatchRegularExpression('/^\s*systemctl (enable|start|restart)\b(?! --now tabularr-update\.path )/m', $install);
        self::assertStringContainsString("tabularr_report new\n", $install);
        self::assertStringContainsString('"    sudo systemctl enable --now {$service}"', $this->read('bin/install-summary.php'));
    }

    /**
     * pacman runs post_install over a server that still runs when its record of the package is gone, as after a
     * pacman that was killed halfway. That server would run on beside the new files, and every run it starts fails.
     */
    public function testAnInstallOverARunningServerRestartsIt(): void
    {
        self::assertStringContainsString(
            "systemctl is-active --quiet tabularr.service; then\n        log \"restarting the service\"\n        systemctl try-restart tabularr.service || RESTART_FAILED=1\n    else\n        tabularr_port_check\n    fi\n    tabularr_report new\n",
            $this->installFunction('post_install'),
        );
    }

    /**
     * The install guide says a held port is named at install. The check runs on a fresh
     * install alone, because on an upgrade the port's holder is this app.
     */
    public function testAFreshInstallNamesAHeldPortBeforeTheReportThatSaysHowToStart(): void
    {
        $install = $this->installFunction('post_install');
        $check = strpos($install, 'tabularr_port_check');
        $enable = strpos($install, 'tabularr_report new');
        self::assertNotFalse($check, 'post_install no longer runs the port check.');
        self::assertNotFalse($enable);
        self::assertLessThan($enable, $check);
        self::assertStringNotContainsString('tabularr_port_check', $this->installFunction('post_upgrade'));

        $portCheck = (string) preg_replace('/\\\\\n\s*/', '', $this->installFunction('tabularr_port_check'));
        self::assertStringContainsString('"$FRANKENPHP" php-cli "$APP_DIR/bin/check-port.php" --wait-seconds=0 --no-log || true', $portCheck);
    }

    /**
     * pacman keeps a package whose post_install failed and exits 0, so each step is checked
     * and a failure names the command that runs the steps again.
     */
    public function testAFailedStepStopsTheInstallAndSaysHowToFinishIt(): void
    {
        $configure = $this->installFunction('tabularr_configure');
        self::assertMatchesRegularExpression('/^\s+systemd-sysusers [^\n]+ \|\| \{\n[^\n]+\n\s+return 1\n/m', $configure);
        self::assertMatchesRegularExpression('/^\s+systemd-tmpfiles --create [^\n]+ \|\| \{\n[^\n]+\n\s+return 1\n/m', $configure);

        foreach (['post_install' => 'trap \'rm -f \/run\/tabularr-replacing\' EXIT\n    FIRST_SETUP=1', 'post_upgrade' => 'trap \'rm -f \/run\/tabularr-replacing\' EXIT\n    tabularr_first_setup_is_owed && FIRST_SETUP=1'] as $function => $first) {
            self::assertMatchesRegularExpression(
                '/^    ' . $first . '\n    tabularr_configure \|\| \{\n\s+tabularr_configure_failed\n(?:\s+sh [^\n]+ arch \|\| true\n)?\s+return 1\n\s+\}\n/',
                $this->installFunction($function),
                "{$function} carries on after a failed step, or fails without saying how to finish.",
            );
        }
        self::assertStringContainsString('sudo pacman -U <the same tabularr package file>', $this->installFunction('tabularr_configure_failed'));
    }

    /** A server left running across an upgrade runs the old code beside task workers running the new. */
    public function testAnUpgradeRestartsOnlyARunningService(): void
    {
        $upgrade = $this->installFunction('post_upgrade');

        self::assertMatchesRegularExpression(
            '/if systemctl is-active --quiet tabularr\.service; then\n(?:\s+if \[ "\$\(vercmp[^\n]+\n\s+log [^\n]+\n\s+fi\n)?\s+log "restarting the service"\n\s+systemctl try-restart tabularr\.service/',
            $upgrade,
        );
        self::assertDoesNotMatchRegularExpression('/^\s*systemctl (enable|start) (?!--now tabularr-update\.path )/m', $upgrade);
    }

    public function testRemovalStopsTheServiceAndKeepsTheDataRoot(): void
    {
        self::assertStringContainsString('systemctl --no-reload disable --now tabularr.service', $this->installFunction('pre_remove'));

        $remove = $this->installFunction('post_remove');
        // Only what the root updater made goes, which is never in the data root.
        self::assertDoesNotMatchRegularExpression('/^\s*(sudo )?rm (?!-rf \/var\/lib\/tabularr-update \/var\/cache\/tabularr-update \/run\/tabularr-update$|-f \/run\/tabularr-replacing$)/m', $remove);
        self::assertStringNotContainsString('userdel', $remove);
        self::assertStringContainsString('are still in $DATA_ROOT, so a later install', $remove);
        self::assertStringContainsString('echo "    sudo bash $DELETE_SCRIPT"', $remove);
    }

    public function testTheBuildImageIsPinnedToADatedTagAndItsDigest(): void
    {
        self::assertMatchesRegularExpression(
            '/^FROM docker\.io\/archlinux\/archlinux:base-devel-\d{8}\.\d+\.\d+@sha256:[0-9a-f]{64}$/m',
            $this->read('deploy/arch/arch-build.Containerfile'),
        );
        self::assertStringNotContainsString('-Syu', $this->code('deploy/arch/arch-build.Containerfile'));
    }
}

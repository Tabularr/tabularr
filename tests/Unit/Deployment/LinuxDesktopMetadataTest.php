<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use App\Core\AppVersion;
use PHPUnit\Framework\TestCase;

/**
 * The four files that make the Linux packages an APPLICATION rather than a set of files:
 * the desktop entry, the AppStream metainfo, the icon and the launcher they point at.
 *
 * Their failure mode is silence. None of them is executed by anything the other
 * deployment gates run. A desktop entry whose `Exec=` names a binary the package does not
 * install produces a menu item that does nothing when clicked; a metainfo whose
 * `<launchable>` names a `.desktop` that is not there produces a software-center entry with
 * no launch button. Neither is an error anywhere. The package installs, the service runs,
 * and only a person clicking finds out.
 *
 * That is not hypothetical: the packages shipped none of this until 2026-08-28, and the
 * symptom actually seen was KDE Discover calling the package `media-browser_0`.
 * (That particular string is Discover naming the FILE. `QFileInfo::baseName()` truncates
 * `media-browser_0.1.0.1850~beta_amd64.deb` at the first dot. So no metadata inside the
 * package changes it. Everything after the install does depend on these files.)
 *
 * The whole set is held together by ONE identifier, and every assertion below is some
 * version of "the two ends still agree about it".
 */
final class LinuxDesktopMetadataTest extends TestCase
{
    private const string APPSTREAM_ID = 'com.tabularr.tabularr';

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    private function read(string $relative): string
    {
        $path = $this->root() . '/' . $relative;
        self::assertFileExists($path, "$relative has moved; this gate is now checking nothing.");

        return (string) file_get_contents($path);
    }

    /**
 * The desktop entry's keys, comments and the group header stripped.
 *
 * @return array<string, string>
 */
    private function desktopEntry(): array
    {
        $entries = [];

        foreach (explode("\n", $this->read('deploy/linux/' . self::APPSTREAM_ID . '.desktop')) as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#') || str_starts_with($line, '[')) {
                continue;
            }

            [$key, $value] = array_pad(explode('=', $line, 2), 2, '');
            $entries[$key] = $value;
        }

        return $entries;
    }

    /**
 * The comment header is stripped before anything is searched for, the same trap
 * {@see RpmSpecTest} documents: that header explains the id, the license and the missing
 * screenshots block in prose, so a raw substring search would match the sentence about a
 * thing rather than the thing.
 */
    private function metainfo(): string
    {
        return (string) preg_replace(
            '/<!--.*?-->/s',
            '',
            $this->read('deploy/linux/' . self::APPSTREAM_ID . '.metainfo.xml'),
        );
    }

    private function metainfoValue(string $element): string
    {
        $matched = preg_match('#<' . preg_quote($element, '#') . '[^>]*>(.*?)</' . preg_quote($element, '#') . '>#s', $this->metainfo(), $m);
        self::assertSame(1, $matched, "The metainfo has no <$element>.");

        return trim($m[1]);
    }

    /**
 * The one that holds the set together. AppStream resolves a desktop-application
 * component to its launcher BY FILENAME, so the id, the metainfo's `<launchable>` and the
 * file's own basename have to be the same word three times. Rename one and the component
 * and the launcher become two unrelated records. With no error from either.
 */
    public function testTheIdTheLaunchableAndTheDesktopFilenameAreOneName(): void
    {
        self::assertSame(self::APPSTREAM_ID, $this->metainfoValue('id'));
        self::assertSame(self::APPSTREAM_ID . '.desktop', $this->metainfoValue('launchable'));
        self::assertFileExists(
            $this->root() . '/deploy/linux/' . self::APPSTREAM_ID . '.desktop',
            'The desktop entry must be named after the AppStream id.',
        );
    }

    /**
 * `Icon=` is a THEME NAME, not a path: the desktop looks for `<name>.png` in the hicolor
 * theme. Install the icon under any other basename and the entry silently renders with a
 * generic placeholder.
 */
    public function testTheIconNameMatchesTheIconTheInstallerActuallyPlaces(): void
    {
        $installer = $this->read('deploy/linux/install-desktop-metadata.sh');

        self::assertSame(self::APPSTREAM_ID, $this->desktopEntry()['Icon'] ?? null);
        self::assertStringContainsString('"$STAGE/usr/share/icons/hicolor/$size/apps/$APPSTREAM_ID.png"', $installer, 'The installer must place each size under the id, in the hicolor theme.');
        self::assertStringContainsString('"$STAGE/usr/share/icons/hicolor/scalable/apps/$APPSTREAM_ID.svg"', $installer, 'The installer must place the scalable icon under the id.');
        self::assertSame(self::iconSizes(), $this->installerIconSizes(), 'The installer places other sizes than brand/logo/icons.py writes.');
        foreach (self::iconSizes() as $size) {
            $png  = $this->root() . '/desktop/icons/hicolor/' . $size . '/apps/' . self::APPSTREAM_ID . '.png';
            $info = is_file($png) ? getimagesize($png) : false;
            self::assertIsArray($info, "{$png} is gone. Run python brand/logo/build.py.");
            self::assertSame($size, $info[0] . 'x' . $info[1], "{$png} is not the size its folder names.");
        }
        self::assertFileExists($this->root() . '/desktop/icons/hicolor/scalable/apps/' . self::APPSTREAM_ID . '.svg');
    }

    /**
     * The hicolor sizes `brand/logo/icons.py` writes, as folder names.
     *
     * @return list<string>
     */
    private static function iconSizes(): array
    {
        return ['16x16', '22x22', '24x24', '32x32', '48x48', '64x64', '96x96', '128x128', '256x256', '512x512'];
    }

    /**
     * @return list<string>
     */
    private function installerIconSizes(): array
    {
        preg_match('/^ICON_SIZES="([^"]+)"$/m', $this->read('deploy/linux/install-desktop-metadata.sh'), $m);

        return explode(' ', $m[1] ?? '');
    }

    /**
 * `Exec=` names a bare command, so it is resolved through PATH at click time. Nothing
 * checks it at install time and nothing reports it at click time either.
 */
    public function testTheExecCommandIsTheBinaryTheInstallerPlacesInUsrBin(): void
    {
        $exec = $this->desktopEntry()['Exec'] ?? '';
        self::assertSame('tabularr-ui', $exec);

        self::assertStringContainsString(
            '"$STAGE/usr/bin/tabularr-ui"',
            $this->read('deploy/linux/install-desktop-metadata.sh'),
            'The command named by Exec= is not the one the installer places.',
        );
        self::assertSame($exec, $this->metainfoValue('binary'), 'The metainfo <provides> names a different command.');
    }

    /**
 * The release version is substituted at build time from the stager's VERSION. A literal
 * here would be a second place to bump at every release. And, unbumped, a software
 * center confidently showing the wrong version of an otherwise correct package.
 */
    public function testTheReleaseVersionIsAPlaceholderRatherThanALiteral(): void
    {
        self::assertMatchesRegularExpression(
            '/<release version="\{\{VERSION}}" date="\{\{RELEASE_DATE}}"/',
            $this->metainfo(),
            'The metainfo must carry placeholders; install-desktop-metadata.sh substitutes both.',
        );
    }

    /**
 * rpm removes what `%files` lists and nothing else. A path the installer writes but the
 * spec does not claim is not an error at build time on a spec with `AutoReqProv: no`.
 * It is a file that installs and is then left behind forever by `dnf remove`.
 */
    public function testEveryPathTheInstallerWritesIsClaimedByTheRpmFilesList(): void
    {
        $spec = $this->read('deploy/rpm/tabularr.spec');
        $files = substr($spec, (int) strpos($spec, "\n%files"));
        $files = substr($files, 0, (int) strpos($files, "\n%pre"));

        // Comments first: the block above the list explains WHY /usr/bin is not claimed as a
        // directory, and naming these paths in prose is not owning them.
        $files = (string) preg_replace('/^#.*$/m', '', $files);

        foreach ([
            '/usr/bin/tabularr-ui',
            '/usr/share/polkit-1/actions/' . self::APPSTREAM_ID . '.manage-service.policy',
            '/usr/share/polkit-1/actions/' . self::APPSTREAM_ID . '.claim.policy',
            '/usr/share/applications/' . self::APPSTREAM_ID . '.desktop',
            '/usr/share/metainfo/' . self::APPSTREAM_ID . '.metainfo.xml',
            '/usr/share/icons/hicolor/scalable/apps/' . self::APPSTREAM_ID . '.svg',
            ...array_map(static fn(string $size): string => '/usr/share/icons/hicolor/' . $size . '/apps/' . self::APPSTREAM_ID . '.png', self::iconSizes()),
        ] as $path) {
            self::assertStringContainsString($path, $files, "%files does not claim $path.");
        }
    }

    /**
 * One shared installer, called by every Linux packager. The same decision, for the same
 * reason, as the shared stager and the single systemd unit. A format that stops calling
 * it does not fail; it just quietly ships a package without an application in it.
 */
    public function testEveryBuildScriptInstallsTheMetadata(): void
    {
        foreach (['deploy/debian/build-deb.sh', 'deploy/rpm/build-rpm.sh', 'deploy/arch/build-arch.sh'] as $script) {
            self::assertStringContainsString(
                'deploy/linux/install-desktop-metadata.sh" --stage "$STAGE" --version "$VERSION"',
                $this->read($script),
                "$script no longer installs the desktop metadata.",
            );
            self::assertStringContainsString(
                '--desktop-binary "$DESKTOP_BINARY"',
                $this->read($script),
                "$script no longer hands the desktop window to the installer.",
            );
        }
    }

    /**
     * The installer places the window where the launcher and the install rows look for it.
     *
     * A launcher that looks elsewhere opens a browser on every desktop, with no error.
     */
    public function testTheWindowIsInstalledWhereTheLauncherStartsIt(): void
    {
        $binary = '/opt/tabularr/desktop/tabularr-desktop';

        self::assertStringContainsString(
            '"$STAGE' . $binary . '"',
            $this->read('deploy/linux/install-desktop-metadata.sh'),
        );

        foreach (['deploy/linux/tabularr-ui.sh', 'deploy/linux/verify-install.sh'] as $script) {
            $text = $this->read($script);
            self::assertStringContainsString('APP_DIR=/opt/tabularr', $text, $script);
            self::assertStringContainsString('DESKTOP_BINARY="$APP_DIR/desktop/tabularr-desktop"', $text, $script);
        }

        self::assertStringContainsString(
            'BINARY_NAME="tabularr-desktop"',
            $this->read('deploy/linux/build-desktop.sh'),
            'The build names the binary differently from the path the package installs.',
        );
    }

    /**
     * WebKitGTK is a Recommends in the `.deb`, a weak dependency in the `.rpm` and an
     * optdepends in the Arch package.
     *
     * A hard dependency makes every headless server install the window's 165 MB engine.
     */
    public function testBothPackagesRecommendWebKitGtkAndNeitherRequiresIt(): void
    {
        $control = $this->read('deploy/debian/control');
        self::assertMatchesRegularExpression('/^Recommends:.*\blibwebkit2gtk-4\.1-0\b/m', $control);
        self::assertDoesNotMatchRegularExpression('/^(Depends|Pre-Depends):.*webkit/mi', $control);

        $spec = (string) preg_replace('/^#.*$/m', '', $this->read('deploy/rpm/tabularr.spec'));
        self::assertMatchesRegularExpression('/^Recommends:\s+libwebkit2gtk-4\.1\.so\.0\(\)\(64bit\)$/m', $spec);
        self::assertDoesNotMatchRegularExpression('/^Requires(\([a-z]+\))?:.*webkit/mi', $spec);

        $pkgbuild = (string) preg_replace('/^\s*#.*$/m', '', $this->read('deploy/arch/PKGBUILD'));
        self::assertMatchesRegularExpression("/^optdepends=\([^)]*'webkit2gtk-4\.1: /m", $pkgbuild);
        self::assertDoesNotMatchRegularExpression("/^depends=\([^)]*webkit/m", $pkgbuild);

        foreach (['deploy/linux/tabularr-ui.sh', 'deploy/linux/verify-install.sh'] as $script) {
            self::assertStringContainsString(
                '\'libwebkit2gtk-4\\.1\\.so\\.0 \'',
                $this->read($script),
                "$script no longer asks ldconfig for the library the Recommends installs.",
            );
        }
    }

    /**
     * The tray's library and pkexec are Recommends in the `.deb`, weak dependencies in the
     * `.rpm` and optdepends in the Arch package, like WebKitGTK.
     *
     * The window shows no tray icon without the first and names the systemctl command without
     * the second, so a headless server needs neither.
     */
    public function testThePackagesRecommendTheTrayAndPolkitAndRequireNeither(): void
    {
        $control = $this->read('deploy/debian/control');
        self::assertMatchesRegularExpression('/^Recommends:.*\blibayatana-appindicator3-1\b.*\bpkexec\b/m', $control);
        self::assertDoesNotMatchRegularExpression('/^(Depends|Pre-Depends):.*(appindicator|pkexec|polkit)/mi', $control);

        $spec = (string) preg_replace('/^#.*$/m', '', $this->read('deploy/rpm/tabularr.spec'));
        self::assertMatchesRegularExpression('/^Recommends:\s+libayatana-appindicator3\.so\.1\(\)\(64bit\)$/m', $spec);
        self::assertMatchesRegularExpression('/^Recommends:\s+polkit$/m', $spec);
        self::assertDoesNotMatchRegularExpression('/^Requires(\([a-z]+\))?:.*(appindicator|polkit)/mi', $spec);

        $pkgbuild = (string) preg_replace('/^\s*#.*$/m', '', $this->read('deploy/arch/PKGBUILD'));
        self::assertMatchesRegularExpression("/^optdepends=\([^)]*'libayatana-appindicator: /m", $pkgbuild);
        self::assertMatchesRegularExpression("/^optdepends=\([^)]*'polkit: /m", $pkgbuild);
    }

    /**
     * bzip2 is a Recommends in the `.deb`, a weak dependency in the `.rpm` and an optdepends in the
     * Arch package, because the speech language model that Settings, Media Tools installs comes as
     * a `.tar.bz2`, which the system's tar unpacks with it.
     */
    public function testThePackagesRecommendBzip2ForTheSpeechLanguageModel(): void
    {
        self::assertMatchesRegularExpression('/^Recommends:.*\bbzip2\b/m', $this->read('deploy/debian/control'));

        $spec = (string) preg_replace('/^#.*$/m', '', $this->read('deploy/rpm/tabularr.spec'));
        self::assertMatchesRegularExpression('/^Recommends:\s+bzip2$/m', $spec);

        $pkgbuild = (string) preg_replace('/^\s*#.*$/m', '', $this->read('deploy/arch/PKGBUILD'));
        self::assertMatchesRegularExpression("/^optdepends=\([^)]*'bzip2: /m", $pkgbuild);
    }

    /**
     * The polkit action names the helper by the path the package installs it at, and the
     * window runs that path. pkexec finds the action by that path, so a helper anywhere else
     * falls back to polkit's generic action, which allows any program.
     */
    public function testThePolkitActionNamesTheHelperTheWindowRuns(): void
    {
        $helper = '/opt/tabularr/desktop/tabularr-service';
        $action = self::APPSTREAM_ID . '.manage-service';
        $policy = $this->read('deploy/linux/' . $action . '.policy');

        self::assertStringContainsString('<action id="' . $action . '">', $policy);
        self::assertStringContainsString('<annotate key="org.freedesktop.policykit.exec.path">' . $helper . '</annotate>', $policy);
        self::assertMatchesRegularExpression('/<allow_active>auth_admin(_keep)?<\/allow_active>/', $policy, 'Every caller needs an administrator.');
        self::assertDoesNotMatchRegularExpression('/<allow_[a-z]+>yes<\/allow_[a-z]+>/', $policy, 'Nobody starts the service without a password.');

        $installer = $this->read('deploy/linux/install-desktop-metadata.sh');
        self::assertStringContainsString('"$STAGE' . $helper . '"', $installer);
        self::assertStringContainsString('"$STAGE/usr/share/polkit-1/actions/$POLICY_ID.policy"', $installer);
        self::assertStringContainsString('POLICY_ID="$APPSTREAM_ID.manage-service"', $installer);

        $service = $this->read('desktop/src/service.rs');
        self::assertStringContainsString('pub const HELPER: &str = "' . $helper . '";', $service);
        self::assertStringContainsString('/usr/share/polkit-1/actions/' . $action . '.policy', $service);

        $script = $this->read('deploy/linux/tabularr-service.sh');
        self::assertStringContainsString('start | stop)', $script);
        self::assertStringContainsString('exec systemctl "$1" tabularr.service', $script);
    }

    /**
     * The claim code has a helper and an action of its own.
     *
     * pkexec finds an action by the helper's path alone, so a helper shared with Start Server
     * would read the code under the password kept for a start. `auth_admin` with no `_keep` asks
     * every time.
     */
    public function testTheClaimCodeHasAnActionOfItsOwnThatAsksEveryTime(): void
    {
        $helper = '/opt/tabularr/desktop/tabularr-claim';
        $action = self::APPSTREAM_ID . '.claim';
        $policy = $this->read('deploy/linux/' . $action . '.policy');

        self::assertStringContainsString('<action id="' . $action . '">', $policy);
        self::assertStringContainsString('<annotate key="org.freedesktop.policykit.exec.path">' . $helper . '</annotate>', $policy);
        preg_match_all('/<allow_(any|inactive|active)>([a-z_]+)<\/allow_[a-z]+>/', $policy, $defaults);
        self::assertSame(['any', 'inactive', 'active'], $defaults[1]);
        self::assertSame(['auth_admin', 'auth_admin', 'auth_admin'], $defaults[2], 'An administrator is asked every time.');
        self::assertStringNotContainsString('tabularr-claim', $this->read('deploy/linux/' . self::APPSTREAM_ID . '.manage-service.policy'));

        $installer = $this->read('deploy/linux/install-desktop-metadata.sh');
        self::assertStringContainsString('install -D -m 0755 "$CLAIM_HELPER_SRC" "$STAGE' . $helper . '"', $installer);
        self::assertStringContainsString('CLAIM_POLICY_ID="$APPSTREAM_ID.claim"', $installer);
        self::assertStringContainsString('"$STAGE/usr/share/polkit-1/actions/$CLAIM_POLICY_ID.policy"', $installer);

        $claim = $this->read('desktop/src/claim.rs');
        self::assertStringContainsString('const HELPER: &str = "' . $helper . '";', $claim);
        self::assertStringContainsString('/usr/share/polkit-1/actions/' . $action . '.policy', $claim);
        self::assertStringContainsString('.arg("--disable-internal-agent")', $claim, 'pkexec must not ask in a terminal.');
    }

    /**
     * Every package tells a signed-in KDE desktop to reload its icons after it installs them.
     *
     * Plasma 5 keeps an icon it has drawn until plasmashell restarts, so without the signal a new
     * logo reaches the panel only at the next sign-in.
     */
    public function testEveryPackageTellsASignedInDesktopToReloadItsIcons(): void
    {
        $helper = '/opt/tabularr/desktop/refresh-icons';

        $script = $this->read('deploy/linux/refresh-icons.sh');
        self::assertStringContainsString('emit /KIconLoader org.kde.KIconLoader iconChanged i 0', $script, 'The signal is the one KIconLoader listens for.');
        self::assertStringContainsString('runuser -u "$user" --', $script, 'A session bus accepts only its own user.');
        self::assertStringEndsWith("exit 0\n", $script, 'A desktop that cannot be reached must not fail an install.');

        $installer = $this->read('deploy/linux/install-desktop-metadata.sh');
        self::assertStringContainsString('install -D -m 0755 "$REFRESH_ICONS_SRC" "$STAGE' . $helper . '"', $installer);

        $call = '"$APP_DIR/desktop/refresh-icons" || true';
        self::assertStringContainsString($call, $this->read('deploy/debian/postinst'));
        $spec = $this->read('deploy/rpm/tabularr.spec');
        self::assertStringContainsString($call, substr($spec, (int) strpos($spec, "\n%posttrans")));
        $arch = $this->read('deploy/arch/tabularr.install');
        self::assertStringContainsString($call, $arch);
        foreach (['post_install', 'post_upgrade'] as $hook) {
            preg_match('/^' . $hook . '\(\) \{\n(.*?)^\}/ms', $arch, $body);
            self::assertStringContainsString('tabularr_refresh_icons', $body[1] ?? '', "Arch's $hook does not reload the icons.");
        }
    }

    /**
     * The autostart entry runs the launcher with `--tray`, the launcher hands its arguments to
     * the window, and opens no browser for `--tray` where the window cannot start.
     */
    public function testTheAutostartEntryReachesTheWindowThroughTheLauncher(): void
    {
        $launcher = $this->read('deploy/linux/tabularr-ui.sh');
        self::assertStringContainsString('exec "$DESKTOP_BINARY" "$@"', $launcher);
        self::assertMatchesRegularExpression('/if \[ "\$\{1:-\}" = "--tray" \]; then\s+exit 0/', $launcher);

        self::assertStringContainsString('pub const EXEC: &str = "Exec=tabularr-ui --tray";', $this->read('desktop/src/settings.rs'));
        self::assertStringContainsString('pub const TRAY_FLAG: &str = "--tray";', $this->read('desktop/src/args.rs'));
    }

    /**
     * The desktop shows launch feedback until a window with this class maps.
     *
     * GTK takes the class from the binary's name, so a renamed binary leaves the pointer
     * spinning until the desktop's timeout on every launch.
     */
    public function testTheDesktopEntryWaitsForTheWindowTheLauncherStarts(): void
    {
        $entry = $this->desktopEntry();

        self::assertSame('true', $entry['StartupNotify'] ?? null);
        self::assertSame('tabularr-desktop', $entry['StartupWMClass'] ?? null);
    }

    /**
 * Three files name the project's home and its license in three vocabularies. They are
 * one fact, and the failure of a copy is to be merely stale rather than wrong-looking.
 */
    public function testTheHomepageAndLicenseAgreeAcrossEveryPackagingFormat(): void
    {
        $homepage = AppVersion::WEBSITE;

        self::assertStringContainsString("Homepage: $homepage", $this->read('deploy/debian/control'));
        self::assertStringContainsString("URL:            $homepage", $this->read('deploy/rpm/tabularr.spec'));
        self::assertStringContainsString("url='$homepage'", $this->read('deploy/arch/PKGBUILD'));
        self::assertStringContainsString("<url type=\"homepage\">$homepage</url>", $this->metainfo());

        self::assertSame(
            'AGPL-3.0-or-later',
            $this->metainfoValue('project_license'),
            'The metainfo must spell the license exactly as the RPM spec spells its first.',
        );
        self::assertStringContainsString(
            'License:        AGPL-3.0-or-later AND ',
            $this->read('deploy/rpm/tabularr.spec'),
        );
    }

    /**
 * `Version=` in a desktop entry is the SPEC revision, never the application's. Writing
 * the app version there is ignored rather than reported, and it drifts silently.
 */
    public function testTheDesktopEntryDeclaresTheSpecVersionNotTheAppVersion(): void
    {
        $entry = $this->desktopEntry();

        self::assertSame('1.5', $entry['Version'] ?? null);
        self::assertSame('Application', $entry['Type'] ?? null);
        self::assertSame('Tabularr', $entry['Name'] ?? null);
        // Video is an Additional category and is meaningless without a Main one beside it.
        self::assertSame('AudioVideo;Video;', $entry['Categories'] ?? null);
    }
}

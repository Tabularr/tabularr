<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use App\Core\Lifecycle\DesktopServer;
use App\Tools\Provisioning\HostDistribution;
use App\Tools\Provisioning\HostPackage;
use PHPUnit\Framework\TestCase;

/**
 * The macOS server's payload: the runtime pin, the tarball stager, the launchd agent template
 * and the Homebrew formula, held together.
 *
 * The agent and the formula's service block describe one launchd job under one label, written
 * by `tabularr-agent.sh` on the app route and by `brew services` on the Homebrew route. A key
 * that drifts between them makes the two routes behave differently, and only a Mac would show
 * it.
 */
final class MacosPayloadTest extends TestCase
{
    private const string LABEL = 'com.tabularr.tabularr.server';

    public function testThePinNamesTheAppleSiliconAssetAndItsHash(): void
    {
        $pin = json_decode((string) file_get_contents(self::root() . '/deploy/frankenphp.json'), true);

        self::assertIsArray($pin);
        $macos = $pin['macos'] ?? null;
        self::assertIsArray($macos);
        self::assertSame('frankenphp-mac-arm64', $macos['asset'] ?? null);
        // Between a move of the recipe and a Mac's build the pin says why it names no file.
        if (isset($macos['pending'])) {
            self::assertIsString($macos['pending']);
            self::assertArrayNotHasKey('sha256', $macos);
        } else {
            self::assertIsString($macos['sha256'] ?? null);
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $macos['sha256']);
        }
        self::assertStringContainsString("'macos'", (string) file_get_contents(self::root() . '/deploy/check-frankenphp-pin.php'));
    }

    public function testTheStagerGatesTheMacRuntimeOnItsPinAndShipsTheAgent(): void
    {
        $stager = (string) file_get_contents(self::root() . '/deploy/macos/stage-payload.sh');

        self::assertStringContainsString('check-frankenphp-pin.php" --platform=macos', $stager);
        self::assertStringContainsString('php-cli "$MACOS_DIR/check-runtime.php" "--binary=$MACOS_FRANKENPHP"', $stager);
        self::assertStringContainsString('deploy/linux/stage-payload.sh', $stager);
        self::assertStringContainsString('"$APP_STAGE/runtime/frankenphp/frankenphp"', $stager);
        self::assertStringContainsString(self::LABEL . '.plist', $stager);
        self::assertStringContainsString('tabularr-agent.sh', $stager);
        // Install Update runs it from the server's copy, so the copy carries it.
        self::assertStringContainsString('install -m 0755 "$MACOS_DIR/update-app.sh" "$APP_STAGE/deploy/macos/"', $stager);
        self::assertStringContainsString('-macos-arm64.tar.gz', $stager);
    }

    public function testTheAgentHasTheKeysTheDecisionsName(): void
    {
        $agent = $this->agent();

        self::assertSame(self::LABEL, $agent['Label']);
        self::assertSame(
            ['@PROGRAM@/deploy/macos/Tabularr', '@PROGRAM@/runtime/frankenphp/frankenphp', 'run', '--config', '@DATA_ROOT@/runtime/Caddyfile'],
            $agent['ProgramArguments'],
        );
        self::assertTrue($agent['RunAtLoad']);
        self::assertSame(['SuccessfulExit' => false], $agent['KeepAlive']);
        self::assertSame(45, $agent['ExitTimeOut']);
        self::assertSame('Interactive', $agent['ProcessType']);
        $environment = $this->environment();
        self::assertSame('0', $environment['APP_LIFECYCLE_STAY_DOWN_EXIT']);
        self::assertStringStartsWith('/opt/homebrew/bin:', $environment['PATH']);
        self::assertSame('@DATA_ROOT@', $environment['TABULARR_DATA_DIR']);
    }

    public function testTheFormulasServiceIsTheSameAgent(): void
    {
        $formula = $this->formula();
        self::assertSame(45, $this->agent()['ExitTimeOut']);

        self::assertStringContainsString('name macos: "' . self::LABEL . '"', $formula);
        self::assertStringContainsString('keep_alive successful_exit: false', $formula);
        self::assertStringContainsString('stop_timeout 45', $formula);
        self::assertStringContainsString('process_type :interactive', $formula);
        self::assertStringContainsString('run_at_load true', $formula);
        self::assertStringContainsString('opt_libexec/"deploy/macos/Tabularr"', $formula);
        self::assertStringContainsString('opt_libexec/"runtime/frankenphp/frankenphp"', $formula);
        self::assertStringContainsString('Library/Application Support/Tabularr/runtime/Caddyfile', $formula);

        preg_match('/environment_variables\((.*?)\n    \)/s', $formula, $block);
        preg_match_all('/^\s+(\w+):\s/m', $block[1] ?? '', $names);
        $formulaNames = $names[1];
        $agentNames = array_keys($this->environment());
        sort($formulaNames);
        sort($agentNames);
        self::assertSame($agentNames, $formulaNames);
    }

    /** The formula installs the tools the app asks for on a Mac, by the names Homebrew uses. */
    public function testTheFormulaDependsOnEveryToolTheMacUses(): void
    {
        preg_match_all('/^  depends_on "([^"]+)"$/m', $this->formula(), $matches);
        $expected = array_map(
            static fn(HostPackage $package): string => $package->nameOn(HostDistribution::Homebrew),
            [HostPackage::Ffmpeg, HostPackage::MediaInfo, HostPackage::MkvToolNix, HostPackage::Fswatch],
        );
        sort($expected);

        self::assertSame($expected, $matches[1]);
    }

    /** launchd restarts every exit but 0 under the agent's KeepAlive, so a stay-down status must reach it as 0. */
    public function testRunAppEndsEveryStayDownThroughTheOverride(): void
    {
        $runApp = (string) file_get_contents(self::root() . '/deploy/run-app.sh');

        self::assertStringNotContainsString('exit "$EXIT_CONFIG"', $runApp);
        self::assertStringNotContainsString('exit "$EXIT_GAVE_UP"', $runApp);
        self::assertSame(6, substr_count($runApp, 'stay_down "$EXIT_'));
        self::assertStringContainsString('exit "${APP_LIFECYCLE_STAY_DOWN_EXIT:-$1}"', $runApp);
    }

    /**
     * The bundle run-app.sh wraps frankenphp in names Tabularr in every privacy prompt, keeps
     * the executable name PhpCliCommand, lsof and pgrep know the server by, and carries no
     * version, which would change its signature and with it every folder answer at an upgrade.
     */
    public function testTheServerBundleNamesTabularrForEveryPrompt(): void
    {
        $xml = simplexml_load_file(self::root() . '/deploy/macos/server-bundle/Info.plist');
        self::assertNotFalse($xml);
        $plist = self::plistValue($xml->dict);
        self::assertIsArray($plist);

        self::assertSame('com.tabularr.tabularr.server', $plist['CFBundleIdentifier'] ?? null);
        self::assertSame('Tabularr', $plist['CFBundleName'] ?? null);
        self::assertSame('Tabularr', $plist['CFBundleDisplayName'] ?? null);
        self::assertSame('frankenphp', $plist['CFBundleExecutable'] ?? null);
        self::assertSame('Tabularr', $plist['CFBundleIconFile'] ?? null);
        self::assertSame('1', $plist['CFBundleVersion'] ?? null);
        self::assertSame('1', $plist['CFBundleShortVersionString'] ?? null);
        $purposes = [
            'NSDesktopFolderUsageDescription',
            'NSDocumentsFolderUsageDescription',
            'NSDownloadsFolderUsageDescription',
            'NSRemovableVolumesUsageDescription',
            'NSNetworkVolumesUsageDescription',
            'NSLocalNetworkUsageDescription',
        ];
        foreach ($purposes as $key) {
            self::assertIsString($plist[$key] ?? null, $key);
            self::assertStringStartsWith('Tabularr ', $plist[$key], $key);
        }

        $stager = (string) file_get_contents(self::root() . '/deploy/macos/stage-payload.sh');
        self::assertStringContainsString('server-bundle/Info.plist', $stager);
        self::assertStringContainsString('"$APP_ROOT/desktop/icons/icon.icns" "$APP_STAGE/deploy/macos/server-bundle/Tabularr.icns"', $stager);
        $app = (string) file_get_contents(self::root() . '/deploy/macos/build-app.sh');
        self::assertStringContainsString('server/deploy/macos/server-bundle/Tabularr.icns', $app);
        self::assertStringContainsString("printf 'server-tarball-sha256 = %s\\n'", $app, 'tools/prepare-release.php reads this line from the image.');
        self::assertStringNotContainsString('iconutil', $app, 'The window shows the icon brand/logo/build.py writes, as the server bundle does.');

        $runApp = (string) file_get_contents(self::root() . '/deploy/run-app.sh');
        self::assertStringContainsString('BUNDLE_TEMPLATE="$APP_ROOT/deploy/macos/server-bundle"', $runApp);
        self::assertStringContainsString('/Tabularr.app/Contents/MacOS/frankenphp', $runApp);
    }

    /**
     * The ad-hoc server bundle run-app.sh builds for a program folder that ships no signed one
     * covers the macOS FrankenPHP, the bundle's Info.plist byte for byte, comment included, and its
     * icon. A Mac keeps a folder or network answer to it only while that signature stays the same,
     * so a change to any of them asks again, once per protected place. A release's bundle carries
     * the Developer ID, which keys every answer to the Team ID instead.
     */
    public function testEveryInputOfTheServerBundlesSignatureIsPinned(): void
    {
        $pin = json_decode((string) file_get_contents(self::root() . '/deploy/frankenphp.json'), true);
        self::assertIsArray($pin);
        self::assertIsArray($pin['macos'] ?? null);
        $inputs = [
            'the macOS FrankenPHP in deploy/frankenphp.json' => $pin['macos']['sha256'] ?? (isset($pin['macos']['pending']) ? 'pending' : null),
            'deploy/macos/server-bundle/Info.plist'          => hash_file('sha256', self::root() . '/deploy/macos/server-bundle/Info.plist'),
            'desktop/icons/icon.icns'                        => hash_file('sha256', self::root() . '/desktop/icons/icon.icns'),
        ];

        self::assertSame(
            [
                'the macOS FrankenPHP in deploy/frankenphp.json' => 'eb2d3e9c6aeb8f0d3330055fc2c06351d40d37a3e2016f59a8dee61d6e2a946a',
                'deploy/macos/server-bundle/Info.plist'          => '6d36c3739ed47c1a78e76bae2b55822d1938243c7ba57aa17d003c8c426602de',
                'desktop/icons/icon.icns'                        => '4a271ed6bfb88cac7d905d62321ff5099c4a2d71a449a22300a05dbe0f7335af',
            ],
            $inputs,
            'This change gives an ad-hoc Mac server bundle a new signature, so after the upgrade macOS asks again before '
            . 'a Tabularr without the Developer ID reads the Desktop, Documents, Downloads, a removable or network volume, or '
            . 'the local network. Ship it when that is worth one more round of prompts, and update the hash here.',
        );
    }

    /** The app and the formula state one oldest macOS, which the window links for and the build checks. */
    public function testTheAppAndTheFormulaStateOneMinimumMacos(): void
    {
        $build = (string) file_get_contents(self::root() . '/deploy/macos/build-app.sh');
        preg_match('/^MINIMUM_MACOS=(\d+)\.0$/m', $build, $minimum);
        $major = $minimum[1] ?? '';
        $releases = ['15' => 'sequoia', '26' => 'tahoe'];
        self::assertArrayHasKey($major, $releases, 'Name the release Homebrew uses for macOS ' . $major);

        self::assertSame(1, preg_match_all('/^  depends_on macos: :(\w+)$/m', $this->formula(), $formula));
        self::assertSame($releases[$major] ?? null, $formula[1][0] ?? null);
        self::assertStringNotContainsString('depends_on :macos', $this->formula());

        self::assertStringContainsString('MACOSX_DEPLOYMENT_TARGET="$MINIMUM_MACOS" cargo rustc --release --locked -- -D warnings', $build);
        self::assertMatchesRegularExpression('#<key>LSMinimumSystemVersion</key>\s*<string>\$MINIMUM_MACOS</string>#', $build);
        self::assertStringContainsString('version_above "$needs" "$MINIMUM_MACOS"', $build);
    }

    /**
     * macOS names the agent by its first program's file name in Login Items and its background
     * notice, so the agent starts through deploy/macos/Tabularr, which the payload carries.
     * RunAppSupervisorTest runs it.
     */
    public function testTheAgentStartsThroughAFileNamedTabularr(): void
    {
        $stager = (string) file_get_contents(self::root() . '/deploy/macos/stage-payload.sh');

        self::assertStringContainsString('install -m 0755 "$MACOS_DIR/Tabularr" "$APP_STAGE/deploy/macos/"', $stager);
        self::assertStringStartsWith('#!/bin/sh', (string) file_get_contents(self::root() . '/deploy/macos/Tabularr'));
    }

    /**
     * Each entitlement the server is signed with is one measured on a Mac, and the guide names
     * each one with its measurement. A key added without that widens what code inside the
     * server may do and goes unnoticed.
     */
    public function testEveryServerEntitlementIsAMeasuredOne(): void
    {
        $xml = simplexml_load_file(self::root() . '/deploy/macos/entitlements/server.plist');
        self::assertNotFalse($xml);
        $entitlements = self::plistValue($xml->dict);
        self::assertIsArray($entitlements);
        $packaging = (string) file_get_contents(self::root() . '/docs/PACKAGING.md');

        self::assertSame(['com.apple.security.cs.allow-jit' => true], $entitlements);
        foreach (array_keys($entitlements) as $key) {
            self::assertStringContainsString('`' . $key . '`', $packaging, "PACKAGING.md names {$key} with its measurement.");
        }
    }

    /**
     * The signed route keeps the key on the build rig: build-app.sh packs the app for the rig
     * and makes the image from what returns, after checking that every Mach-O file carries the
     * hardened runtime and one Team ID, and sign-app.sh reads the identity from a file outside
     * the repository.
     */
    public function testTheSignedRouteKeepsTheIdentityOffTheMac(): void
    {
        $build = (string) file_get_contents(self::root() . '/deploy/macos/build-app.sh');
        $sign = (string) file_get_contents(self::root() . '/deploy/macos/sign-app.sh');

        self::assertStringContainsString('--app-only)', $build);
        self::assertStringContainsString('--signed-app)', $build);
        self::assertStringContainsString('codesign --verify --strict --deep "$1"', $build);
        self::assertStringContainsString("flags=0x[0-9a-f]*(.*runtime.*)", $build);
        self::assertStringNotContainsString('--sign ', substr($build, (int) strpos($build, 'if [ -n "$SIGNED_APP" ]'), 1200), 'The Mac signs nothing on the signed route.');

        self::assertStringContainsString('IDENTITY_FILE="${TABULARR_SIGNING_IDENTITY:-}"', $sign);
        self::assertStringContainsString('SERVER_ENTITLEMENTS="$MACOS_DIR/entitlements/server.plist"', $sign);
        self::assertStringContainsString('--for-notarization', $sign);
        self::assertStringContainsString('rcodesign_quietly notary-submit --api-key-file "$NOTARY_KEY" "$IMAGE"', $sign);
        self::assertStringContainsString('[ "$state" = Accepted ] || die', $sign, "rcodesign's wait succeeds whatever the verdict.");
        self::assertStringContainsString('rcodesign_quietly staple "$IMAGE"', $sign);
        self::assertStringNotContainsString('"$RCODESIGN" sign', $sign, "rcodesign's output names the certificate, so it never reaches the console.");
        self::assertDoesNotMatchRegularExpression('/\b(?=[A-Z0-9]*\d)(?=[A-Z0-9]*[A-Z])[A-Z0-9]{10}\b/', $sign, 'No Team ID is written into the script.');
    }

    /**
     * The Mac window opens only a Server signed with Tabularr's Developer ID, so the release signs
     * the Homebrew tarball on the build rig right after it is packed: its frankenphp, and the server
     * bundle run-app.sh runs as it is. The formula's test checks both on the user's Mac, and the
     * Mac app's ad-hoc build leaves the tarball's bundle out, because signing it again would break
     * its seal.
     */
    public function testTheHomebrewTarballIsSignedWithTheReleasesDeveloperId(): void
    {
        $build = (string) file_get_contents(self::root() . '/deploy/build.ps1');
        $macos = substr($build, (int) strpos($build, 'function Invoke-MacosBuild'), 4000);
        self::assertStringContainsString('deploy/macos/sign-app.sh --server', $macos);
        self::assertLessThan(
            (int) strpos($macos, "Write-BuildRecord 'macos-server'"),
            (int) strpos($macos, 'deploy/macos/sign-app.sh --server'),
            'The build record describes the signed tarball.',
        );
        self::assertStringContainsString('TABULARR_SIGNING_IDENTITY', $macos);

        self::assertStringContainsString('system "codesign", "--verify", "--strict", libexec/"runtime/frankenphp/frankenphp"', $this->formula());
        self::assertStringContainsString('system "codesign", "--verify", "--strict", libexec/"deploy/macos/server-bundle/Tabularr.app"', $this->formula());
        self::assertStringNotContainsString('ad-hoc one', $this->formula());

        $app = (string) file_get_contents(self::root() . '/deploy/macos/build-app.sh');
        $dropped = strpos($app, 'rm -rf "$APP/Contents/Resources/server/deploy/macos/server-bundle/Tabularr.app"');
        self::assertNotFalse($dropped, "The ad-hoc build drops the tarball's signed bundle.");
        self::assertLessThan((int) strpos($app, 'log "signing ad hoc"'), $dropped);
    }

    /**
     * macOS files a launch agent under the Mac app, with its name and icon, only when the agent
     * names the app in AssociatedBundleIdentifiers and its first program carries the app's Team
     * ID. A script cannot, so the app compiles the launcher in its place, and the window's
     * sign-in agent names the app too. MacosLauncherTest runs the launcher.
     */
    public function testTheAppsAgentsBelongToTheApp(): void
    {
        $build = (string) file_get_contents(self::root() . '/deploy/macos/build-app.sh');
        $settings = (string) file_get_contents(self::root() . '/desktop/src/settings.rs');

        self::assertSame(['com.tabularr.tabularr'], $this->agent()['AssociatedBundleIdentifiers'] ?? null);
        self::assertSame('1', $this->environment()[DesktopServer::MACOS_ENV], "The app's agent is a Desktop Server.");
        self::assertStringContainsString(DesktopServer::MACOS_ENV . ':            "0"', $this->formula(), 'Homebrew serves every interface.');
        self::assertStringContainsString('-mmacosx-version-min="$MINIMUM_MACOS"', $build);
        self::assertStringContainsString('-o "$APP/Contents/Resources/server/deploy/macos/Tabularr" "$MACOS_DIR/launcher.c"', $build);
        self::assertStringContainsString('<key>AssociatedBundleIdentifiers</key>\n\t<array>\n\t\t<string>com.tabularr.tabularr</string>', $settings);
        self::assertStringNotContainsString('AssociatedBundleIdentifiers', $this->formula(), 'Homebrew has no app to file its agent under.');
    }

    public function testTheLinuxPackagesLeaveTheMacFilesOut(): void
    {
        $linux = (string) file_get_contents(self::root() . '/deploy/linux/stage-payload.sh');

        self::assertStringContainsString('"$APP_STAGE/deploy/macos" \\', $linux);
        self::assertStringContainsString('"$APP_STAGE/deploy/homebrew" \\', $linux);
    }

    /** @return array<string, mixed> */
    private function agent(): array
    {
        $xml = simplexml_load_file(self::root() . '/deploy/macos/' . self::LABEL . '.plist');
        self::assertNotFalse($xml);
        $value = self::plistValue($xml->dict);
        self::assertIsArray($value);

        /** @var array<string, mixed> $value */
        return $value;
    }

    /** @return array<string, string> */
    private function environment(): array
    {
        $environment = [];
        $values = $this->agent()['EnvironmentVariables'];
        self::assertIsArray($values);
        foreach ($values as $name => $value) {
            self::assertIsString($value);
            $environment[(string) $name] = $value;
        }

        return $environment;
    }

    private static function plistValue(\SimpleXMLElement $node): mixed
    {
        return match ($node->getName()) {
            'dict' => self::plistDict($node),
            'array' => array_map(self::plistValue(...), iterator_to_array($node->children(), false)),
            'string' => (string) $node,
            'integer' => (int) (string) $node,
            'true' => true,
            'false' => false,
            default => null,
        };
    }

    /** @return array<string, mixed> */
    private static function plistDict(\SimpleXMLElement $dict): array
    {
        $result = [];
        $key = null;
        foreach ($dict->children() as $child) {
            if ($child->getName() === 'key') {
                $key = (string) $child;
                continue;
            }
            if ($key !== null) {
                $result[$key] = self::plistValue($child);
                $key = null;
            }
        }

        return $result;
    }

    private function formula(): string
    {
        return (string) file_get_contents(self::root() . '/deploy/homebrew/tabularr.rb');
    }

    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }
}

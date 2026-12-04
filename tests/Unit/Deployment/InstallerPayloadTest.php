<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * What setup.exe is allowed to carry onto a user's machine.
 *
 * `build-installer.ps1` stages an allowlist rather than excluding things from the
 * working tree, which is the right shape. But an allowlist is only as good as the last
 * person to add a line to it, and nothing anywhere fails when it grows. That is the gap
 * this fills: the payload is a security and privacy surface, not a packaging detail.
 *
 * @see docs/PACKAGING.md "The payload"
 */
final class InstallerPayloadTest extends TestCase
{
    /**
     * The files under `deploy\` that an installed script names but that the repository does not
     * hold where they are named, because the build or Setup makes them after the stage is trimmed,
     * or because an older version installed them and a script looks for what that version left
     * running. A key that ends with a slash covers its folder.
     */
    private const array NOT_FROM_THE_STAGE = [
        'windows/tabularr-tray.ps1' => 'the tray before TabularrTray.exe, whose process stop-install-processes.ps1 still stops on an upgrade',
        'windows/service/' => 'install-service.ps1 renders the service files for each machine at install time',
        'windows/program-files.txt' => 'build-installer.ps1 writes the list once the stage holds the whole payload',
        'windows/shell/TabularrShell.exe' => 'build-shell.ps1 compiles it before the stage is made',
        'windows/shell/TabularrTray.exe' => 'build-shell.ps1 compiles it before the stage is made',
        'windows/shell/TabularrRun.exe' => 'build-shell.ps1 compiles it before the stage is made',
    ];

    private function payload(): string
    {
        $script = dirname(__DIR__, 3) . '/deploy/windows/installer/build-installer.ps1';
        self::assertFileExists($script, 'build-installer.ps1 has moved; this gate is checking nothing.');

        $contents = (string) file_get_contents($script);
        $matched = preg_match('/^\$payload = @\((.*)\)$/m', $contents, $matches);
        self::assertSame(
            1,
            $matched,
            'build-installer.ps1 no longer declares $payload as a one-line array. That array is '
            . 'the whole answer to "what ships"; if it has changed shape, this gate has to be '
            . 'taught the new one rather than left matching nothing.',
        );

        return $matches[1];
    }

    /**
 * docs/ does not ship.
 *
 * It is ~40 internal engineering documents: work orders, measured bug write-ups, the
 * a maintainer's hostname and log paths, and plans for work that has not happened.
 * On a user's disk, sitting in the install directory, they are indistinguishable from
 * user-facing help and get read as such.
 *
 * Nothing in the installed tree opens a file under it. Every reference across `App\`,
 * `web\`, `bin\` and `deploy\` is prose inside a comment or an error message pointing a
 * *developer* at the repository. So dropping it costs nothing and is not detectable at
 * runtime, which is exactly why it needs a test rather than a comment.
 */
    public function testTheInstallerDoesNotShipTheEngineeringDocs(): void
    {
        self::assertStringNotContainsString(
            "'docs'",
            $this->payload(),
            "build-installer.ps1 is staging docs/ again. Those are internal engineering "
            . 'documents - they are written for a developer - and on a '
            . "user's machine they read as product documentation. The app's own help is in the "
            . 'UI; README.md is the one document written for a reader of the tree.',
        );
    }

    /**
 * And the things that must keep shipping keep shipping.
 *
 * A test that only forbids is one deletion away from being satisfied by an empty
 * payload. These four are the ones without which the installed app does not boot at
 * all: the code, the entry points, the deployment scripts every install step shells out
 * to, and the document root.
 */
    public function testTheInstallerStillShipsEverythingTheAppNeedsToRun(): void
    {
        $payload = $this->payload();

        foreach (['src', 'bin', 'deploy', 'web'] as $required) {
            self::assertStringContainsString(
                "'" . $required . "'",
                $payload,
                "build-installer.ps1 no longer stages {$required}/. The installed app cannot run "
                . 'without it.',
            );
        }
    }

    /**
     * The logo kit in `brand\` does not ship. The installed app reads none of it.
     */
    public function testTheInstallerDoesNotShipTheBrandKit(): void
    {
        self::assertStringNotContainsString("'brand'", $this->payload(), 'build-installer.ps1 stages brand\\.');
    }

    /**
     * The installer ships `help\`, built by `tools\build-help.php` once the staged `--no-dev`
     * vendor exists.
     */
    public function testTheInstallerShipsTheHelpPagesBuiltAfterTheNoDevInstall(): void
    {
        $script = $this->script();

        $autoloader = strpos($script, "if (-not (Test-Path (Join-Path \$stageDir 'vendor\\autoload.php')))");
        $build = strpos($script, "(Join-Path \$appRoot 'tools\\build-help.php')");

        self::assertIsInt($autoloader, 'the staged autoloader check has moved');
        self::assertIsInt($build, 'build-installer.ps1 no longer builds help\\ into the stage');
        self::assertGreaterThan($autoloader, $build, 'the help build runs before the staged vendor\\ exists');
        self::assertStringContainsString("\"--out=\$(Join-Path \$stageDir 'help')\"", $script);
        self::assertStringContainsString("\"--autoload=\$(Join-Path \$stageDir 'vendor\\autoload.php')\"", $script);
    }

    /** A library's own tests come with it where its archive holds them, and nothing in the app runs one. */
    public function testNoLibraryBringsItsTests(): void
    {
        $script = $this->script();

        $trim = strpos($script, "Where-Object { \$_.Name -in @('test', 'tests') }");
        self::assertIsInt($trim, 'build-installer.ps1 no longer removes the libraries\' tests.');
        self::assertGreaterThan(strpos($script, '& composer install --no-dev'), $trim);
        self::assertLessThan(strpos($script, "(Join-Path \$appRoot 'tools\\build-help.php')"), $trim);

        // The .deb, the .rpm, the Arch package, and the macOS tarball are staged by one script.
        $find = 'find "$APP_STAGE/vendor" -mindepth 3 -maxdepth 3 -type d \\( -name test -o -name tests \\)';
        $stager = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/linux/stage-payload.sh');
        self::assertGreaterThan(strpos($stager, 'run_composer install --no-dev'), strpos($stager, $find));
        self::assertLessThan(strpos($stager, '$APP_ROOT/tools/build-help.php'), strpos($stager, $find));
        $image = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/docker/Dockerfile');
        $find = 'RUN find vendor -mindepth 3 -maxdepth 3 -type d \\( -name test -o -name tests \\) -exec rm -rf {} +';
        self::assertGreaterThan(strpos($image, 'RUN composer dump-autoload'), strpos($image, $find));
        self::assertLessThan(strpos($image, 'FROM vendor AS help'), strpos($image, $find));
    }

    /**
     * A process keeps the folder it was started in, so a shortcut starts none in the program folder, and
     * Setup removes the folder it did not make itself. explorer.exe starts both last-page boxes at the
     * rights of the person signed in, also under a Setup that was started elevated.
     */
    public function testNothingHoldsOrOutlivesTheProgramFolder(): void
    {
        $iss = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/windows/installer/tabularr.iss');

        self::assertStringNotContainsString('WorkingDir: "{app}"', $iss);
        self::assertStringContainsString('Type: dirifempty; Name: "{app}"', $iss);
        preg_match_all('/^Filename: "([^"]+)"; \\\\\R(?:    [^\n]*\R)*?    Flags: postinstall/m', $iss, $boxes);
        self::assertSame(['{win}\\explorer.exe', '{win}\\explorer.exe'], $boxes[1]);
        $root = dirname(__DIR__, 3);
        self::assertStringContainsString('Set-TabularrWorkingFolder', (string) file_get_contents($root . '/deploy/windows/start-app.ps1'));
        self::assertStringContainsString('LeaveTheProgramFolder();', (string) file_get_contents($root . '/deploy/windows/shell/tray/Program.cs'));
        self::assertStringContainsString('WORKING_FOLDER: &str = "%USERPROFILE%";', (string) file_get_contents($root . '/desktop/src/settings.rs'));
        self::assertStringContainsString('[TabularrShortcuts.Link]::Write($shortcut, $launcher, $arguments, \'%USERPROFILE%\',', (string) file_get_contents($root . '/deploy/windows/startup-shortcut.ps1'));
    }

    /**
     * The help build's copy of `site\` and its packages sit under the work root, outside the
     * stage, and are removed, so no website file and no site `vendor\` reaches the installer.
     */
    public function testNoSiteFileAndNoSiteVendorReachTheInstaller(): void
    {
        $script = $this->script();

        self::assertStringNotContainsString("'site'", $this->payload(), 'build-installer.ps1 stages site\\.');
        self::assertStringContainsString("\$helpSite = Join-Path \$workRoot 'help-site'", $script, 'the help build\'s site copy is not under the work root');
        self::assertDoesNotMatchRegularExpression('/\$helpSite = Join-Path \$stageDir/', $script, 'the help build\'s site copy is inside the stage');
        self::assertStringContainsString('& composer install "--working-dir=$helpSite" --no-dev --no-scripts', $script);
        self::assertStringContainsString('"--site=$helpSite"', $script);
        self::assertStringContainsString("\"--autoload=\$(Join-Path \$helpSite 'vendor\\autoload.php')\"", $script);
        self::assertStringContainsString('Remove-Item -LiteralPath $helpSite -Recurse -Force -ErrorAction SilentlyContinue', $script, 'the scratch copy stays on disk after the build');
    }

    /** @return list<string> The files build-installer.ps1 keeps in deploy\windows\installer\. */
    private function installerKeeps(): array
    {
        self::assertSame(1, preg_match('/Where-Object \{ \$_\.Name -notin @\((.*?)\) \}/', $this->script(), $match), 'build-installer.ps1 no longer names the files it keeps in deploy\windows\installer\.');
        preg_match_all("/'([^']+)'/", $match[1] ?? '', $names);

        return $names[1];
    }

    private function script(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/windows/installer/build-installer.ps1');
    }

    /**
 * The one thing `deploy/` is allowed to leave behind for a Windows install.
 *
 * `deploy/` is staged wholesale and trimmed back, so anything new in it ships by
 * default. The same shape, and the same failure, as the `.deb`'s payload
 * ({@see DebianPayloadTest}).
 *
 * This is the list that tripled setup.exe. `deploy/debian/dist/` is where a built
 * `.deb` lands, and nothing trimmed it: the first time a `.deb` was built on the same
 * machine, two 46 MB packages went inside the Windows installer and it grew from 48 MB
 * to 141 MB. No warning, no error. The installer was simply bigger, and only on a
 * machine where somebody happened to have built the other platform's package first.
 * Which is to say the bug was invisible on every machine that had not, including the
 * one that produced the last release.
 *
 * @return list<string>
 */
    private function trimmedFromDeploy(): array
    {
        $script = (string) file_get_contents(
            dirname(__DIR__, 3) . '/deploy/windows/installer/build-installer.ps1',
        );

        $matched = preg_match('/foreach \(\$junk in @\((.*?)\)\)/s', $script, $matches);
        self::assertSame(
            1,
            $matched,
            'build-installer.ps1 no longer declares its deploy/ trim list as `foreach ($junk in '
            . '@(...))`. That list is the whole answer to what other-platform and build-time '
            . 'material stays out of setup.exe; this gate has to be taught the new shape rather '
            . 'than left matching nothing.',
        );

        // Anchored to the start of a line, so that an apostrophe in a trailing comment cannot
        // be read as opening a quoted entry. It already did: "# this repository's own tooling"
        // swallowed the rest of the line and every entry after it, and the gate then reported
        // that build.ps1 and build.cmd were untrimmed when they were sitting right there.
        preg_match_all("/^\s*'([^']+)'/m", $matches[1], $entries);

        return $entries[1];
    }

    /**
 * What a Windows install genuinely needs out of `deploy/`: the supervisor, the php.ini it
 * renders, the extension check, and the `windows\` scripts every install step shells out
 * to. Everything else is another platform's, or build-time.
 */
    public function testEveryDeployEntryEitherShipsOnWindowsOrIsTrimmed(): void
    {
        $ships = ['run-app.ps1', 'php.windows.ini', 'render-php-ini.ps1', 'check-runtime-extensions.php', 'windows'];
        $trimmed = $this->trimmedFromDeploy();

        $entries = scandir(dirname(__DIR__, 3) . '/deploy');
        self::assertNotFalse($entries, 'deploy/ could not be read; this gate is checking nothing.');

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || in_array($entry, $ships, true)) {
                continue;
            }

            self::assertContains(
                $entry,
                $trimmed,
                sprintf(
                    'deploy/%s would ship inside setup.exe. The .iss installs the whole stage, so '
                    . 'anything left in deploy/ lands on a user\'s machine — including, when it is '
                    . 'a build-output directory, whatever the last build put there. Add it to '
                    . 'build-installer.ps1\'s $junk list, or to this test\'s $ships if a Windows '
                    . 'install genuinely needs it.',
                    $entry,
                ),
            );
        }
    }

    /**
     * Every file under `deploy\` that Setup or an installed script runs or reads is one Setup
     * installs. The scripts name them as `'deploy\...'` in PowerShell and as `{app}\deploy\...` or
     * `{#StageDir}\deploy\...` in the .iss, and a name that the `$junk` list or the installer
     * folder's allowlist removes fails only on a user's machine, where nothing reports it. A few
     * named files are made after the stage is trimmed or come from an older version, which
     * {@see NOT_FROM_THE_STAGE} lists with where each comes from. Comments are left out, because
     * they name files of other platforms.
     * {@see DebianPayloadTest} and {@see DockerPayloadTest} hold the Linux packages and the image to
     * the same rule.
     */
    public function testEveryDeployFileAnInstalledScriptNamesIsInstalled(): void
    {
        $root = dirname(__DIR__, 3) . '/deploy/';
        $scripts = ['run-app.ps1', 'render-php-ini.ps1', 'windows/installer/tabularr.iss'];
        foreach ((array) glob($root . 'windows/*.ps1') as $script) {
            $scripts[] = 'windows/' . basename((string) $script);
        }
        foreach ($this->installerKeeps() as $helper) {
            $scripts[] = 'windows/installer/' . $helper;
        }

        $named = [];
        foreach ($scripts as $script) {
            self::assertFileExists($root . $script, "deploy/{$script} has moved, so this test no longer reads the files it names.");
            $code = (string) file_get_contents($root . $script);
            if (str_ends_with($script, '.iss')) {
                $code = (string) preg_replace('/^\s*;.*$/m', '', $code);
                preg_match_all('#\{(?:app|\#StageDir)\}\\\\deploy\\\\([A-Za-z0-9._\\\\-]+)#', $code, $found);
            } else {
                $code = (string) preg_replace(['/<#.*?#>/s', '/^\s*#.*$/m'], '', $code);
                preg_match_all("#'\\\\?deploy\\\\([A-Za-z0-9._\\\\-]+)'#", $code, $found);
            }
            foreach ($found[1] as $path) {
                $named[strtr($path, '\\', '/')] = $script;
            }
        }
        self::assertArrayHasKey('render-php-ini.ps1', $named, 'The scripts no longer name deploy\render-php-ini.ps1, so this test reads nothing.');
        self::assertArrayHasKey('windows/start-app.ps1', $named, 'The .iss no longer names deploy\windows\start-app.ps1, so this test no longer reads the .iss.');

        $trimmed = array_map(static fn(string $entry): string => strtr($entry, '\\', '/'), $this->trimmedFromDeploy());
        foreach ($named as $path => $script) {
            $madeLater = array_filter(
                array_keys(self::NOT_FROM_THE_STAGE),
                static fn(string $made): bool => $path === rtrim($made, '/') || (str_ends_with($made, '/') && str_starts_with($path, $made)),
            );
            if ($madeLater !== []) {
                continue;
            }
            self::assertFileExists($root . $path, sprintf('deploy/%s names deploy/%s, which does not exist.', $script, $path));
            foreach ($trimmed as $removed) {
                self::assertFalse(
                    $path === $removed || str_starts_with($path, $removed . '/'),
                    sprintf('deploy/%s names deploy/%s, which build-installer.ps1 removes from Setup.', $script, $path),
                );
            }
            if (str_starts_with($path, 'windows/installer/')) {
                self::assertContains(
                    substr($path, strlen('windows/installer/')),
                    $this->installerKeeps(),
                    sprintf('deploy/%s names deploy/%s, which build-installer.ps1 removes from Setup.', $script, $path),
                );
            }
        }
    }

    /**
 * The installer's own directory is pruned to an allowlist, not a list of exclusions.
 *
 * Everything under `deploy\windows\installer\` is build-time. The .iss sources, the build
 * script, the fetched 7-Zip and CA build cache, `dist\`, and the version-compare prover's
 * `dist-check\`. The post-install script, the downgrade check, the library lister, the
 * program folder lock, the data root lock, the data deletion, the dialog about a held port, and
 * the removal of retired program files are the only runtime files.
 * Keeping it as an allowlist is what stops the *next* thing added there from shipping.
 */
    public function testTheInstallerDirectoryKeepsOnlySetupHelpers(): void
    {
        $script = (string) file_get_contents(
            dirname(__DIR__, 3) . '/deploy/windows/installer/build-installer.ps1',
        );

        self::assertMatchesRegularExpression(
            '/Where-Object \{ \$_\.Name -notin @\(\'post-install\.ps1\', \'check-downgrade\.ps1\', \'list-library-paths\.ps1\', \'lock-program-folder\.ps1\', \'lock-data-root\.ps1\', \'delete-data-root\.ps1\', \'port-held\.ps1\', \'retired-program-files\.ps1\'\) \}/',
            $script,
            'build-installer.ps1 no longer prunes deploy\windows\installer\ down to '
            . 'the eight setup helpers. Without that, the build cache, the .iss sources and every '
            . 'previously built installer in dist\ ship inside the new one.',
        );
    }
}

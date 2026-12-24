<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use App\Config\AppDataRoot;
use App\Config\Deployment\ClaimCodeCommand;
use App\Config\SettingsRegistry;
use App\Core\AppVersion;
use App\Core\Lifecycle\ContainerData;
use App\Tools\Provisioning\ToolPackage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The texts a person reads while installing, upgrading, or removing Tabularr, held to the code
 * wherever they name a path, a port, a command, a setting, or a state.
 *
 * The words themselves are nobody's to pin. What fails here is a text that became untrue.
 */
final class InstallTextsFollowTheCodeTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string LINUX_DATA = '/var/lib/tabularr';

    /**
     * When a script that only prints a text counts as hung. It ends at once on a quiet computer, and a
     * busy one took more than 30 seconds to start its bash.
     */
    private const int HUNG_SECONDS = 240;

    /** Where a removal copies the script that deletes what Tabularr stored in the data root. */
    private const string DELETE_SCRIPT = '/var/lib/tabularr-removed/delete-data-root.sh';

    /** The four texts a store or a package manager shows before anything is installed. */
    private const array DESCRIPTIONS = [
        'deploy/debian/control',
        'deploy/rpm/tabularr.spec',
        'deploy/linux/com.tabularr.tabularr.metainfo.xml',
    ];

    protected function tearDown(): void
    {
        $this->removeTemporaryDirectories();
        parent::tearDown();
    }

    /** @return iterable<string, array{string}> */
    public static function descriptions(): iterable
    {
        foreach (self::DESCRIPTIONS as $file) {
            yield $file => [$file];
        }
    }

    /**
     * A package's description names the default port and says to open Tabularr right after the
     * install, because the claim code is off by default and the first person who opens it sets up
     * its sign-in. It names no claim code, which a new install has only when it was turned on.
     */
    #[DataProvider('descriptions')]
    public function testADescriptionNamesTheDefaultPortAndSaysToOpenItRightAway(string $file): void
    {
        $text = $this->flat($file);

        self::assertStringContainsString('http://localhost:' . SettingsRegistry::defaultInt('server.port'), $text);
        self::assertStringContainsString('Open it right after the install, because the first person who opens it sets up its sign-in in Setup.', $text);
        self::assertStringNotContainsString(basename(AppDataRoot::claimCodePath()), $text);
        self::assertStringContainsString('TABULARR_DATA_DIR=' . self::LINUX_DATA, $this->read('deploy/linux/tabularr.service'));
    }

    /** Without the line a store does not find the installed app, and Debian 12 reads only the old author key. */
    public function testTheStorePageNamesThePackageTheAuthorAndAPictureTheWebsiteServes(): void
    {
        $metainfo = $this->read('deploy/linux/com.tabularr.tabularr.metainfo.xml');
        $component = simplexml_load_string($metainfo);
        self::assertNotFalse($component, 'The metainfo is not XML.');

        $package = (string) $component->pkgname;
        self::assertMatchesRegularExpression('/^Package: ' . preg_quote($package, '/') . '$/m', $this->read('deploy/debian/control'));
        self::assertMatchesRegularExpression('/^Name:\s+' . preg_quote($package, '/') . '$/m', $this->read('deploy/rpm/tabularr.spec'));
        self::assertMatchesRegularExpression('/^pkgname=' . preg_quote($package, '/') . '$/m', $this->read('deploy/arch/PKGBUILD'));

        self::assertSame(AppVersion::AUTHOR, (string) $component->developer->name);
        self::assertSame(AppVersion::AUTHOR, (string) $component->developer_name);

        $image = (string) $component->screenshots->screenshot->image;
        self::assertStringStartsWith(AppVersion::WEBSITE . '/', $image);
        self::assertFileExists($this->path('site/public' . substr($image, strlen(AppVersion::WEBSITE))));

        // The package repository's catalog puts in its own, and two of either is no catalog.
        self::assertStringContainsString(
            'for tag in ("icon", "metadata_license", "pkgname", "developer_name", "screenshots"):',
            $this->read('deploy/repository/build_repository.py'),
        );
    }

    public function testEveryManifestNamesOnePublisherAndOneAddress(): void
    {
        $iss = $this->read('deploy/windows/installer/tabularr.iss');
        self::assertStringContainsString('#define AppPublisher "' . AppVersion::AUTHOR . '"', $iss);
        self::assertStringContainsString('#define AppURL "' . AppVersion::WEBSITE . '"', $iss);
        self::assertStringContainsString('AppCopyright=Copyright (C) ' . AppVersion::COPYRIGHT_YEARS . ' {#AppPublisher}', $iss);

        $dockerfile = $this->read('deploy/docker/Dockerfile');
        self::assertStringContainsString('org.opencontainers.image.vendor="' . AppVersion::AUTHOR . '"', $dockerfile);
        self::assertStringContainsString('org.opencontainers.image.url="' . AppVersion::WEBSITE . '"', $dockerfile);
        self::assertStringContainsString('org.opencontainers.image.source="' . AppVersion::REPOSITORY_URL . '"', $dockerfile);

        self::assertStringContainsString(
            'Copyright © ' . AppVersion::COPYRIGHT_YEARS . ' ' . AppVersion::AUTHOR . '. Licensed under ' . AppVersion::LICENSE_SPDX . '.',
            $this->read('deploy/macos/build-app.sh'),
        );
        self::assertStringContainsString('homepage "' . AppVersion::WEBSITE . '"', $this->read('deploy/homebrew/tabularr.rb'));
        foreach (['claim', 'manage-service'] as $policy) {
            self::assertStringContainsString(
                '<vendor_url>' . AppVersion::WEBSITE . '</vendor_url>',
                $this->read("deploy/linux/com.tabularr.tabularr.{$policy}.policy"),
            );
        }
    }

    /** Every page of the website an installed file or the image sends a person to. */
    public function testEveryAddressOfTheWebsiteIsAPageThereIs(): void
    {
        $found = [];
        foreach ([
            'deploy/linux/tabularr.service', 'deploy/podman/tabularr.container', 'deploy/docker/compose.yaml', 'deploy/docker/Dockerfile',
            'deploy/podman/README.md', 'deploy/linux/com.tabularr.tabularr.metainfo.xml',
        ] as $file) {
            preg_match_all('~' . preg_quote(AppVersion::WEBSITE, '~') . '/(guides(?:/[a-z0-9/-]+)?)~', $this->read($file), $pages);
            foreach ($pages[1] as $page) {
                $found[] = $page;
                if ($page !== 'guides') {
                    self::assertFileExists($this->path("site/content/{$page}.md"), "{$file} sends a person to {$page}.");
                }
            }
        }

        self::assertContains('guides/getting-started/install-with-docker', $found);
        self::assertContains('guides/getting-started/install-with-rootless-podman', $found);
        self::assertContains('guides', $found);
    }

    /** The reference files run the published image on the default port, with the volume the app's own words name. */
    public function testTheContainerFilesRunThePublishedImageOnTheDefaultPort(): void
    {
        $image = AppVersion::IMAGE . ':' . AppVersion::IMAGE_TAG;
        $port = SettingsRegistry::defaultInt('server.port');
        $compose = $this->read('deploy/docker/compose.yaml');
        $quadlet = $this->read('deploy/podman/tabularr.container');

        self::assertStringContainsString("    image: {$image}\n", $compose);
        self::assertStringContainsString("Image={$image}\n", $quadlet);
        self::assertStringContainsString("\"0.0.0.0:{$port}:{$port}\"", $compose);
        self::assertStringContainsString("PublishPort={$port}:{$port}\n", $quadlet);
        self::assertStringContainsString('- ' . ContainerData::VOLUME . ':/data', $compose);
        self::assertStringContainsString('Volume=' . ContainerData::VOLUME . ':/data', $quadlet);
        self::assertStringContainsString("http://localhost:{$port}", $compose);
        self::assertStringContainsString("http://localhost:{$port}", $quadlet);

        // The line that keeps Shut Down down, which the entrypoint reads under this name.
        self::assertStringContainsString('TABULARR_STAY_DOWN: "1"', $compose);
        self::assertStringContainsString('${TABULARR_STAY_DOWN:-}', $this->read('deploy/docker/entrypoint.sh'));
    }

    /** @return iterable<string, array{string}> */
    public static function packageScripts(): iterable
    {
        yield 'deb' => ['deploy/debian/postinst'];
        yield 'rpm' => ['deploy/rpm/tabularr.spec'];
        yield 'arch' => ['deploy/arch/tabularr.install'];
    }

    /** A state the report does not know would read as `running` and probe a server nothing started. */
    #[DataProvider('packageScripts')]
    public function testEveryStateAPackageReportsIsOneTheReportKnows(string $file): void
    {
        $summary = $this->read('bin/install-summary.php');
        self::assertSame(1, preg_match('/const INSTALL_SUMMARY_STATES = \[(.*?)\];/', $summary, $list));
        preg_match_all("/'([a-z-]+)'/", $list[1] ?? '', $known);

        preg_match_all('/--state=([a-z][a-z-]*)/', $this->read($file), $used);
        self::assertNotSame([], $used[1]);
        self::assertSame([], array_values(array_diff($used[1], $known[1])));
        if ($file === 'deploy/arch/tabularr.install') {
            preg_match_all('/^    tabularr_report ([a-z-]+)$/m', $this->read($file), $turnedOff);
            self::assertSame(['new', 'turned-off'], $turnedOff[1]);
            self::assertSame([], array_values(array_diff($turnedOff[1], $known[1])));
        }
    }

    /** The report looks for the waiting sentence in the file the unit's own folder holds. */
    #[DataProvider('packageScripts')]
    public function testThePackageNamesTheStartupIssueTheSupervisorWrites(string $file): void
    {
        self::assertSame(1, preg_match('/^RuntimeDirectory=(\S+)$/m', $this->read('deploy/linux/tabularr.service'), $folder));
        self::assertStringContainsString('PUBLIC_ISSUE="$RUNTIME_DIRECTORY/startup-issue.txt"', $this->read('deploy/run-app.sh'));
        self::assertStringContainsString('--startup-issue=/run/' . ($folder[1] ?? '') . '/startup-issue.txt', $this->read($file));
    }

    /** With the port held the service is started and waits, so no text tells a person to start it. */
    public function testAHeldPortLeavesNoServiceStopped(): void
    {
        // The .deb starts the unit through deb-systemd-invoke, which DebianServiceActionsAskPolicyTest pins.
        foreach (['deploy/debian/postinst' => 'service_action start || true', 'deploy/rpm/tabularr.spec' => 'systemctl start tabularr.service || true'] as $file => $startLine) {
            $script = $this->read($file);
            $check = strpos($script, '/bin/check-port.php');
            self::assertIsInt($check, $file);
            $waits = strpos($script, 'log "starting the service, which waits until the port is free"', $check);
            self::assertIsInt($waits, $file);
            $start = strpos($script, $startLine, $waits);
            self::assertIsInt($start, $file);
            self::assertStringNotContainsString('exit', substr($script, $check, $start - $check), $file);
            self::assertSame(
                1,
                substr_count(substr($script, $check, $start - $check), "\n        fi\n"),
                $file . ' starts the service in one branch only.',
            );
        }
    }

    /**
     * Removal names the folder the package keeps and the command that deletes only what Tabularr made
     * there, and runs nothing of the kind. The command runs the deletion script, which the removal
     * copies out of the program folder before its files go, and which an install deletes again.
     */
    public function testRemovalNamesTheFolderItKeepsAndDeletesNothing(): void
    {
        self::assertFileExists(dirname(__DIR__, 3) . '/deploy/delete-data-root.sh');
        self::assertStringContainsString('REMOVED_COPY=' . self::DELETE_SCRIPT . "\n", $this->read('deploy/delete-data-root.sh'));
        foreach (['deploy/debian/postrm', 'deploy/rpm/tabularr.spec', 'deploy/arch/tabularr.install'] as $file) {
            $script = $this->read($file);
            self::assertStringContainsString('DATA_ROOT=' . self::LINUX_DATA, $script, $file);
            self::assertStringContainsString('DELETE_SCRIPT=' . self::DELETE_SCRIPT . "\n", $script, $file);
            self::assertStringContainsString('echo "    sudo bash $DELETE_SCRIPT"', $script, $file);
            self::assertStringNotContainsString('rm -r $DATA_ROOT', $script, $file);
            self::assertDoesNotMatchRegularExpression('~^\s*(?:sudo )?rm [^\n]*\$DATA_ROOT~m', $script, $file);
        }

        $copy = 'install -m 0644 /opt/tabularr/deploy/delete-data-root.sh ' . self::DELETE_SCRIPT . ' || true';
        self::assertMatchesRegularExpression('~remove \| deconfigure\).*?if \[ "\$1" = remove \] .*?' . preg_quote($copy, '~') . '.*?;;\nupgrade~s', $this->read('deploy/debian/prerm'));
        $spec = $this->read('deploy/rpm/tabularr.spec');
        $erase = substr($spec, (int) strpos($spec, "\n%preun\n"), (int) strpos($spec, "\n%postun\n") - (int) strpos($spec, "\n%preun\n"));
        self::assertGreaterThan(strpos($erase, 'exit 0'), strpos($erase, $copy), 'The copy is made on a real erase, after the upgrade branch has left.');
        $arch = $this->read('deploy/arch/tabularr.install');
        self::assertMatchesRegularExpression('~pre_remove\(\) \{.*?install -m 0644 "\$APP_DIR/deploy/delete-data-root\.sh" "\$DELETE_SCRIPT" \|\| true.*?\n\}~s', $arch);

        self::assertStringContainsString("configure | abort-remove) rm -rf /var/lib/tabularr-removed ;;", $this->read('deploy/debian/postinst'));
        self::assertStringContainsString("\nrm -rf /var/lib/tabularr-removed\n", substr($spec, (int) strpos($spec, "\n%post\n"), 4000));
        // post_install and post_upgrade both start with tabularr_configure.
        self::assertMatchesRegularExpression('~tabularr_configure\(\) \{\n(?:    #[^\n]*\n)*    rm -rf "\$\{DELETE_SCRIPT%/\*\}"\n~', $arch);
    }

    /**
     * `apt remove` says where the data is kept, as `apt purge` does, because it is the command a person
     * runs first and the one after which the folder is easiest to forget. An upgrade says nothing.
     */
    public function testTheDebianPackageSaysWhereTheDataIsOnRemoveAndOnPurge(): void
    {
        $bash = self::bash();
        if ($bash === null) {
            self::markTestSkipped('No bash on this host to run the script with.');
        }
        $root = str_replace('\\', '/', $this->createTemporaryDirectory('postrm-data'));
        $copy = str_replace('\\', '/', $this->createTemporaryDirectory('postrm-removed')) . '/delete-data-root.sh';
        $script = str_replace('DATA_ROOT=' . self::LINUX_DATA . "\n", "DATA_ROOT='{$root}'\n", $this->read('deploy/debian/postrm'), $replaced);
        self::assertSame(1, $replaced);
        $script = str_replace('DELETE_SCRIPT=' . self::DELETE_SCRIPT . "\n", "DELETE_SCRIPT='{$copy}'\n", $script, $replaced);
        self::assertSame(1, $replaced);
        $said = static function (string $argument) use ($bash, $script): string {
            $process = new Process([$bash, '-s', '--', $argument]);
            $process->setInput($script);
            $process->setTimeout(self::HUNG_SECONDS);
            $process->run();
            self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());

            return $process->getOutput();
        };
        $kept = "Tabularr was removed. Your library database, settings, logs, backups, and the\ntools Tabularr downloaded are still in {$root}, so a later install\n"
            . "picks them up again. Your media files were not touched.\n";
        $command = "To delete the database, settings, logs, backups, and the tools Tabularr\ndownloaded as well, which cannot be undone, run the command below. It deletes\n"
            . "only what Tabularr made, so files you put in {$root} yourself stay:\n    sudo bash {$copy}\n";

        // Without the copy, which a removal that could not make it leaves, there is no command to name.
        self::assertSame($kept, $said('remove'));
        file_put_contents($copy, "#!/bin/bash\n");
        self::assertSame($kept . $command, $said('remove'));
        self::assertSame($kept . $command, $said('purge'));
        self::assertSame('', $said('upgrade'));
        self::assertSame('', $said('abort-install'));
    }

    /**
     * Every text of an installer or a package that names the database and the settings Tabularr keeps
     * also names the backups and the tools Tabularr downloaded, because those go with them when the
     * data is deleted. The texts are read across the `echo` lines and the joined strings they are
     * written in.
     */
    public function testEveryTextOfTheKeptDataNamesTheToolsTabularrDownloaded(): void
    {
        $files = ['deploy/windows/installer/tabularr.iss', 'deploy/debian/postrm', 'deploy/debian/control', 'deploy/rpm/tabularr.spec', 'deploy/arch/tabularr.install'];
        foreach ($files as $file) {
            $text = (string) preg_replace(['/"\s*echo\s+"/', "/'\s*\+\s*'/"], ' ', $this->flat($file));
            $found = preg_match_all('/database, settings, .{0,80}/', $text, $matches);
            self::assertGreaterThan(0, $found, "{$file} names the kept data nowhere, so this test reads nothing there.");
            foreach ($matches[0] as $said) {
                self::assertStringContainsString('the tools Tabularr downloaded', $said, $file);
                self::assertMatchesRegularExpression('/\bbackups\b/', $said, "{$file} names the kept data without the backups, which go with it.");
            }
        }
    }

    /** A failed setup step ends in the command of its own package manager, each proven on a guest. */
    public function testAFailedSetupStepNamesItsOwnPackageManager(): void
    {
        self::assertStringContainsString('sudo dpkg --configure tabularr', $this->read('deploy/debian/postinst'));
        $spec = $this->read('deploy/rpm/tabularr.spec');
        self::assertStringContainsString('sudo pacman -U ', $this->read('deploy/arch/tabularr.install'));

        // %posttrans runs after a failed %post, and reads the file the failure left.
        self::assertStringContainsString(': >"$STATE_DIR/not-set-up"', $spec);
        self::assertStringContainsString('rm -f "$STATE_DIR/not-set-up"', $spec);
        self::assertStringContainsString('if [ -f /var/lib/rpm-state/tabularr/not-set-up ]; then', $spec);
        self::assertStringContainsString('STATE_DIR=/var/lib/rpm-state/tabularr', $spec);
    }

    /**
     * What the person reads at a failed step. Only a first install leaves nothing running, and a package
     * from the repository has no file to install again.
     */
    public function testAFailedSetupStepSaysWhatIsTrueOfAnUpgradeToo(): void
    {
        $bash = self::bash();
        if ($bash === null) {
            self::markTestSkipped('No bash on this host to run the functions with.');
        }
        $stopped = 'Tabularr is installed but not set up, and it will not start.';
        $unfinished = 'Tabularr is installed but not set up.';
        $said = function (string $file, string $function, string $before, string $call) use ($bash): string {
            $functions = '';
            foreach (['on_a_first_install', $function] as $name) {
                preg_match("/^(?:EARLIER_VERSION=[^\\n]*\\n)?{$name}\\(\\) \\{\\n.*?^\\}\\n/ms", $this->read($file), $source);
                $functions .= $source[0] ?? '';
            }
            self::assertStringContainsString("{$function}() {", $functions, $file);
            $process = new Process([$bash, '-s']);
            $process->setInput("{$before}\n{$functions}{$call}\n");
            $process->setTimeout(self::HUNG_SECONDS);
            $process->run();
            self::assertSame('', $process->getOutput(), 'It goes to standard error.');

            return $process->getErrorOutput();
        };

        // The render step's own line, as each script runs it.
        $render = function (string $file): string {
            self::assertSame(1, preg_match('/^ +(echo "Tabularr could not create the web server\'s settings.*)$/m', $this->read($file), $line), $file);

            return $line[1] ?? '';
        };
        $cannotStart = "Tabularr could not create the web server's settings, so it cannot start.\n";
        $notMade = "Tabularr could not create the web server's settings.\n";

        $debian = static fn(string $arguments): string => $said('deploy/debian/postinst', 'not_set_up', "set -e -- {$arguments}", $render('deploy/debian/postinst') . "\nnot_set_up");
        foreach (['configure', "configure ''"] as $first) {
            self::assertStringStartsWith($cannotStart . $stopped . "\n", $debian($first));
        }
        self::assertStringStartsWith($notMade . $unfinished . "\n", $debian('configure 0.1.0~beta'));

        $root = $this->createTemporaryDirectory('not-set-up');
        $state = str_replace('\\', '/', $root);
        $rpm = static fn(string $tools): string => $said('deploy/rpm/tabularr.spec', 'not_set_up', "STATE_DIR='{$state}'\n{$tools}", $render('deploy/rpm/tabularr.spec') . "\nnot_set_up");
        self::assertSame(
            $notMade . $unfinished . "\nFix the cause above. If you installed it from the package repository, then run:\n    sudo dnf reinstall tabularr\n"
            . "If you installed it from a downloaded file, run this instead:\n    sudo dnf reinstall ./<the same tabularr package file>\n",
            $rpm(''),
        );
        self::assertStringContainsString(
            "    sudo zypper install --force tabularr\nIf you installed it from a downloaded file, run this instead:\n"
            . "    sudo zypper install --force ./<the same tabularr package file>\n",
            $rpm('zypper() { :; }'),
        );
        file_put_contents($root . '/first-setup', '');
        self::assertStringStartsWith($cannotStart . $stopped . "\n", $rpm(''));

        $arch = 'deploy/arch/tabularr.install';
        $failed = "CADDYFILE='{$state}/Caddyfile'\ntabularr_configure() {\n" . $render($arch) . "\nreturn 1\n}\nsystemctl() { :; }\n";
        foreach (['tabularr_first_setup_is_owed', 'tabularr_configure_failed'] as $function) {
            self::assertSame(1, preg_match('/^(?:FIRST_SETUP=""\n)?' . $function . '\(\) \{\n.*?^\}\n/ms', $this->read($arch), $words), $function);
            $failed .= $words[0] ?? '';
        }
        $owed = $cannotStart . $stopped . "\n";
        self::assertStringStartsWith($owed, $said($arch, 'post_install', $failed, 'post_install 2'));
        self::assertStringStartsWith($owed, $said($arch, 'post_upgrade', $failed, 'post_upgrade 2 2'), 'pacman -U finishes a first install through post_upgrade.');
        file_put_contents($root . '/Caddyfile', '');
        self::assertStringStartsWith($owed, $said($arch, 'post_install', $failed, 'post_install 2'));
        self::assertStringStartsWith($notMade . $unfinished . "\n", $said($arch, 'post_upgrade', $failed, 'post_upgrade 2 1'));
    }

    /** The formula's caveats name the agent's own data folder, and the command prints the file a claim reads. */
    public function testTheFormulasCaveatsNameTheAgentsDataFolder(): void
    {
        $formula = $this->read('deploy/homebrew/tabularr.rb');

        self::assertStringContainsString('"#{Dir.home}/Library/Application Support/Tabularr"', $formula);
        self::assertStringNotContainsStringIgnoringCase('claim', $formula);
        self::assertStringContainsString('http://localhost:' . SettingsRegistry::defaultInt('server.port') . ' in your browser right away', $formula);
    }

    /**
     * Every Linux and Windows install guide names the backups among the data it keeps, and every Linux
     * guide names the command its package's removal names, says that the command lists the folders the
     * settings place outside the data root, and deletes nothing with `rm -r`, as the Mac guides do.
     */
    public function testEveryInstallGuideNamesTheBackupsAndTheCommandThatDeletesOnlyTabularrsNames(): void
    {
        $guides = 'site/content/guides/getting-started/';
        $outside = 'It also lists any folder where you had Tabularr keep its database, backups, or other data outside';
        foreach (['debian-and-ubuntu', 'fedora-rocky-and-rhel', 'opensuse', 'arch-linux'] as $linux) {
            $guide = $this->read($guides . $linux . '.md');
            self::assertStringContainsString("\n\$ sudo bash " . self::DELETE_SCRIPT . "\n", $guide, $linux);
            self::assertDoesNotMatchRegularExpression('~\brm -r\S* [^\n]*/var/lib/tabularr\b~', $guide, $linux);
            self::assertStringContainsString($outside . ' `' . self::LINUX_DATA . '`', $guide, $linux);
        }
        foreach (['mac-app', 'homebrew-on-a-mac'] as $mac) {
            self::assertStringContainsString($outside . ' that folder', $this->read($guides . $mac . '.md'), $mac);
        }
        foreach (['debian-and-ubuntu', 'fedora-rocky-and-rhel', 'opensuse', 'arch-linux', 'windows-installer'] as $page) {
            $text = $this->flat($guides . $page . '.md');
            $found = preg_match_all('/database, settings, .{0,80}/', $text, $matches);
            self::assertGreaterThan(0, $found, "{$page} names the kept data nowhere, so this test reads nothing there.");
            foreach ($matches[0] as $said) {
                self::assertMatchesRegularExpression('/\bbackups\b/', $said, "{$page} names the kept data without the backups.");
            }
        }
    }

    /**
     * Only the installs a removal names the deletion script for carry it: the Linux packages, the Mac
     * app, and Homebrew's server, which all take the payload the Linux stager keeps it in. The
     * container image leaves it out, because a container is removed with its image and no removal
     * message names it there, and so does the Windows install, which deletes with its own script.
     */
    public function testOnlyTheInstallsThatNameTheDeletionScriptCarryIt(): void
    {
        self::assertMatchesRegularExpression('~^RUN rm -rf \./deploy/windows (?:[^\n]*\\\\\n)*[^\n]*\./deploy/delete-data-root\.sh~m', $this->read('deploy/docker/Dockerfile'));
        self::assertMatchesRegularExpression("~^\\s*'delete-data-root\\.sh',~m", $this->read('deploy/windows/installer/build-installer.ps1'));
        self::assertStringContainsString('deploy/linux/stage-payload.sh', $this->read('deploy/macos/stage-payload.sh'));
    }

    /**
     * The Mac's removals delete only what Tabularr made in the data root, as a Linux removal does: the
     * Mac guide and the Homebrew guide run `deploy/delete-data-root.sh` from where the app and Homebrew's
     * server keep it, before either is removed, and no line deletes the whole data root. The caveats name
     * the backups and the same command, and every one of these texts names the backups.
     */
    public function testTheMacRemovalsDeleteOnlyWhatTabularrMade(): void
    {
        $data = '(?:"Application Support/Tabularr"|Application\\\\ Support/Tabularr|"[^"]*Application Support/Tabularr")';
        $guides = [
            'site/content/guides/getting-started/mac-app.md' => '/Applications/Tabularr.app/Contents/Resources/server/deploy/delete-data-root.sh',
            'site/content/guides/getting-started/homebrew-on-a-mac.md' => '/opt/homebrew/opt/tabularr/libexec/deploy/delete-data-root.sh',
        ];
        foreach ($guides as $file => $script) {
            $guide = $this->read($file);
            $section = substr($guide, (int) strpos($guide, "### Remove everything\n"));
            self::assertDoesNotMatchRegularExpression('~\brm -r\S*[^\n]*' . $data . '(?=\s|$)~', $section, "{$file} deletes the whole data root, a person's own files included.");
            self::assertStringContainsString("\n\$ bash {$script}\n", $section, $file);
            self::assertMatchesRegularExpression('~The `bash` line deletes your settings, databases, logs, backups, and the tools Tabularr downloaded~', $section, $file);
        }
        // The app keeps the server's program files in Contents/Resources/server, Homebrew in libexec, and
        // both take deploy/delete-data-root.sh from the payload the Linux stager keeps it in.
        self::assertStringContainsString('mv "$WORK/tabularr" "$APP/Contents/Resources/server"', $this->read('deploy/macos/build-app.sh'));
        self::assertStringContainsString('mv "$WORK/tabularr" "$app/Contents/Resources/server"', $this->read('deploy/macos/assemble-app.sh'));
        self::assertMatchesRegularExpression('~\|/deploy/delete-data-root\\\\\.sh\$~', $this->read('deploy/rpm/build-rpm.sh'));
        $homebrew = $this->read('site/content/guides/getting-started/homebrew-on-a-mac.md');
        self::assertLessThan(strpos($homebrew, "\n\$ brew uninstall tabularr\n", (int) strpos($homebrew, '### Remove everything')), strpos($homebrew, "\n\$ bash /opt/homebrew/opt/tabularr/libexec/"), 'The command runs before Homebrew removes it.');

        $formula = $this->read('deploy/homebrew/tabularr.rb');
        self::assertStringContainsString('libexec.install Dir["*"]', $formula);
        self::assertStringContainsString("        bash #{opt_libexec}/deploy/delete-data-root.sh\n", $formula);
        self::assertMatchesRegularExpression('~databases, settings, logs, backups, and the tools it\s+downloaded~', $formula);
    }

    /**
     * Every kind of install says what the claim code is for in the same words, and names the one
     * command that prints it again. The container's script and Windows Setup cannot call PHP, so
     * their copies are held here to what the report, provisioning, and the claim page build.
     */
    public function testEveryKindOfInstallSaysTheSameOfTheClaimCode(): void
    {
        $file = basename(AppDataRoot::claimCodePath());

        $provision = $this->read('bin/provision.php');
        self::assertStringContainsString('\'Tabularr asks for claim code \' . $pendingCode->getValue() . " when it is first opened.\n"', $provision);
        self::assertStringContainsString("'This command prints it again: '", $provision);
        self::assertStringContainsString('ClaimCodeCommand::forFile(AppDataRoot::claimCodePath(), HostPlatform::current(), ', $provision);

        // The script names the engine and the data folder with variables, and the class with their values.
        $entrypoint = $this->read('deploy/docker/entrypoint.sh');
        self::assertStringContainsString('echo "Tabularr asks for claim code $code when it is first opened."', $entrypoint);
        self::assertStringContainsString('podman*) engine=podman ;;', $entrypoint);
        self::assertStringContainsString('*) engine=docker ;;', $entrypoint);
        self::assertSame(1, preg_match('/^ +echo "This command prints it again: (.+)"$/m', $entrypoint, $spelled));
        foreach (['docker' => false, 'podman' => true] as $engine => $podman) {
            self::assertSame(
                ClaimCodeCommand::forContainer('/data/' . $file, $podman),
                strtr($spelled[1] ?? '', ['$engine' => $engine, '$TABULARR_DATA_DIR' => '/data']),
            );
        }
        self::assertStringContainsString('container_name: ' . ClaimCodeCommand::CONTAINER_NAME . "\n", $this->read('deploy/docker/compose.yaml'));
        self::assertStringContainsString('ContainerName=' . ClaimCodeCommand::CONTAINER_NAME . "\n", $this->read('deploy/podman/tabularr.container'));

        $summary = $this->read('bin/install-summary.php');
        self::assertStringContainsString("install_summary_noted('Claim code', \$code->getValue(), '(the first page asks for it)')", $summary);
        self::assertStringContainsString("install_summary_row('Print it again', ClaimCodeCommand::forFile(AppDataRoot::claimCodePath(), ", $summary);
        self::assertSame(self::LINUX_DATA . '/' . $file, ClaimCodeCommand::LINUX_PACKAGE_FILE);

        $iss = $this->flat('deploy/windows/installer/tabularr.iss');
        self::assertStringContainsString("'{#AppName} asks for this code when it is first opened. Write it down before you' + ' click Finish.'", $iss);
        self::assertStringContainsString("'The {#AppName} window enters this code for you the first time it opens, and a browser asks for it' + ' only until then.'", $iss, 'Once the window has entered the code, no browser asks for it.');
    }

    /** Setup's last page reads the port, the code, and the failed tools from where the app and the step write them. */
    public function testSetupsLastPageReadsWhatTheStepWrites(): void
    {
        $iss = $this->read('deploy/windows/installer/tabularr.iss');
        $step = $this->read('deploy/windows/installer/post-install.ps1');

        self::assertStringContainsString('#define DefaultPort "' . SettingsRegistry::defaultInt('server.port') . '"', $iss);
        self::assertStringContainsString("if Pos('\"server.port\"', Line) <> 1 then", $iss);
        self::assertStringContainsString("DataRootPath() + '\\" . basename(AppDataRoot::claimCodePath()) . "'", $iss);
        // One setting a line is how ConfigJsonStore and provisioning both write the file.
        self::assertStringContainsString('JSON_PRETTY_PRINT', $this->read('bin/provision.php'));

        self::assertStringContainsString("' -ToolReport \"' + ToolReportPath()", $iss);
        self::assertStringContainsString("[string] \$ToolReport = ''", $step);
        // The installer offers the three media tools, and dovi_tool is installed from Settings,
        // Media Tools when a Dolby Vision task needs it.
        foreach (ToolPackage::mediaTools() as $package) {
            self::assertStringContainsString("'" . $package->value . "' = '" . $package->label() . "'", $step);
        }

        self::assertStringContainsString("Result := ExpandConstant('{commonappdata}\\Tabularr');", $iss);
    }

    /**
     * The uninstaller's last message says what happened to the data the person chose to keep or to
     * delete. Inno shows its own closing message with one text whatever was chosen, so that one says
     * only that Tabularr was removed, and the message right after it reads the checkbox.
     */
    public function testTheUninstallersLastMessageSaysWhatHappenedToTheData(): void
    {
        $iss = $this->read('deploy/windows/installer/tabularr.iss');

        self::assertStringContainsString("\nUninstalledAll=%1 was removed.\n", $iss);
        // The message after it is the script's own, which Inno titles with this text, "Uninstall" unless it is set.
        self::assertStringContainsString("\nUninstallAppTitle={#AppName} Uninstall\n", $iss);
        self::assertStringNotContainsString('unless you chose', $iss);
        self::assertMatchesRegularExpression(
            "/if \\(CurUninstallStep <> usDone\\) or UninstallSilent then\n    Exit;\n"
            . "  if not UninstallDeleteData then\n    MsgBox\\('Your library database, settings, logs, backups, and the tools Tabularr downloaded are still in '\n"
            . "      \\+ DataRootPath\\(\\) \\+ ', so a later install picks them up again.', mbInformation, MB_OK\\)\n"
            . "  else if GetArrayLength\\(UninstallLeftData\\) = 0 then\n    MsgBox\\('Your library database, settings, logs, backups, and the tools Tabularr downloaded were deleted too.',\n"
            . "      mbInformation, MB_OK\\)\n  else\n    ShowLeftData\\(/",
            $iss,
        );
        self::assertStringContainsString('if UninstallDeleteData and (CurUninstallStep = usPostUninstall) then' . "\n" . "    UninstallLeftData := DeleteStoredData(ExpandConstant('{tmp}'));", $iss);
    }

    /** An install that stopped partway reads the same in the window, the tray, and the shortcut, with the reason last. */
    public function testAnUnfinishedInstallSaysTheSameEverywhere(): void
    {
        foreach (['desktop/src/endpoint.rs', 'deploy/windows/shell/tray/TrayIcon.cs', 'deploy/windows/start-app.ps1'] as $file) {
            $source = $this->read($file);
            $head = strpos($source, 'Tabularr Server is not set up on this computer, so nothing can start it.');
            $repair = strpos($source, 'Run the Tabularr setup again to finish the install. Your library and settings are kept.');

            self::assertIsInt($head, $file);
            self::assertIsInt($repair, $file);
            self::assertLessThan($repair, $head, $file);
            if ($file !== 'deploy/windows/start-app.ps1') {
                self::assertGreaterThan($repair, strpos($source, 'The last install stopped before it finished:'), $file);
            }
        }
    }

    /** Another account of the computer reads the same in the window, the tray, and the shortcut. */
    public function testAnInstallOfAnotherAccountSaysTheSameEverywhere(): void
    {
        foreach (['desktop/src/endpoint.rs', 'deploy/windows/shell/tray/TrayIcon.cs', 'deploy/windows/start-app.ps1'] as $file) {
            self::assertStringContainsString(
                'Tabularr runs in another Windows account on this computer, so that account has to start it.',
                str_replace('" + "', '', $this->flat($file)),
                $file,
            );
        }

        // While that account's server answers, all three name the one address, which is the one they asked.
        foreach ([
            'desktop/src/endpoint.rs'                  => '{port}/ in a browser."',
            'deploy/windows/shell/tray/TrayIcon.cs'    => '" + port + "/ in a browser."',
            'deploy/windows/start-app.ps1'             => '$Port/ in a browser."',
        ] as $file => $address) {
            self::assertStringContainsString(
                'Tabularr runs in another Windows account on this computer. Open http://127.0.0.1:' . $address,
                str_replace('Open " + "http', 'Open http', $this->flat($file)),
                $file,
            );
        }
        self::assertStringContainsString('"http://127.0.0.1:" + port + path', $this->read('deploy/windows/shell/tray/AppProbe.cs'));
        self::assertStringContainsString('"http://127.0.0.1:$Port/api/health"', $this->read('deploy/windows/app-port.ps1'));
    }

    /** The shortcut asks the server first, so it never sends a person to another account for one that runs. */
    public function testTheShortcutSaysThatAServerRunsBeforeItSaysHowToStartIt(): void
    {
        $script = $this->flat('deploy/windows/start-app.ps1');
        $runs = strpos($script, 'Tabularr runs in another Windows account on this computer. Open ');
        $hidden = strpos($script, 'This Windows account cannot see which port Tabularr uses.');
        $start = strpos($script, 'so that account has to " + "start it.');

        self::assertIsInt($runs);
        self::assertIsInt($hidden);
        self::assertIsInt($start);
        self::assertLessThan($hidden, $runs);
        self::assertLessThan($start, $hidden);
        self::assertStringEndsWith(
            'if (Test-TabularrAnswering -Port $Port) { Show-Message ("',
            substr($script, 0, $runs),
        );
    }

    /** An account that cannot tell whether the server runs reads the same in the window, the tray, and the shortcut. */
    public function testAPortThisAccountCannotSeeSaysTheSameEverywhere(): void
    {
        foreach (['desktop/src/endpoint.rs', 'deploy/windows/shell/tray/TrayIcon.cs', 'deploy/windows/start-app.ps1'] as $file) {
            self::assertStringContainsString(
                'This Windows account cannot see which port Tabularr uses. Ask the person who installed it.',
                str_replace('" + "', '', $this->flat($file)),
                $file,
            );
        }
    }

    /** A refused id or folder names the usual cause and what the system said, which can be another. */
    public function testARefusedIdKeepsWhatTheSystemSaid(): void
    {
        $bash = self::bash();
        if ($bash === null) {
            self::markTestSkipped('No bash on this host to run the functions with.');
        }
        $source = $this->read('deploy/docker/entrypoint.sh');
        $fakes = "fatal() { printf '%s\\n' \"\$@\"; exit 78; }\nlog() { :; }\nmounts_under() { :; }\nvalidate_id() { :; }\n"
            . "strip_leading_zeros() { printf '%s' \"\$1\"; }\nid() { echo 1000; }\nAPP_USER=app\nAPP_GROUP=app\nTABULARR_DATA_DIR=/\n";
        foreach (['cannot_take_the_ids', 'take_ownership_of_the_data_root', 'adopt_ids_and_drop_privileges'] as $name) {
            self::assertSame(1, preg_match("/^{$name}\\(\\) \\{\\n.*?^\\}\\n/ms", $source, $function), $name);
            $fakes .= $function[0] ?? '';
        }
        $run = static function (string $lines) use ($bash, $fakes): string {
            // On stdin, because a script this long does not survive a Windows command line.
            $process = new Process([$bash, '-s']);
            $process->setInput("set -e\n{$fakes}{$lines}\n");
            $process->setTimeout(self::HUNG_SECONDS);
            $process->run();

            return (string) preg_replace('/\s+/', ' ', $process->getOutput() . $process->getErrorOutput());
        };

        self::assertStringContainsString(
            'could not run as user 99, group 100.',
            $said = $run("groupmod() { echo 'groupmod: no space left' >&2; return 1; }\nPUID=99 PGID=100 adopt_ids_and_drop_privileges"),
        );
        self::assertStringContainsString('The system said: groupmod: no space left', $said);
        self::assertStringContainsString(
            'The system said: usermod: account busy',
            $run("groupmod() { :; }\nusermod() { echo 'usermod: account busy' >&2; return 1; }\nPUID=99 PGID=100 adopt_ids_and_drop_privileges"),
        );
        self::assertStringContainsString(
            'could not be given to user 99, group 100.',
            $said = $run("chown() { echo 'chown: Operation not permitted' >&2; return 1; }\ntake_ownership_of_the_data_root 99 100"),
        );
        self::assertStringContainsString('The system said: chown: Operation not permitted', $said);

        // What is mounted can be a file, such as a settings file of the host's.
        self::assertStringContainsString(
            'left /data/config.json as it is, because you mounted it.',
            $run("chown() { :; }\nlog() { echo \"\$1\"; exit 0; }\nmounts_under() { echo /data/config.json; }\ndecode_mount() { decoded=\"\$1\"; }\ntake_ownership_of_the_data_root 99 100"),
        );
    }

    /** The two roles of PUID and PGID each name the other's command. */
    public function testARefusedIdNamesTheCommandThatPrintsIt(): void
    {
        $bash = self::bash();
        if ($bash === null) {
            self::markTestSkipped('No bash on this host to run the function with.');
        }
        self::assertSame(1, preg_match('/^validate_id\(\) \{\n.*?^\}\n/ms', $this->read('deploy/docker/entrypoint.sh'), $function));
        $run = static function (string $arguments) use ($bash, $function): string {
            $process = new Process([$bash, '-c', "fatal() { printf '%s\\n' \"\$@\"; exit 78; }\n" . ($function[0] ?? '') . "validate_id {$arguments}"]);
            $process->setTimeout(self::HUNG_SECONDS);
            $process->run();

            return (string) preg_replace('/\s+/', ' ', $process->getOutput());
        };

        self::assertStringContainsString("PUID must be a number, and it is 'plex'. Use the number `id -u` prints", $run("PUID -u PGID -g plex"));
        self::assertStringContainsString('and for PGID the one `id -g` prints.', $run('PUID -u PGID -g plex'));
        self::assertStringContainsString('Use the number `id -g` prints on the host for the account that owns your media, and for PUID the one `id -u` prints.', $run('PGID -g PUID -u plex'));
        self::assertStringContainsString('PGID is 0, which is the administrator account, root.', $run('PGID -g PUID -u 0'));
        self::assertStringContainsString('PUID is 99999999999, which is too large. The largest is 4294967294.', $run('PUID -u PGID -g 99999999999'));
        self::assertSame('', $run('PUID -u PGID -g 1000'));

        self::assertStringContainsString('validate_id PUID -u PGID -g "$puid"', $this->read('deploy/docker/entrypoint.sh'));
        self::assertStringContainsString('validate_id PGID -g PUID -u "$pgid"', $this->read('deploy/docker/entrypoint.sh'));
    }

    private function flat(string $file): string
    {
        return (string) preg_replace('/\s+/', ' ', $this->read($file));
    }

    private function path(string $relative): string
    {
        return dirname(__DIR__, 3) . '/' . $relative;
    }

    private function read(string $relative): string
    {
        $contents = file_get_contents($this->path($relative));
        self::assertIsString($contents, $relative);

        return str_replace("\r\n", "\n", $contents);
    }

    /** Git for Windows' bash on Windows, and the system bash elsewhere. */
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

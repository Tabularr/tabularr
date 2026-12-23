<?php

declare(strict_types=1);

namespace Tests\Unit\Updates;

use App\Config\AppDataRoot;
use App\Core\AppVersion;
use App\Core\Http\HttpClient;
use App\Core\Lifecycle\AdministratorToken;
use App\Core\Lifecycle\InstallShape;
use App\Core\Models\LogLevel;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Tools\Provisioning\AppInstall;
use App\Tools\Provisioning\HostDistribution;
use App\Tools\Provisioning\HostPackageManager;
use App\Updates\LinuxRootUpdate;
use App\Updates\MacAppUpdate;
use App\Updates\Release;
use App\Updates\ReleaseArtifact;
use App\Updates\UpdateInstaller;
use App\Updates\UpdateRoute;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesDirectoryLinks;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Updates\RecordingDetachedProcess;

/**
 * The hash gate. The one thing standing between a release feed and an elevated,
 * unattended installer running on the user's machine.
 *
 * Why this is a unit test and not part of the live proof.
 *
 * The end-to-end run (feed to download to verify to launch against a real published release)
 * is owed and still owed: it needs an HTTPS host and a signed release, and the feed client
 * refuses plain HTTP by design. Correctly, since the hash arrives in that response. But the
 * *decision* this class makes needs neither. `HttpClient` is injected, `getToStream()` takes
 * its sink as a parameter, and the data root is redirectable, so every branch of
 * {@see UpdateInstaller::download()} can be driven here with bytes chosen by the test.
 *
 * Leaving it uncovered because the live proof was blocked would have been the wrong trade:
 * the live run proves the pieces connect, and these tests prove the refusals actually refuse.
 * A hash check that quietly passed everything would look identical in a successful live run.
 *
 * {@see UpdateInstaller::launch()} is exercised where it refuses, and once where it must
 * *not*. The install-mode guard has to be able to tell "this app cannot elevate" from
 * "nothing said which mode this is", and only the second of those describes every install
 * that existed before the guard did. The launch itself is `DetachedProcess`'s contract,
 * tested there.
 */
final class UpdateInstallerTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use CreatesDirectoryLinks;

    /** The bytes every "good" download in this file delivers, and their real digest. */
    private const string PAYLOAD = 'MZ this is a setup.exe as far as anything here is concerned';

    private string $dataRoot = '';
    private string|false $originalDataDir = false;
    private string|false $originalInstallShape = false;

    /** Whether the update script the Mac app's server started still runs, as the doubled probe answers. */
    private bool $scriptRuns = true;

    /** The start mark the doubled probe reads for any pid. */
    private string $scriptMark = 'mark-1';

    /** @var Stub&HttpClient */
    private HttpClient $httpClient;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dataRoot = $this->createTemporaryDirectory('update-installer');

        $this->originalDataDir = getenv('TABULARR_DATA_DIR');
        putenv('TABULARR_DATA_DIR=' . $this->dataRoot);
        AppDataRoot::resetForTests();

        // Whatever launched THIS process advertised is not what these tests are about, and
        // on a development box running under the supervisor it would be a real value.
        $this->originalInstallShape = getenv(InstallShape::ENV);
        putenv(InstallShape::ENV);

        $this->httpClient = self::createStub(HttpClient::class);
    }

    protected function tearDown(): void
    {
        if (is_string($this->originalDataDir)) {
            putenv('TABULARR_DATA_DIR=' . $this->originalDataDir);
        } else {
            putenv('TABULARR_DATA_DIR');
        }
        AppDataRoot::resetForTests();
        if (is_string($this->originalInstallShape)) {
            putenv(InstallShape::ENV . '=' . $this->originalInstallShape);
        } else {
            putenv(InstallShape::ENV);
        }

        parent::tearDown();
    }

    // The gate

    public function testAMatchingHashLeavesTheInstallerUnderItsFinalName(): void
    {
        $installer = $this->installerDelivering(self::PAYLOAD);

        $result = $installer->download($this->release(), $this->artifact(hash('sha256', self::PAYLOAD)));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $path = (string) $result->getValue();
        self::assertFileExists($path);
        self::assertSame(self::PAYLOAD, file_get_contents($path));
        self::assertStringEndsWith('.exe', $path);
        self::assertFileDoesNotExist($path . '.part', 'The staging name must be gone once it passes.');
    }

    /**
 * The whole point of the class.
 *
 * A mismatch must not merely be reported. The bytes must not exist under any name
 * something could run. This asserts the *absence* of both files rather than the failure
 * Result, because a version of this that returned a failure and left the file behind
 * would pass a laxer test and still hand a future caller an unverified installer.
 */
    public function testAMismatchedHashDeletesTheFileAndRunsNothing(): void
    {
        $installer = $this->installerDelivering('something else entirely');

        $result = $installer->download($this->release(), $this->artifact(hash('sha256', self::PAYLOAD)));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('nothing was run', $result->getMessage());

        self::assertSame(
            [],
            $this->stagedFiles(),
            'A failed verification must leave nothing behind — not the .exe, not the .part.',
        );
    }

    public function testATransportFailureLeavesNoPartialFile(): void
    {
        $this->httpClient->method('getToStream')->willReturnCallback(
            /** @return array<string, mixed> */
            static function (string $url, mixed $sink): array {
                // Half a file, then the connection dies. The shape that makes "resume it"
                // tempting and wrong: nothing has authenticated these bytes.
                self::assertIsResource($sink);
                fwrite($sink, substr(self::PAYLOAD, 0, 10));

                return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'connection reset', 'content_type' => ''];
            },
        );

        $result = $this->installer()->download($this->release(), $this->artifact(hash('sha256', self::PAYLOAD)));

        self::assertTrue($result->isFailure());
        self::assertSame([], $this->stagedFiles());
    }

    /**
     * A disk that fills during the download is told in the words the Mac's update script has for
     * one, with what is free once the part is gone. A write that fails with room on the disk keeps
     * the transport's own words, because the cause is another one.
     */
    public function testADiskThatFillsDuringTheDownloadSaysHowMuchIsNeeded(): void
    {
        $this->httpClient->method('getToStream')->willReturnCallback(
            /** @return array<string, mixed> */
            static function (string $url, mixed $sink): array {
                self::assertIsResource($sink);
                fwrite($sink, str_repeat('x', 1048576));

                return ['ok' => false, 'status' => 200, 'body' => '', 'error' => 'Failure writing output to destination', 'errno' => CURLE_WRITE_ERROR, 'content_type' => ''];
            },
        );
        $download = fn(float $free): string => (new UpdateInstaller(
            $this->httpClient,
            new SpyLogger(),
            new HostPackageManager(HostDistribution::Debian, 'Debian GNU/Linux 13 (trixie)'),
            new AdministratorToken(static fn(): ?bool => null),
            freeSpace: static fn(string $folder): float => $free,
        ))->download($this->release(), new ReleaseArtifact('https://example.test/setup.exe', str_repeat('a', 64), 214 * 1048576))->getMessage();

        $folder = str_replace('\\', '/', $this->installer()->stagingDirectory());
        self::assertSame(
            "There is not enough free space in {$folder} for the update, so nothing was installed. It needs 214 MB, and 160 MB is free. Free up some space, and then install the update again.",
            str_replace('\\', '/', $download(159 * 1048576)),
        );
        self::assertStringContainsString('Failure writing output to destination', $download(900 * 1048576));
        self::assertSame([], $this->stagedFiles());
    }

    /**
     * A download that is sent on to an address that is not HTTPS is not followed, and the failure
     * says that in a sentence of its own, because cURL's text for it names a protocol and a redirect.
     */
    public function testADownloadSentOnToAnAddressThatIsNotHttpsSaysSo(): void
    {
        $this->httpClient->method('getToStream')->willReturn(
            ['ok' => false, 'status' => 302, 'body' => '', 'error' => 'Protocol "http" is disabled (in redirect)', 'errno' => CURLE_UNSUPPORTED_PROTOCOL, 'content_type' => ''],
        );

        $result = $this->installer()->download($this->release(), $this->artifact(hash('sha256', self::PAYLOAD)));

        self::assertTrue($result->isFailure());
        self::assertSame(
            'Downloading https://example.test/setup.exe failed, because the download was sent on to an address '
            . 'that is not HTTPS, and Tabularr follows no such address.',
            $result->getMessage(),
        );
        self::assertSame([], $this->stagedFiles());
    }

    /**
     * A download that stood still for a minute says so in words a person reads, rather than in
     * cURL's, and what to do.
     */
    public function testADownloadThatStoodStillSaysSo(): void
    {
        $this->httpClient->method('getToStream')->willReturn(
            ['ok' => false, 'status' => 200, 'body' => '', 'error' => 'Operation too slow. Less than 1024 bytes/sec transferred the last 60 seconds', 'errno' => CURLE_OPERATION_TIMEDOUT, 'content_type' => ''],
        );

        $result = $this->installer()->download($this->release(), $this->artifact(hash('sha256', self::PAYLOAD)));

        self::assertTrue($result->isFailure());
        self::assertSame(
            'The download of Tabularr 0.2.0-beta stood still for a minute, so it was stopped and nothing was installed. '
            . NameMark::fromStars('Check the connection of this computer to the internet, and then choose *Install Update* again.'),
            $result->getMessage(),
        );
        self::assertSame([], $this->stagedFiles());
    }

    /**
     * The folder a person is told to run the verified file from is spelled with one kind of
     * separator, because a command prompt reads a `/` inside a Windows path as the start of an option.
     */
    public function testTheStagingFolderIsSpelledWithOneKindOfSeparator(): void
    {
        putenv('TABULARR_DATA_DIR=C:\ProgramData\Tabularr');
        AppDataRoot::resetForTests();

        self::assertSame('C:\ProgramData\Tabularr\runtime\updates', $this->installer()->stagingDirectory());
    }

    /**
 * The version reaches us from the feed and lands in a filesystem path.
 *
 * A publisher. Or whoever has replaced them. Writing `../../../evil` must not be able
 * to steer the write out of the staging directory. The sanitizer is one `preg_replace`,
 * which is exactly the kind of line that survives a refactor as a no-op.
 */
    public function testAHostileVersionStringCannotEscapeTheStagingDirectory(): void
    {
        $installer = $this->installerDelivering(self::PAYLOAD);
        $release = new Release(
            channel: 'beta',
            version: '../../../../windows/system32/evil',
            releasedOn: '2026-09-01',
            notesUrl: '',
            files: [],
        );

        $result = $installer->download($release, $this->artifact(hash('sha256', self::PAYLOAD)));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $path = (string) $result->getValue();

        $staging = realpath($installer->stagingDirectory());
        self::assertIsString($staging);
        self::assertSame(
            $staging,
            realpath(dirname($path)),
            'The downloaded file must be inside the staging directory whatever the feed called the release.',
        );
    }

    public function testTheDownloadDemandsAVerifiedHttpsOnlyTransport(): void
    {
        /** @var array<mixed, mixed> $options */
        $options = [];
        $this->httpClient->method('getToStream')->willReturnCallback(
            /** @return array<string, mixed> */
            function (string $url, mixed $sink, mixed $headers, mixed $given) use (&$options): array {
                $options = is_array($given) ? $given : [];
                self::assertIsResource($sink);
                fwrite($sink, self::PAYLOAD);

                return ['ok' => true, 'status' => 200, 'body' => '', 'error' => null, 'content_type' => ''];
            },
        );

        $downloaded = $this->installer()->download($this->release(), $this->artifact(hash('sha256', self::PAYLOAD)));
        self::assertTrue($downloaded->isSuccess(), $downloaded->getMessage());

        // Both halves matter: the certificate is verified even where an operator relaxed
        // validation for their LAN, and a redirect cannot walk the download off HTTPS.
        self::assertTrue($options['secure_transport'] ?? false);
        // The advertised size plus a tolerance, so a URL that turns out to point at something
        // enormous is abandoned rather than filling the data root before the hash is reached.
        self::assertGreaterThan(0, $options['max_bytes'] ?? 0);
        // A publisher's download URL is a CDN redirect in every real deployment, and a
        // download that stands still is given up rather than held for ever, while one that
        // still moves has no time limit as a whole.
        self::assertTrue($options['follow_location'] ?? false);
        self::assertGreaterThan(0, $options['stall_seconds'] ?? 0);
    }

    // Launching, and housekeeping

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testLaunchingSomethingThatIsNotThereFailsRatherThanSpawning(): void
    {
        class_alias(RecordingDetachedProcess::class, \App\Core\Process\DetachedProcess::class);
        $result = $this->installer()->launch($this->dataRoot . '/no-such-installer.exe');

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('gone', $result->getMessage());
    }

    /**
     * The Desktop shape's server runs in the person's own session without an elevated token, so it
     * starts the checked Setup through Windows' administrator prompt, which the person answers,
     * rather than handing them the file. start-update.ps1 asks for the prompt and writes the
     * refusal when the person answers No, into the outcome file Setup itself writes.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheDesktopShapeStartsSetupThroughTheAdministratorPrompt(): void
    {
        class_alias(RecordingDetachedProcess::class, \App\Core\Process\DetachedProcess::class);
        RecordingDetachedProcess::$succeeds = true;
        $installerPath = $this->dataRoot . '/Tabularr-9.9.9-setup.exe';
        file_put_contents($installerPath, 'MZ');
        putenv(InstallShape::ENV . '=desktop');

        $installer = $this->installer();
        $result = $installer->launch($installerPath);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNull($installer->handOffReason());
        $resolved = (string) realpath($installerPath);
        $folder = dirname($resolved) . DIRECTORY_SEPARATOR;
        self::assertSame(
            'powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File "'
            . AppDataRoot::programRoot() . DIRECTORY_SEPARATOR . 'deploy' . DIRECTORY_SEPARATOR . 'windows' . DIRECTORY_SEPARATOR . 'start-update.ps1"'
            . ' -Setup "' . $resolved . '" -Log "' . $folder . 'setup.log" -Outcome "' . $folder . 'setup-outcome-' . AppVersion::full() . '.txt"',
            RecordingDetachedProcess::$calls[0]['command'],
        );
    }

    /**
 * And the other direction, which is the one that could break every existing install.
 *
 * A service install from before the mode choice existed advertises nothing at all. If
 * "unknown" were treated as "cannot elevate", self-updating would stop working on
 * every machine already out there. A regression invisible in any test that only
 * checked the refusal. So: no advertised mode means the launch is attempted exactly as
 * it always was, and here it reaches a recording substitute for DetachedProcess.
 * The substitute returns its own refusal without starting a background process.
 */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAnInstallThatAdvertisesNoModeIsNotRefused(): void
    {
        class_alias(RecordingDetachedProcess::class, \App\Core\Process\DetachedProcess::class);
        $installerPath = $this->dataRoot . '/Tabularr-9.9.9-setup.exe';
        file_put_contents($installerPath, 'MZ');
        putenv(InstallShape::ENV);

        $result = $this->installer()->launch($installerPath);

        // The recording substitute returns a launch refusal independently of the install
        // shape. This assertion distinguishes that refusal from the mode guard, so an
        // installation without an advertised mode still reaches the launch boundary.
        $refusedByTheModeGuard = $result->isFailure()
            && str_contains($result->getMessage(), 'run when I log in');
        self::assertFalse(
            $refusedByTheModeGuard,
            'An install that advertises no mode must be launched exactly as it always was.',
        );
    }

    /**
 * Pruning sweeps `.part` files as well as `.exe`s.
 *
 * The `.part` leftovers are the ones that actually pile up: `download()` only clears the
 * leftovers of the version it is currently fetching, so a transfer killed by a reboot
 * leaves 40 MB behind that a `*.exe` sweep will never match. The name ends `.exe.part`.
 */
    public function testPruningKeepsTheNamedFileAndSweepsEverythingElseIncludingPartials(): void
    {
        $installer = $this->installer();
        $staging = $installer->stagingDirectory();
        mkdir($staging, 0o777, true);

        $keep = $staging . '/Tabularr-0.3.0-beta-setup.exe';
        $old = $staging . '/Tabularr-0.2.0-beta-setup.exe';
        $abandoned = $staging . '/Tabularr-0.2.0-beta-setup.exe.part';
        // Sorts AFTER the kept file, which is what makes "skip it" distinguishable from
        // "stop here": glob() returns names in order, so with only older siblings the two
        // read the same. A newer staged build sitting behind the one being kept is the
        // ordinary case after a superseded download.
        // Kills `UpdateInstaller.php:280:Continue_`.
        $newer = $staging . '/Tabularr-0.4.0-beta-setup.exe';
        foreach ([$keep, $old, $abandoned, $newer] as $file) {
            file_put_contents($file, 'x');
        }

        $installer->pruneStaging($keep);

        self::assertFileExists($keep);
        self::assertFileDoesNotExist($old);
        self::assertFileDoesNotExist($abandoned);
        self::assertFileDoesNotExist($newer, 'the sweep must continue past the file it keeps');
    }

    /** Each installation is told in one sentence what Install Update does there, before anyone chooses it. */
    public function testEachInstallIsToldWhatInstallUpdateDoes(): void
    {
        $service = $this->installer(true, HostPlatform::Windows);
        self::assertSame(UpdateRoute::WindowsSetup, $service->route());
        self::assertSame(
            NameMark::fromStars('*Install Update* downloads the installer, checks it against the signed update feed, and runs it. Tabularr stops while the installer runs and starts again on the new version.'),
            $service->installSentence(),
        );

        putenv(InstallShape::ENV . '=desktop');
        $desktop = $this->installer(null, HostPlatform::Windows);
        self::assertSame(UpdateRoute::WindowsPrompt, $desktop->route());
        self::assertSame(
            NameMark::fromStars('*Install Update* downloads the installer and checks it against the signed update feed, and then Windows asks you to allow it. Tabularr stops while the installer runs and starts again on the new version.'),
            $desktop->installSentence(),
        );
        putenv(InstallShape::ENV);

        $handOff = $this->installer(false, HostPlatform::Windows);
        self::assertSame(UpdateRoute::WindowsTray, $handOff->route());
        self::assertTrue($handOff->isSupportedOnThisPlatform());

        foreach ([[HostDistribution::Debian, 'apt'], [HostDistribution::Fedora, 'dnf'], [HostDistribution::OpenSuseTumbleweed, 'zypper'], [HostDistribution::Arch, 'pacman']] as [$distribution, $manager]) {
            $linux = $this->installerOn($distribution, HostPlatform::Linux, linuxRoot: true);
            self::assertSame(UpdateRoute::LinuxPackage, $linux->route());
            self::assertSame(
                NameMark::fromStars("*Install Update* has Tabularr's updater, which runs as root, check the release against the signed update feed and install it with {$manager}. Tabularr stops while {$manager} installs it and starts again on the new version."),
                $linux->installSentence(),
            );
        }

        $mac = $this->installerOn(HostDistribution::Homebrew, HostPlatform::MacOs, macApp: true);
        self::assertSame(UpdateRoute::MacApp, $mac->route());
        self::assertSame(
            NameMark::fromStars("*Install Update* downloads the disk image, checks it against the signed update feed and Apple's notarization, and replaces this Tabularr app with the new one. Tabularr stops for a moment and starts again on the new version, and a window that was open opens again."),
            $mac->installSentence(),
        );
    }

    /**
     * The Mac app in its place carries the release once the first Install Update replaced it, while
     * the old server still runs, and only the Mac app is replaced before its server stops.
     */
    public function testAReleaseIsInstalledAlreadyWhenTheMacAppInItsPlaceCarriesIt(): void
    {
        $mac = $this->installerOn(HostDistribution::Homebrew, HostPlatform::MacOs, macApp: true);
        file_put_contents(
            $this->dataRoot . '/Applications/Tabularr.app/Contents/Info.plist',
            "<plist><dict><key>CFBundleShortVersionString</key>\n<string>0.2.0</string>\n<key>CFBundleVersion</key>\n<string>26377</string></dict></plist>",
        );

        self::assertTrue($mac->installedAlready($this->release('0.2.0.26377-beta')));
        self::assertFalse($mac->installedAlready($this->release('0.2.0.26378-beta')), 'a newer build');
        self::assertFalse($mac->installedAlready($this->release('0.2.1-beta')), 'a version without a build number');
        self::assertFalse(
            $this->installerOn(HostDistribution::Windows, HostPlatform::Windows)->installedAlready($this->release('0.2.0.26377-beta')),
            'Windows replaces the program files only after the server stopped',
        );
    }

    /**
     * A second Install Update queued behind the first starts the moment the first read the update
     * script's checked outcome, before the script puts the new app in place, so the release the
     * script still installs is installed already, and a newer one is not.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheReleaseTheUpdateScriptStillInstallsIsInstalledAlready(): void
    {
        class_alias(RecordingDetachedProcess::class, \App\Core\Process\DetachedProcess::class);
        RecordingDetachedProcess::$succeeds = true;
        $mac = $this->installerOn(HostDistribution::Homebrew, HostPlatform::MacOs, macApp: true);
        @mkdir($mac->stagingDirectory(), 0o777, true);
        $image = $mac->stagingDirectory() . '/Tabularr-9.9.9.26500-beta.dmg';
        file_put_contents($image, 'image');
        self::assertNull($mac->updateUnderway(), 'no script was started');

        self::assertTrue($mac->launch($image, '9.9.9.26500-beta')->isSuccess());

        self::assertSame('9.9.9.26500-beta', $mac->updateUnderway());
        self::assertTrue($mac->installedAlready($this->release('9.9.9.26500-beta')));
        self::assertFalse($mac->installedAlready($this->release('9.9.9.26501-beta')), 'a newer release');

        $this->scriptMark = 'mark-2';
        self::assertNull($mac->updateUnderway(), 'another process was given the pid');
        $this->scriptMark = 'mark-1';
        $this->scriptRuns = false;
        self::assertNull($mac->updateUnderway(), 'the script ended without putting the app in place');
        self::assertFalse($mac->installedAlready($this->release('9.9.9.26500-beta')));

        $this->scriptRuns = true;
        $record = $mac->stagingDirectory() . '/' . AppDataRoot::UPDATE_MAC_APP_RUN;
        file_put_contents($record, str_replace(AppVersion::full(), '0.0.1.1-beta', (string) file_get_contents($record)));
        self::assertNull($mac->updateUnderway(), 'a script an earlier server started is over once this server runs');
    }

    /** A Linux package without the root updater, a container, and the Homebrew server are told how to install it themselves. */
    public function testInstallsWithoutAWayToUpdateThemselvesCannotApply(): void
    {
        foreach ([
            $this->installerOn(HostDistribution::Debian, HostPlatform::Linux),
            $this->installerOn(HostDistribution::Container, HostPlatform::Linux),
            $this->installerOn(HostDistribution::Homebrew, HostPlatform::MacOs),
        ] as $installer) {
            self::assertSame(UpdateRoute::None, $installer->route());
            self::assertFalse($installer->isSupportedOnThisPlatform());
            self::assertSame('', $installer->installSentence());
        }
    }

    /** An install that cannot update itself is told how its own host installs the new release. */
    public function testTheRefusalNamesThisHostsWayToUpdate(): void
    {
        $fedora = $this->installerOn(HostDistribution::Fedora, HostPlatform::Linux);
        $container = $this->installerOn(HostDistribution::Container, HostPlatform::Linux);

        self::assertSame(
            'This installation cannot install its own updates. Download the new .rpm package from ' . AppVersion::DOWNLOAD_URL . ' and install it the way this one was installed.',
            $fedora->unsupportedPlatformFailure()->getMessage(),
        );
        self::assertSame(
            'This installation cannot install its own updates. In the folder that holds compose.yaml, run docker compose pull, then docker compose up -d.',
            $container->unsupportedPlatformFailure()->getMessage(),
        );
    }

    /** The Mac app downloads the release's disk image under a name that says what it is. */
    public function testTheMacAppDownloadsADiskImage(): void
    {
        $http = self::createStub(HttpClient::class);
        $http->method('getToStream')->willReturnCallback(static function (string $url, mixed $sink): array {
            self::assertIsResource($sink);
            fwrite($sink, self::PAYLOAD);

            return ['ok' => true, 'status' => 200, 'error' => null];
        });
        $installer = $this->installerOn(HostDistribution::Homebrew, HostPlatform::MacOs, macApp: true, http: $http);

        $result = $installer->download($this->release('9.9.9'), $this->artifact(hash('sha256', self::PAYLOAD)));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertStringEndsWith('Tabularr-9.9.9.dmg', (string) $result->getValue());
    }

    /** The Mac app starts update-app.sh from its server's copy, in a session of its own, naming the version the feed named. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheMacAppStartsItsReplacementInASessionOfItsOwn(): void
    {
        class_alias(RecordingDetachedProcess::class, \App\Core\Process\DetachedProcess::class);
        RecordingDetachedProcess::$succeeds = true;
        $image = $this->dataRoot . '/Tabularr-9.9.9.dmg';
        file_put_contents($image, 'image');
        $installer = $this->installerOn(HostDistribution::Homebrew, HostPlatform::MacOs, macApp: true);

        $result = $installer->launch($image, '9.9.9');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(417, $result->getValue());
        $command = RecordingDetachedProcess::$posix[0] ?? '';
        self::assertStringContainsString('update-app.sh', $command);
        self::assertStringContainsString(' --version 9.9.9 ', $command);
        self::assertStringStartsWith("/usr/bin/perl -MPOSIX -e '", $command, 'The script outlives the server it stops.');
        self::assertSame([], RecordingDetachedProcess::$calls, 'No Windows process is started on a Mac.');
    }

    /** The Linux route asks the root updater and downloads nothing itself, so a launch there is refused. */
    public function testALinuxPackageDownloadsNothingItself(): void
    {
        $linux = $this->installerOn(HostDistribution::Debian, HostPlatform::Linux, linuxRoot: true);

        self::assertTrue($linux->download($this->release(), $this->artifact(hash('sha256', self::PAYLOAD)))->isFailure());
    }

    /** What the root updater refused is the card's Last Update line on a Linux package. */
    public function testALinuxPackageReadsTheRootUpdatersRefusal(): void
    {
        $outcomes = $this->dataRoot . '/run-update';
        mkdir($outcomes);
        file_put_contents($outcomes . '/outcome-' . AppVersion::full() . '.txt', "refused\nThe feed was refused.\nabc\n");
        file_put_contents($this->dataRoot . '/own-request', "abc\n");
        $linux = $this->installerOn(HostDistribution::Debian, HostPlatform::Linux, linuxRoot: true);

        self::assertSame('The updater did not install the update. The feed was refused.', $linux->lastRefusal());
    }

    // Fixtures

    /** @param ?bool $administrator Whether the token holds Administrators, null when it cannot be read. */
    private function installer(?bool $administrator = null, ?HostPlatform $platform = null): UpdateInstaller
    {
        return new UpdateInstaller(
            $this->httpClient,
            new SpyLogger(),
            new HostPackageManager(HostDistribution::Debian, 'Debian GNU/Linux 13 (trixie)'),
            new AdministratorToken(static fn(): ?bool => $administrator),
            platform: $platform,
        );
    }

    /**
     * An installer on another host, with the root updater's watch or the Mac app's copy in the
     * test's data root when the case asks for one.
     */
    private function installerOn(
        HostDistribution $distribution,
        HostPlatform $platform,
        bool $linuxRoot = false,
        bool $macApp = false,
        ?HttpClient $http = null,
    ): UpdateInstaller {
        $watch = $this->dataRoot . '/tabularr-update.path';
        if ($linuxRoot) {
            touch($watch);
        }
        $program = $this->dataRoot . '/server';
        if ($macApp) {
            @mkdir($program . '/deploy/macos', 0o777, true);
            @mkdir($this->dataRoot . '/Applications/Tabularr.app/Contents', 0o777, true);
            file_put_contents($program . '/deploy/macos/update-app.sh', "#!/bin/bash\n");
            file_put_contents($program . '/app-location', $this->dataRoot . "/Applications/Tabularr.app\n");
        }

        return new UpdateInstaller(
            $http ?? $this->httpClient,
            new SpyLogger(),
            new HostPackageManager($distribution, $distribution->name, $macApp ? AppInstall::MacApp : AppInstall::Package),
            new AdministratorToken(static fn(): ?bool => null),
            new LinuxRootUpdate($this->dataRoot . '/run-tabularr/update-request', $this->dataRoot . '/run-update', $watch, $platform === HostPlatform::Linux, ownRequest: $this->dataRoot . '/own-request'),
            new MacAppUpdate($program, $macApp),
            $platform,
            isAlive: fn(int $pid): bool => $this->scriptRuns,
            startMarkOf: fn(int $pid): string => $this->scriptMark,
        );
    }

    /** An installer whose transport writes exactly `$bytes` into the sink and succeeds. */
    private function installerDelivering(string $bytes): UpdateInstaller
    {
        $this->httpClient->method('getToStream')->willReturnCallback(
            /** @return array<string, mixed> */
            static function (string $url, mixed $sink) use ($bytes): array {
                self::assertIsResource($sink);
                fwrite($sink, $bytes);

                return ['ok' => true, 'status' => 200, 'body' => '', 'error' => null, 'content_type' => ''];
            },
        );

        return $this->installer();
    }

    private function release(string $version = '0.2.0-beta'): Release
    {
        return new Release(
            channel: 'beta',
            version: $version,
            releasedOn: '2026-09-01',
            notesUrl: 'https://example.test/notes',
            files: [],
        );
    }

    private function artifact(string $sha256): ReleaseArtifact
    {
        return new ReleaseArtifact('https://example.test/setup.exe', $sha256, strlen(self::PAYLOAD));
    }

    /**
 * Everything currently in the staging directory, names only.
 *
 * @return list<string>
 */
    private function stagedFiles(): array
    {
        $staging = $this->installer()->stagingDirectory();
        if (!is_dir($staging)) {
            return [];
        }

        $entries = scandir($staging);

        return $entries === false
            ? []
            : array_values(array_diff($entries, ['.', '..']));
    }

    /** Verifies staging refusal without contacting the transport. */
    public function testABlockedStagingDirectoryFailsBeforeTransport(): void
    {
        $installer = $this->installer();
        $directory = $installer->stagingDirectory();
        mkdir(dirname($directory), 0o755, true);
        file_put_contents($directory, 'blocked');
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::never())->method('getToStream');
        $result = (new UpdateInstaller($http, new SpyLogger(), new HostPackageManager(HostDistribution::Debian, 'Debian GNU/Linux 13 (trixie)'), new AdministratorToken(static fn(): ?bool => null)))->download($this->release(), $this->artifact(hash('sha256', self::PAYLOAD)));
        self::assertTrue($result->isFileSystemFailure());
        self::assertSame('blocked', file_get_contents($directory));
    }

    /** Verifies the transfer budget and supplied progress callback. */
    public function testTransportReceivesTheDownloadBudgetAndProgressCallback(): void
    {
        $progress = static function (int $received, int $expected): void {};
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::once())->method('getToStream')->willReturnCallback(
            /** @return array<string, mixed> */
            static function (string $url, mixed $sink, array $headers, array $options) use ($progress): array {
                self::assertSame([], $headers);
                // No time limit for the whole download, which a slow connection makes long, and a
                // minute standing still ends it.
                self::assertArrayNotHasKey('timeout', $options);
                self::assertSame(\App\Config\SettingsRegistry::DOWNLOAD_STALL_SECONDS, $options['stall_seconds']);
                self::assertSame(strlen(self::PAYLOAD) + 1_048_576, $options['max_bytes']);
                self::assertSame($progress, $options['progress']);
                self::assertIsResource($sink);
                fwrite($sink, self::PAYLOAD);
                return ['ok' => true, 'status' => 200, 'body' => '', 'error' => null, 'content_type' => ''];
            },
        );
        $result = (new UpdateInstaller($http, new SpyLogger(), new HostPackageManager(HostDistribution::Debian, 'Debian GNU/Linux 13 (trixie)'), new AdministratorToken(static fn(): ?bool => null)))->download($this->release(), $this->artifact(hash('sha256', self::PAYLOAD)), $progress);
        self::assertTrue($result->isSuccess());
    }

    /** Verifies transport refusal independently of the received hash. */
    public function testATransportRefusalStillFailsWhenThePartialBytesHaveTheExpectedHash(): void
    {
        $this->httpClient->method('getToStream')->willReturnCallback(
            /** @return array<string, mixed> */
            static function (string $url, mixed $sink): array {
                self::assertIsResource($sink);
                fwrite($sink, self::PAYLOAD);
                return ['ok' => false, 'status' => 503, 'body' => '', 'error' => 'transport refused', 'content_type' => ''];
            },
        );
        $result = $this->installer()->download($this->release(), $this->artifact(hash('sha256', self::PAYLOAD)));
        self::assertTrue($result->isCommandFailure());
        self::assertStringContainsString('transport refused', $result->getMessage());
        self::assertSame([], $this->stagedFiles());
    }

    /** Verifies the installer command and pid through a recording process substitute. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheVerifiedInstallerLaunchForwardsItsCommandAndPid(): void
    {
        class_alias(RecordingDetachedProcess::class, \App\Core\Process\DetachedProcess::class);
        RecordingDetachedProcess::$succeeds = true;
        $path = $this->dataRoot . '/verified setup.exe';
        file_put_contents($path, 'fixture');
        putenv(InstallShape::ENV . '=service');
        $logger = new SpyLogger();
        $installer = new UpdateInstaller($this->httpClient, $logger, new HostPackageManager(HostDistribution::Debian, 'Debian GNU/Linux 13 (trixie)'), new AdministratorToken(static fn(): ?bool => null));
        $result = $installer->launch($path);
        self::assertTrue($result->isSuccess());
        self::assertStringContainsString('Launching the installer.', implode("\n", $logger->messagesAt(LogLevel::Notice)));
        self::assertSame([], $logger->messagesAt(LogLevel::Warning));
        self::assertSame(417, $result->getValue());
        $resolved = (string) realpath($path);
        self::assertSame([['command' => '"' . $resolved . '" /VERYSILENT /SUPPRESSMSGBOXES /NORESTART'
            . ' /LOG="' . dirname($resolved) . DIRECTORY_SEPARATOR . 'setup.log"'
            . ' /UPDATEOUTCOME="' . dirname($resolved) . DIRECTORY_SEPARATOR . 'setup-outcome-' . AppVersion::full() . '.txt"', 'logFile' => 'NUL', 'inheritHandles' => false]], RecordingDetachedProcess::$calls);
    }

    /** Setup gets no path through a link, however many lie on the way, because it opens none a standard account made. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheLaunchNamesNoPathThroughALink(): void
    {
        class_alias(RecordingDetachedProcess::class, \App\Core\Process\DetachedProcess::class);
        RecordingDetachedProcess::$succeeds = true;
        mkdir($this->dataRoot . '/real');
        file_put_contents($this->dataRoot . '/real/verified.exe', 'fixture');
        $this->createDirectoryLink('junction', $this->dataRoot . '/real', $this->dataRoot . '/second');
        $this->createDirectoryLink('junction', $this->dataRoot . '/second', $this->dataRoot . '/first');
        putenv(InstallShape::ENV . '=service');

        self::assertTrue($this->installer()->launch($this->dataRoot . '/first/verified.exe')->isSuccess());

        self::assertStringStartsWith('"' . realpath($this->dataRoot . '/real/verified.exe') . '" ', RecordingDetachedProcess::$calls[0]['command']);
        self::assertStringNotContainsString('second', RecordingDetachedProcess::$calls[0]['command']);
    }

    /** A launch clears the outcome an earlier Setup left, so the next one is its own. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testALaunchClearsTheLastOutcome(): void
    {
        class_alias(RecordingDetachedProcess::class, \App\Core\Process\DetachedProcess::class);
        RecordingDetachedProcess::$succeeds = true;
        $path = $this->dataRoot . '/verified.exe';
        file_put_contents($path, 'fixture');
        putenv(InstallShape::ENV . '=service');
        $this->outcome("refused\r\nOld reason.");

        self::assertTrue($this->installer()->launch($path)->isSuccess());
        self::assertSame('', $this->installer()->lastRefusal());
    }

    /**
     * An update that starts clears the outcome an earlier Setup left, so the card never shows that
     * Setup's reason beside an update that failed before any Setup ran.
     */
    public function testAnUpdateThatStartsClearsTheLastOutcome(): void
    {
        $this->outcome("refused\r\nOld reason.");
        $this->httpClient->method('getToStream')->willReturn(
            ['ok' => false, 'status' => 404, 'body' => '', 'error' => null, 'errno' => 0, 'content_type' => ''],
        );

        self::assertTrue($this->installer()->download($this->release(), $this->artifact(hash('sha256', self::PAYLOAD)))->isFailure());
        self::assertSame('', $this->installer()->lastRefusal());
    }

    /** A Setup that stops itself fails the wait with its reason, and the card keeps it. */
    public function testARefusedSetupIsReportedWithItsReason(): void
    {
        $this->outcome("refused\r\nThe data folder is a link.\r\n\r\nRun Setup again once this is fixed.");
        $sentence = 'Setup did not install the update. The data folder is a link. Run Setup again once this is fixed.';

        $result = $this->installer()->awaitOutcome((int) getmypid());

        self::assertTrue($result->isFailure());
        self::assertSame($sentence, $result->getMessage());
        self::assertSame('UpdateInstaller', $result->getCategory());
        self::assertSame($sentence, $this->installer()->lastRefusal());
    }

    /** A Setup that has checked the machine ends the wait at once, with nothing to show. */
    public function testACheckedSetupEndsTheWait(): void
    {
        $this->outcome("checked\r\n");

        self::assertTrue($this->installer()->awaitOutcome((int) getmypid())->isSuccess());
        self::assertSame('', $this->installer()->lastRefusal());
    }

    /** A Setup that ends without a word fails the wait and names its log. */
    public function testASetupThatEndsWithoutAnOutcomeFailsNamingItsLog(): void
    {
        $result = $this->installer()->awaitOutcome(0);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString($this->installer()->stagingDirectory() . DIRECTORY_SEPARATOR . 'setup.log', $result->getMessage());
        self::assertSame('', $this->installer()->lastRefusal());
    }

    /** A refusal an earlier version of the app met is over, since another one runs now. */
    public function testARefusalAnEarlierVersionMetIsOver(): void
    {
        $this->outcome("refused\r\nThe data folder is a link.", '0.0.1-beta');

        self::assertSame('', $this->installer()->lastRefusal());
    }

    private function outcome(string $text, string $version = ''): void
    {
        $directory = $this->installer()->stagingDirectory();
        if (!is_dir($directory)) {
            mkdir($directory, 0o777, true);
        }
        file_put_contents($directory . '/setup-outcome-' . ($version === '' ? AppVersion::full() : $version) . '.txt', $text);
    }

    /** Verifies the installer category on a detached-launch refusal. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testADetachedLaunchFailureKeepsItsFailureCategory(): void
    {
        class_alias(RecordingDetachedProcess::class, \App\Core\Process\DetachedProcess::class);
        $path = $this->dataRoot . '/verified.exe';
        file_put_contents($path, 'fixture');
        putenv(InstallShape::ENV . '=service');
        $result = $this->installer()->launch($path);
        self::assertTrue($result->isCommandFailure());
        self::assertSame('UpdateInstaller', $result->getCategory());
        self::assertCount(1, RecordingDetachedProcess::$calls);
    }

    /**
     * A service on an account that is not an administrator cannot run setup.exe, which needs
     * the Administrators group, so it says so, names the account and hands over the verified file.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAServiceWithoutAdministratorsHandsTheVerifiedFileOver(): void
    {
        class_alias(RecordingDetachedProcess::class, \App\Core\Process\DetachedProcess::class);
        RecordingDetachedProcess::$succeeds = true;
        $path = $this->dataRoot . '/verified setup.exe';
        file_put_contents($path, 'fixture');
        putenv(InstallShape::ENV . '=service');
        putenv('USERNAME=xferf25');

        $installer = $this->installer(false, HostPlatform::Windows);
        $result = $installer->launch($path);

        self::assertTrue($result->isFailure());
        self::assertSame([], RecordingDetachedProcess::$calls, 'Nothing is started that Windows refuses.');
        self::assertSame(
            'This installation runs under the account xferf25, which is not an administrator, so it cannot '
            . 'start an installer that needs administrator rights. The update was downloaded and verified: run '
            . 'it yourself from ' . PathNormalizer::forDisplay($path),
            $result->getMessage(),
        );
    }

    /**
     * Windows gives a service's built-in account the computer's name followed by `$`, which nobody
     * knows as an account, so the hand-off says what kind of account it is and leaves the name out.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAServiceAccountOfWindowsIsNotNamedAfterTheComputer(): void
    {
        putenv(InstallShape::ENV . '=service');
        putenv('USERNAME=WIN11-LAB$');

        self::assertSame(
            'This installation runs as a Windows service under a service account of Windows, which is not an administrator',
            $this->installer(false, HostPlatform::Windows)->handOffReason(),
        );
    }

    /** A token holding Administrators and an unreadable one both leave the launch to run, as before. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAnAdministratorOrUnreadableTokenStartsTheInstaller(): void
    {
        class_alias(RecordingDetachedProcess::class, \App\Core\Process\DetachedProcess::class);
        RecordingDetachedProcess::$succeeds = true;
        $path = $this->dataRoot . '/verified setup.exe';
        file_put_contents($path, 'fixture');
        putenv(InstallShape::ENV . '=service');

        self::assertTrue($this->installer(true)->launch($path)->isSuccess());
        self::assertTrue($this->installer(null)->launch($path)->isSuccess());
        self::assertCount(2, RecordingDetachedProcess::$calls);
        self::assertNull($this->installer(true)->handOffReason());
    }
}

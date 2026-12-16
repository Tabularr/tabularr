<?php

declare(strict_types=1);

namespace Tests\Unit\Updates;

use App\Config\AppDataRoot;
use App\Core\AppVersion;
use App\Core\Http\HttpClient;
use App\Core\Lifecycle\AdministratorToken;
use App\Core\Lifecycle\InstallShape;
use App\Core\Models\LogLevel;
use App\Core\Utils\PathNormalizer;
use App\Tools\Provisioning\HostDistribution;
use App\Tools\Provisioning\HostPackageManager;
use App\Updates\Release;
use App\Updates\ReleaseArtifact;
use App\Updates\UpdateInstaller;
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
        // 45 MB transfer needs a deadline of its own. Both were deletable with the suite
        // green. Kills `UpdateInstaller.php:139:TrueValue` and `:137:ArrayItemRemoval`.
        self::assertTrue($options['follow_location'] ?? false);
        self::assertGreaterThan(0, $options['timeout'] ?? 0);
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
 * The user-session install mode cannot start setup.exe, and says so instead of finding
 * out the hard way.
 *
 * That mode's scheduled task runs unelevated on purpose. An elevated token carries
 * none of the drive mappings the mode exists to reach. And Windows refuses to
 * `CreateProcess` an executable manifested `requireAdministrator` from an unelevated
 * one (ERROR_ELEVATION_REQUIRED, 740). Without this guard the download would succeed,
 * the hash would verify, and the run would end on a bare error number with the
 * verified 45 MB file sitting in a directory nobody had been told about.
 */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheDesktopShapeRefusesToLaunchAndNamesTheVerifiedFile(): void
    {
        class_alias(RecordingDetachedProcess::class, \App\Core\Process\DetachedProcess::class);
        $installerPath = $this->dataRoot . '/Tabularr-9.9.9-setup.exe';
        file_put_contents($installerPath, 'MZ');
        putenv(InstallShape::ENV . '=desktop');

        $result = $this->installer()->launch($installerPath);

        self::assertTrue($result->isFailure());
        // The path, because "run it yourself" is not actionable without it - the staging
        // directory is inside a data root restricted to SYSTEM + Administrators.
        self::assertStringContainsString(PathNormalizer::forDisplay($installerPath), $result->getMessage());
        // And WHY, in the shape's own words, so the user is not left thinking the update
        // failed. The sentence comes from InstallShape::selfDescription(), which is the single
        // owner of it - asserting the phrase here is what keeps the two in step.
        self::assertStringContainsString(
            InstallShape::Desktop->selfDescription(),
            $result->getMessage(),
        );
        self::assertStringContainsString('administrator rights', $result->getMessage());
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

    public function testWindowsIsTheOnlyPlatformThatCanApply(): void
    {
        self::assertSame(
            DIRECTORY_SEPARATOR === '\\',
            $this->installer()->isSupportedOnThisPlatform(),
        );
    }

    /** A Linux install is told how its own host installs the new release. */
    public function testTheRefusalOffWindowsNamesThisHostsPackageManager(): void
    {
        $fedora = new UpdateInstaller($this->httpClient, new SpyLogger(), new HostPackageManager(HostDistribution::Fedora, 'Fedora Linux 44'), new AdministratorToken(static fn(): ?bool => null));
        $container = new UpdateInstaller($this->httpClient, new SpyLogger(), new HostPackageManager(HostDistribution::Container, 'the container image'), new AdministratorToken(static fn(): ?bool => null));

        self::assertSame(
            'Tabularr installs its own updates only on Windows. Download the new .rpm package from ' . AppVersion::DOWNLOAD_URL . ' and install it the way this one was installed.',
            $fedora->unsupportedPlatformFailure()->getMessage(),
        );
        self::assertSame(
            'Tabularr installs its own updates only on Windows. In the folder that holds compose.yaml, run docker compose pull, then docker compose up -d.',
            $container->unsupportedPlatformFailure()->getMessage(),
        );
    }

    // Fixtures

    /** @param ?bool $administrator Whether the token holds Administrators, null when it cannot be read. */
    private function installer(?bool $administrator = null): UpdateInstaller
    {
        return new UpdateInstaller($this->httpClient, new SpyLogger(), new HostPackageManager(HostDistribution::Debian, 'Debian GNU/Linux 13 (trixie)'), new AdministratorToken(static fn(): ?bool => $administrator));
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
                self::assertSame(\App\Config\SettingsRegistry::UPDATE_DOWNLOAD_TIMEOUT_SECONDS, $options['timeout']);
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

        $installer = $this->installer(false);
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
            $this->installer(false)->handOffReason(),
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

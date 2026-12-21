<?php

declare(strict_types=1);

namespace App\Updates;

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use App\Core\AppVersion;
use App\Core\Http\HttpClient;
use App\Core\Lifecycle\AdministratorToken;
use App\Core\Lifecycle\InstallShape;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Net\UrlRedactor;
use App\Core\Platform\HostPlatform;
use App\Core\Process\DetachedProcess;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\ProcessPresence;
use App\Core\ReleaseFile;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ProcessUtils;
use App\Tools\Provisioning\HostPackageManager;

/**
 * Installs a release from inside the app, by the route this installation has, which
 * {@see route()} names.
 *
 * A Windows service runs the release's setup.exe itself, the Windows Desktop shape starts it
 * through Windows' administrator prompt, a Windows service on an account that is not an
 * administrator downloads and checks it and asks the tray icon of a signed-in person to start it
 * ({@see WindowsTrayUpdate}), handing the file over when nobody does, a Linux package asks its
 * root updater ({@see LinuxRootUpdate}), and the Mac app replaces itself with the app in the
 * release's disk image ({@see MacAppUpdate}). A container, the Homebrew server, and a Linux package whose root
 * updater is not installed are told how to install the release themselves, and
 * {@see isSupportedOnThisPlatform()} keeps the button away from them.
 *
 * The verification is what makes this safe. Every route ends with a program that changes the
 * installation, and the only thing between that and an arbitrary file is the SHA-256 from
 * {@see UpdateFeed}, which reads it from a signed manifest. {@see download()} writes to a staging
 * name, hashes it, and only then lets anything else touch the file. A mismatch deletes the file
 * and reports. It is never run, never kept, and never retried on its own. The Linux route
 * downloads nothing here, because its root updater reads the signed feed and checks the file
 * itself and trusts nothing this process hands it but the channel.
 *
 * The program the launch starts first checks whether it may install, and {@see awaitOutcome()}
 * reports what it refused. Then it stops this service, so the process that called this is about
 * to be killed, and the caller must write its terminal job state immediately after this returns.
 * There is no check here that the app came back, because proving a restart needs a process that
 * outlives it. The person reloading the page is the finish signal, as in every other
 * self-updating app of this shape. docs/PACKAGING.md "Updates" describes every route.
 */
/*
 * This class is deliberately not `final`. {@see UpdateService} asks it one question it
 * cannot answer for itself, whether this machine can install its own updates, and that
 * answer is `DIRECTORY_SEPARATOR`, which no test can change. Doubling this class is the
 * only way to exercise the branch where a release exists but this deployment cannot apply
 * it, which is the branch every Debian and Docker install lives in and which a Windows
 * development box can otherwise never reach. `HttpClient`, `Config` and
 * `AppSettingsRepository` are open for the same reason.
 */
class UpdateInstaller
{
    /** The start of the name of the file Setup writes its outcome to, in {@see stagingDirectory()}. */
    private const string OUTCOME_PREFIX = AppDataRoot::UPDATE_OUTCOME_PREFIX;

    /** Setup's own log, in {@see stagingDirectory()}. */
    private const string LOG_FILE = AppDataRoot::UPDATE_SETUP_LOG;

    /** The Mac app update script's log, in {@see stagingDirectory()}. */
    private const string MAC_LOG_FILE = AppDataRoot::UPDATE_MAC_APP_LOG;

    /** Which Mac app update script runs and the release it installs, in {@see stagingDirectory()}, which {@see updateUnderway()} reads. */
    private const string MAC_RUN_FILE = AppDataRoot::UPDATE_MAC_APP_RUN;

    /** How long to wait for Setup's outcome. Its checks take seconds, or a minute over a very large data folder. */
    private const int OUTCOME_WAIT_SECONDS = 900;

    private const int OUTCOME_POLL_MICROSECONDS = 100_000;

    /**
     * How far past the advertised size to allow before abandoning.
     *
     * The hash settles the exact size. This bounds the damage from a URL that turns out to
     * point at something enormous.
     */
    private const int SIZE_TOLERANCE_BYTES = 1_048_576;

    /** @var \Closure(string): (float|false) */
    private readonly \Closure $freeSpace;

    /** @var \Closure(int): ?bool */
    private readonly \Closure $isAlive;

    /** @var \Closure(int): ?string */
    private readonly \Closure $startMarkOf;

    /**
     * @param HostPlatform|null $platform The host this runs on, or null to ask this one.
     * @param ?\Closure(string): (float|false) $freeSpace The free space of a folder's disk, `disk_free_space()` by default.
     * @param ?\Closure(int): ?bool $isAlive Whether a pid runs, {@see ProcessUtils::isAlive()} by default.
     * @param ?\Closure(int): ?string $startMarkOf A pid's start mark, {@see ProcessUtils::startMarkBySpawning()} by default,
     *        which reads it on macOS, where no other probe does.
     */
    public function __construct(
        private readonly HttpClient         $httpClient,
        private readonly LoggerInterface    $logger,
        private readonly HostPackageManager $packageManager,
        private readonly AdministratorToken   $administrator,
        private readonly LinuxRootUpdate    $linuxRoot = new LinuxRootUpdate(),
        private readonly MacAppUpdate       $macApp = new MacAppUpdate(),
        private readonly ?HostPlatform      $platform = null,
        private readonly WindowsTrayUpdate  $tray = new WindowsTrayUpdate(),
        ?\Closure                            $freeSpace = null,
        ?\Closure                            $isAlive = null,
        ?\Closure                            $startMarkOf = null,
    ) {
        $this->freeSpace = $freeSpace ?? static fn(string $folder): float|false => @disk_free_space($folder);
        $this->isAlive = $isAlive ?? ProcessUtils::isAlive(...);
        $this->startMarkOf = $startMarkOf ?? ProcessUtils::startMarkBySpawning(...);
    }

    /** How this installation installs a release when a person chooses Install Update. */
    public function route(): UpdateRoute
    {
        $platform = $this->platform ?? HostPlatform::current();

        return match (true) {
            $platform->isWindows() && $this->handOffReason() !== null      => UpdateRoute::WindowsTray,
            $platform->isWindows() && InstallShape::current()?->runsUnelevated() === true => UpdateRoute::WindowsPrompt,
            $platform->isWindows()                                          => UpdateRoute::WindowsSetup,
            $platform === HostPlatform::Linux && $this->linuxRoot->isInstalled() => UpdateRoute::LinuxPackage,
            $platform === HostPlatform::MacOs && $this->macApp->isInstalled()    => UpdateRoute::MacApp,
            default                                                         => UpdateRoute::None,
        };
    }

    /**
     * Whether the release is in its place already, or on its way there, though this server still
     * runs the old version.
     *
     * Only the Mac app is replaced before its server stops: update-app.sh swaps the app and opens
     * it, and the old server answers until the new one does. A second Install Update, pressed while
     * the first ran, then runs in the old server, which would install the same release again and
     * close the window the first one opened. It starts as soon as the first run reads the script's
     * checked outcome, about 20 seconds before the script swaps the app, so the release the script
     * still installs, {@see updateUnderway()}, counts as installed too. Windows Setup and the Linux
     * package manager stop the server before they replace it, so a run left behind runs in the new
     * server, which is current.
     */
    public function installedAlready(Release $release): bool
    {
        if ($this->route() !== UpdateRoute::MacApp) {
            return false;
        }
        if ($this->updateUnderway() === $release->version) {
            return true;
        }
        $numbers = explode('-', $release->version, 2)[0];

        return substr_count($numbers, '.') === 3 && $this->macApp->appVersion() === $numbers;
    }

    /**
     * The release the Mac app's update script that this server started is installing, while that
     * script runs, or null.
     *
     * The script lives until it has put the new app in its place and opened it, so while it runs
     * the release is on its way, whether or not it has written its outcome yet. A script that ended
     * either put the app in place, which {@see installedAlready()} reads from the app itself, or
     * failed, and then nothing is underway. A script an earlier version of the server started is
     * over, because this server is the version it left, and a pid another process has now is not
     * the script, which the start mark tells.
     */
    public function updateUnderway(): ?string
    {
        if ($this->route() !== UpdateRoute::MacApp) {
            return null;
        }
        $text = @file_get_contents($this->stagingDirectory() . DIRECTORY_SEPARATOR . self::MAC_RUN_FILE);
        $lines = is_string($text) ? explode("\n", $text) : [];
        if (count($lines) < 4 || !ctype_digit($lines[0]) || $lines[2] !== AppVersion::full() || $lines[3] === '') {
            return null;
        }
        $script = new ProcessIdentity((int) $lines[0], $lines[1]);

        return $script->presence($this->isAlive, $this->startMarkOf) === ProcessPresence::Gone ? null : $lines[3];
    }

    /**
     * What Install Update does on this installation, as the sentence the Updates card shows
     * before anyone chooses it, or '' where it does nothing.
     */
    public function installSentence(): string
    {
        $manager = match (true) {
            $this->packageManager->releaseFile() === ReleaseFile::Deb  => 'apt',
            $this->packageManager->releaseFile() === ReleaseFile::Arch => 'pacman',
            $this->packageManager->distribution->usesZypper()          => 'zypper',
            default                                                     => 'dnf',
        };

        return match ($this->route()) {
            UpdateRoute::WindowsSetup => NameMark::fromStars('*Install Update* downloads the installer, checks it against the signed update feed, and runs it.'
                . ' Tabularr stops while the installer runs and starts again on the new version.'),
            UpdateRoute::WindowsPrompt => NameMark::fromStars('*Install Update* downloads the installer and checks it against the signed update feed, and then Windows asks you to allow it.'
                . ' Tabularr stops while the installer runs and starts again on the new version.'),
            UpdateRoute::LinuxPackage => NameMark::fromStars("*Install Update* has Tabularr's updater, which runs as root, check the release against the signed update feed and install it with {$manager}."
                . " Tabularr stops while {$manager} installs it and starts again on the new version."),
            UpdateRoute::MacApp => NameMark::fromStars("*Install Update* downloads the disk image, checks it against the signed update feed and Apple's notarization, and replaces this Tabularr app with the new one."
                . ' Tabularr stops for a moment and starts again on the new version, and a window that was open opens again.'),
            UpdateRoute::WindowsTray => NameMark::fromStars('*Install Update* downloads the installer and checks it against the signed update feed, and then the Tabularr tray icon asks a person signed in to Windows to allow it.'
                . ' Tabularr stops while the installer runs and starts again on the new version. When nobody allows it, you get the checked file to run yourself.'),
            UpdateRoute::None => '',
        };
    }

    /**
     * Asks a Linux package's root updater for the newest release on the channel.
     *
     * @return Result<string|null> The request's token, which {@see awaitRootUpdate()} takes.
     */
    public function requestRootUpdate(string $channel): Result
    {
        return $this->linuxRoot->request($channel);
    }

    /**
     * Waits until the root updater says it checked the release and installs it next, or why it stopped.
     *
     * @return Result<string|null> The version it installs.
     */
    public function awaitRootUpdate(#[\SensitiveParameter] string $token): Result
    {
        return $this->linuxRoot->awaitOutcome($token);
    }

    /**
     * Asks a Linux package's root updater to stop before it installs the release it checked, as the
     * Install Update task does when a task started while the updater downloaded it.
     *
     * @return Result<null>
     */
    public function cancelRootUpdate(#[\SensitiveParameter] string $token): Result
    {
        return $this->linuxRoot->cancel($token);
    }

    /**
     * Asks the Tabularr tray icon of the people signed in to Windows to start the checked Setup,
     * which names the outcome file {@see awaitOutcome()} reads. See {@see WindowsTrayUpdate}.
     *
     * @return Result<string|null> The request's token.
     */
    public function askTheTray(string $version, string $channel, string $feedUrl, string $installerPath): Result
    {
        $this->forgetEarlierOutcomes();

        return $this->tray->request($version, $channel, $feedUrl, $installerPath, $this->outcomePath());
    }

    /**
     * Waits for the tray icons' answers to the request with this token.
     *
     * @return array{started: string, lines: list<string>}
     */
    public function awaitTray(#[\SensitiveParameter] string $token): array
    {
        return $this->tray->await($token);
    }

    /** Takes the request with this token away from the tray icons. */
    public function withdrawTrayRequest(#[\SensitiveParameter] string $token): void
    {
        $this->tray->withdraw($token);
    }

    /**
     * Why this process cannot start an installer that needs administrator rights, as the start
     * of a sentence, or null when it can.
     *
     * A service on an account that is not an administrator holds no elevated token, runs in no
     * person's session, and so has no administrator prompt to show, and Setup started from it
     * exits without installing. The Desktop shape's task is unelevated too, but it runs in the
     * person's own session, where {@see launch()} starts Setup through Windows' administrator
     * prompt. A token that cannot be read leaves the launch to try.
     */
    public function handOffReason(): ?string
    {
        if (!($this->platform ?? HostPlatform::current())->isWindows() || InstallShape::current()?->runsUnelevated() === true) {
            return null;
        }
        if ($this->administrator->isAdministrator() === false) {
            $account = getenv('USERNAME');
            // Windows names a service's built-in account, such as NetworkService, by the
            // computer's name followed by `$`, which nobody knows as an account.
            if (is_string($account) && str_ends_with($account, '$')) {
                return 'This installation runs as a Windows service under a service account of Windows, which is not an administrator';
            }

            return 'This installation runs under '
                . (is_string($account) && $account !== '' ? 'the account ' . $account . ', which is' : 'an account that is')
                . ' not an administrator';
        }

        return null;
    }

    /** Whether this installation can install an update from inside the app, by any {@see route()}. */
    public function isSupportedOnThisPlatform(): bool
    {
        return $this->route() !== UpdateRoute::None;
    }

    /**
     * Where a downloaded installer is staged, under the data root so an uninstall sweeps it.
     *
     * A hand-off tells a person to run the file from here, so a Windows path is spelled with
     * `\` alone, because a command prompt reads a `/` inside one as the start of an option.
     */
    public function stagingDirectory(): string
    {
        return PathNormalizer::forDisplay(AppDataRoot::runtimeDir() . DIRECTORY_SEPARATOR . AppDataRoot::UPDATES_FOLDER);
    }

    /**
     * Download and verify the artifact, returning the path to the checked file.
     *
     * @param null|callable(int, int): void $onProgress `(bytesReceived, bytesExpected)`
     * @return Result<string|null>
     */
    public function download(Release $release, ReleaseArtifact $artifact, ?callable $onProgress = null): Result
    {
        // The root updater downloads and checks its own copy, so nothing here may stand in for it.
        if ($this->route() === UpdateRoute::LinuxPackage) {
            return Result::invalidArgumentFailure('A Linux package downloads its update through its root updater.')->withCategory(LogCategory::forClass(self::class));
        }
        $directory = $this->stagingDirectory();
        if (!is_dir($directory) && !@mkdir($directory, 0o755, true) && !is_dir($directory)) {
            return Result::fileSystemFailure(
                'Could not create the update staging folder at ' . LogText::path($directory),
            )->withCategory(LogCategory::forClass(self::class));
        }

        // Named for the release, so a directory left behind explains itself, and sanitized
        // because the version arrives from the feed and lands in a path.
        $safeVersion = (string) preg_replace('/[^A-Za-z0-9._-]/', '_', $release->version);
        $target = $directory . DIRECTORY_SEPARATOR . AppDataRoot::UPDATE_DOWNLOAD_PREFIX . $safeVersion
            . ($this->route() === UpdateRoute::MacApp ? '.dmg' : '-setup.exe');
        $partial = $target . '.part';

        // A previous attempt's leftovers. They are removed rather than resumed, because a
        // partial file of unknown provenance is what the hash check exists to refuse, and
        // resuming would mean trusting bytes nothing verified.
        @unlink($partial);
        @unlink($target);
        // An earlier Setup's reason is about an update that is over once this one starts, and the
        // card would show it beside a download that failed before any Setup ran.
        $this->forgetEarlierOutcomes();

        $handle = @fopen($partial, 'wb');
        if ($handle === false) {
            return Result::fileSystemFailure('Could not open ' . $partial . ' for writing.')->withCategory(LogCategory::forClass(self::class));
        }

        $this->logger->verbose('downloading ' . UrlRedactor::redact($artifact->url), LogCategory::forClass(self::class));

        $response = $this->httpClient->getToStream($artifact->url, $handle, [], [
            // No time limit as a whole, because a slow connection makes the download long and it
            // still moves, and a minute standing still ends it.
            'stall_seconds'   => SettingsRegistry::DOWNLOAD_STALL_SECONDS,
            'follow_location' => true,
            // Verified regardless of the Settings, Security relaxation, and pinned to HTTPS
            // for every redirect hop. A release asset URL that bounces to plain HTTP is not
            // a download this may make. See HttpClient::applyTransportSecurity().
            'secure_transport' => true,
            'max_bytes'       => $artifact->bytes + self::SIZE_TOLERANCE_BYTES,
            'progress'        => $onProgress,
        ]);
        fclose($handle);

        if (!$response['ok']) {
            $fullDisk = ($response['errno'] ?? CURLE_OK) === CURLE_WRITE_ERROR ? $this->fullDiskSentence($directory, $artifact->bytes, (int) @filesize($partial)) : null;
            @unlink($partial);
            if ($fullDisk !== null) {
                return Result::fileSystemFailure($fullDisk)->withCategory(LogCategory::forClass(self::class));
            }
            if (($response['errno'] ?? CURLE_OK) === CURLE_OPERATION_TIMEDOUT && $response['status'] > 0) {
                return Result::commandFailure(
                    'The download of ' . AppVersion::NAME . ' ' . $release->version . ' stood still for a minute, so it was stopped and nothing was installed. '
                    . NameMark::fromStars('Check the connection of this computer to the internet, and then choose *Install Update* again.'),
                )->withCategory(LogCategory::forClass(self::class));
            }
            // The transport follows a redirect to HTTPS alone, and cURL's text for the refusal
            // names a protocol and a redirect, which says nothing to the person reading the card.
            if (($response['errno'] ?? CURLE_OK) === CURLE_UNSUPPORTED_PROTOCOL) {
                return Result::commandFailure(sprintf(
                    'Downloading %s failed, because the download was sent on to an address that is not HTTPS, and %s follows no such address.',
                    UrlRedactor::redact($artifact->url),
                    AppVersion::NAME,
                ))->withCategory(LogCategory::forClass(self::class));
            }
            $detail = $response['error'] ?? ('HTTP ' . $response['status']);

            return Result::commandFailure(sprintf(
                'Downloading %s failed: %s',
                UrlRedactor::redact($artifact->url),
                $detail,
            ))->withCategory(LogCategory::forClass(self::class));
        }

        // Hashed under the .part name and renamed only once it passes. A file that failed
        // verification must never exist under a name anything would run.
        $actual = @hash_file('sha256', $partial);
        if ($actual === false) {
            @unlink($partial);

            return Result::fileSystemFailure('Could not hash the downloaded installer.')->withCategory(LogCategory::forClass(self::class));
        }

        if (!hash_equals($artifact->sha256, strtolower($actual))) {
            @unlink($partial);

            return Result::unexpectedValueFailure(sprintf(
                'The downloaded installer for %s does not match the hash the update '
                . 'feed published (expected %s, got %s). It was deleted and nothing was run.',
                $release->version,
                $artifact->sha256,
                strtolower($actual),
            ))->withCategory(LogCategory::forClass(self::class));
        }

        if (!@rename($partial, $target)) {
            @unlink($partial);

            return Result::fileSystemFailure('Could not move the verified installer into ' . $target)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithString(
            $target,
            'Downloaded and verified ' . $release->version . '.',
            LogLevel::Verbose,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Why a download that could not be written failed, in the words `deploy/macos/update-app.sh` has
     * for a full disk, or null when the disk has room and the cause is another one.
     *
     * @param int $written What the download had written, which is free again once it is deleted.
     */
    private function fullDiskSentence(string $directory, int $needed, int $written): ?string
    {
        $free = ($this->freeSpace)($directory);
        if ($free === false || $free + $written >= $needed) {
            return null;
        }
        $size = new ByteFormatter();

        return sprintf(
            'There is not enough free space in %s for the update, so nothing was installed. It needs %s, and %s is free. Free up some space, and then install the update again.',
            LogText::path($directory),
            $size->formatStaged($needed),
            $size->formatStaged((int) $free + $written),
        );
    }

    /**
     * Start the verified installer, detached, and return its pid.
     *
     * It passes `/VERYSILENT` because there is nobody at the keyboard. This runs as a
     * service in session 0, where a wizard is invisible and blocks forever. It passes
     * `/NORESTART` because a reboot is never this app's decision to make on someone's
     * server.
     *
     * Elevation needs no ceremony on LocalSystem or an administrator's account, whose child is
     * already privileged, and there is no UAC prompt in session 0 to satisfy.
     *
     * Any other process cannot do this at all. The user-session mode's scheduled task runs
     * unelevated on purpose, because an elevated token does not carry the drive mappings
     * the mode exists to reach, and a service on a scoped share account has no elevated
     * token. Setup started from such a service asks for elevation that session 0 cannot
     * grant and exits without installing, while its start succeeds, so a launch would report
     * an update that never happens. The download and its hash check still happen, and this
     * step stops and hands the user the verified file instead. See {@see handOffReason()}.
     *
     * `/UPDATEOUTCOME=` names the file Setup writes its refusal to, which
     * {@see awaitOutcome()} reads, and `/LOG=` one for its own log. Every path is resolved
     * first, because Setup opens no path through a link a standard account made, and a data
     * folder that leads through one is a refusal it must still be able to report.
     *
     * It detaches through {@see DetachedProcess}, which is not a style preference. `exec()`
     * on Windows waits for EOF on the child's stdout pipe, so a fire-and-forget launch
     * would hold this process until setup.exe finished, meaning until setup.exe killed it. It
     * gives setup.exe none of this process's handles. The service's output pipe among them
     * would keep the stopped service's supervisor alive for as long as Setup runs, and Setup
     * could neither replace that program nor start the service again.
     *
     * @return Result<int|null> the pid
     */
    public function launch(string $installerPath, string $version = ''): Result
    {
        if (!is_file($installerPath)) {
            return Result::fileNotFoundFailure('The verified installer is gone: ' . LogText::path($installerPath))->withCategory(LogCategory::forClass(self::class));
        }

        // Only a positive answer refuses. An install that advertises nothing and a token that
        // cannot be read keep the behavior they have.
        $reason = $this->handOffReason();
        if ($reason !== null) {
            return Result::invalidArgumentFailure(
                $reason . ', so it cannot start an installer that needs administrator rights. '
                . 'The update was downloaded and verified: run it yourself from ' . LogText::path($installerPath),
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $this->forgetEarlierOutcomes();
        if ($this->route() === UpdateRoute::MacApp) {
            return $this->launchOnMac($installerPath, $version);
        }
        $program = self::resolved($installerPath);
        $directory = dirname($program) . DIRECTORY_SEPARATOR;
        $log = $directory . self::LOG_FILE;
        $outcome = $directory . basename($this->outcomePath());
        // The Desktop shape's server runs in the person's session with no elevated token, so
        // start-update.ps1 asks Windows for its administrator prompt and starts Setup with the same
        // arguments once the person answers Yes, or writes the refusal when they answer No.
        $command = InstallShape::current()?->runsUnelevated() === true
            ? 'powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File "'
                . AppDataRoot::programRoot() . DIRECTORY_SEPARATOR . 'deploy' . DIRECTORY_SEPARATOR . 'windows' . DIRECTORY_SEPARATOR . 'start-update.ps1"'
                . ' -Setup "' . $program . '" -Log "' . $log . '" -Outcome "' . $outcome . '"'
            : '"' . $program . '" /VERYSILENT /SUPPRESSMSGBOXES /NORESTART /LOG="' . $log . '" /UPDATEOUTCOME="' . $outcome . '"';

        $this->logger->notice(
            'Launching the installer. This service is about to be stopped and '
            . 'replaced by it.',
            LogCategory::forClass(self::class),
        );

        $spawn = DetachedProcess::spawnWindowsReturningPid($command, 'NUL', inheritHandles: false);
        if ($spawn->isFailure()) {
            return Result::commandFailure($spawn->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        return $spawn;
    }

    /**
     * Starts `deploy/macos/update-app.sh` on the checked disk image, in a session of its own,
     * because the app it replaces stops this server.
     *
     * @return Result<int|null> the pid
     */
    private function launchOnMac(string $image, string $version): Result
    {
        $command = ProcessUtils::detachedShellCommandUnder(
            $this->macApp->command($image, $version, $this->outcomePath()),
            $this->stagingDirectory() . DIRECTORY_SEPARATOR . self::MAC_LOG_FILE,
            MacAppUpdate::SHELL,
            HostPlatform::MacOs,
            ownSession: true,
        );
        $this->logger->notice('Starting the update script of the Mac app. This server is about to be stopped and replaced.', LogCategory::forClass(self::class));

        $spawn = DetachedProcess::spawnPosix($command);
        if ($spawn->isFailure()) {
            return Result::commandFailure($spawn->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        // Best effort: without the record, a second Install Update finds the release only once
        // the script has put the app in its place.
        $script = ProcessIdentity::of((int) $spawn->getValue(), $this->startMarkOf);
        @file_put_contents(
            $this->stagingDirectory() . DIRECTORY_SEPARATOR . self::MAC_RUN_FILE,
            implode("\n", [$script->pid, $script->startMark, AppVersion::full(), $version]) . "\n",
            LOCK_EX,
        );

        return $spawn;
    }

    /**
     * Waits until the Setup {@see launch()} started says it stops the app next, or that it
     * stops itself, and fails with its reason in the second case.
     *
     * Setup writes its outcome before it stops anything, so this returns while the process
     * still has time to record it. A Setup that ends without one fails too, naming its log.
     * One that says nothing for {@see OUTCOME_WAIT_SECONDS} is left to run.
     *
     * @return Result<null>
     */
    public function awaitOutcome(?int $pid): Result
    {
        $deadline = hrtime(true) + self::OUTCOME_WAIT_SECONDS * 1_000_000_000;
        do {
            // Asked before the file is read, so an outcome written as Setup ended is seen. A Setup
            // a tray icon started is no process of this one, so only its outcome is read.
            $alive = $pid === null || ProcessUtils::isAlive($pid);
            $outcome = $this->readOutcome();
            if ($outcome !== null && $outcome->refused) {
                return Result::commandFailure($this->refusalSentence($outcome->reason), LogLevel::Warning)
                    ->withCategory(LogCategory::forClass(self::class));
            }
            if ($outcome !== null) {
                return Result::success('Setup found nothing to refuse.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
            if (!$alive) {
                return Result::commandFailure(
                    ($this->route() === UpdateRoute::MacApp ? 'The update script of the Mac app' : 'Setup') . ' ended without installing the update and gave no reason. Its log is '
                    . LogText::path($this->stagingDirectory() . '/' . ($this->route() === UpdateRoute::MacApp ? self::MAC_LOG_FILE : self::LOG_FILE)),
                    LogLevel::Warning,
                )->withCategory(LogCategory::forClass(self::class));
            }
            usleep(self::OUTCOME_POLL_MICROSECONDS);
        } while (hrtime(true) < $deadline);

        return Result::success('Setup is still running.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Why the last Setup this version of the app started did not install its release, or ''.
     * The outcome's name carries this version, so a refusal is over once another one runs.
     */
    public function lastRefusal(): string
    {
        if ($this->route() === UpdateRoute::LinuxPackage) {
            return $this->linuxRoot->lastRefusal();
        }
        $outcome = $this->readOutcome();

        return $outcome !== null && $outcome->refused ? $this->refusalSentence($outcome->reason) : '';
    }

    /**
     * A path with no link in it. On Windows `realpath()` resolves one junction a call, so a
     * path through a junction to a junction takes one call for each.
     */
    private static function resolved(string $path): string
    {
        for ($hop = 0; $hop < 63; $hop++) {
            $next = realpath($path);
            if ($next === false || $next === $path) {
                break;
            }
            $path = $next;
        }

        return $path;
    }

    private function refusalSentence(string $reason): string
    {
        $sentence = $this->route() === UpdateRoute::MacApp ? 'The update script of the Mac app did not install the update.' : 'Setup did not install the update.';

        return $reason === '' ? $sentence : $sentence . ' ' . $reason;
    }

    /** Removes every outcome file an earlier Setup wrote, whichever version started it. */
    private function forgetEarlierOutcomes(): void
    {
        foreach (glob($this->stagingDirectory() . DIRECTORY_SEPARATOR . self::OUTCOME_PREFIX . '*') ?: [] as $earlier) {
            @unlink($earlier);
        }
    }

    private function readOutcome(): ?UpdateOutcome
    {
        $path = $this->outcomePath();
        $text = is_file($path) ? @file_get_contents($path) : false;

        return $text === false ? null : UpdateOutcome::parse($text);
    }

    private function outcomePath(): string
    {
        return $this->stagingDirectory() . DIRECTORY_SEPARATOR . self::OUTCOME_PREFIX
            . preg_replace('/[^A-Za-z0-9._-]/', '_', AppVersion::full()) . '.txt';
    }

    /**
     * Delete staged installers other than the one named.
     *
     * It is called after a successful launch, so a machine that has updated several times
     * is not carrying a stack of 45 MB executables in its data root. It is best-effort and
     * says nothing, because this process has seconds to live and failing an update over
     * housekeeping would be absurd.
     *
     * The `.part` files are swept too, and they are the ones that accumulate. A download
     * killed by a reboot or a lost connection leaves one behind, {@see download()} removes
     * only the leftovers of the version it is currently fetching, and a `*.exe` sweep never
     * matches a name ending `.exe.part`. Without this, the abandoned 40 MB of a superseded
     * release would sit in the data root permanently.
     */
    public function pruneStaging(string $keep = ''): void
    {
        $directory = $this->stagingDirectory() . DIRECTORY_SEPARATOR;
        // Compared by name rather than by whole path. Everything here is in one directory,
        // so the name is the whole identity, while the two paths being compared are
        // assembled by different code and only happen to agree on separators.
        // `C:\x/updates\f.exe` and `C:\x/updates/f.exe` are the same file and different
        // strings, and comparing paths deletes the file this was told to keep the first time
        // a caller builds one with a forward slash.
        $keepName = $keep === '' ? '' : basename($keep);

        foreach (['*.exe', '*.dmg', '*.part'] as $pattern) {
            foreach (glob($directory . $pattern) ?: [] as $file) {
                if ($keepName !== '' && basename($file) === $keepName) {
                    continue;
                }

                @unlink($file);
            }
        }
    }

    /** @return Result<null> */
    public function unsupportedPlatformFailure(): Result
    {
        return Result::invalidArgumentFailure(
            'This installation cannot install its own updates. '
            . $this->packageManager->appUpdate()->sentence() . '.',
            LogLevel::Warning,
        )->withCategory(LogCategory::forClass(self::class));
    }
}

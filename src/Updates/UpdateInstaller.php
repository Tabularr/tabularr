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
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ProcessUtils;
use App\Tools\Provisioning\HostPackageManager;

/**
 * Fetches a release's setup.exe, proves it is the right file, and hands it to Windows.
 *
 * The verification is what makes this safe. It ends with an elevated, unattended installer
 * running on the user's machine, and the only thing between that and an arbitrary
 * executable is the SHA-256 from {@see UpdateFeed}, which reads it from a signed manifest. It
 * downloads to a staging name, hashes it, and only then lets anything else touch the file. A mismatch deletes the
 * file and reports. It is never run, never kept and never retried on its own.
 *
 * It runs on Windows alone, and specifically on the service install. A Linux package updates
 * through its package manager, from the repository the user added or from a downloaded file,
 * and a Docker install by pulling an image. A Windows installer would be wrong on both, so
 * {@see isSupportedOnThisPlatform()} gates the button rather than letting it fail with a
 * message. Those installs are still told a new version exists. See
 * {@see UpdateStatus::$canApply}.
 *
 * Windows has two install shapes and only one of them can finish this. The user-session
 * mode, which runs when the user logs in, is unelevated by design and cannot start setup.exe
 * at all, and neither can a service on an account that is not an administrator.
 * {@see handOffReason()} names both, and {@see launch()} refuses there and hands over the
 * verified file. The download half is identical in all of them.
 *
 * The spawned setup.exe first checks whether it may install, and {@see awaitOutcome()} reports
 * what it refused. Then it stops this service, because its `PrepareToInstall` stops the service
 * before replacing files, so the process that called this is about to be killed. Two
 * consequences shape the code below.
 *
 * The caller must write its terminal job state immediately after this returns. An orphaned
 * `running` row is the failure mode, and nothing later can clean it up because there is no
 * later.
 *
 * There is no post-restart verification here and there cannot be. Proving the app came back
 * requires a process that outlives the restart, and the only thing in that position is the
 * supervisor. The user reloading the page is the finish signal, as in every other
 * self-updating app of this shape.
 *
 * One limitation is accepted rather than fixed: the tray icon does not come back. setup.exe
 * stops it before replacing files, and the silent path never restarts it, because the
 * finish-page entry carries `skipifsilent`. A service running as LocalSystem cannot reach
 * into a user's interactive session to relaunch it, so the icon is gone until the next
 * sign-in. See docs/PACKAGING.md "Updates".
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
    private const string OUTCOME_PREFIX = 'setup-outcome-';

    /** Setup's own log, in {@see stagingDirectory()}. */
    private const string LOG_FILE = 'setup.log';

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

    public function __construct(
        private readonly HttpClient         $httpClient,
        private readonly LoggerInterface    $logger,
        private readonly HostPackageManager $packageManager,
        private readonly AdministratorToken   $administrator,
    ) {}

    /**
     * Why this process cannot start an installer that needs administrator rights, as the start
     * of a sentence, or null when it can.
     *
     * The Desktop shape's task is unelevated by design. A service on an account that is not an
     * administrator holds no elevated token, and Setup started from it exits without
     * installing, so the service shape alone does not say whether the launch can work. A
     * token that cannot be read leaves the launch to try.
     */
    public function handOffReason(): ?string
    {
        $shape = InstallShape::current();
        if ($shape !== null && $shape->runsUnelevated()) {
            return 'This installation ' . $shape->selfDescription() . ', which is deliberately not elevated';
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

    /**
     * Whether this machine can install an update from inside the app.
     *
     * Windows is the whole test. The setup.exe path is the only self-update this app has,
     * and a Linux install's updates come from its package manager.
     */
    public function isSupportedOnThisPlatform(): bool
    {
        return HostPlatform::current()->isWindows();
    }

    /**
     * Where a downloaded installer is staged, under the data root so an uninstall sweeps it.
     *
     * A hand-off tells a person to run the file from here, so a Windows path is spelled with
     * `\` alone, because a command prompt reads a `/` inside one as the start of an option.
     */
    public function stagingDirectory(): string
    {
        return PathNormalizer::forDisplay(AppDataRoot::runtimeDir() . DIRECTORY_SEPARATOR . 'updates');
    }

    /**
     * Download and verify the artifact, returning the path to the checked file.
     *
     * @param null|callable(int, int): void $onProgress `(bytesReceived, bytesExpected)`
     * @return Result<string|null>
     */
    public function download(Release $release, ReleaseArtifact $artifact, ?callable $onProgress = null): Result
    {
        $directory = $this->stagingDirectory();
        if (!is_dir($directory) && !@mkdir($directory, 0o755, true) && !is_dir($directory)) {
            return Result::fileSystemFailure(
                'Could not create the update staging folder at ' . LogText::path($directory),
            )->withCategory(LogCategory::forClass(self::class));
        }

        // Named for the release, so a directory left behind explains itself, and sanitized
        // because the version arrives from the feed and lands in a path.
        $safeVersion = (string) preg_replace('/[^A-Za-z0-9._-]/', '_', $release->version);
        $target = $directory . DIRECTORY_SEPARATOR . 'Tabularr-' . $safeVersion . '-setup.exe';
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
            'timeout'         => SettingsRegistry::UPDATE_DOWNLOAD_TIMEOUT_SECONDS,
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
            @unlink($partial);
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
    public function launch(string $installerPath): Result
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
        $program = self::resolved($installerPath);
        $directory = dirname($program) . DIRECTORY_SEPARATOR;
        $command = '"' . $program . '" /VERYSILENT /SUPPRESSMSGBOXES /NORESTART'
            . ' /LOG="' . $directory . self::LOG_FILE . '"'
            . ' /UPDATEOUTCOME="' . $directory . basename($this->outcomePath()) . '"';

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
     * Waits until the Setup {@see launch()} started says it stops the app next, or that it
     * stops itself, and fails with its reason in the second case.
     *
     * Setup writes its outcome before it stops anything, so this returns while the process
     * still has time to record it. A Setup that ends without one fails too, naming its log.
     * One that says nothing for {@see OUTCOME_WAIT_SECONDS} is left to run.
     *
     * @return Result<null>
     */
    public function awaitOutcome(int $pid): Result
    {
        $deadline = hrtime(true) + self::OUTCOME_WAIT_SECONDS * 1_000_000_000;
        do {
            // Asked before the file is read, so an outcome written as Setup ended is seen.
            $alive = ProcessUtils::isAlive($pid);
            $outcome = $this->readOutcome();
            if ($outcome !== null && $outcome->refused) {
                return Result::commandFailure(self::refusalSentence($outcome->reason), LogLevel::Warning)
                    ->withCategory(LogCategory::forClass(self::class));
            }
            if ($outcome !== null) {
                return Result::success('Setup found nothing to refuse.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
            if (!$alive) {
                return Result::commandFailure(
                    'Setup ended without installing the update and gave no reason. Its log is '
                    . LogText::path($this->stagingDirectory() . '/' . self::LOG_FILE),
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
        $outcome = $this->readOutcome();
        return $outcome !== null && $outcome->refused ? self::refusalSentence($outcome->reason) : '';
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

    private static function refusalSentence(string $reason): string
    {
        return $reason === '' ? 'Setup did not install the update.' : 'Setup did not install the update. ' . $reason;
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

        foreach (['*.exe', '*.part'] as $pattern) {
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
            'Tabularr installs its own updates only on Windows. '
            . $this->packageManager->appUpdate()->sentence() . '.',
            LogLevel::Warning,
        )->withCategory(LogCategory::forClass(self::class));
    }
}

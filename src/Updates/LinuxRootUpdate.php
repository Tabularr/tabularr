<?php

declare(strict_types=1);

namespace App\Updates;

use App\Config\AppDataRoot;
use App\Core\AppVersion;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\SystemMonotonicClock;

/**
 * Asks the root updater of a Linux package for an update, and reads its answer.
 *
 * The .deb, the .rpm, and the Arch package install `deploy/tabularr-update.php` with a path unit,
 * `tabularr-update.path`, that starts it as root when {@see REQUEST} appears. The service account
 * may write that file, in the runtime folder its own unit owns, and nothing more: the updater reads
 * the signed feed itself, installs only the newest signed release newer than the installed one, and
 * runs the package manager, so this process never gains a right to change the program.
 *
 * The request names the channel and a random token. The updater writes how far it came into
 * {@see OUTCOMES}, a folder only root can write, under the installed version's name, and carries the
 * token back, so an answer to an earlier request is never read as this one's. `checked` means the
 * release passed every check and the package manager runs next, which stops this service. Until
 * then the app may still ask the updater to stop, with {@see cancel()}, which writes the token into
 * {@see STOP} beside the request.
 *
 * The token of the last request is kept in the data root, so Last Update on the Updates card shows
 * only the answer to this installation's own Install Update, and never a run that root or a person
 * started outside the card.
 *
 * docs/PACKAGING.md "Updates" and docs/SECURITY.md "The root updater" describe both halves.
 */
final readonly class LinuxRootUpdate
{
    public const string REQUEST = '/run/tabularr/update-request';

    /** The name of the file beside {@see REQUEST} that asks the updater to stop before it installs. */
    public const string STOP = 'update-stop';

    public const string OUTCOMES = '/run/tabularr-update';

    /** The path unit the packages install, whose presence says this install can ask. */
    public const string WATCH = '/usr/lib/systemd/system/tabularr-update.path';

    /** How long the updater has to write `started`. systemd starts it at once, so this is generous. */
    private const int START_WAIT_SECONDS = 60;

    /**
     * How long the updater may say nothing after `started`. Its download has no time limit as a
     * whole, because a slow connection makes it long, so the wait has none either while the
     * updater says `started` again with the time, which it does every 15 seconds while it downloads. Reading the
     * signed feed and asking the package manager which versions the repository offers come before
     * that and say nothing, and a refresh of the repository's lists over a slow connection takes
     * minutes.
     */
    private const int QUIET_SECONDS = 600;

    private const int POLL_MICROSECONDS = 250_000;

    /**
     * @param bool|null $linux Whether this is Linux, or null to ask this host.
     * @param string|null $ownRequest The file that keeps the token of this installation's last request, or null for the one under the data root.
     * @param (\Closure(int): void)|null $pause Waits this many microseconds between two looks at the updater's answer, or null to sleep.
     */
    public function __construct(
        private string $request = self::REQUEST,
        private string $outcomes = self::OUTCOMES,
        private string $watch = self::WATCH,
        private ?bool $linux = null,
        private int $startWaitSeconds = self::START_WAIT_SECONDS,
        private ?string $ownRequest = null,
        private int $quietSeconds = self::QUIET_SECONDS,
        private MonotonicClock $clock = new SystemMonotonicClock(),
        private ?\Closure $pause = null,
    ) {}

    /** Whether this is a Linux package with the root updater's watch installed. */
    public function isInstalled(): bool
    {
        return ($this->linux ?? HostPlatform::current() === HostPlatform::Linux) && is_file($this->watch);
    }

    /**
     * Writes the request, under another name first so the updater never reads half of it.
     *
     * @return Result<string|null> The request's token, which {@see awaitOutcome()} takes.
     */
    public function request(string $channel): Result
    {
        $folder = dirname($this->request);
        $token = bin2hex(random_bytes(16));
        $written = is_dir($folder)
            && $this->remember($token)
            && @file_put_contents($this->request . '.new', $channel . "\n" . $token . "\n") !== false
            && @rename($this->request . '.new', $this->request);
        if (!$written) {
            @unlink($this->request . '.new');

            return Result::fileSystemFailure(
                'Tabularr could not write its update request to ' . LogText::path($folder) . ', so the updater could not be asked.'
                . NameMark::fromStars(' Restart Tabularr and choose *Install Update* again.'),
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithString($token, 'Asked the updater for the newest release on the ' . $channel . ' channel.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Waits until the updater says it checked the release, or why it stopped.
     *
     * @param string $token The token {@see request()} returned.
     * @return Result<string|null> The version it installs next.
     */
    public function awaitOutcome(#[\SensitiveParameter] string $token): Result
    {
        $started = false;
        $saidAt = null;
        $deadline = $this->clock->now() + $this->startWaitSeconds;
        do {
            $outcome = $this->outcome();
            if ($outcome !== null && $token !== '' && $outcome['token'] === $token) {
                if ($outcome['state'] === 'checked' || $outcome['state'] === 'installed') {
                    return Result::successWithString($outcome['detail'], 'The updater checked ' . $outcome['detail'] . '.', LogLevel::Debug)
                        ->withCategory(LogCategory::forClass(self::class));
                }
                if ($outcome['state'] === 'refused' || $outcome['state'] === 'failed') {
                    return Result::commandFailure($outcome['detail'], LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
                }
                // Each `started` the updater writes while it downloads names the time it wrote it.
                $said = $outcome['detail'];
                if (!$started || $said !== $saidAt) {
                    $started = true;
                    $saidAt = $said;
                    $deadline = $this->clock->now() + $this->quietSeconds;
                }
            }
            if ($this->clock->now() >= $deadline) {
                break;
            }
            ($this->pause ?? usleep(...))(self::POLL_MICROSECONDS);
        } while (true);

        return Result::commandFailure($started
            ? 'Tabularr\'s updater has said nothing for ' . intdiv($this->quietSeconds, 60) . ' minutes while it downloaded and checked the update, so Tabularr stopped waiting for it.'
                . ' What it last did is in its log, which journalctl -u tabularr-update shows.'
            : 'Tabularr\'s updater did not start within ' . $this->startWaitSeconds . ' seconds, so nothing was installed. Its watch may be turned off,'
                . ' which sudo systemctl enable --now tabularr-update.path turns on.', LogLevel::Warning)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Asks the updater to stop before it installs the release of the request with this token,
     * which it reads in the seconds after it says `checked`.
     *
     * @return Result<null>
     */
    public function cancel(#[\SensitiveParameter] string $token): Result
    {
        $stop = dirname($this->request) . '/' . self::STOP;
        $written = @file_put_contents($stop . '.new', $token . "\n") !== false && @rename($stop . '.new', $stop);

        return $written
            ? Result::success('Asked the updater to stop before it installs.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))
            : Result::fileSystemFailure('Tabularr could not ask its updater to stop, in ' . LogText::path($stop) . '.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Why the last update this installation's own Install Update asked for did not install, or ''.
     * An answer that carries no token or another one is a run the card did not start.
     */
    public function lastRefusal(): string
    {
        $outcome = $this->outcome();
        $own = $this->ownToken();

        return $outcome !== null && $own !== '' && hash_equals($own, $outcome['token']) && in_array($outcome['state'], ['refused', 'failed'], true)
            ? 'The updater did not install the update. ' . $outcome['detail']
            : '';
    }

    /** Keeps the request's token, so {@see lastRefusal()} knows the answer to it. */
    private function remember(#[\SensitiveParameter] string $token): bool
    {
        $file = $this->ownRequestFile();
        $folder = dirname($file);

        return (is_dir($folder) || @mkdir($folder, 0o750, true) || is_dir($folder))
            && @file_put_contents($file . '.new', $token . "\n") !== false
            && @rename($file . '.new', $file);
    }

    private function ownToken(): string
    {
        $file = $this->ownRequestFile();
        $text = is_file($file) ? @file_get_contents($file, length: 64) : false;

        return $text === false ? '' : trim($text);
    }

    private function ownRequestFile(): string
    {
        return $this->ownRequest ?? AppDataRoot::runtimeDir() . DIRECTORY_SEPARATOR . AppDataRoot::UPDATES_FOLDER . DIRECTORY_SEPARATOR . AppDataRoot::ROOT_UPDATE_REQUEST;
    }

    /** @return array{state: string, detail: string, token: string}|null */
    private function outcome(): ?array
    {
        $file = $this->outcomes . '/outcome-' . preg_replace('/[^A-Za-z0-9._-]/', '_', AppVersion::full()) . '.txt';
        clearstatcache(true, $file);
        $text = is_file($file) ? @file_get_contents($file) : false;
        if ($text === false) {
            return null;
        }
        [$state, $detail, $token] = array_pad(array_map(trim(...), explode("\n", $text, 4)), 3, '');

        return ['state' => $state, 'detail' => $detail, 'token' => $token];
    }
}

<?php

declare(strict_types=1);

namespace App\Updates;

use App\Core\AppVersion;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\ReleaseFile;
use App\Core\Utils\ResultHandler;
use App\Notifications\NotificationEvent;
use App\Notifications\NotificationOutbox;
use App\Tools\Provisioning\HostPackageManager;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Answers the two questions the rest of the app asks about updates: what is known, and go
 * find out.
 *
 * Reading and checking are strictly separate. {@see status()} never touches the network. It
 * reads what the last check persisted, which lets Settings, Status render in a request with
 * no outbound HTTP call in front of the page, and with no check running on every page load,
 * which is slow and hammers someone's release host.
 *
 * {@see check()} does the fetching and belongs to a task. The scheduled
 * Check for Updates and the Check Now button both run it, and neither is on a request
 * path.
 *
 * Nothing opens over a page to announce a release. The finding is a line on the status page,
 * a mark beside the version in the settings sidebar, and a reminder in the top bar's health
 * badge, which {@see UpdateAvailableHealthCheck} gives from {@see status()} and a person can
 * dismiss until a newer release is found, because a colored mark alone tells nobody what it
 * means and pages without the settings sidebar show none.
 */
final class UpdateService
{
    public function __construct(
        private readonly UpdateFeed            $feed,
        private readonly UpdateStateRepository $state,
        private readonly UpdateSettings        $settings,
        private readonly UpdateInstaller       $installer,
        private readonly LoggerInterface       $logger,
        private readonly ResultHandler         $resultHandler,
        private readonly NotificationOutbox    $outbox,
        private readonly HostPackageManager    $packageManager,
    ) {}

    /** The update feed's address, which a tray icon reads the signed feed from itself. */
    public function feedUrl(): string
    {
        return $this->settings->feedUrl();
    }

    /**
     * What is known right now, without asking anyone.
     */
    public function status(): UpdateStatus
    {
        $current = AppVersion::full();
        $channel = $this->settings->channel();
        $canApply = $this->installer->isSupportedOnThisPlatform();
        // This is a supervision question rather than a platform one. The install can
        // download and verify a release and then has to hand the file over rather than run
        // it, because its process holds no elevated token: the user-session mode's task by
        // design, and a service on an account that is not an administrator.
        $throughTray = $this->installer->handOffReason() !== null;

        if (!$this->settings->isConfigured()) {
            return new UpdateStatus(
                state: UpdateAvailability::NotConfigured,
                currentVersion: $current,
                latestVersion: '',
                channel: $channel,
                checkedAt: '',
                notesUrl: '',
                error: '',
                canApply: false,
                appliesThroughTray: $throughTray,
            );
        }

        $recorded = $this->state->load();

        if (!$recorded->hasEverRun()) {
            return new UpdateStatus(
                state: UpdateAvailability::NeverChecked,
                currentVersion: $current,
                latestVersion: '',
                channel: $channel,
                checkedAt: '',
                notesUrl: '',
                error: '',
                canApply: false,
                appliesThroughTray: $throughTray,
            );
        }

        // Nothing an earlier feed offered is repeated, because a host that serves a feed nobody
        // signed may serve other files too.
        if ($recorded->feedRefusal !== '') {
            return new UpdateStatus(
                state: UpdateAvailability::Refused,
                currentVersion: $current,
                latestVersion: '',
                channel: $channel,
                checkedAt: $recorded->checkedAt,
                notesUrl: '',
                error: $recorded->feedRefusal,
                canApply: false,
                appliesThroughTray: $throughTray,
            );
        }

        // A recorded failure wins over a stale version without erasing it. The card says it
        // could not check and still shows what the last good check found, because both are
        // true and the second is the one that matters.
        $state = match (true) {
            $recorded->error !== ''                                    => UpdateAvailability::Failed,
            $recorded->latestVersion === ''                            => UpdateAvailability::NoRelease,
            AppVersion::isNewerThan($recorded->latestVersion, $current) => UpdateAvailability::Available,
            default                                                    => UpdateAvailability::UpToDate,
        };

        // Offered only when there is something to apply, this platform can apply it, and the
        // release publishes a file for it.
        $applicable = $canApply && $state === UpdateAvailability::Available && $recorded->fileUrl !== '';

        return new UpdateStatus(
            state: $state,
            currentVersion: $current,
            latestVersion: $recorded->latestVersion,
            channel: $channel,
            checkedAt: $recorded->checkedAt,
            notesUrl: $recorded->notesUrl,
            error: $recorded->error,
            canApply: $applicable,
            appliesThroughTray: $throughTray,
            refusal: $this->installer->lastRefusal(),
            fileUrl: $recorded->fileUrl,
            fileSha256: $recorded->fileSha256,
            beforeYouUpdate: $state === UpdateAvailability::Available ? self::askedBefore($recorded->beforeYouUpdate, $current, $recorded->latestVersion) : [],
            installSentence: $applicable ? $this->installer->installSentence() : '',
        );
    }

    /**
     * What the versions after the running one, up to the release, ask before an update, oldest
     * version first, because a person who skips versions meets each of their changes.
     *
     * @param array<string, list<string>> $versions
     * @return list<string>
     */
    private static function askedBefore(array $versions, string $current, string $latest): array
    {
        uksort($versions, AppVersion::compare(...));
        $asked = [];
        foreach ($versions as $version => $items) {
            if (AppVersion::isNewerThan($version, $current) && !AppVersion::isNewerThan($version, $latest)) {
                array_push($asked, ...$items);
            }
        }

        return $asked;
    }

    /**
     * Ask the feed, record the answer, and report what it said.
     *
     * The persisted record is written on both paths. A check that failed and left no trace
     * is indistinguishable from one that never ran, and the difference matters to whoever
     * is looking at the card wondering why nothing has happened.
     *
     * @return Result<UpdateStatus|null>
     */
    public function check(): Result
    {
        $now = $this->now();
        $channel = $this->settings->channel();

        $fetched = $this->feed->fetch();

        if ($fetched->getStatus() === ResultStatus::NoOp) {
            // No feed is configured, so nothing is recorded. This is not a check that
            // failed, it is a check that was never asked for, and stamping checkedAt would
            // make the card claim an answer it does not have.
            return Result::successWithObject(
                $this->status(),
                'No update feed is configured; nothing to check.',
                LogLevel::Debug,
            )->withCategory(LogCategory::forClass(self::class));
        }

        if ($fetched->isFailure()) {
            $this->state->recordFailure($now, $fetched->getMessage())->log($this->resultHandler, __METHOD__);

            // The feed's level is carried rather than forced to warning. Raising it here would
            // put a line on the Events page under Health each day the feed is broken.
            $failure = Result::commandFailure(
                'Update check failed: ' . $fetched->getMessage(),
                $fetched->getLogLevel(),
            )->withCategory(LogCategory::forClass(self::class));

            // The feed's cause is carried too. A check someone pressed for fails with this
            // Result, and the job row keeps the cause, so Settings, Status files an offline
            // check under the internet rather than among the tasks that failed here.
            $cause = $fetched->getFailureReason();

            if ($cause !== null) {
                return $failure->withFailureReason($cause);
            }

            return $failure;
        }

        /** @var UpdateManifest $manifest */
        $manifest = $fetched->getValue();
        $release = $manifest->forChannel($channel);

        $this->remember($now, $channel, $release);

        if ($release === null) {
            // The feed answered, so this is not a failure. The last release it listed may have
            // been withdrawn, and what it said before is forgotten so nothing offers it.
            $message = $this->noReleaseSentence($channel, $manifest);
            $this->logger->debug($message, LogCategory::forClass(self::class));

            return Result::successWithObject($this->status(), $message, LogLevel::Info)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $status = $this->status();
        $this->logger->debug(sprintf(
            'Checked %s: running %s, feed offers %s.',
            $channel,
            AppVersion::full(),
            $release->version,
        ), LogCategory::forClass(self::class));

        return Result::successWithObject($status, $status->checkSummary(), LogLevel::Info);
    }

    /**
     * Raises `update.available` when the feed's version is newer than the one this install
     * runs and newer than the one the last check recorded, so each release is announced once.
     */
    private function announce(string $previous, string $latest, string $channel, string $notesUrl): void
    {
        $current = AppVersion::full();
        if (!AppVersion::isNewerThan($latest, $current) || ($previous !== '' && !AppVersion::isNewerThan($latest, $previous))) {
            return;
        }

        $this->outbox->raise(NotificationEvent::updateAvailable($current, $latest, $channel, $notesUrl !== '' ? $notesUrl : null));
    }

    /** Records what the feed lists on this channel now, or that it lists nothing, and announces a new release. */
    private function remember(string $now, string $channel, ?Release $release): void
    {
        $previous = $this->state->load()->latestVersion;
        $this->state->recordSuccess(
            $now,
            $release === null ? '' : $release->version,
            $release === null ? '' : $release->notesUrl,
            $release?->file($this->packageManager->releaseFile()),
            $release === null ? [] : $release->beforeYouUpdate,
        )->log($this->resultHandler, __METHOD__);

        if ($release !== null) {
            $this->announce($previous, $release->version, $channel, $release->notesUrl);
        }
    }

    private function noReleaseSentence(string $channel, UpdateManifest $manifest): string
    {
        $others = $manifest->channels();

        return sprintf('The update feed lists no release on the %s channel', $channel)
            . ($others === [] ? '.' : ' (it has: ' . implode(', ', $others) . ').');
    }

    /**
     * The release this installation would install, re-read from the feed.
     *
     * The answer is recorded like a check's, so a release withdrawn since the check leaves the
     * card as soon as someone presses its button.
     *
     * Apply re-fetches rather than trusting the recorded state. The state may be days old
     * and the publisher may have pulled a bad release, and above all the hash must come
     * from a feed whose signature was just checked rather than from a database row that has
     * been sitting next to the file it authenticates.
     *
     * @return Result<Release|null>
     */
    public function releaseToApply(): Result
    {
        $fetched = $this->feed->fetch();
        if ($fetched->getStatus() === ResultStatus::NoOp) {
            return Result::invalidArgumentFailure(
                'No update feed is configured, so there is nothing to install.',
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }
        if ($fetched->isFailure()) {
            return Result::commandFailure($fetched->getMessage(), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        /** @var UpdateManifest $manifest */
        $manifest = $fetched->getValue();
        $channel = $this->settings->channel();
        $release = $manifest->forChannel($channel);
        $this->remember($this->now(), $channel, $release);

        if ($release === null) {
            return Result::unexpectedValueFailure(
                $this->noReleaseSentence($channel, $manifest),
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        // Re-judged here rather than trusted from the card. Between the check and the press
        // the app may have been upgraded by other means, and installing what the feed says
        // without this check runs an older installer over a newer install.
        if (!AppVersion::isNewerThan($release->version)) {
            return Result::noOp(sprintf(
                '%s is already the newest release on the %s channel.',
                AppVersion::full(),
                $channel,
            ), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // The file this host installs, which the Linux root updater downloads itself and the other
        // routes here. A release that publishes none for this host has nothing to install on it.
        $file = $this->packageManager->releaseFile() ?? ReleaseFile::Windows;
        if ($release->file($file) === null) {
            return Result::unexpectedValueFailure(sprintf(
                'Release %s publishes no %s.',
                $release->version,
                match ($file) {
                    ReleaseFile::MacApp => 'disk image of the Mac app',
                    ReleaseFile::Deb    => '.deb package',
                    ReleaseFile::Rpm    => '.rpm package',
                    ReleaseFile::Arch   => 'Arch Linux package',
                    default             => 'Windows installer',
                },
            ), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithObject($release, $release->version . ' is installable.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    private function now(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }
}

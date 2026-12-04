<?php

declare(strict_types=1);

namespace App\Updates;

use App\Core\AppVersion;
use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use Override;

/**
 * Says on every page, through the top bar's health badge, that the last check found a newer
 * release, because the Media Table, the Tasks page, and other pages without the Settings sidebar
 * show no other sign of it.
 *
 * It is a reminder rather than a problem, because running an older release is a choice a person
 * may keep. Its fingerprint is the new version, so a dismissal hides it until a check finds a newer
 * release, and an installed update clears it because the running version is then no older. A check
 * that fails later keeps the finding, as the update card of Settings, Status keeps it, because a
 * machine that lost its network has not stopped having an update available.
 *
 * Its link is the release's notes, or the website's changelog when the feed names none, which
 * opens in a new tab, and its message says what the update card offers on this platform.
 */
final readonly class UpdateAvailableHealthCheck implements HealthCheck
{
    public const string KEY = 'updates.available';

    private const string STATUS_PAGE = 'the Updates section of the Status page in Settings';

    public function __construct(
        private UpdateService $updates,
    ) {}

    /** @return list<HealthIssue> */
    #[Override]
    public function issues(): array
    {
        $status = $this->updates->status();
        $failed = $status->state === UpdateAvailability::Failed;
        if (!$status->isAvailable() && !($failed && $status->latestVersion !== '' && AppVersion::isNewerThan($status->latestVersion, $status->currentVersion))) {
            return [];
        }
        $notes = $status->releaseNotesUrl();
        $host = (string) preg_replace('/^www\./', '', (string) parse_url($notes, PHP_URL_HOST));
        $what = $status->notesUrl === '' ? 'the changelog' : 'the release notes';

        return [
            new HealthIssue(
                key: self::KEY,
                severity: HealthSeverity::Reminder,
                title: 'Tabularr ' . $status->latestVersion . ' is available',
                message: 'Tabularr ' . $status->latestVersion . ' is available, and this installation runs ' . $status->currentVersion . '. '
                    . $this->howItInstalls($status, $failed) . ' A dismissed reminder comes back when a newer release is found.',
                actionUrl: $notes,
                actionLabel: 'Read ' . $what . ($host === '' ? '' : ' on ' . $host),
                dismissable: true,
                fingerprint: $status->latestVersion,
            ),
        ];
    }

    /** What the update card of Settings, Status offers for this release here, in one sentence. */
    private function howItInstalls(UpdateStatus $status, bool $failed): string
    {
        return match (true) {
            $failed => 'The last check for updates failed, and ' . self::STATUS_PAGE . ' says why.',
            $status->canApply && $status->appliesByHandOff => 'Choose Download ' . $status->latestVersion . ' in ' . self::STATUS_PAGE
                . ' to download and check it, and then run the file it gives you.',
            $status->canApply => 'Choose Update to ' . $status->latestVersion . ' in ' . self::STATUS_PAGE . ' to install it.',
            default => ucfirst(self::STATUS_PAGE) . ' says how to install it.',
        };
    }
}

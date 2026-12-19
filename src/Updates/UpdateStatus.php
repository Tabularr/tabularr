<?php

declare(strict_types=1);

namespace App\Updates;

use App\Core\AppVersion;

/**
 * The whole answer the update card renders from: what state we are in, what version is out
 * there, and whether this machine can do anything about it from here.
 *
 * `canApply` is separate from `state` on purpose. A Linux package or Docker install can be
 * told that 0.2.0 exists, which is how its owner knows to install the new package or pull a
 * new image, and there is no setup.exe to run, so the button must not appear. Folding the two would
 * mean choosing between misreporting availability and offering a button that cannot work.
 *
 * `appliesByHandOff` is a third, separate thing. The install can act, and what it can do is
 * download and verify rather than install. That is the Windows user-session mode, which
 * runs when the user logs in, is unelevated on purpose, and cannot start an installer that
 * requires elevation. Folding it into `canApply` hides a working action behind an
 * instruction to install it the way it was installed. Leaving it out entirely makes the
 * card promise a restart it cannot deliver and then fail the task for behaving as designed.
 */
final readonly class UpdateStatus
{
    public function __construct(
        public UpdateAvailability $state,
        public string $currentVersion,
        public string $latestVersion,
        public string $channel,
        public string $checkedAt,
        public string $notesUrl,
        public string $error,
        public bool $canApply,
        public bool $appliesByHandOff = false,
        /** Why Setup did not install the last update the app started, '' otherwise. */
        public string $refusal = '',
        public string $fileUrl = '',
        /** The SHA-256 that the signed feed named for that file, '' when no check recorded one. */
        public string $fileSha256 = '',
        /**
         * What the versions between this one and the release ask a person to do before they
         * update, oldest first, as the titles of their Before You Update entries.
         *
         * @var list<string>
         */
        public array $beforeYouUpdate = [],
        /** What Install Update does on this installation, as one sentence, '' where it hands the file over or cannot install. */
        public string $installSentence = '',
    ) {}

    public function isAvailable(): bool
    {
        return $this->state === UpdateAvailability::Available;
    }

    /**
     * Whether this installation runs a build newer than the newest release on its channel, such
     * as a build made from a checkout after that release.
     */
    public function runsNewerThanTheNewestRelease(): bool
    {
        return $this->state === UpdateAvailability::UpToDate
            && $this->latestVersion !== ''
            && AppVersion::isNewerThan($this->currentVersion, $this->latestVersion);
    }

    /**
     * What a check found, as the sentence that ends the check's run: an update, the running
     * version as the newest release, or the running version as newer than the newest release.
     */
    public function checkSummary(): string
    {
        return match (true) {
            $this->state === UpdateAvailability::Available => sprintf(
                'Update available: %s (this installation runs %s).',
                $this->latestVersion,
                $this->currentVersion,
            ),
            $this->runsNewerThanTheNewestRelease() => sprintf(
                '%s is newer than %s, the newest release on the %s channel.',
                $this->currentVersion,
                $this->latestVersion,
                $this->channel,
            ),
            $this->state === UpdateAvailability::UpToDate => sprintf(
                '%s is the newest release on the %s channel.',
                $this->currentVersion,
                $this->channel,
            ),
            default => 'Update check completed.',
        };
    }

    /** The latest release's notes, or the website's changelog when the feed gave none. */
    public function releaseNotesUrl(): string
    {
        return $this->notesUrl !== '' ? $this->notesUrl : AppVersion::CHANGELOG_URL;
    }
}

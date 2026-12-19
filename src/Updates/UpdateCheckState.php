<?php

declare(strict_types=1);

namespace App\Updates;

/**
 * What the last check found, as it was persisted.
 *
 * The card reads this rather than the network. A settings page must render with no outbound
 * HTTP call in the request path, and a check that runs on a schedule needs somewhere to
 * leave its answer. Nothing here is authoritative about the present state of the feed. It
 * is a record of a moment, which is why `checkedAt` is shown beside it.
 */
final readonly class UpdateCheckState
{
    /**
     * @param string $checkedAt     the UTC `Y-m-d H:i:s` of the last completed check, or
     *                              `''` when none has run on this installation
     * @param string $latestVersion the newest version the feed advertised on this
     *                              installation's channel, or `''` when it lists none
     * @param string $notesUrl      the release notes for that version, or `''`
     * @param string $error         why the last check failed, or `''` when it succeeded. It
     *                              is kept alongside the version rather than instead of it,
     *                              so a transient network failure does not erase a real
     *                              finding from the card.
     * @param string $fileUrl       this host's file of that version, or `''` when the release
     *                              publishes none for it
     * @param string $feedRefusal   why the last feed that was read was refused, or `''`
     * @param string $fileSha256    the SHA-256 that the feed named for that file, or `''`
     * @param array<string, list<string>> $beforeYouUpdate what each released version asks before
     *                              an update to it, by the version, as that release's feed named it
     */
    public function __construct(
        public string $checkedAt = '',
        public string $latestVersion = '',
        public string $notesUrl = '',
        public string $error = '',
        public string $fileUrl = '',
        public string $feedRefusal = '',
        public string $fileSha256 = '',
        public array $beforeYouUpdate = [],
    ) {}

    public function hasEverRun(): bool
    {
        return $this->checkedAt !== '';
    }
}

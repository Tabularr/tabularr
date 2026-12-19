<?php

declare(strict_types=1);

namespace App\Updates;

use App\Core\ReleaseFile;

/**
 * The newest release the feed advertises on one channel.
 *
 * A release is announced on every platform and installable from inside the app on Windows
 * alone. A platform with no file still learns that 0.2.0 exists, which is how a user knows to
 * pull a new image or install a new package by hand.
 */
final readonly class Release
{
    /**
     * @param string           $channel   the feed key this came from, such as `beta` or
     *                                    `stable`
     * @param string           $version   the full SemVer, such as `0.2.0-beta`, ordered
     *                                    against the running build by
     *                                    {@see \App\Core\AppVersion::compare()}
     * @param string           $releasedOn `YYYY-MM-DD`, or `''` when the feed omits it
     * @param string           $notesUrl  where a human reads what changed, or `''` when it
     *                                    is absent, in which case the card links the
     *                                    website's changelog
     * @param array<string, ReleaseArtifact> $files the published files, keyed by
     *                                    {@see ReleaseFile} value
     * @param array<string, list<string>> $beforeYouUpdate what each released version asks a
     *                                    person to do before they update to it, as the titles
     *                                    of its Before You Update entries, by the version
     */
    public function __construct(
        public string $channel,
        public string $version,
        public string $releasedOn,
        public string $notesUrl,
        public array $files,
        public array $beforeYouUpdate = [],
    ) {}

    /** The published file of one kind, or null when this release has none. */
    public function file(?ReleaseFile $kind): ?ReleaseArtifact
    {
        return $kind === null ? null : $this->files[$kind->value] ?? null;
    }
}

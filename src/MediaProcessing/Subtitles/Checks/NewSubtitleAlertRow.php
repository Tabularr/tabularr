<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

/**
 * The kinds of alert one row of New Subtitles shows, with the subtitle hash and the time it was
 * listed that the row was read with, which {@see NewSubtitleAlertRepository} keeps.
 */
final readonly class NewSubtitleAlertRow
{
    /**
     * @param int $kinds The bits {@see NewSubtitleAlertKind::maskOf()} gives.
     * @param bool $owed Whether a part of the row is still to be read, so Read New Subtitles reads it again, while the Alerts filter finds it by the kinds it shows until then.
     */
    public function __construct(
        public int $newSubtitleId,
        public string $subtitleHash,
        public string $listedAt,
        public int $kinds,
        public bool $owed = false,
    ) {}
}

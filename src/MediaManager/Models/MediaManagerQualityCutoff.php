<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

/** What a title's quality profile says about upgrading its files by custom format score. */
final readonly class MediaManagerQualityCutoff
{
    /**
     * @param bool $upgradeAllowed Whether the profile lets the media manager upgrade a file.
     * @param int $cutoffFormatScore The custom format score at which upgrades stop.
     */
    public function __construct(
        public bool $upgradeAllowed,
        public int  $cutoffFormatScore,
    ) {}
}

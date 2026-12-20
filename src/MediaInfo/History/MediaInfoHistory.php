<?php

declare(strict_types=1);

namespace App\MediaInfo\History;

use App\Config\Config;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\NameMark;

/**
 * Keeps the MediaInfo of a version a successor replaced, for `history.mediainfo_retention_days`.
 *
 * It is called where a version gets a successor: a task's replacement, a scan that saw a file
 * change at its path, a scan that found a file gone and another video of its media item in its
 * place, as after an upgrade by a media manager, a restore that retires the live version, a media
 * manager upgrade that replaced a task output, and an upload that overwrote a file. Each call comes before
 * {@see \App\Library\Cleanup\RegenerableFileDataCleaner} deletes the version's `mediainfo_*`
 * rows, because those rows are what it copies. A missing file with no other video in its place, a
 * duplicate row and a removed library path have no successor, so they keep nothing.
 */
class MediaInfoHistory
{
    public function __construct(
        private readonly MediaInfoSnapshotRepository $snapshots,
        private readonly Config                      $config,
    ) {}

    /**
     * Snapshots a replaced version while history is on. The value says whether a snapshot
     * was written, and a caller logs a failure and carries on.
     *
     * @return Result<bool>
     */
    public function keepReplaced(int $mediaFileId): Result
    {
        if ($mediaFileId < 1) {
            return Result::successWithBool(false, '', LogLevel::Debug);
        }
        if ($this->retentionDays() === 0) {
            return Result::successWithBool(false, NameMark::fromStars('*MediaInfo History* keeps none (0 days).'), LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return $this->snapshots->capture($mediaFileId, DbClock::now());
    }

    /**
     * The snapshot of a version, or null when it has none: never replaced, kept before the
     * retention ran out, or taken while history was off.
     *
     * @return Result<MediaInfoSnapshot|null>
     */
    public function find(int $mediaFileId): Result
    {
        return $this->snapshots->find($mediaFileId);
    }

    /**
     * Drops the snapshot of a version that is live again after a restore, whose own stored
     * MediaInfo is the current one.
     *
     * @return Result<int>
     */
    public function forgetLive(int $mediaFileId): Result
    {
        return $this->snapshots->deleteByMediaFileIds([$mediaFileId]);
    }

    /** The retention in days, where 0 keeps none. */
    public function retentionDays(): int
    {
        return max(0, $this->config->settingInt('history.mediainfo_retention_days'));
    }
}

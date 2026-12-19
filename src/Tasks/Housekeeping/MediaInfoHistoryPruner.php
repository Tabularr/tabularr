<?php

declare(strict_types=1);

namespace App\Tasks\Housekeeping;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\NameMark;
use App\MediaInfo\History\MediaInfoHistory;
use App\MediaInfo\History\MediaInfoSnapshotRepository;

/**
 * Deletes MediaInfo snapshots older than `history.mediainfo_retention_days`, in batches of
 * {@see SettingsRegistry::MEDIAINFO_HISTORY_PRUNE_BATCH}.
 *
 * At 0 days it deletes every snapshot, because 0 keeps none. A snapshot is not part of the
 * identity chain, so expiring one never touches a version.
 */
class MediaInfoHistoryPruner
{
    public function __construct(
        private readonly MediaInfoHistory            $history,
        private readonly MediaInfoSnapshotRepository $snapshots,
        private readonly LoggerInterface             $logger,
    ) {}

    /** @return Result<int> snapshots deleted */
    public function run(): Result
    {
        $days = $this->history->retentionDays();
        $cutoff = (new \DateTimeImmutable(DbClock::now(), new \DateTimeZone('UTC')))
            ->modify('-' . $days . ' days')
            ->format(DbClock::FORMAT);

        $deleted = 0;
        do {
            $batch = $this->snapshots->deleteCapturedBy($cutoff, SettingsRegistry::MEDIAINFO_HISTORY_PRUNE_BATCH);
            if ($batch->isFailure()) {
                return $batch;
            }
            $deleted += $batch->getValue();
        } while ($batch->getValue() === SettingsRegistry::MEDIAINFO_HISTORY_PRUNE_BATCH);

        if ($deleted > 0) {
            $this->logger->info(sprintf(
                'Deleted %s older than %d days.',
                CountFormatter::withNoun($deleted, 'MediaInfo snapshot', 'MediaInfo snapshots'),
                $days,
            ), LogCategory::forClass(self::class));
        }

        return Result::successWithInt($deleted, NameMark::fromStars('*MediaInfo History* pruned.'), LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}

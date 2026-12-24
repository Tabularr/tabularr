<?php

declare(strict_types=1);

namespace App\MediaInfo\Services;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;

/**
 * The reads {@see StatisticsWriterReader} makes for one run, such as one library scan, which end once one of
 * them has passed its time limit.
 *
 * An ffprobe that hangs costs each read its whole limit, 45 s, so a scan of 11 movies took 227 s in place of
 * 1. The run then reads no further writer and says so in one line. Its files keep the rule for tags whose
 * writer is not known, and StatisticsWriterBackfillDuty reads them later. A scan that reads MediaInfo in
 * several calls passes one run to all of them.
 */
final class StatisticsWriterRun
{
    private bool $isOver = false;

    /** Whether the run reads no writer any more. */
    public function isOver(): bool
    {
        return $this->isOver;
    }

    /** Ends the reads of the run, because the one of `$filePath` passed its limit of `$seconds`. */
    public function endAfter(string $filePath, int $seconds, LoggerInterface $logger): void
    {
        if ($this->isOver) {
            return;
        }
        $this->isOver = true;
        $logger->info(sprintf(
            'ffprobe did not finish within %d seconds when it read which program wrote the statistics tags of %s, so this run leaves the other files that need this read to the background runner, which reads them later.',
            $seconds,
            LogText::path($filePath),
        ), LogCategory::forClass(self::class));
    }
}

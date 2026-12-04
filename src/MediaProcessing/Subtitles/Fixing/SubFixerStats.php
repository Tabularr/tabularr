<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

class SubFixerStats
{
    public int $totalLines = 0;
    public int $totalModified = 0;
    public int $totalEmptyRemoved = 0;
    public int $totalShort = 0;
    public int $totalLyrics = 0;
    public int $totalDialogue = 0;
    public int $totalMaxGapReached = 0;
    public int $totalSplitMixed = 0;
    public int $totalSplitRemoved = 0;
    public int $totalSplitTooLong = 0;
    public int $totalFast = 0;
    public int $totalTooFast = 0;
    public int $totalOverlapping = 0;
    public int $totalMergedDuplicate = 0;
    public int $totalMergedTooFast = 0;
    public int $totalMergedOverlapping = 0;
    public int $totalRepairedOverlapping = 0;
    public int $totalTooLong = 0;
    public int $totalCrowdedSdh = 0;
    public int $totalDurationTooLong = 0;

    public int $newTotalLines = 0;
    public int $newTotalFast = 0;
    public int $newTotalTooFast = 0;
    public int $newTotalOverlapping = 0;
    public int $newTotalTooLong = 0;
}

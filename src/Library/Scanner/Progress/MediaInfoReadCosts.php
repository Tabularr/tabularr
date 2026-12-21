<?php

declare(strict_types=1);

namespace App\Library\Scanner\Progress;

use App\MediaInfo\MediaInfoParseSpeed;

/**
 * What one MediaInfo read of a file costs a scan, in seconds: its class's cost measured on
 * production, scaled by the reads that run at once, the parse speed, whether the scan reads its
 * files in detail, and how much slower than its cost a slow share reads. {@see MediaInfoStep}
 * prices its files with it.
 *
 * Media info's costs were measured with {@see MediaInfoStep::COST_WORKERS} workers at Standard
 * parse speed. They scale with the configured count, and Fast divides them by
 * {@see MediaInfoStep::FAST_SPEEDUP}, except after a walk slower than its estimate, see
 * {@see withSlowdown()}.
 */
final readonly class MediaInfoReadCosts
{
    /**
     * @param bool $inDetail Whether the scan reads its files in detail whatever `$parseSpeed`
     *        says, as a scan that finds few new files does while Detailed MediaInfo is Automatic.
     * @param int $detailedUpTo The most new files a scan reads in detail whatever `$parseSpeed`
     *        says, {@see \App\MediaInfo\DetailedMediaInfoMode::detailedScanLimit()}, so the first
     *        estimate of a scan that finds that many or fewer prices them at the detailed cost.
     * @param float $slowdown How many times its cost media info takes per file, 1 until a walk
     *        slower than its estimate says the files sit on a slow share.
     */
    public function __construct(
        private int                 $workers = MediaInfoStep::COST_WORKERS,
        private MediaInfoParseSpeed $parseSpeed = MediaInfoParseSpeed::Standard,
        private bool                $inDetail = false,
        private int                 $detailedUpTo = 0,
        private float               $slowdown = 1.0,
    ) {}

    /** The number of media info reads at once these costs reckon with. */
    public function workers(): int
    {
        return max(1, $this->workers);
    }

    /** The same costs with media info read `$workers` files at once. */
    public function withWorkers(int $workers): self
    {
        return new self(max(1, $workers), $this->parseSpeed, $this->inDetail, $this->detailedUpTo, $this->slowdown);
    }

    /** The same costs with media info read in detail, or at the configured level again. */
    public function readingInDetail(bool $inDetail): self
    {
        return new self($this->workers, $this->parseSpeed, $inDetail, $this->detailedUpTo, $this->slowdown);
    }

    /** How many times its cost media info takes per file, see {@see withSlowdown()}. */
    public function slowdown(): float
    {
        return $this->slowdown;
    }

    /**
     * The same costs with media info taking `$slowdown` times its cost per file, which a walk
     * slower than its estimate sets, because the reads that follow come from the same share.
     *
     * A slowdown prices each read from its Standard cost, even at Fast, because a read over a slow
     * share is network round trips, which Fast does not save. A lab guest's Samba share with 20 ms
     * added each way read a file in 437 ms at Standard and 544 ms at Fast, one at a time, so Fast's
     * ninth of the Standard price put the bar far ahead of the reads. A fast disk keeps Fast's price.
     */
    public function withSlowdown(float $slowdown): self
    {
        return new self($this->workers, $this->parseSpeed, $this->inDetail, $this->detailedUpTo, max(1.0, $slowdown));
    }

    /** Seconds media info takes per file of the class with the configured workers, parse speed, and slowdown. */
    public function fileSeconds(bool $audio): float
    {
        $cost = $audio ? MediaInfoStep::AUDIO_FILE_COST_MICROSECONDS : MediaInfoStep::VIDEO_FILE_COST_MICROSECONDS;
        $speed = $this->inDetail ? MediaInfoParseSpeed::detailed() : $this->parseSpeed;
        $speedup = $speed === MediaInfoParseSpeed::Fast && $this->slowdown <= 1.0 ? MediaInfoStep::FAST_SPEEDUP : 1;

        return $cost * MediaInfoStep::COST_WORKERS / max(1, $this->workers) / $speedup * $this->slowdown / 1_000_000;
    }

    /**
     * How many times media info's estimate of a workload with `$newFiles` new files grows when the
     * walk's slowdown goes from this one to `$slowdown`. It is more than the ratio of the two
     * slowdowns when the reads are at Fast, which a slowdown prices from the Standard cost.
     */
    public function slowdownScale(float $slowdown, int $newFiles): float
    {
        $costs = $this->pricedFor($newFiles);
        $before = $costs->fileSeconds(false);

        return $before > 0.0 ? $costs->withSlowdown($slowdown)->fileSeconds(false) / $before : 1.0;
    }

    /** These costs for a scan that finds `$newFiles` new files, in detail when it reads that few in detail. */
    public function pricedFor(int $newFiles): self
    {
        return $newFiles > 0 && $newFiles <= $this->detailedUpTo ? $this->readingInDetail(true) : $this;
    }
}

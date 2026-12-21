<?php

declare(strict_types=1);

namespace App\Library\Scanner\Progress;

use App\Library\ValueObjects\ScanWorkload;

/**
 * What a scan that walks the files has found to do, which every step sizes itself by: the new
 * files and titles the walked slices found, what the slices still to walk are expected to hold,
 * and the titles the database holds in the scope, which size a forced pass.
 *
 * It names no step. The progress reporter fills it as the walk returns each slice, and each step
 * reads from it what its own work is, see {@see ScanStep::estimateFrom()}.
 */
final class ScanWork
{
    /** What the walked slices found, or null until the walk's first slice returns. */
    public ?ScanWorkload $walked = null;

    /** The walked slices with what the slices still to walk are expected to hold, or null before the first. */
    public ?ScanWorkload $whole = null;

    /** The slices the walk has sized, which give its own rate per slice. */
    public int $walkedSlices = 0;

    /**
     * The new media files the media servers count in the scope's unscanned folders, and of
     * those the music files, which size the slices a sliced walk has yet to reach.
     */
    public int $expectedNewFiles = 0;

    public int $expectedNewAudioFiles = 0;

    /**
     * The titles the database holds in the scope, by {@see \App\Config\Model\MediaKind} value,
     * which size a forced pass.
     *
     * @var array<string, int>
     */
    public array $knownTitles = [];

    /**
     * The folders the walk reads, null for every library, and whether the scan was given no
     * paths, which price the reads an earlier scan left as a scan of every library.
     *
     * @var list<string>|null
     */
    public ?array $walkRoots = null;

    public bool $givenNoPaths = false;

    /** Whether the walk has returned a slice, from when the bar is spent by time. */
    public function walkReturned(): bool
    {
        return $this->walked !== null;
    }

    /**
     * Adds one walked slice, with `$slicesLeft` slices still to walk of which `$emptySlicesLeft`
     * hold no file the database knows, and returns the whole walk as it is now expected.
     */
    public function addSlice(ScanWorkload $slice, int $slicesLeft, int $emptySlicesLeft): ScanWorkload
    {
        $this->walked = $this->walked === null ? $slice : $this->walked->plus($slice);
        $this->walkedSlices++;
        [$audioLeft, $otherLeft] = $this->unwalkedNewFiles($this->walked, $slicesLeft, $emptySlicesLeft);
        $this->whole = $this->walked->withUnwalkedNewFiles($audioLeft, $otherLeft);

        return $this->whole;
    }

    /**
     * The new media files the slices still to walk are expected to hold, as [audio, other].
     *
     * Two figures size them, and the larger stands. One is what the media servers counted in the
     * scope, less what the walk has found. The other is the walk's own rate, the new media files
     * of an average walked slice times the slices left that the database holds nothing in. With
     * no slice left the walk is whole and expects nothing.
     *
     * @return array{int, int}
     */
    private function unwalkedNewFiles(ScanWorkload $walked, int $slicesLeft, int $emptySlicesLeft): array
    {
        if ($slicesLeft <= 0) {
            return [0, 0];
        }
        $walkedMedia = $walked->newAudioFiles + $walked->newVideoFiles;
        $counted = max(0, $this->expectedNewFiles - $walkedMedia);
        $countedAudio = min($counted, max(0, $this->expectedNewAudioFiles - $walked->newAudioFiles));
        $rate = (int) round($walkedMedia / max(1, $this->walkedSlices) * min($slicesLeft, max(0, $emptySlicesLeft)));
        if ($rate <= $counted) {
            return [$countedAudio, $counted - $countedAudio];
        }
        $rateAudio = $walkedMedia > 0 ? (int) round($rate * $walked->newAudioFiles / $walkedMedia) : 0;

        return [$rateAudio, $rate - $rateAudio];
    }

    /** The titles the database holds in the scope, every kind together. */
    public function knownTitleCount(): int
    {
        return array_sum($this->knownTitles);
    }

    /** The files of a title in the scan's scope on average, or 1 before the walk has counted any. */
    public function filesPerTitle(): float
    {
        $walked = $this->walked;
        $titles = ($walked?->newTitles() ?? 0) + $this->knownTitleCount();
        if ($walked === null || $titles <= 0) {
            return 1.0;
        }
        $files = $walked->knownAudioFiles + $walked->knownOtherFiles + $walked->unwalkedFiles + $walked->newFiles();

        return max(1.0, $files / $titles);
    }
}

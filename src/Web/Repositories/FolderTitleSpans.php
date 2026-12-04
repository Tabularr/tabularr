<?php

declare(strict_types=1);

namespace App\Web\Repositories;

/**
 * Counts the titles with a live file at the end of each period, from the periods each file
 * lived through. Period -1 is before the first, and a live file ends one past the last.
 */
final class FolderTitleSpans
{
    /** @var array<int, int> the first period each title has a still live file in */
    private array $liveFrom = [];

    /** @var array<int, array<int, int>> each title's ended spans, the latest end keyed by start */
    private array $ended = [];

    public function __construct(private readonly int $periodCount) {}

    /** A file of a title that was live from one period until another. A file with no title is left out. */
    public function add(int $titleId, int $from, int $until): void
    {
        if ($titleId < 1) {
            return;
        }
        if ($until >= $this->periodCount) {
            $this->liveFrom[$titleId] = min($this->liveFrom[$titleId] ?? $from, $from);

            return;
        }
        $this->ended[$titleId][$from] = max($this->ended[$titleId][$from] ?? $until, $until);
    }

    /** @return list<int> the titles live at each period's end, oldest first */
    public function counts(): array
    {
        $changes = array_fill(0, $this->periodCount + 1, 0);
        foreach ($this->liveFrom as $from) {
            $changes[max(0, $from)]++;
        }
        foreach ($this->ended as $titleId => $spans) {
            // The live file covers every later period, so an ended one only adds what comes before it.
            $limit = $this->liveFrom[$titleId] ?? $this->periodCount;
            ksort($spans);
            $covered = -1;
            foreach ($spans as $from => $until) {
                $start = max($from, $covered, 0);
                $end = min($until, $limit);
                if ($end > $start) {
                    $changes[$start]++;
                    $changes[$end]--;
                    $covered = $end;
                }
            }
        }

        $counts = [];
        $running = 0;
        for ($period = 0; $period < $this->periodCount; $period++) {
            $running += $changes[$period];
            $counts[] = $running;
        }

        return $counts;
    }
}

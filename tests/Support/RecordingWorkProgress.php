<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Progress\ProgressCount;
use App\Core\Progress\WorkProgressListener;
use Override;

/**
 * A {@see WorkProgressListener} that keeps every line it is handed.
 *
 * The production chain coalesces writes downstream, in
 * {@see \App\Tasks\Execution\Support\TaskProgressReporter}, so a test that asserts a long walk
 * says something during the walk has to observe the raw emissions. A throttled recorder would
 * drop the intermediate lines under test and report a pass.
 *
 * `advance()` records its counts in `$counts`, and its detail in `$lines` only when the detail is
 * non-empty. An empty detail leaves the description alone rather than emitting a line.
 */
final class RecordingWorkProgress implements WorkProgressListener
{
    /** @var list<string> */
    public array $lines = [];

    /** @var list<float> The unit fraction each note carried, positionally matching $lines. */
    public array $fractions = [];

    /** @var list<array{0: int, 1: int}> The done and total of every advance, in order. */
    public array $counts = [];

    /** @var list<ProgressCount|null> The walk count each note carried, positionally matching the notes. */
    public array $noteCounts = [];

    #[Override]
    public function advance(int $done, int $total, string $detail = ''): void
    {
        $this->counts[] = [$done, $total];
        if ($detail !== '') {
            $this->lines[] = $detail;
            // Pushed in lockstep so $fractions stays index-aligned with $lines. An advance()
            // that recorded only the line would shift every later fraction by one, and the
            // assertion would then be reading its neighbor.
            $this->fractions[] = 0.0;
        }
    }

    #[Override]
    public function note(string $detail, float $unitFraction = 0.0, ?ProgressCount $count = null): void
    {
        $this->lines[] = $detail;
        $this->fractions[] = $unitFraction;
        $this->noteCounts[] = $count;
    }
}

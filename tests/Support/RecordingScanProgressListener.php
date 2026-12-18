<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Progress\ProgressCount;
use App\Library\Contracts\ScanProgressListener;
use App\Library\ValueObjects\ScanPhase;
use Override;
use PHPUnit\Framework\Assert;

/**
 * Captures every phase, percent and message a scan reports, so a test can assert both the
 * wording and the phase sequence.
 *
 * It lives here rather than beside one test because two suites need it, the reporter's own tests
 * and the enrichment runner's plan-pairing test, and a helper defined inside a test file is only
 * autoloadable when that file happens to be part of the same run.
 */
final class RecordingScanProgressListener implements ScanProgressListener
{
    /** @var list<array{0: ScanPhase, 1: int, 2: string, 3: ?ProgressCount}> */
    public array $events = [];

    #[Override]
    public function onScanProgress(ScanPhase $phase, int $percent, string $message, ?ProgressCount $checked = null): void
    {
        $this->events[] = [$phase, $percent, $message, $checked];
    }

    /** @return array{0: ScanPhase, 1: int, 2: string, 3: ?ProgressCount} */
    public function last(): array
    {
        $last = $this->events[count($this->events) - 1] ?? null;
        if ($last === null) {
            Assert::fail('Expected the reporter to emit progress, but nothing was emitted.');
        }
        return $last;
    }

    public function lastMessage(): string
    {
        return $this->last()[2];
    }

    /** The count of the last report that the run's results bar shows, or null for a report without one. */
    public function lastCount(): ?ProgressCount
    {
        return $this->last()[3];
    }

    /**
     * The phases that were reported, in first-seen order and without repeats. That is the
     * sequence a scan executed, for comparison against its
     * {@see \App\Library\ValueObjects\ScanPlan}.
     *
     * @return list<ScanPhase>
     */
    public function distinctPhasesInOrder(): array
    {
        $phases = [];
        foreach ($this->events as [$phase]) {
            if (!in_array($phase, $phases, true)) {
                $phases[] = $phase;
            }
        }
        return $phases;
    }
}

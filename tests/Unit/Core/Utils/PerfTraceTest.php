<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\PerfTrace;
use PHPUnit\Framework\TestCase;

/**
 * The batch-run micro-profiler: probes accumulate only inside a begin()/end()
 * window (so web/worker code paths carrying probes stay no-ops), and the report
 * renders largest-first with an "unaccounted" line for un-probed time inside
 * the named parent segment.
 */
final class PerfTraceTest extends TestCase
{
    protected function setUp(): void
    {
        PerfTrace::end();
    }

    protected function tearDown(): void
    {
        PerfTrace::end();
    }

    public function testProbesOutsideAWindowAccumulateNothing(): void
    {
        PerfTrace::add('outside', PerfTrace::mark());

        PerfTrace::begin();
        $lines = PerfTrace::reportLines(1.0);

        $this->assertSame([], $lines, 'a probe fired before begin() must leave no trace in the window');
    }

    public function testSegmentsAccumulateAcrossCallsAndReportLargestFirst(): void
    {
        PerfTrace::begin();

        // Two hits on 'small', one on 'large'. With controlled marks so the
        // ordering assertion cannot flake: a mark taken earlier yields a larger
        // accumulated duration.
        $earlier = PerfTrace::mark() - 50_000_000; // 50 ms ago
        PerfTrace::add('large', $earlier);
        PerfTrace::add('small', PerfTrace::mark());
        PerfTrace::add('small', PerfTrace::mark());

        $lines = PerfTrace::reportLines(1.0);

        $this->assertCount(3, $lines, 'header + one line per segment');
        $this->assertStringContainsString('run breakdown', $lines[0]);
        $this->assertStringContainsString('large', $lines[1], 'segments must render largest first');
        $this->assertStringContainsString('small', $lines[2]);
        $this->assertStringContainsString('2 call(s)', $lines[2], 'per-segment call counts must accumulate');
    }

    /**
     * The three numbers on a segment line, asserted as numbers. The test above pins the
     * segment ORDER and the call count; the seconds column and the average were never
     * asserted at all, so the accumulator could stop accumulating (each probe overwriting
     * the last), start from a second rather than zero, or compute the average per second
     * instead of per call, with the suite green.
     *
     * The marks are synthetic offsets from `hrtime()`. 25 and 60 seconds without waiting
     * for any. Chosen large enough that the microseconds of real time between `mark()`
     * and `add()` cannot reach the asserted digits.
     */
    public function testEachSegmentLineReportsAccumulatedSecondsCallsAndAveragePerCall(): void
    {
        PerfTrace::begin();

        // 'small' is probed FIRST and is the smaller segment, so insertion order is not
        // the reported order: the report is sorted by time, not by arrival.
        PerfTrace::add('small', PerfTrace::mark() - 25_000_000_000);
        PerfTrace::add('small', PerfTrace::mark() - 25_000_000_000);
        PerfTrace::add('large', PerfTrace::mark() - 60_000_000_000);

        $lines = PerfTrace::reportLines(1.0);

        self::assertCount(3, $lines, 'header + one line per segment');
        self::assertMatchesRegularExpression(
            '/large\s+60\.\d{3}s\s+1 call\(s\)\s+avg\s+60000\.\d+ms/',
            $lines[1],
        );
        self::assertMatchesRegularExpression(
            '/small\s+50\.\d{3}s\s+2 call\(s\)\s+avg\s+25000\.\d+ms/',
            $lines[2],
            'two 25-second probes are 50 seconds and a 25-second average',
        );
    }

    /**
     * The unaccounted line belongs to a parent that was actually probed. Naming one that
     * was not is how a caller's fixed segment list behaves on a run where that phase never
     * happened, and it must produce no line rather than a line about a segment with no time.
     */
    public function testNoUnaccountedLineIsRenderedForAParentThatWasNeverProbed(): void
    {
        PerfTrace::begin();
        PerfTrace::add('loop', PerfTrace::mark() - 10_000_000_000);

        $lines = PerfTrace::reportLines(1.0, 'never_ran', ['loop']);

        self::assertCount(2, $lines, 'header + the one probed segment, and nothing else');
        self::assertStringNotContainsString(':other', implode("\n", $lines));
    }

    /**
     * EVERY named child is subtracted, and a named child that never ran contributes
     * nothing. The existing test names a single child, which a sum that keeps only the
     * last child satisfies, and no unprobed one at all.
     */
    public function testTheUnaccountedLineSumsEveryNamedChildAndIgnoresUnprobedOnes(): void
    {
        PerfTrace::begin();

        PerfTrace::add('loop', PerfTrace::mark() - 10_000_000_000);
        PerfTrace::add('first', PerfTrace::mark() - 3_000_000_000);
        PerfTrace::add('second', PerfTrace::mark() - 2_000_000_000);

        $lines = PerfTrace::reportLines(1.0, 'loop', ['first', 'second', 'never_ran']);
        $last = $lines[count($lines) - 1];

        self::assertStringContainsString('loop:other', $last);
        self::assertMatchesRegularExpression('/loop:other\s+5\.\d{3}s/', $last, '10s parent minus 3s and 2s children');
    }

    /**
     * Probes fire in the SQLite statement runner, the Mercure transport and the file log
     * sink. Hot paths a long-lived FrankenPHP worker runs on every request, forever,
     * outside any collection window. The early return in `add()` is the only thing that
     * keeps that from being an unbounded map of segment names: nothing ever reads the
     * accumulated value, so the leak is the whole of the symptom.
     */
    public function testProbesOutsideAWindowCannotAccumulateState(): void
    {
        $baseline = memory_get_usage();

        for ($i = 0; $i < 50_000; $i++) {
            PerfTrace::add('segment-' . $i, PerfTrace::mark());
            PerfTrace::count('counted-' . $i);
        }

        self::assertLessThan(
            1_000_000,
            memory_get_usage() - $baseline,
            'probes outside a window retained state — a worker process would grow without bound',
        );
    }

    public function testUnaccountedLineIsParentMinusNamedChildren(): void
    {
        PerfTrace::begin();

        PerfTrace::add('loop', PerfTrace::mark() - 100_000_000);  // 100 ms
        PerfTrace::add('child', PerfTrace::mark() - 40_000_000);  // 40 ms
        PerfTrace::add('nested', PerfTrace::mark() - 90_000_000); // overlaps. Not a named child

        $lines = PerfTrace::reportLines(1.0, 'loop', ['child']);

        $last = $lines[count($lines) - 1];
        $this->assertStringContainsString('loop:other', $last);
        // ~60 ms of the parent is not covered by the named child; the overlapping
        // 'nested' segment must not be subtracted.
        $this->assertMatchesRegularExpression('/loop:other\s+0\.0[56]\d*s/', $last);
    }

    public function testEndClosesTheWindowAndDropsState(): void
    {
        PerfTrace::begin();
        PerfTrace::add('segment', PerfTrace::mark());
        PerfTrace::end();

        $this->assertFalse(PerfTrace::isActive());

        PerfTrace::begin();
        $this->assertSame([], PerfTrace::reportLines(1.0), 'a new window must not inherit prior segments');
    }
}

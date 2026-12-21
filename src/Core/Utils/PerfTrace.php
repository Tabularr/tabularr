<?php

declare(strict_types=1);

namespace App\Core\Utils;

/**
 * Process-wide micro-profiler behind the batch-run breakdown. Named probes accumulate wall
 * time and call counts, and {@see reportLines()} renders the per-segment table a run prints
 * at INFO level, so a slow run on any machine can be diagnosed from its console output.
 *
 * The accumulator is static because probes sit in hot paths across unrelated domains: the
 * SQLite statement runner, the Mercure transport, the file log sink and the batch item
 * loop. Threading an injected collector through every one of those constructors would
 * couple core infrastructure to task-batch diagnostics permanently, and a static
 * accumulator keeps each probe two lines and dependency-free.
 *
 * State accumulates only between {@see begin()} and {@see end()}, and
 * {@see \App\Tasks\Batch\Processors\BatchProcessor::run()} is the sole owner of that pair.
 * A web request never begins a window, so every probe outside a batch run returns early
 * and nothing accumulates across long-lived worker requests.
 *
 * Segments nest: `db_read` time spent while loading the skip map counts in both `db_read`
 * and `skip_map_load`. Only the segments the report caller names as direct children of the
 * parent loop feed the unaccounted line, because the cross-cutting segments, `db_*`,
 * `mercure_*`, `log_file_write` and `flush_*`, overlap the loop segments by design.
 */
final class PerfTrace
{
    private static bool $active = false;

    /** @var array<string, float> Accumulated seconds per segment. */
    private static array $seconds = [];

    /** @var array<string, int> Probe hits per segment. */
    private static array $calls = [];

    private function __construct() {}

    /** Open a fresh collection window (drops any previous one). */
    public static function begin(): void
    {
        self::$active = true;
        self::$seconds = [];
        self::$calls = [];
    }

    /** Close the window and drop all accumulated state. */
    public static function end(): void
    {
        self::$active = false;
        self::$seconds = [];
        self::$calls = [];
    }

    public static function isActive(): bool
    {
        return self::$active;
    }

    /**
     * Probe start marker, to be paired with {@see add()}. It reads monotonic nanoseconds,
     * so a probe is immune to a wall-clock adjustment.
     */
    public static function mark(): int
    {
        return hrtime(true);
    }

    /** Accumulate the time since $mark (a {@see mark()} value) into $segment. */
    public static function add(string $segment, int $mark): void
    {
        if (!self::$active) {
            return;
        }
        self::$seconds[$segment] = (self::$seconds[$segment] ?? 0.0) + (hrtime(true) - $mark) / 1_000_000_000;
        self::$calls[$segment] = (self::$calls[$segment] ?? 0) + 1;
    }

    /** Count a segment hit without timing it. */
    public static function count(string $segment): void
    {
        if (!self::$active) {
            return;
        }
        self::$calls[$segment] = (self::$calls[$segment] ?? 0) + 1;
    }

    /**
     * Renders the breakdown, largest segment first. When $parentSegment is
     * given, a final line shows the parent's time not covered by the named
     * $childSegments, which is time spent in un-probed code inside that parent.
     *
     * @param list<string> $childSegments The direct, non-overlapping children of $parentSegment.
     * @return list<string> Empty when no window is open or nothing was recorded.
     */
    public static function reportLines(float $runTotalSeconds, string $parentSegment = '', array $childSegments = []): array
    {
        if (!self::$active || self::$seconds === []) {
            return [];
        }

        $lines = [];
        $lines[] = sprintf(
            '[Perf] ── run breakdown — total %.2fs (segment, seconds, calls, and average ms; nested segments overlap) ──',
            $runTotalSeconds,
        );

        $segments = self::$seconds;
        arsort($segments);
        foreach ($segments as $name => $sec) {
            $callCount = self::$calls[$name] ?? 0;
            $lines[] = sprintf(
                '[Perf] %-24s %9.3fs %8s %-5s  avg %9.4fms',
                $name,
                $sec,
                CountFormatter::format($callCount),
                CountFormatter::noun($callCount, 'call', 'calls'),
                $callCount > 0 ? ($sec * 1000 / $callCount) : 0.0,
            );
        }

        if ($parentSegment !== '' && isset($segments[$parentSegment])) {
            $childSum = 0.0;
            foreach ($childSegments as $child) {
                $childSum += self::$seconds[$child] ?? 0.0;
            }
            $lines[] = sprintf(
                '[Perf] %-24s %9.3fs',
                $parentSegment . ':other',
                max(0.0, $segments[$parentSegment] - $childSum),
            );
        }

        return $lines;
    }
}

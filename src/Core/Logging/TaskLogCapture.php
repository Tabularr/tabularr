<?php

declare(strict_types=1);

namespace App\Core\Logging;

use App\Core\Utils\NameMark;
use App\Core\Models\LogLevel;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DisplayUtils;

/**
 * Captures log lines into the task-log buffers for runtime.db, which is attached as schema
 * `runtime` and holds them in its `job_logs` table.
 *
 * It is a {@see LogSink}, so the Logger fans records into it, and an injectable service, so
 * the batch pipeline drives its scopes. Both sides hold the same DI singleton.
 *
 * Level gating does not happen here. {@see Logger} is the one authority for the capture
 * gate, which is the `task_log_level` threshold described on its docblock. This sink records
 * whatever the Logger hands it, so debug and verbose flow through when `task_log_level` is
 * lowered, independently of `minimum_log_level`.
 *
 * Two buffers keep job-level messages, the task header and footer, distinct from per-file
 * messages. A per-file scope is a {@see FileCaptureScope} token rather than a bool, so a
 * scope cannot be left latched open and the job footer cannot be misrouted. Both buffers are
 * line-capped, so a runaway task cannot grow them without bound.
 *
 * The job buffer keeps a job's first lines, its latest lines and every warning and error in
 * between, and counts the lines it leaves out by kind. A first scan writes one line per new
 * file, and a buffer that kept only its first lines lost the warnings and the closing lines
 * that the run's closing message points to.
 */
final class TaskLogCapture implements LogSink
{
    /** The first lines of a job, kept whatever follows them. */
    private const int JOB_HEAD_LINES = 5000;
    /** The latest lines of a job past its head, where its summary and closing lines land. */
    private const int JOB_TAIL_LINES = 15000;
    /** The warnings and errors past the head, kept while the lines around them are left out. */
    private const int JOB_PINNED_LINES = 10000;
    /** The warnings and errors of one kind past the head, so one repeated warning cannot crowd out the rest. */
    private const int JOB_PINNED_PER_KIND = 1000;
    /** The kinds of left-out line the gap note names before it counts the rest together. */
    private const int LEFT_OUT_KINDS = 8;
    private const int FILE_LINE_CAP = 5000;

    /** @var string[] The job's first {@see JOB_HEAD_LINES} lines. */
    private array $jobBuffer = [];
    /** @var float[] When each {@see $jobBuffer} entry was written, for the merge with a child's lines. */
    private array $jobTimes = [];

    /** @var array<int, array{0: float, 1: string, 2: string}> The latest lines past the head, as time, line and kind. */
    private array $jobTail = [];

    /** @var list<array{0: float, 1: string}> The warnings and errors past the head, as time and line. */
    private array $jobPinned = [];

    /** @var array<string, int> The warnings and errors past the head kept so far, by kind. */
    private array $pinnedByKind = [];

    /** @var array<string, int> The lines left out of the job buffer, counted by kind. */
    private array $leftOut = [];
    private int $leftOutTotal = 0;
    private int $pinnedLeftOut = 0;
    /** When the latest line left out of the tail was written, which places the gap note. */
    private float $leftOutUntil = 0.0;
    /** When the first warning or error past its cap was written, which places a note with no tail gap. */
    private float $pinnedLeftOutFrom = 0.0;

    /** Where this process keeps its lines when it is a child of a job, or null until wired. */
    private ?JobChildLog $childLog = null;

    /** The job this process was started for by another process, or 0 when it was not. */
    private int $inheritedJobId = 0;

    /** @var string[] */
    private array $fileBuffer = [];
    private bool $fileTruncated = false;

    private bool $scopeOpen = false;
    /** Bumped on every beginFileScope, so a stale scope token cannot flush a later scope. */
    private int $scopeGeneration = 0;

    /**
     * The display clock for {@see appendJobLogEvent()}, or null until one is wired.
     *
     * {@see LoggerFactory} sets it, because that is where the app's one {@see LogClock} is
     * built, and it runs before any task can log, since nothing logs before the Logger
     * exists. It is not a constructor dependency, because this class has none and is
     * constructed bare in about 90 tests, and requiring a clock to accept a pre-formatted
     * marker line would pay for the exception in every case.
     *
     * Null degrades to the verbatim line.
     */
    private ?LogClock $clock = null;

    /**
     * Captures a record the Logger's capture gate already admitted, with no level filter
     * here, because the Logger owns that decision.
     *
     * While a file scope is open the line routes to the file buffer, and otherwise to the
     * job buffer.
     */
    public function write(LogRecord $record): void
    {
        // Stripped for the reason the file sinks strip: the task-log modal renders this
        // text verbatim in a <textarea>, where escape bytes are unreadable.
        $line = DisplayUtils::stripColor($record->toLine());
        if ($this->childLog !== null && $this->inheritedJobId > 0 && $record->jobId === $this->inheritedJobId) {
            $this->childLog->append($this->inheritedJobId, microtime(true), $line);
            return;
        }
        if ($this->scopeOpen) {
            $this->appendCapped($this->fileBuffer, $line, self::FILE_LINE_CAP, $this->fileTruncated);
            return;
        }
        $this->appendToJob(
            $line,
            $record->level === LogLevel::Warning || $record->level === LogLevel::Error,
            static fn(): string => $record->levelName() . ' ' . self::stem(DisplayUtils::stripColor($record->renderedMessage())),
        );
    }

    /**
     * Opens a per-file capture scope, resetting the file buffer.
     *
     * A scope that is still open is force-closed and a warning goes into the job buffer, so
     * an abandoned scope is reported rather than misrouting lines.
     */
    public function beginFileScope(): FileCaptureScope
    {
        if ($this->scopeOpen) {
            $this->scopeOpen = false;
            $this->fileBuffer = [];
            $this->fileTruncated = false;
            $this->appendJobLogLine(NameMark::fromStars('[TaskLogCapture] *Previous file* scope was force-closed (unbalanced beginFileScope).'));
        }

        $this->fileBuffer = [];
        $this->fileTruncated = false;
        $this->scopeOpen = true;
        $this->scopeGeneration++;
        $generation = $this->scopeGeneration;

        return new FileCaptureScope(fn(): ?string => $this->closeFileScope($generation));
    }

    /**
     * Detaches the scope of $generation and returns its captured text, or null when it is
     * empty.
     *
     * Only the currently-open generation flushes, and a stale token is a no-op.
     * {@see FileCaptureScope::close()} calls back into it.
     */
    private function closeFileScope(int $generation): ?string
    {
        if (!$this->scopeOpen || $generation !== $this->scopeGeneration) {
            return null;
        }

        $output = $this->fileBuffer === [] ? null : implode("\n", $this->fileBuffer);
        $this->fileBuffer = [];
        $this->fileTruncated = false;
        $this->scopeOpen = false;
        return $output;
    }

    /**
     * Appends a pre-formatted line directly to the job-level log buffer.
     *
     * It differs from normal capture in two ways:
     *
     *  - the string is stored verbatim, with no level tag or timestamp added, because a
     *    caller passes content that is already shaped, such as a
     *    {@see \App\Tasks\Logging\FileLogMarker} line or per-file lines captured with their
     *    own prefixes. It may span several lines, and it is one buffer entry rejoined on
     *    flush;
     *  - it always targets the job buffer, even while a file scope is open, which lets the
     *    batch pipeline drop a per-file marker into the job log at the right chronological
     *    spot.
     */
    public function appendJobLogLine(string $line): void
    {
        if ($line === '') {
            return;
        }
        if ($this->childLog !== null && $this->inheritedJobId > 0 && (int) getenv('TASK_JOB_ID') === $this->inheritedJobId) {
            $this->childLog->append($this->inheritedJobId, microtime(true), $line);
            return;
        }
        $this->appendToJob($line, false, static fn(): string => self::stem(self::withoutLinePrefix($line)));
    }

    /**
     * Keeps this process's lines for `$inheritedJobId` in `$childLog` rather than in memory,
     * because this process is that job's child and only the job's own process saves its log.
     * {@see LoggerFactory} wires it with the job this process was started with, and 0 for a
     * process started for no job keeps every line in memory.
     */
    public function useChildLog(JobChildLog $childLog, int $inheritedJobId): void
    {
        $this->childLog = $childLog;
        $this->inheritedJobId = max(0, $inheritedJobId);
    }

    /** Wires the display clock that {@see appendJobLogEvent()} timestamps with. */
    public function useClock(LogClock $clock): void
    {
        $this->clock = $clock;
    }

    /**
     * Appends a message to the job log, formatted like every other line in it.
     *
     * It is the leveled sibling of {@see appendJobLogLine()}, for content that is prose
     * rather than a marker. Both bypass the Logger's capture threshold, which is why they
     * exist, for a record that belongs in the job log however the user has set their levels.
     * Only this one produces a line shaped `[INFO] 2026-08-18 14:32:05.123 +02:00: ...`.
     *
     * The task-log modal renders these lines verbatim, one after another, and a line with no
     * level and no timestamp among lines that have both reads as a defect rather than as a
     * different kind of record. A record's level is part of what it says.
     *
     * It falls back to the bare message when no clock has been wired, as {@see $clock} says,
     * because a line with the level and no timestamp would be a third shape.
     */
    public function appendJobLogEvent(LogLevel $level, string $message): void
    {
        if ($message === '') {
            return;
        }

        $message = implode("\n", LogText::lines($message));
        $timestamp = $this->clock?->nowFormatted();
        $this->appendJobLogLine($timestamp === null
            ? $message
            : (new LogRecord($level, $message, $timestamp))->toLine());
    }

    /**
     * Returns the accumulated job-level lines joined by newlines and clears the buffer, or
     * returns null when nothing was captured.
     *
     * With `$jobId`, the lines the job's child processes kept in {@see JobChildLog} since the
     * last flush join them, each placed by the time it was written.
     */
    public function flushJobLogBuffer(int $jobId = 0): ?string
    {
        $children = $jobId > 0 && $this->childLog !== null ? $this->childLog->take($jobId) : [];
        if ($this->jobBuffer === [] && $children === []) {
            return null;
        }
        [$own, $ownTimes] = $this->ownLines();
        $output = implode("\n", self::merged($own, $ownTimes, $children));
        $this->resetJobBuffer();
        return $output;
    }

    /**
     * The job buffer's lines in the order they were written, with the gap note after the
     * last line left out.
     *
     * @return array{0: string[], 1: float[]}
     */
    private function ownLines(): array
    {
        $later = $this->jobPinned;
        if ($this->leftOutTotal > 0) {
            $later[] = [$this->leftOutUntil > 0.0 ? $this->leftOutUntil : $this->pinnedLeftOutFrom, $this->gapNote()];
        }
        foreach ($this->jobTail as [$at, $line]) {
            $later[] = [$at, $line];
        }
        // usort is stable, so the note stays after a kept line written in the same instant.
        usort($later, static fn(array $a, array $b): int => $a[0] <=> $b[0]);

        $lines = $this->jobBuffer;
        $times = $this->jobTimes;
        foreach ($later as [$at, $line]) {
            $lines[] = $line;
            $times[] = $at;
        }

        return [$lines, $times];
    }

    /**
     * The line that stands for the lines left out, naming the most frequent kinds.
     *
     * Every line left out of the tail precedes it. A warning or error past its cap may come
     * later, so the note claims a place only when none was.
     */
    private function gapNote(): string
    {
        $counts = $this->leftOut;
        arsort($counts);
        $named = array_slice($counts, 0, self::LEFT_OUT_KINDS, true);
        $parts = [];
        foreach ($named as $kind => $count) {
            $parts[] = CountFormatter::format($count) . ' "' . $kind . '"';
        }
        $rest = $this->leftOutTotal - array_sum($named);
        if ($rest > 0) {
            $parts[] = CountFormatter::withNoun($rest, 'other line', 'other lines');
        }
        $kept = $this->pinnedLeftOut === 0
            ? ' before this line, and every warning and error is kept'
            : sprintf(
                ', and warnings and errors are kept up to %s of a kind and %s in all',
                CountFormatter::format(self::JOB_PINNED_PER_KIND),
                CountFormatter::format(self::JOB_PINNED_LINES),
            );

        return sprintf(
            NameMark::fromStars("[%s left out of this saved log%s: %s. The task's log file has every line, unless *Write to Log File* was off for the run.]"),
            CountFormatter::withNoun($this->leftOutTotal, 'line is', 'lines are'),
            $kept,
            implode(', ', $parts),
        );
    }

    /**
     * The two logs as one, in the order their lines were written. Each is in order already,
     * so this walks them side by side, and a line of this process goes first on a tie.
     *
     * @param string[] $own
     * @param float[] $ownTimes
     * @param list<array{0: float, 1: string}> $children
     * @return string[]
     */
    private static function merged(array $own, array $ownTimes, array $children): array
    {
        $merged = [];
        $child = 0;
        $childCount = count($children);
        foreach ($own as $index => $line) {
            $at = $ownTimes[$index] ?? INF;
            while ($child < $childCount && $children[$child][0] < $at) {
                $merged[] = $children[$child][1];
                $child++;
            }
            $merged[] = $line;
        }
        for (; $child < $childCount; $child++) {
            $merged[] = $children[$child][1];
        }

        return $merged;
    }

    /**
     * Discards the job-level buffer without returning it. WebKernel calls it at the end of
     * an HTTP request, so the long-lived worker-mode singleton does not grow.
     */
    public function resetJobBuffer(): void
    {
        $this->jobBuffer = [];
        $this->jobTimes = [];
        $this->jobTail = [];
        $this->jobPinned = [];
        $this->pinnedByKind = [];
        $this->leftOut = [];
        $this->leftOutTotal = 0;
        $this->pinnedLeftOut = 0;
        $this->leftOutUntil = 0.0;
        $this->pinnedLeftOutFrom = 0.0;
    }

    /**
     * Adds a line to the job buffer with the time it was written.
     *
     * Past the head a warning or an error is pinned up to its caps, and any other line joins
     * the tail, whose oldest line is left out and counted by its kind once the tail is full.
     *
     * @param \Closure(): string $kind
     */
    private function appendToJob(string $line, bool $pinned, \Closure $kind): void
    {
        $at = microtime(true);
        if (count($this->jobBuffer) < self::JOB_HEAD_LINES) {
            $this->jobBuffer[] = $line;
            $this->jobTimes[] = $at;
            return;
        }
        if ($pinned) {
            $pinnedKind = $kind();
            $ofKind = $this->pinnedByKind[$pinnedKind] ?? 0;
            if ($ofKind < self::JOB_PINNED_PER_KIND && count($this->jobPinned) < self::JOB_PINNED_LINES) {
                $this->jobPinned[] = [$at, $line];
                $this->pinnedByKind[$pinnedKind] = $ofKind + 1;
                return;
            }
            $this->pinnedLeftOut++;
            $this->pinnedLeftOutFrom = $this->pinnedLeftOutFrom > 0.0 ? $this->pinnedLeftOutFrom : $at;
            $this->leaveOut($pinnedKind);
            return;
        }

        $this->jobTail[] = [$at, $line, $kind()];
        if (count($this->jobTail) <= self::JOB_TAIL_LINES) {
            return;
        }
        $oldest = array_key_first($this->jobTail);
        [$oldestAt, , $oldestKind] = $this->jobTail[$oldest];
        unset($this->jobTail[$oldest]);
        $this->leaveOut($oldestKind);
        $this->leftOutUntil = $oldestAt;
    }

    /** Counts one line left out of the job buffer, by kind for the first kinds seen. */
    private function leaveOut(string $kind): void
    {
        if (isset($this->leftOut[$kind]) || count($this->leftOut) < self::LEFT_OUT_KINDS * 4) {
            $this->leftOut[$kind] = ($this->leftOut[$kind] ?? 0) + 1;
        }
        $this->leftOutTotal++;
    }

    /**
     * What a line says with its varying parts dropped, the text before its first colon with
     * digits as `#`, such as `INFO [LibraryScanner] New file added` for every new file.
     */
    private static function stem(string $message): string
    {
        $colon = strpos($message, ': ');
        $stem = $colon !== false && $colon <= 80 ? substr($message, 0, $colon) : substr($message, 0, 80);

        return (string) preg_replace('/\d+/', '#', $stem);
    }

    /** A captured line without the level, time and job identity that a log record puts in front. */
    private static function withoutLinePrefix(string $line): string
    {
        return (string) preg_replace('/^\[[A-Z]+\] \S+ \S+ \S+: (?:\[job=[^\]]*\] )?/', '', $line, 1);
    }

    /**
     * @param string[] $buffer
     */
    private function appendCapped(array &$buffer, string $line, int $cap, bool &$truncated): void
    {
        if (count($buffer) >= $cap) {
            if (!$truncated) {
                $buffer[] = '[capture truncated at ' . $cap . ' lines]';
                $truncated = true;
            }
            return;
        }
        $buffer[] = $line;
    }
}

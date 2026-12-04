<?php

declare(strict_types=1);

namespace App\Tasks\Logging;

/**
 * Merges the lines another process wrote into a job's log with the lines its worker flushes,
 * in the order they were written.
 *
 * A job's log is its worker's capture, flushed when the run ends. The background runner says
 * while the run is still going that the worker waits for a folder, because a worker held in a
 * system call cannot say it, and that line is already stored when the worker flushes. Merging
 * by time puts it among the worker's lines where it happened, instead of before all of them
 * or nowhere.
 *
 * An entry is a line that starts with a level and a timestamp, with the lines after it that
 * do not. Each side keeps its own order, and an entry with no readable time stays with the
 * side's entry before it. On equal times the stored side comes first.
 */
final class JobLogInterleave
{
    /** The level bracket and the timestamp `LogClock` renders, fraction and offset included. */
    private const string ENTRY_PATTERN = '/^\[[A-Z]+\] (\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})(\.\d{1,6})?( [+-]\d{2}:\d{2})?: /';

    private function __construct() {}

    /** The stored log and the worker's flush as one log, in the order the lines were written. */
    public static function merge(string $stored, string $flushed): string
    {
        if (trim($stored) === '') {
            return $flushed;
        }
        if (trim($flushed) === '') {
            return $stored;
        }

        $left = self::entries($stored);
        $right = self::entries($flushed);
        $merged = [];
        $i = 0;
        $j = 0;
        while ($i < count($left) && $j < count($right)) {
            if ($left[$i]['time'] <= $right[$j]['time']) {
                $merged[] = $left[$i++]['text'];
            } else {
                $merged[] = $right[$j++]['text'];
            }
        }
        for (; $i < count($left); $i++) {
            $merged[] = $left[$i]['text'];
        }
        for (; $j < count($right); $j++) {
            $merged[] = $right[$j]['text'];
        }

        return implode("\n", $merged);
    }

    /** Only the entries `$category` wrote, as the bracket after the timestamp names it. */
    public static function entriesOf(string $log, string $category): string
    {
        $kept = [];
        foreach (self::entries($log) as $entry) {
            if (preg_match(self::ENTRY_PATTERN, $entry['text'], $match) === 1
                && str_starts_with(substr($entry['text'], strlen($match[0])), '[' . $category . '] ')) {
                $kept[] = $entry['text'];
            }
        }

        return implode("\n", $kept);
    }

    /**
     * The log split into entries, each carrying the time its first line names, or the time of
     * the entry before it when that line names none.
     *
     * @return list<array{time: float, text: string}>
     */
    private static function entries(string $log): array
    {
        $times = [];
        $texts = [];
        $time = -INF;
        foreach (explode("\n", $log) as $line) {
            $lineTime = self::lineTime($line);
            if ($lineTime !== null || $texts === []) {
                $time = $lineTime ?? $time;
                $times[] = $time;
                $texts[] = $line;
                continue;
            }
            $texts[count($texts) - 1] .= "\n" . $line;
        }

        $entries = [];
        foreach ($texts as $index => $text) {
            $entries[] = ['time' => $times[$index], 'text' => $text];
        }

        return $entries;
    }

    /** The Unix time a line was written to the millisecond, or null when it names none. */
    private static function lineTime(string $line): ?float
    {
        if (preg_match(self::ENTRY_PATTERN, $line, $match) !== 1) {
            return null;
        }
        $offset = $match[3] ?? '';
        $parsed = \DateTimeImmutable::createFromFormat(
            $offset === '' ? '!Y-m-d H:i:s' : '!Y-m-d H:i:s P',
            $match[1] . $offset,
        );
        if ($parsed === false) {
            return null;
        }

        return $parsed->getTimestamp() + (float) ('0' . ($match[2] ?? ''));
    }
}

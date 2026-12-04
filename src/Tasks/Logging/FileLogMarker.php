<?php

declare(strict_types=1);

namespace App\Tasks\Logging;

/**
 * Single source of truth for the per-file log reference marker.
 *
 * A batch job's job-level log in runtime.job_logs.raw_output does not embed each file's
 * per-file output. That text lives once in runtime.job_files.raw_output, and the job log
 * carries a compact marker line at the chronological position where the file was processed:
 *
 *     @@FILE_LOG_REF:12345@@
 *
 * The number is the runtime.job_files row id. At read time {@see TaskLogStitcher} expands
 * each marker back into the referenced per-file text, producing one seamless log without
 * writing the per-file bytes twice.
 *
 * Both sides of the contract, emit and parse, live here, so the literal marker string is
 * written nowhere else.
 */
final class FileLogMarker
{
    // There is no shared PATTERN constant, for two reasons. An `m` flag would disagree with
    // both readers below, which are single-line by contract, because under `/m` a marker
    // anywhere inside a multi-line string matches. And a pattern hidden behind a constant is
    // a pattern the mutation tool cannot plant its anchor mutants on, while the anchors are
    // the point of the shape: a coincidental `@@FILE_LOG_REF:1@@` inside a line of real log
    // text must never be mistaken for a marker.

    /**
     * Build the marker line for a runtime.job_files row id. The returned string is a
     * complete line with nothing else on it, ready to append to the job-log buffer.
     */
    public static function line(int $jobFileId): string
    {
        return '@@FILE_LOG_REF:' . $jobFileId . '@@';
    }

    /**
     * Extract the job_files row id from a single marker line, or null when the
     * line is not a marker.
     */
    public static function idFromLine(string $line): ?int
    {
        if (preg_match('/^@@FILE_LOG_REF:(\d+)@@$/', $line, $matches) !== 1) {
            return null;
        }
        return (int) $matches[1];
    }

    /**
     * Extract every referenced job_files row id from a whole job-log string, in order of
     * appearance. It sizes the run and batch-loads the referenced per-file logs while
     * stitching.
     *
     * It walks lines rather than running preg_match_all() over the whole log, which builds a
     * full-match array and a capture array before a single id is converted. A run with
     * hundreds of thousands of files would pay two arrays of short strings for a result that
     * is a list of ints.
     *
     * @return list<int>
     */
    public static function extractIds(string $jobLog): array
    {
        $ids = [];
        foreach (self::lines($jobLog) as $line) {
            $id = self::idFromLine($line);
            if ($id !== null) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * Yield the log's lines one at a time, rather than materializing them all the way
     * explode() would. A job log is as large as the run that produced it, and everything
     * reading one here walks it start to end.
     *
     * @return \Generator<int, string>
     */
    public static function lines(string $jobLog): \Generator
    {
        $length = strlen($jobLog);
        $offset = 0;

        while ($offset <= $length) {
            $newline = strpos($jobLog, "\n", $offset);
            if ($newline === false) {
                yield substr($jobLog, $offset);
                return;
            }
            yield substr($jobLog, $offset, $newline - $offset);
            $offset = $newline + 1;
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Core\Logging;

/**
 * What a log sink does after an append that wrote less than its line, under the lock it
 * holds for the line.
 *
 * A write that fills the disk keeps the part of the line that fit and reports that many
 * bytes. The next line written after the disk is freed would then join that part, and in a
 * file of JSON entries make both unreadable. {@see FileLogSink}, {@see LiveLogSink} and
 * {@see JobChildLog} cut the part off again, so a file always ends on a whole line.
 */
final class LogFileAppend
{
    private function __construct() {}

    /**
     * Cuts off the `$written` bytes a short write left at the end of the file. It raises
     * nothing, because it runs under the caller's lock, and a truncate that fails leaves
     * the part where it is.
     *
     * @param resource $handle
     */
    public static function cutShortWrite($handle, int $written): void
    {
        if ($written <= 0) {
            return;
        }
        $stat = @fstat($handle);
        if (is_array($stat) && $stat['size'] >= $written) {
            @ftruncate($handle, max(0, $stat['size'] - $written));
        }
    }
}

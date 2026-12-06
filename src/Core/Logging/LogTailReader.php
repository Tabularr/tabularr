<?php

declare(strict_types=1);

namespace App\Core\Logging;

use App\Config\SettingsRegistry;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\VisibleText;

/**
 * Bounded incremental reads shared by the settings and task log viewers.
 *
 * A live log runs to tens of MB, so nothing here loads a file whole. Every call is one
 * `fseek` and one `fread` of at most {@see SettingsRegistry::LOG_TAIL_CHUNK_BYTES}.
 *
 * The protocol is offset-based, and the client passes back the previous chunk's
 * `nextOffset`. A negative offset is a first read, which starts
 * {@see SettingsRegistry::LOG_TAIL_INITIAL_WINDOW_BYTES} before the end, aligned to a line
 * boundary, so the viewer opens on a bounded recent window. An offset beyond the current
 * size means the file shrank underneath the client, because rotation truncated or replaced
 * it, and is answered with the same fresh window and `reset = true`.
 *
 * A chunk larger than the per-poll cap drains through `truncated`. The chunk is cut back to
 * its last complete line, so the client never renders a torn line, and the client chains
 * follow-up polls until it catches up. A single line longer than the whole cap is returned
 * torn, and the client buffers it as a partial until its terminator arrives.
 */
final class LogTailReader
{
    /**
     * One bounded read of `$path` from `$offset`, where a negative offset is the first read.
     *
     * A failure is normal, because rotation renames the file between polls, so the
     * controller maps one to a 404 and the client re-opens.
     *
     * @return Result<LogTailChunk>
     */
    public function read(string $path, int $offset, string $previousIdentity = ''): Result
    {
        clearstatcache(true, $path);
        if (!is_file($path)) {
            return Result::fileNotFoundFailure('Log file not found: ' . LogText::path($path), LogLevel::Notice);
        }
        $fp = @fopen($path, 'rb');
        if ($fp === false) {
            return Result::fileSystemFailure('Could not open log file: ' . LogText::path($path), LogLevel::Warning);
        }
        $stat = fstat($fp);
        if ($stat === false) {
            fclose($fp);
            return Result::fileSystemFailure('Could not stat log file: ' . LogText::path($path), LogLevel::Warning);
        }
        $size = $stat['size'];
        $identity = $stat['ino'] !== 0 ? $stat['dev'] . ':' . $stat['ino'] : '';

        $reset = $offset > $size || ($previousIdentity !== '' && $identity !== '' && $previousIdentity !== $identity);
        $isWindowStart = $offset < 0 || $reset;
        $start = $isWindowStart
            ? max(0, $size - SettingsRegistry::LOG_TAIL_INITIAL_WINDOW_BYTES)
            : $offset;

        $toRead = min(SettingsRegistry::LOG_TAIL_CHUNK_BYTES, $size - $start);
        $data = '';
        if ($toRead > 0) {
            fseek($fp, $start);
            $readRaw = fread($fp, $toRead);
            if ($readRaw === false) {
                fclose($fp);
                return Result::fileSystemFailure('Could not read log file: ' . LogText::path($path), LogLevel::Warning);
            }
            $data = $readRaw;
        }
        fclose($fp);

        // A window start usually lands mid-line, so the read drops through the first
        // terminator and the view begins on a whole line. A chunk with no terminator, which
        // is one line longer than the window, stays as it is.
        if ($isWindowStart && $start > 0) {
            $firstNewline = strpos($data, "\n");
            if ($firstNewline !== false) {
                $start += $firstNewline + 1;
                $data = substr($data, $firstNewline + 1);
            }
        }

        // When more bytes were available than one chunk carries, the chunk is cut back to
        // the last complete line, so the client never renders a torn line mid-append. A
        // capped chunk with no terminator is returned torn, as the class docblock says.
        if ($start + strlen($data) < $size) {
            $lastNewline = strrpos($data, "\n");
            if ($lastNewline !== false) {
                $data = substr($data, 0, $lastNewline + 1);
            }
        }

        $nextOffset = $start + strlen($data);

        return Result::successWithObject(new LogTailChunk(
            chunk: VisibleText::validUtf8($data),
            startOffset: $start,
            nextOffset: $nextOffset,
            fileSize: $size,
            reset: $reset,
            truncated: $nextOffset < $size,
            identity: $identity,
        ));
    }
}

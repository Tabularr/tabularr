<?php

declare(strict_types=1);

namespace App\Core\Logging;

/**
 * One bounded read of a live log file, as returned by {@see LogTailReader::read()}.
 *
 * The client polls with the previous `$nextOffset`. `$reset` says the file shrank underneath
 * that offset, because rotation renamed or truncated it, so the chunk is a fresh tail window
 * rather than a continuation and the client clears what it has rendered. `$truncated` says
 * more bytes were already available than one chunk carries, so the client may chain an
 * immediate follow-up poll instead of waiting for the next tick.
 */
final readonly class LogTailChunk
{
    public function __construct(
        public string $chunk,
        public int    $startOffset,
        public int    $nextOffset,
        public int    $fileSize,
        public bool   $reset,
        public bool   $truncated,
        public string $identity = '',
    ) {}
}

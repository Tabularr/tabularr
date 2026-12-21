<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

use App\Config\AppDataRoot;

/**
 * A person's request that the background runner give its cached memory back, as a count of the
 * requests made, which one file holds.
 *
 * Release Cached Memory runs in a web worker, which cannot reach into the runner's process, so
 * the worker counts its request in this file and the runner releases at its next pass when the
 * count is higher than the last one it answered. A count rather than the file's modification time
 * tells two requests apart within one second. A file that cannot be written costs only that
 * release, because the runner still gives its memory back once it has been idle for the idle
 * window.
 */
final class RunnerReleaseRequest
{
    /** The file name under the runtime directory. */
    public const string FILE_NAME = AppDataRoot::RUNNER_RELEASE_REQUEST;

    public function __construct(
        private readonly string $path,
    ) {}

    /** Asks the background runner to release its cached memory at its next pass. */
    public function ask(): void
    {
        if (!is_dir(dirname($this->path))) {
            @mkdir(dirname($this->path), 0775, true);
        }
        // A read in the middle of the write finds no count and answers at the next pass.
        @file_put_contents($this->path, (string) (($this->latest() ?? 0) + 1), LOCK_EX);
    }

    /**
     * The count of the newest request, or null when nobody has asked. A file an earlier version
     * touched without writing a count, or one read while it is written, counts as 0.
     */
    public function latest(): ?int
    {
        clearstatcache(true, $this->path);
        $text = @file_get_contents($this->path);
        if ($text === false) {
            return null;
        }
        $text = trim($text);

        return ctype_digit($text) ? (int) $text : 0;
    }
}

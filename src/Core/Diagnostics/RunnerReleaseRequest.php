<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

/**
 * A person's request that the background runner give its cached memory back, as one file's
 * modification time.
 *
 * Release Cached Memory runs in a web worker, which cannot reach into the runner's process, so
 * the worker touches this file and the runner releases at its next pass when the file is newer
 * than the last request it answered. A file that cannot be written costs only that release,
 * because the runner still gives its memory back once it has been idle for the idle window.
 */
final class RunnerReleaseRequest
{
    /** The file name under the runtime directory. */
    public const string FILE_NAME = 'runner-release.request';

    public function __construct(
        private readonly string $path,
    ) {}

    /** Asks the background runner to release its cached memory at its next pass. */
    public function ask(): void
    {
        if (!@touch($this->path)) {
            @mkdir(dirname($this->path), 0775, true);
            @touch($this->path);
        }
    }

    /** The Unix time of the newest request, or null when nobody has asked. */
    public function askedAt(): ?int
    {
        clearstatcache(true, $this->path);
        $mtime = @filemtime($this->path);

        return $mtime === false ? null : $mtime;
    }
}

<?php

declare(strict_types=1);

namespace App\Library\Watch;

use App\Core\Models\Result;

/**
 * A source of filesystem change lines for {@see WatchDuty}, read inside the background runner.
 * Each instance serves one watch generation, from one `start()` to its `stop()`, and is then
 * discarded. Nothing here may block past the read timeout, because the runner's scheduling
 * waits on the same thread.
 */
interface WatchBackend
{
    /**
     * Starts watching the paths the backend was built with. The duty calls `stop()` after a
     * failed start, so a start that fails partway leaves its cleanup to it.
     *
     * @return Result<null>
     */
    public function start(): Result;

    /**
     * Returns the complete `<events>|<path>` lines and diagnostic lines that arrive within the
     * timeout.
     *
     * @return array{events: list<string>, errors: list<string>}
     */
    public function readLines(float $timeoutSeconds): array;

    public function isRunning(): bool;

    /** Releases every watch resource, and is safe before a start, after a failed one and twice. */
    public function stop(): void;

    /** Whether a directory created after the start is watched without a restart. */
    public function watchesNewDirectories(): bool;

    /** Whether the host caps the watched directories, so the duty counts the scope against it. */
    public function hasWatchLimit(): bool;

    /** The name that log lines about the backend carry, and the category of its diagnostic lines. */
    public function name(): string;
}

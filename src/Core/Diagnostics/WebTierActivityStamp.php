<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use App\Core\Utils\MonotonicClock;

/**
 * When the web tier last served a request that counts as activity, a person using the app
 * rather than a page refreshing itself, as {@see WorkerActivity::countsAsActivity()} decides,
 * as one file's mtime.
 *
 * {@see WorkerActivity} answers that for one process and cannot be read from another. A
 * worker's idle clock reaches the outside only through a release probe, and that probe is
 * the call {@see \App\Scheduling\IdleMemoryReleaser} avoids making on every tick. This file
 * is the shared reading: any worker stamps it, and the releaser stats it once per pass.
 * {@see \App\Scheduling\RunnerMemoryReleaseDuty} reads it too, so the background runner gives
 * its own memory back only once nobody has used the app for the same window.
 *
 * It is one file for the whole tier, because every reader wants the newest activity across
 * the pool and none wants a worker id. A worker that dies leaves a stamp that is old, so
 * nothing is pruned.
 */
final class WebTierActivityStamp
{
    /** The file name under the runtime directory. */
    public const string FILE_NAME = AppDataRoot::WEB_ACTIVITY_STAMP;

    /** The monotonic reading of this process's last stamp, or null until it has made one. */
    private ?float $stampedAt = null;

    public function __construct(
        private readonly string $path,
        private readonly MonotonicClock $clock,
    ) {}

    /**
     * Records that this worker served a counted request.
     *
     * A stamp that cannot be written leaves the releaser reading an older activity time, and
     * the worker-side idle guard still refuses a release the worker is too busy for. A
     * failure therefore costs a probe rather than a dropped cache, and is not worth a log
     * line on a path that runs on every request.
     */
    public function stamp(): void
    {
        $now = $this->clock->now();
        if ($this->stampedAt !== null && ($now - $this->stampedAt) < SettingsRegistry::WEB_ACTIVITY_STAMP_THROTTLE_SECONDS) {
            return;
        }

        $this->stampedAt = $now;

        if (!@touch($this->path)) {
            @mkdir(dirname($this->path), 0775, true);
            @touch($this->path);
        }
    }

    /** The Unix time of the newest stamp any worker made, or null when there is none. */
    public function lastActivityAt(): ?int
    {
        clearstatcache(true, $this->path);
        $mtime = @filemtime($this->path);

        return $mtime === false ? null : $mtime;
    }
}

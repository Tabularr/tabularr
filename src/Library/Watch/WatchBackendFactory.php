<?php

declare(strict_types=1);

namespace App\Library\Watch;

use App\Core\Platform\HostPlatform;

/**
 * Builds a fresh backend for each generation of watched paths: {@see DirectoryChangeWatch} on
 * Windows, {@see FsWatchProcess} on macOS and {@see InotifyWaitProcess} everywhere else.
 */
class WatchBackendFactory
{
    private readonly HostPlatform $platform;

    /** @param ?HostPlatform $platform The running host when null, and a test seam. */
    public function __construct(?HostPlatform $platform = null)
    {
        $this->platform = $platform ?? HostPlatform::current();
    }

    /**
     * Whether the backends this factory builds use one kernel watch per folder, which is
     * {@see InotifyWaitProcess}. It answers before any backend is built, so the watcher can fill
     * the limit first.
     */
    public function limitsWatches(): bool
    {
        return !$this->platform->isWindows() && $this->platform !== HostPlatform::MacOs;
    }

    /** @param list<string> $paths */
    public function forPaths(array $paths): WatchBackend
    {
        if ($this->platform->isWindows()) {
            return new DirectoryChangeWatch($paths, Kernel32DirectoryChanges::shared(), ChildProcessDirectoryHandleOpener::forThisProcess());
        }

        if ($this->platform === HostPlatform::MacOs) {
            return new FsWatchProcess($paths);
        }

        return new InotifyWaitProcess($paths);
    }
}

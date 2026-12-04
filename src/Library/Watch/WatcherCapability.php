<?php

declare(strict_types=1);

namespace App\Library\Watch;

use App\Core\Platform\HostPlatform;
use App\Tools\Provisioning\HostPackage;
use App\Tools\Provisioning\HostPackageManager;

/**
 * Answers whether this host can watch the filesystem, and is the single source of truth for
 * that decision. {@see WatchDuty} reads it to decide whether to start a backend, and the
 * libraries settings page reads it to show an inactive-on-this-host notice.
 *
 * | Host | Supported when |
 * |---|---|
 * | Linux | `inotifywait` is on `PATH` |
 * | macOS | `fswatch` is on `PATH`, which Homebrew installs |
 * | Windows | FFI loads {@see Kernel32DirectoryChanges} |
 * | Any other | Never |
 *
 * On Linux it detects the `inotifywait` binary rather than the kernel facility. inotify has
 * been in every Linux kernel since 2.6.13 and no Linux host this app runs on lacks it. What a host
 * commonly lacks is `inotify-tools`, the userspace package providing `inotifywait`, which
 * Debian and Ubuntu do not install by default and which this app shells out to. This class's
 * reason strings and every message built from them therefore name the package, because saying
 * the host does not support inotify sends an operator looking for a kernel or filesystem
 * problem that is not there. The install commands in that reason are
 * {@see HostPackageManager}'s, so they name this host's package manager.
 *
 * The per-path `inotify_enabled` flag stays settable on every platform, so a config edited on
 * Windows still drives a Linux or Docker deployment. This class reports only whether the
 * running server can act on it.
 *
 * It has no dependency and no state beyond a memo of each host-immutable probe, so it is safe
 * as a shared singleton and simple to unit-test.
 */
class WatcherCapability
{
    /** The lazy memo of the inotifywait lookup, which is host-immutable rather than config. */
    private ?bool $inotifyWaitAvailable = null;

    private readonly HostPlatform $platform;

    /** @var (\Closure(): bool)|null Test seam: overrides the real inotifywait PATH probe. */
    private readonly ?\Closure $inotifyWaitProbe;

    /** The lazy memo of whether FFI loads the Windows binding, which is fixed for the process. */
    private ?bool $windowsBindingAvailable = null;

    /** @var (\Closure(): bool)|null Test seam: overrides the real Windows binding probe. */
    private readonly ?\Closure $windowsBindingProbe;

    /** The lazy memo of the fswatch lookup on macOS. */
    private ?bool $fswatchAvailable = null;

    /** @var (\Closure(): bool)|null Test seam: overrides the real fswatch PATH probe. */
    private readonly ?\Closure $fswatchProbe;

    /** Read only when a reason names the install commands, which on Windows never happens. */
    private ?HostPackageManager $packageManager;

    /**
     * Every parameter defaults to the real host and serves as a test seam, so the container
     * autowires this with no arguments and `new WatcherCapability(...)` stays permitted for
     * the container and the tests.
     *
     * @param (\Closure(): bool)|null $inotifyWaitProbe Overrides the inotifywait PATH probe.
     * @param (\Closure(): bool)|null $windowsBindingProbe Overrides the Windows binding probe.
     * @param (\Closure(): bool)|null $fswatchProbe Overrides the fswatch PATH probe.
     */
    public function __construct(
        ?HostPlatform $platform = null,
        ?\Closure $inotifyWaitProbe = null,
        ?HostPackageManager $packageManager = null,
        ?\Closure $windowsBindingProbe = null,
        ?\Closure $fswatchProbe = null,
    ) {
        $this->platform = $platform ?? HostPlatform::current();
        $this->inotifyWaitProbe = $inotifyWaitProbe;
        $this->packageManager = $packageManager;
        $this->windowsBindingProbe = $windowsBindingProbe;
        $this->fswatchProbe = $fswatchProbe;
    }

    /**
     * Whether this host can run the watcher: Linux with `inotifywait` on PATH, macOS with
     * `fswatch` on PATH, or Windows where FFI loads the kernel32 binding.
     */
    public function isSupported(): bool
    {
        if ($this->platform->isWindows()) {
            return $this->hasWindowsBinding();
        }
        if ($this->platform === HostPlatform::MacOs) {
            return $this->hasFswatch();
        }

        return $this->isLinux() && $this->hasInotifyWait();
    }

    /**
     * The reason the host cannot watch, for the settings notice and the supervisor log line.
     * It is the empty string when the host is supported.
     */
    public function unsupportedReason(): string
    {
        if ($this->platform->isWindows()) {
            return $this->hasWindowsBinding()
                ? ''
                : "the FFI extension cannot reach kernel32. Check that the runtime's php.ini loads php_ffi.dll and sets ffi.enable=1";
        }
        if ($this->platform === HostPlatform::MacOs) {
            if ($this->hasFswatch()) {
                return '';
            }
            $this->packageManager ??= HostPackageManager::forThisHost();

            return 'the fswatch binary is not on PATH. '
                . $this->packageManager->instruction([HostPackage::Fswatch])->sentence();
        }
        if (!$this->isLinux()) {
            return 'Tabularr cannot monitor folders for changes on ' . $this->platform->familyName();
        }
        if (!$this->hasInotifyWait()) {
            // Names the package rather than the capability. The kernel is never the problem
            // here, and the missing piece is inotify-tools. See the class docblock.
            $this->packageManager ??= HostPackageManager::forThisHost();

            return 'the inotifywait binary is not on PATH. '
                . $this->packageManager->instruction([HostPackage::InotifyTools])->sentence();
        }
        return '';
    }

    /**
     * Whether this host is one install of inotify-tools away from watching.
     *
     * It is narrower than `!isSupported()`, which is also true on a host with no watcher, where
     * the `inotify_enabled` flag is inert so a config edited on a development host can drive
     * a Linux deployment, and on Windows without FFI.
     * {@see InotifyToolsHealthCheck} asks this instead, so it does not report that design as a
     * fault: Linux, with the userspace package absent.
     */
    public function isMissingInotifyTools(): bool
    {
        return $this->isLinux() && !$this->hasInotifyWait();
    }

    /**
     * The package one install away from watching on this host: inotify-tools on Linux and
     * fswatch on macOS, or null when the watcher's tool is present or none can be installed.
     */
    public function missingWatcherPackage(): ?HostPackage
    {
        if ($this->isMissingInotifyTools()) {
            return HostPackage::InotifyTools;
        }

        return $this->platform === HostPlatform::MacOs && !$this->hasFswatch() ? HostPackage::Fswatch : null;
    }

    /**
     * The kernel's per-user inotify watch limit from `fs.inotify.max_user_watches`, or null
     * when it cannot be read on a host that is not Linux or whose proc entry is absent.
     */
    public function maxUserWatches(): ?int
    {
        if (!$this->isLinux()) {
            return null;
        }
        $raw = @file_get_contents('/proc/sys/fs/inotify/max_user_watches');
        if ($raw === false) {
            return null;
        }
        $trimmed = trim($raw);
        if ($trimmed === '' || !ctype_digit($trimmed)) {
            return null;
        }
        return (int) $trimmed;
    }

    private function isLinux(): bool
    {
        return $this->platform === HostPlatform::Linux;
    }

    private function hasWindowsBinding(): bool
    {
        return $this->windowsBindingAvailable ??= $this->windowsBindingProbe !== null
            ? ($this->windowsBindingProbe)()
            : Kernel32DirectoryChanges::shared() !== null;
    }

    private function hasFswatch(): bool
    {
        if ($this->fswatchAvailable !== null) {
            return $this->fswatchAvailable;
        }
        if ($this->fswatchProbe !== null) {
            return $this->fswatchAvailable = ($this->fswatchProbe)();
        }
        $found = shell_exec('command -v fswatch 2>/dev/null');

        return $this->fswatchAvailable = is_string($found) && trim($found) !== '';
    }

    private function hasInotifyWait(): bool
    {
        if ($this->inotifyWaitAvailable !== null) {
            return $this->inotifyWaitAvailable;
        }
        // Only reached on Linux in practice, because isSupported() and unsupportedReason()
        // gate on isLinux() first, and the guard keeps a probe from shelling out on Windows.
        if (!$this->isLinux()) {
            $this->inotifyWaitAvailable = false;
            return false;
        }
        if ($this->inotifyWaitProbe !== null) {
            $this->inotifyWaitAvailable = ($this->inotifyWaitProbe)();
            return $this->inotifyWaitAvailable;
        }
        $found = shell_exec('command -v inotifywait 2>/dev/null');
        $this->inotifyWaitAvailable = is_string($found) && trim($found) !== '';
        return $this->inotifyWaitAvailable;
    }
}

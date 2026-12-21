<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

/**
 * One package's line on the settings card: what is installed, what is pinned, and
 * whether the binaries actually run right now.
 *
 * The last two are separate questions and the card states both, because they disagree in
 * two cases. A package can run without this app having installed it, where the user already
 * has MKVToolNix from its own installer, and reporting only "Not installed" would push them
 * into a 30 MB download they do not need. A package can be installed by this app and still
 * not run, where the managed tree was deleted by hand or quarantined by antivirus, and
 * reporting only the marker would hide the Update control behind an "Installed" label.
 */
final readonly class ToolInstallStatus
{
    /**
     * @param list<string> $missingTools Labels of this package's executables that will not
     *                                   run from anywhere, whether managed, on PATH, or in a
     *                                   well-known directory. Empty means the package works.
     * @param bool $runsManagedCopy Whether every executable that runs is the copy this app
     *                              installed. A custom path or a copy on PATH is another.
     * @param bool $usesManagedCopy Whether any executable that runs is the copy this app installed.
     * @param list<string> $emptyTools Labels of the executables among `$missingTools` whose program
     *                                 is there and empty, as an antivirus leaves one it removed.
     * @param int $downloadedBytes The bytes an install that stopped left, which the next one goes on from.
     */
    public function __construct(
        public ToolPackage $package,
        public ?string     $installedVersion,
        public string      $availableVersion,
        public int         $downloadBytes,
        public ?string     $resolvedPath,
        public array       $missingTools,
        public bool        $runsManagedCopy = false,
        public bool        $usesManagedCopy = false,
        public array       $emptyTools = [],
        public int         $downloadedBytes = 0,
    ) {}

    public function state(): ToolInstallState
    {
        if ($this->installedVersion === null) {
            return ToolInstallState::NotInstalled;
        }

        return $this->installedVersion === $this->availableVersion
            ? ToolInstallState::UpToDate
            : ToolInstallState::UpdateAvailable;
    }

    /** Whether this app installed a version before the pinned one. An older build of the app pins an older one. */
    public function isOlderThanThePin(): bool
    {
        return $this->installedVersion !== null && version_compare($this->installedVersion, $this->availableVersion, '<');
    }

    /** Whether every executable in this package can be run right now, from anywhere. */
    public function isRunnable(): bool
    {
        return $this->missingTools === [];
    }

    /** The version this app installed, while that copy is the one that runs, or ''. */
    public function runningVersion(): string
    {
        return $this->runsManagedCopy ? $this->installedVersion ?? '' : '';
    }

    /**
     * Whether the working copy came from somewhere other than this app.
     *
     * A runnable package with no marker earns the "already on this system" note, because an
     * install this app did not perform is as good as one it did.
     */
    public function isProvidedBySystem(): bool
    {
        return $this->installedVersion === null && $this->isRunnable();
    }
}

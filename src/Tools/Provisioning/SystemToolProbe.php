<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

use App\Core\Process\ExecutableSearch;

/**
 * Answers whether this machine already provides a whole tool package on its own.
 *
 * The install-time counterpart of {@see ToolInstallStatus::isProvidedBySystem()}. The in-app
 * Install button can ask {@see ToolInventory}, which asks
 * {@see \App\Core\Process\ToolAvailability}, but `bin/install-tool.php` runs during
 * setup.exe, before config.json or a container exists, so it cannot. It shares the search
 * mechanics through {@see ExecutableSearch}, which keeps the two answers from drifting on
 * PATHEXT, the well-known directories, or the execute bit.
 *
 * The setup.exe checkboxes are checked by default, because a box with none of these tools is
 * the common case. On a machine that already has all three, leaving the defaults alone would
 * fetch 68 MB and place a managed copy that discovery then prefers, taking over three
 * working tools from a checkbox the user never thought about.
 *
 * The app's own managed tree is not an answer, because this asks about the system.
 * {@see ToolInstaller::isCurrent()} already skips a managed copy at the pinned version, and
 * an out-of-date managed copy is what an upgrade should replace.
 *
 * `PATH` here is the installer's environment, and the app runs as a service under the machine
 * environment. A tool on the running user's personal PATH and nowhere else is seen as present
 * here and not by the service. Every skip is written to install.log, because the cost of
 * being wrong is one click on Settings, Media Tools, Install, on a card that says the tool is
 * not running.
 */
final class SystemToolProbe
{
    private readonly ExecutableSearch $search;

    /**
     * @param list<string> $wellKnownDirectories Absolute directories, `%VAR%` placeholders
     *        allowed. Required, not defaulted; see {@see self::default()}.
     */
    public function __construct(private readonly array $wellKnownDirectories)
    {
        $this->search = new ExecutableSearch();
    }

    /**
     * The probe as the installer needs it: `PATH` plus the real well-known directories.
     *
     * A named constructor rather than a default parameter value. With the list defaulted, a
     * test that means "nothing is installed" searches the machine's
     * `%ProgramFiles%\MKVToolNix`, so on a developer box the negative cases pass for the
     * wrong reason and go on passing after the probe stops working. An explicit argument
     * forces every caller, test or otherwise, to say which machine it is asking about.
     *
     * `ToolLocator` reaches the same end with a defaulted parameter its tests override,
     * because PHP-DI builds it and skips optional parameters. Nothing autowires this class.
     */
    public static function default(): self
    {
        return new self(ExecutableSearch::WINDOWS_WELL_KNOWN_DIRS);
    }

    /**
     * True only when every executable in the package resolves.
     *
     * All or nothing, because MKVToolNix is three binaries and a half-present package is a
     * broken one. Skipping the download because `mkvmerge` is on PATH would leave every
     * track edit failing on a missing `mkvpropedit`.
     */
    public function providesEntirePackage(ToolPackage $package): bool
    {
        foreach ($package->tools() as $tool) {
            if ($this->locate($tool->value) === null) {
                return false;
            }
        }

        return true;
    }

    /** Where a system copy of one executable would run from, or null. */
    private function locate(string $program): ?string
    {
        return $this->search->locate($program)
            ?? $this->search->locateInDirectories($program, $this->wellKnownDirectories);
    }
}

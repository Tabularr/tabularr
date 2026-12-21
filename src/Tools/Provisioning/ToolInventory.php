<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\ToolAvailability;
use App\Core\Process\ToolLocation;
use App\Core\Process\ToolSource;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;

/**
 * For each package: what is pinned, what is installed, and what runs.
 *
 * The settings card and the install task read the same state, so they cannot disagree. The
 * card reads whether to offer Install or Update there, and the task decides whether the
 * work is already done. A comparison held in two places lets the button offer an
 * update the run then declines as a no-op.
 *
 * Runnability comes from {@see ToolAvailability} rather than a fresh probe, so the card
 * reports what a task finds when it shells out. That includes the well-known directory
 * search, which is why a normally installed MKVToolNix shows as working here.
 */
final class ToolInventory
{
    public function __construct(
        private readonly ToolDownloadCatalog $catalog,
        private readonly ToolAvailability    $availability,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * Whether this app installs the three media tools on this machine.
     *
     * Windows only, which is a statement about the catalog. On Linux these three come from
     * apt, patched and updated by the distro, and a private copy under the data root would
     * shadow that for no gain. The card shows the apt line instead.
     */
    public function supportsThisPlatform(): bool
    {
        return HostPlatform::current()->isWindows();
    }

    /**
     * Whether this app installs the package on this machine: every package on Windows, and
     * dovi_tool and the speech language model on every system that has a build of them, because
     * no package manager carries them.
     */
    public function installsOnThisHost(ToolPackage $package): bool
    {
        return $this->catalog->offersOnThisHost($package);
    }

    /**
     * The media tools this app installs on this machine, which Install Everything Missing
     * installs: all three on Windows and none elsewhere. dovi_tool and the speech language model
     * are left to their own buttons, because one task needs each, so a machine without them is
     * missing nothing.
     *
     * @return list<ToolPackage>
     */
    public function mediaToolsInstalledOnThisHost(): array
    {
        return array_values(array_filter(
            $this->catalog->packagesOfferedOnThisHost(),
            static fn(ToolPackage $package): bool => $package->isMediaTool(),
        ));
    }

    /** @return list<ToolInstallStatus> */
    public function statuses(): array
    {
        $statuses = [];
        foreach (ToolPackage::cases() as $package) {
            $statuses[] = $this->status($package);
        }

        return $statuses;
    }

    public function status(ToolPackage $package): ToolInstallStatus
    {
        $download = $this->catalog->find($package);

        $missing = [];
        $empty = [];
        $resolved = null;
        $managed = true;
        $anyManaged = false;
        foreach ($package->tools() as $tool) {
            $location = $this->availability->location($tool);
            if ($location === null) {
                $missing[] = $tool->label();
                if ($this->availability->emptyProgram($tool) !== null) {
                    $empty[] = $tool->label();
                }
                continue;
            }

            // The first one that resolves, so the card can say where the package is
            // running from without listing three near-identical paths for MKVToolNix.
            $resolved ??= $location->path;
            $isManaged = self::isManagedCopy($package, $location);
            $managed = $managed && $isManaged;
            $anyManaged = $anyManaged || $isManaged;
        }

        $installedVersion = ToolInstallMarker::version($package, $problem);
        Result::success($problem ?? '', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);
        return new ToolInstallStatus(
            package: $package,
            installedVersion: $installedVersion,
            availableVersion: $download === null ? '' : $download->version,
            downloadBytes: $download === null ? 0 : $download->totalBytes(),
            resolvedPath: $resolved,
            missingTools: $missing,
            runsManagedCopy: $resolved !== null && $managed,
            usesManagedCopy: $anyManaged,
            emptyTools: $empty,
            downloadedBytes: $download === null ? 0 : UnfinishedDownloads::bytesOf($download->files()),
        );
    }

    /** A custom path may name this app's own copy, so the folder answers rather than the source. */
    private static function isManagedCopy(ToolPackage $package, ToolLocation $location): bool
    {
        return $location->source === ToolSource::Managed
            || PathNormalizer::isAncestorOrEqualOnDisk(ManagedToolPaths::packageDir($package), $location->path);
    }
}

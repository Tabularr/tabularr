<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

/**
 * What the app-installed copy of a package is, relative to what the catalog pins.
 *
 * Three states and no fourth, because the button is an offer, an upgrade, or absent.
 * Installed but broken is not a state here. {@see ToolInstallStatus} answers runnability
 * separately, and folding the two would make the button's label depend on a filesystem probe
 * that says nothing about which release is on the box.
 */
enum ToolInstallState: string
{
    /** No marker: this app has never installed this package (it may still be on PATH). */
    case NotInstalled = 'not-installed';

    /** The installed version is the one the catalog pins, so a re-install is a no-op. */
    case UpToDate = 'up-to-date';

    /** Installed, but the catalog now pins a different version. */
    case UpdateAvailable = 'update-available';

    /**
     * Whether pressing the button does work.
     *
     * {@see ToolInstaller::install()} answers a no-op for a current install, so offering the
     * control in that state would promise a download that never happens.
     */
    public function isActionable(): bool
    {
        return $this !== self::UpToDate;
    }

    /** The button's wording, which is why the states are distinguished. */
    public function actionLabel(): string
    {
        return match ($this) {
            self::NotInstalled    => 'Install',
            self::UpdateAvailable => 'Update',
            self::UpToDate        => 'Installed',
        };
    }
}

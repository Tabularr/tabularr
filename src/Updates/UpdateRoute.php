<?php

declare(strict_types=1);

namespace App\Updates;

/**
 * How this installation installs a release when a person chooses Install Update, which
 * {@see UpdateInstaller::route()} decides.
 */
enum UpdateRoute
{
    /** A Windows service on an administrator's or Windows' own account, which runs Setup itself. */
    case WindowsSetup;

    /** The Windows Desktop shape, which starts Setup through Windows' administrator prompt. */
    case WindowsPrompt;

    /**
     * A Windows service on an account that is not an administrator, which downloads and checks the
     * installer and asks the tray icon of a signed-in person to start it, or hands the file over.
     */
    case WindowsTray;

    /** A Linux package whose root updater installs the release with the package manager. */
    case LinuxPackage;

    /** The Mac app, which replaces itself with the app in the release's checked disk image. */
    case MacApp;

    /** Any other installation, which is told how to install the release itself. */
    case None;
}

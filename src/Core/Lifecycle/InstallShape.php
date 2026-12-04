<?php

declare(strict_types=1);

namespace App\Core\Lifecycle;

use App\Core\AppVersion;

/**
 * How this Windows installation is supervised: as a service, or inside a user's session.
 *
 * | case      | what a user is shown                                  |
 * |-----------|-------------------------------------------------------|
 * | `Service` | Tabularr Server, running as a Windows service         |
 * | `Desktop` | Tabularr Desktop, which runs the Server for you       |
 *
 * {@see self::label()} owns those words, and nothing else spells them, or the wizard, the
 * tray and the app drift apart.
 *
 * The launcher advertises the shape through {@see self::ENV}, the way
 * {@see LifecycleSupervision} advertises that a supervisor exists. The WinSW manifest and
 * the scheduled-task manifest each pass `-InstallShape` to `deploy/run-app.ps1`, which
 * exports it before the server starts. It is a property of the process, inherited at launch,
 * and never a Caddyfile `env` directive, which populates the request environment alone and
 * is invisible at boot.
 *
 * The shape decides one thing that is not cosmetic. The Desktop shape's scheduled task does
 * not run elevated, because UAC gives an administrator two tokens and drive mappings belong
 * to the unelevated one, so an elevated task would stop seeing the `Z:` that running inside
 * the user's session exists to reach. An unelevated process cannot `CreateProcess` an
 * executable whose manifest requires elevation, which Windows refuses with
 * ERROR_ELEVATION_REQUIRED, 740, and setup.exe is such an executable. The in-app update can
 * download and verify a release in that shape but cannot launch it, and
 * {@see \App\Updates\UpdateInstaller::launch()} says so, naming the file it prepared, rather
 * than reporting error 740 at the end of a progress bar.
 *
 * That property is asked for by name through {@see self::runsUnelevated()} rather than by
 * comparing against a case, so a third shape is handled in one place.
 *
 * An unknown shape is `null`, and a caller treats it as carrying on unchanged. A development
 * run, a Docker container, the Debian package and any install predating the shape choice all
 * export nothing. Guessing `desktop` would break self-updates on every existing service
 * install, and guessing `service` would put the wrong advice in front of the user who needs
 * the right one.
 *
 * @see docs/DESKTOP.md "Install shapes"
 * @see docs/NETWORK_STORAGE.md
 * @see deploy/windows/tabularr-task.xml
 */
enum InstallShape: string
{
    /** The WinSW Windows service. It starts at boot and sees no logon session's drive letters. */
    case Service = 'service';

    /**
     * A per-user triggerless scheduled task that Tabularr Desktop starts on demand.
     *
     * It sees that user's mounts and cannot get an elevated token. How long it runs depends
     * on two settings the Desktop app owns, and none of them change what this case means,
     * which is the session and the token.
     */
    case Desktop = 'desktop';

    /** Exported by `deploy/run-app.ps1`, from the manifest that launched it. */
    public const string ENV = 'APP_INSTALL_SHAPE';

    /**
     * Whether this shape's server runs without an elevated token.
     *
     * It is why the in-app update stops after verifying the download. It is a question about
     * the property rather than a comparison against cases, so adding a third shape is a
     * change in one place.
     */
    public function runsUnelevated(): bool
    {
        return match ($this) {
            self::Service => false,
            self::Desktop => true,
        };
    }

    /** The user-facing name, spelled here and nowhere else. */
    public function label(): string
    {
        return match ($this) {
            self::Service => AppVersion::NAME . ' Server (Windows service)',
            self::Desktop => AppVersion::NAME . ' Desktop',
        };
    }

    /**
     * How this installation describes itself mid-sentence, after "This installation".
     *
     * It words the update hand-off, which says why it cannot run the installer without the
     * user having to know what a scheduled task is.
     */
    public function selfDescription(): string
    {
        return match ($this) {
            self::Service => 'runs as a Windows service',
            self::Desktop => 'runs under your Windows account, started by ' . AppVersion::NAME . ' Desktop',
        };
    }

    /**
     * The shape this process was launched in, or null when nothing advertised one.
     *
     * An unrecognized value is null rather than a failure, because the shape only words a
     * message and a launcher from a later version spelling it something new must not take a
     * working install down. An install upgraded mid-flight looks the same for a few seconds,
     * while a task registered by the previous installer still passes the vocabulary that
     * installer knew.
     *
     * There is no test-override seam, unlike {@see LifecycleSupervision}, because a PHP enum
     * cannot hold the static property one needs and does not need one. `putenv()` sets what
     * this reads, so a test drives the real code path.
     */
    public static function current(): ?self
    {
        $value = getenv(self::ENV);
        if ($value === false) {
            return null;
        }

        return self::tryFrom(strtolower(trim($value)));
    }
}

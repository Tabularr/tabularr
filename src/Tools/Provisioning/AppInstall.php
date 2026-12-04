<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

use App\Core\Lifecycle\DesktopServer;
use App\Core\Platform\HostPlatform;

/**
 * How this copy of the app was installed, where the host's package manager does not say.
 *
 * A container gets a new image and never a package, and Docker and Podman pull one with
 * different commands. A Mac runs either Homebrew's server or the app from the disk image.
 */
enum AppInstall
{
    /** The host's own kind of package, Homebrew's server on a Mac. */
    case Package;

    /** Tabularr.app, whose launch agent started this server. */
    case MacApp;

    case Docker;

    case Podman;

    /** Present in a Podman container and in no other. */
    public const string PODMAN_MARKER = '/run/.containerenv';

    /** How the running process was installed. */
    public static function ofThisProcess(HostPlatform $platform, bool $inContainer, bool $podmanMarker): self
    {
        return match (true) {
            $inContainer                                                          => $podmanMarker ? self::Podman : self::Docker,
            $platform === HostPlatform::MacOs && getenv(DesktopServer::MACOS_ENV) === '1' => self::MacApp,
            default                                                               => self::Package,
        };
    }
}

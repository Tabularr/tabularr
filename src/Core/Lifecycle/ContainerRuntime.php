<?php

declare(strict_types=1);

namespace App\Core\Lifecycle;

/**
 * The container runtime this process runs under, when that runtime changes what the app can see.
 *
 * `deploy/docker/entrypoint.sh` reads the runtime at every start and exports {@see self::ENV},
 * replacing any value a Compose file set. Only that script sets it, so the `.deb`, the `.rpm`
 * and the Windows installer export nothing and read null. docs/SECURITY.md "The address a
 * container sees" holds the measurements behind the detection.
 */
enum ContainerRuntime: string
{
    /** Docker Desktop, which hands the app every published-port visitor from one gateway address. */
    case DockerDesktop = 'docker-desktop';

    /** Podman on a network that keeps each visitor's address, such as pasta. */
    case Podman = 'podman';

    /** Podman on slirp4netns, where rootlessport connects every published-port visitor from `10.0.2.100`. */
    case PodmanSlirp4netns = 'podman-slirp4netns';

    /** Exported by `deploy/docker/entrypoint.sh`. */
    public const string ENV = 'APP_CONTAINER_RUNTIME';

    /** The runtime this process started under, or null for a runtime with nothing to report. */
    public static function current(): ?self
    {
        $value = getenv(self::ENV);

        return $value === false ? null : self::tryFrom($value);
    }

    /** Whether the runtime is Podman, whose commands and files have their own names. */
    public function isPodman(): bool
    {
        return match ($this) {
            self::Podman, self::PodmanSlirp4netns => true,
            self::DockerDesktop => false,
        };
    }
}

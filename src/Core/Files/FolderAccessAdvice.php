<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Platform\HostPlatform;

/**
 * Names who owns a folder the app cannot use, and the commands that give a Linux package's
 * service account the folder's group.
 *
 * systemd starts the service with every group its account belongs to, so joining a group and
 * restarting is the whole fix on a Linux package. A container, a Windows install and a
 * checkout run under accounts this class cannot name a command for, so they get no commands
 * and the caller keeps its own advice.
 */
final class FolderAccessAdvice
{
    /** The account and the systemd unit every Linux package creates. */
    public const string SERVICE_ACCOUNT = 'tabularr';

    /** Files that only a Docker or a Podman container has. */
    public const array CONTAINER_MARKERS = ['/.dockerenv', '/run/.containerenv'];

    public function __construct(
        private readonly FilePermissions $permissions,
        private readonly bool            $linuxPackage,
    ) {}

    /**
     * Whether this process is a Linux package's service: Linux, outside a container, and
     * running as the package's account.
     */
    public static function runsAsLinuxPackage(FilePermissions $permissions): bool
    {
        if (HostPlatform::current() !== HostPlatform::Linux || !function_exists('posix_geteuid')) {
            return false;
        }
        foreach (self::CONTAINER_MARKERS as $marker) {
            if (@file_exists($marker)) {
                return false;
            }
        }

        return $permissions->userName(posix_geteuid()) === self::SERVICE_ACCOUNT;
    }

    public function isLinuxPackage(): bool
    {
        return $this->linuxPackage;
    }

    /** "sonarr and group media", or '' when the folder cannot be read. */
    public function ownerAndGroup(string $path): string
    {
        $state = $this->permissions->stateOf($path);
        if ($state === null) {
            return '';
        }

        return $this->permissions->userName($state->uid) . ' and group ' . $this->permissions->groupName($state->gid);
    }

    /**
     * The groups owning these folders that this process is not a member of, by name.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    public function groupsToJoin(array $paths): array
    {
        $held = $this->permissions->processGroupIds();
        $groups = [];
        foreach ($paths as $path) {
            $state = $this->permissions->stateOf($path);
            if ($state === null || in_array($state->gid, $held, true)) {
                continue;
            }
            $groups[$state->gid] = $this->permissions->groupName($state->gid);
        }

        return array_values($groups);
    }

    /**
     * The sentence that gives the service account these groups, or '' when this is not a
     * Linux package or there is no group to join.
     *
     * @param list<string> $groups
     */
    public function joinCommands(array $groups): string
    {
        if (!$this->linuxPackage || $groups === []) {
            return '';
        }

        return sprintf(
            'Run "sudo usermod -aG %s %s" and then "sudo systemctl restart %s".',
            implode(',', $groups),
            self::SERVICE_ACCOUNT,
            self::SERVICE_ACCOUNT,
        );
    }
}

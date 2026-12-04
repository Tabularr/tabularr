<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * Reads and sets POSIX modes and groups, and names the accounts behind them.
 *
 * It is a port so the permission rule in {@see InheritedPermissions} and the advice in
 * {@see FolderAccessAdvice} can be tested on a host with no POSIX permissions. Production
 * binds {@see NativeFilePermissions}.
 */
interface FilePermissions
{
    /** Whether this host has POSIX modes and groups at all. Windows does not. */
    public function isSupported(): bool;

    /** The mode, owner and group of `$path`, or null when it cannot be read. */
    public function stateOf(string $path): ?PermissionState;

    /** Sets the group of `$path`. It returns '' on success and the system's reason otherwise. */
    public function setGroup(string $path, int $gid): string;

    /** Sets the mode of `$path`. It returns '' on success and the system's reason otherwise. */
    public function setMode(string $path, int $mode): string;

    /** The account name for `$uid`, or the number when no account carries it. */
    public function userName(int $uid): string;

    /** The group name for `$gid`, or the number when no group carries it. */
    public function groupName(int $gid): string;

    /**
     * The groups this process holds, its primary group included.
     *
     * @return list<int>
     */
    public function processGroupIds(): array;

    /** Whether this process can list the folder and enter it. */
    public function canEnter(string $directory): bool;
}

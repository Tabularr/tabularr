<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Platform\HostPlatform;

/**
 * {@see FilePermissions} through PHP's own filesystem and `posix_*` functions.
 *
 * The names come from `posix_getpwuid()` and `posix_getgrgid()` when the posix extension is
 * loaded, and fall back to the number otherwise.
 */
final class NativeFilePermissions implements FilePermissions
{
    public function isSupported(): bool
    {
        return HostPlatform::current()->isPosix();
    }

    public function stateOf(string $path): ?PermissionState
    {
        clearstatcache(true, $path);
        $stat = @stat($path);
        if ($stat === false) {
            return null;
        }

        return new PermissionState($stat['mode'] & 07777, $stat['uid'], $stat['gid']);
    }

    public function setGroup(string $path, int $gid): string
    {
        error_clear_last();

        return @chgrp($path, $gid) ? '' : PhpErrorMessage::last('the group could not be changed');
    }

    public function setMode(string $path, int $mode): string
    {
        error_clear_last();

        return @chmod($path, $mode) ? '' : PhpErrorMessage::last('the mode could not be changed');
    }

    public function userName(int $uid): string
    {
        $entry = function_exists('posix_getpwuid') ? @posix_getpwuid($uid) : false;

        return is_array($entry) && $entry['name'] !== '' ? $entry['name'] : (string) $uid;
    }

    public function groupName(int $gid): string
    {
        $entry = function_exists('posix_getgrgid') ? @posix_getgrgid($gid) : false;

        return is_array($entry) && $entry['name'] !== '' ? $entry['name'] : (string) $gid;
    }

    public function processGroupIds(): array
    {
        if (!function_exists('posix_getgroups') || !function_exists('posix_getegid')) {
            return [];
        }

        $groups = @posix_getgroups();
        $groups = is_array($groups) ? $groups : [];
        $groups[] = posix_getegid();

        return array_values(array_unique(array_map('intval', $groups)));
    }

    /**
     * Listing needs the read bit and entering needs the execute bit, so both are tried. A
     * stat of `<folder>/.` resolves a name inside the folder, which only the execute bit allows.
     */
    public function canEnter(string $directory): bool
    {
        $handle = @opendir($directory);
        if ($handle === false) {
            return false;
        }
        closedir($handle);

        clearstatcache(true, $directory . '/.');

        return @stat($directory . '/.') !== false;
    }

}

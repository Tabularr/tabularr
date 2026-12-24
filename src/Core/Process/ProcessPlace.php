<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Core\Platform\HostPlatform;

/**
 * Names the place whose process table this process reads, so a pid recorded in a file says something only
 * to a process that reads the same table.
 *
 * Two containers can have one hostname and share one data folder, and a data folder can be on a share that
 * two computers open, and in each of them a pid of the other names nothing or a process of its own. On Linux
 * the place is the hostname, the boot of the machine, and the pid namespace, which every container has of its
 * own, and a container that starts again gets a new one. On Windows and macOS it is the
 * name of the computer, and on any other system it cannot be told.
 */
final class ProcessPlace
{
    /**
     * The place of this process, or null when it cannot be told.
     *
     * @param ?\Closure(string): string $readFile Reads a file of `/proc`, or gives '' when it cannot.
     * @param ?\Closure(string): string $readLink Reads a link of `/proc`, or gives '' when it cannot.
     */
    public static function current(?HostPlatform $platform = null, ?\Closure $readFile = null, ?\Closure $readLink = null): ?string
    {
        $host = php_uname('n');
        if ($host === '') {
            return null;
        }
        $platform ??= HostPlatform::current();
        if ($platform !== HostPlatform::Linux) {
            return $platform === HostPlatform::Other ? null : $host;
        }
        $boot = trim(($readFile ?? static fn(string $path): string => (string) @file_get_contents($path))('/proc/sys/kernel/random/boot_id'));
        $namespace = ($readLink ?? static fn(string $path): string => (string) @readlink($path))('/proc/self/ns/pid');

        return $boot === '' || $namespace === '' ? null : $host . ' ' . $boot . ' ' . $namespace;
    }
}

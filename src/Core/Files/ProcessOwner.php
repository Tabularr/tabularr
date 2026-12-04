<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Platform\HostPlatform;

/**
 * The account this process runs as, and whether a directory gives the files it creates to
 * that account.
 *
 * PHP's file session handler refuses a session file another uid owns, unless that uid is root
 * or the process runs as root. An NFS export that squashes every client to one uid gives each
 * new file to that uid, so sessions under it fail while every other write works. This is the
 * one place that question is asked.
 */
final class ProcessOwner
{
    /** The effective uid, or null where the platform has none or cannot say, as on Windows. */
    public static function effectiveUid(): ?int
    {
        if (function_exists('posix_geteuid')) {
            return posix_geteuid();
        }
        if (HostPlatform::current() !== HostPlatform::Linux || !is_readable('/proc/self/status')) {
            return null;
        }

        $status = (string) file_get_contents('/proc/self/status');
        if (preg_match('/^Uid:\s+\d+\s+(\d+)/m', $status, $matches) !== 1) {
            return null;
        }

        return (int) $matches[1];
    }

    /**
     * The uid that owns `$file` when PHP's session handler would refuse it, or null when it would not.
     *
     * The rule is the handler's own: a file owned by this process's uid or by root is accepted,
     * and a process running as root accepts any file.
     */
    public static function foreignOwner(string $file): ?int
    {
        $uid = self::effectiveUid();
        if ($uid === null || $uid === 0) {
            return null;
        }

        clearstatcache(true, $file);
        $owner = @fileowner($file);
        if ($owner === false || $owner === 0 || $owner === $uid) {
            return null;
        }

        return $owner;
    }
}

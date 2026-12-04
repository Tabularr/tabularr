<?php

declare(strict_types=1);

namespace App\Core\Logging;

use DateTimeZone;

/**
 * Detects the host's IANA timezone, dependency-free and best-effort.
 *
 * Two callers rely on it. {@see \App\Kernel\Bootstrap} applies it as the PHP process default,
 * so every `date()` and DateTime call reflects local time rather than a Docker image's UTC
 * php.ini, and {@see BootError} formats a pre-DI panic line in it so the line carries the
 * same zone and offset as the real Logger.
 *
 * The resolution order follows what a deployment configures:
 *
 *  1. the TZ environment variable, the Docker, systemd and cron standard;
 *  2. `/etc/timezone`, on Debian and Ubuntu;
 *  3. the `/etc/localtime` symlink, on RHEL, CentOS and Arch;
 *  4. PHP's current default, from php.ini, which may be UTC.
 *
 * It always returns a valid identifier, discarding an unrecognized candidate in favor of
 * date_default_timezone_get(), which PHP guarantees is valid. It never throws, so it is safe
 * to call before the DI container exists.
 */
final class SystemTimezone
{
    public static function detect(): string
    {
        // The TZ environment variable comes first, as the most portable across Docker and
        // systemd.
        $tz = trim((string) getenv('TZ'));

        // On Debian and Ubuntu, /etc/timezone holds a plain IANA timezone name.
        if ($tz === '' && is_file('/etc/timezone')) {
            $tz = trim((string) @file_get_contents('/etc/timezone'));
        }

        // On RHEL, CentOS and Arch, /etc/localtime is a symlink into zoneinfo.
        if ($tz === '' && is_link('/etc/localtime')) {
            $link = (string) @readlink('/etc/localtime');
            if (preg_match('#zoneinfo/(.+)$#', $link, $m)) {
                $tz = $m[1];
            }
        }

        // Anything PHP would not accept is discarded for the current default, which
        // date_default_timezone_get() guarantees is valid.
        if ($tz === '' || !in_array($tz, DateTimeZone::listIdentifiers(), true)) {
            $tz = date_default_timezone_get();
        }

        return $tz;
    }
}

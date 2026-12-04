<?php

declare(strict_types=1);

namespace Tests\Support\Config {
    /** Supplies timezone sources to an isolated resolver test. */
    final class HostTimezoneSources
    {
        public static string|false $timezone = false;
        public static bool $linked = false;
        public static string|false $target = false;
        public static string $ini = '';
        public static int $targetReads = 0;
    }
}

namespace App\Config\Automatic {
    use Tests\Support\Config\HostTimezoneSources;

    /** Makes the fallback chain reachable without changing installed extensions. */
    function class_exists(string $name): bool
    {
        return $name === \IntlTimeZone::class ? false : \class_exists($name);
    }

    /** Supplies the Debian timezone file without reading host files. */
    function file_get_contents(string $path): string|false
    {
        return HostTimezoneSources::$timezone;
    }

    /** Supplies whether the localtime entry is a symlink. */
    function is_link(string $path): bool
    {
        return HostTimezoneSources::$linked;
    }

    /** Supplies the resolved link target and records unnecessary reads. */
    function realpath(string $path): string|false
    {
        HostTimezoneSources::$targetReads++;

        return HostTimezoneSources::$target;
    }

    /** Supplies the last timezone candidate without editing php.ini. */
    function ini_get(string $name): string
    {
        return HostTimezoneSources::$ini;
    }
}

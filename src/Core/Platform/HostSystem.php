<?php

declare(strict_types=1);

namespace App\Core\Platform;

/**
 * The name of the system this process runs on, as the Status page and the startup banner write it.
 *
 * On Windows it is the edition, version, and build that Windows' own About page shows, which
 * {@see WindowsVersion} reads. On every other system, and on a Windows whose version cannot be
 * read, it is what the kernel calls itself.
 */
final readonly class HostSystem
{
    private function __construct() {}

    /** The name with its release and the processor's kind, such as "Windows 11 Pro, version 24H2, build 26100.2314 (AMD64)". */
    public static function label(): string
    {
        return self::labelFor(WindowsVersion::ofThisComputer(), php_uname('s'), php_uname('r'), php_uname('m'));
    }

    /** The name alone, such as "Windows 11 Pro" or "Linux". */
    public static function name(): string
    {
        return self::nameFor(WindowsVersion::ofThisComputer(), php_uname('s'));
    }

    /**
     * @param string $kernel  The kernel's name, such as "Linux" or "Windows NT".
     * @param string $release The kernel's release, such as "6.12.48".
     * @param string $machine The processor's kind, such as "x86_64" or "AMD64".
     */
    public static function labelFor(?WindowsVersion $windows, string $kernel, string $release, string $machine): string
    {
        return ($windows === null ? $kernel . ' ' . $release : $windows->label()) . ' (' . $machine . ')';
    }

    public static function nameFor(?WindowsVersion $windows, string $kernel): string
    {
        return $windows === null ? $kernel : $windows->edition;
    }
}

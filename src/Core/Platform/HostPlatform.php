<?php

declare(strict_types=1);

namespace App\Core\Platform;

/**
 * The operating system this process runs on, and the single place that reads it.
 *
 * Every platform branch in `src/` and `bin/` asks this enum, so a new platform is decided
 * here once rather than at each site. `PHP_OS_FAMILY` reports macOS as `Darwin`, and every
 * family PHP knows apart from these three, `BSD`, `Solaris` and `Unknown`, is `Other`.
 * A class whose branch a test must reach on any machine takes a case as a constructor
 * argument that defaults to {@see current()}.
 *
 * Enforced: `HostPlatformMustBeAskedRule`.
 */
enum HostPlatform
{
    case Windows;
    case Linux;
    case MacOs;
    case Other;

    /** The platform of the running process. */
    public static function current(): self
    {
        return self::fromFamily(PHP_OS_FAMILY);
    }

    /** The platform a `PHP_OS_FAMILY` value names, for a test that states the host. */
    public static function fromFamily(string $family): self
    {
        return match ($family) {
            'Windows' => self::Windows,
            'Linux' => self::Linux,
            'Darwin' => self::MacOs,
            default => self::Other,
        };
    }

    public function isWindows(): bool
    {
        return $this === self::Windows;
    }

    /** True for every platform but Windows, which is the side of each branch a Mac takes. */
    public function isPosix(): bool
    {
        return $this !== self::Windows;
    }

    /**
     * Whether the host's usual filesystem treats two names that differ only in case as one.
     *
     * NTFS does, and so does APFS as macOS formats it by default. A case-sensitive APFS
     * volume is rare and is a recorded limit on macOS, as a case-sensitive folder is on
     * Windows.
     */
    public function hasCaseInsensitiveNames(): bool
    {
        return $this === self::Windows || $this === self::MacOs;
    }

    /**
     * The `PHP_OS_FAMILY` spelling of this platform, for a sentence that names the host.
     *
     * `Other` gives the running host's own family when this host is one, so a BSD server
     * still reads `BSD`, and `Unknown` when it is not.
     */
    public function familyName(): string
    {
        return match ($this) {
            self::Windows => 'Windows',
            self::Linux => 'Linux',
            self::MacOs => 'Darwin',
            self::Other => self::current() === self::Other ? PHP_OS_FAMILY : 'Unknown',
        };
    }
}

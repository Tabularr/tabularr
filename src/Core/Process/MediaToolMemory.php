<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Config\SettingsRegistry;
use App\Core\Diagnostics\HostResources;
use App\Core\Platform\HostPlatform;

/** How much address space one mediainfo may take. */
final class MediaToolMemory
{
    private static ?int $limit = null;

    private function __construct() {}

    /**
     * Half the memory this machine has, within {@see SettingsRegistry::MEDIAINFO_MEMORY_MIN_BYTES}
     * and {@see SettingsRegistry::MEDIAINFO_MEMORY_MAX_BYTES}, or null off Linux, which alone
     * holds a process to such a limit.
     */
    public static function limitBytes(?HostPlatform $platform = null): ?int
    {
        if (($platform ?? HostPlatform::current()) !== HostPlatform::Linux) {
            return null;
        }

        return self::$limit ??= max(
            SettingsRegistry::MEDIAINFO_MEMORY_MIN_BYTES,
            min(
                SettingsRegistry::MEDIAINFO_MEMORY_MAX_BYTES,
                intdiv((new HostResources())->effectiveMemoryBytes() ?? PHP_INT_MAX, 2),
            ),
        );
    }
}

<?php

declare(strict_types=1);

namespace Tests\Support\Files {
    /** Supplies unresolved and different device numbers inside an isolated test process. */
    final class DeviceStatBoundary
    {
        /** @var array<string, int> */
        public static array $devices = [];
        public static bool $linksRefused = false;
    }
}

namespace App\Core\Files {
    use Tests\Support\Files\DeviceStatBoundary;

    /**
     * Overrides device numbers while retaining the native file metadata.
     * @return array<int|string, int>|false
     */
    function stat(string $filename): array|false
    {
        $answer = \stat($filename);
        if ($answer !== false && isset(DeviceStatBoundary::$devices[$filename])) {
            $answer['dev'] = DeviceStatBoundary::$devices[$filename];
        }
        return $answer;
    }

    /** Refuses a hard link when the destination filesystem does not support it. */
    function link(string $target, string $link): bool
    {
        return !DeviceStatBoundary::$linksRefused && \link($target, $link);
    }
}

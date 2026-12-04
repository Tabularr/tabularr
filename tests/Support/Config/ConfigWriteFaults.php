<?php

declare(strict_types=1);

namespace Tests\Support\Config {
    /** Controls config write failures in an isolated test process. */
    final class ConfigWriteFaults
    {
        public static string $configPath = '';
        public static ?int $temporaryBytes = null;
        public static ?int $inPlaceBytes = null;
        public static bool $refuseRename = false;
        public static int $renameCount = 0;
    }
}

namespace App\Config\Writing {
    use Tests\Support\Config\ConfigWriteFaults;

    /** Refuses replacement when a test requires the in-place fallback. */
    function rename(string $from, string $to): bool
    {
        ConfigWriteFaults::$renameCount++;
        if (ConfigWriteFaults::$refuseRename) {
            return false;
        }

        return \rename($from, $to);
    }

    /** Writes a bounded prefix or returns false for the selected config path. */
    function file_put_contents(string $path, string $contents, int $flags = 0): int|false
    {
        $bytes = $path === ConfigWriteFaults::$configPath
            ? ConfigWriteFaults::$inPlaceBytes
            : ConfigWriteFaults::$temporaryBytes;
        if ($bytes === -1) {
            return false;
        }
        if ($bytes !== null) {
            $contents = substr($contents, 0, $bytes);
        }

        return \file_put_contents($path, $contents, $flags);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Support\Notifications;

use App\Core\Platform\HostPlatform;

/**
 * Writes a script this host runs, so a test of the Script target runs a real process.
 *
 * Windows gets a `.cmd` file and POSIX an executable `.sh` file with a `/bin/sh` shebang. Each
 * call names both bodies, because the test runs on whichever host it is on.
 */
final class HostScript
{
    private function __construct() {}

    /** Writes `$base` into `$folder` and answers the file name it chose. */
    public static function write(string $folder, string $base, string $windowsBody, string $posixBody): string
    {
        if (!is_dir($folder)) {
            mkdir($folder, 0777, true);
        }
        if (HostPlatform::current()->isWindows()) {
            $name = $base . '.cmd';
            file_put_contents($folder . '/' . $name, "@echo off\r\n" . str_replace("\n", "\r\n", $windowsBody) . "\r\n");
        } else {
            $name = $base . '.sh';
            file_put_contents($folder . '/' . $name, "#!/bin/sh\n" . $posixBody . "\n");
            chmod($folder . '/' . $name, 0755);
        }

        return $name;
    }

    /** A script that copies standard input to `received.json` and the variables to `env.txt`, in its working folder. */
    public static function recorder(string $folder, string $base = 'record'): string
    {
        return self::write(
            $folder,
            $base,
            "more > received.json\nset TABULARR_ > env.txt\nexit /b 0",
            "cat > received.json\nenv | grep '^TABULARR_' | sort > env.txt\nexit 0",
        );
    }
}

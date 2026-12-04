<?php

declare(strict_types=1);

namespace Tests\Support\Files;

use App\Core\Platform\HostPlatform;

/** A folder that tells two names apart by case, on a host that can make one. */
final class CaseSensitiveFolder
{
    /** Makes an empty folder tell names apart by case, and answers whether it does. */
    public static function make(string $folder): bool
    {
        if (HostPlatform::current()->isWindows()) {
            exec('fsutil file setCaseSensitiveInfo "' . str_replace('/', '\\', $folder) . '" enable 2>NUL');
        }
        file_put_contents($folder . '/Probe', 'A');
        file_put_contents($folder . '/probe', 'b');
        $tellsApart = file_get_contents($folder . '/Probe') === 'A';
        @unlink($folder . '/Probe');
        @unlink($folder . '/probe');

        return $tellsApart;
    }
}

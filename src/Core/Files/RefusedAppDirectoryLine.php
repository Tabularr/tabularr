<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Lifecycle\InstallShape;
use App\Core\Lifecycle\ServiceFolderAdvice;

/**
 * The Events line for an app folder the boot probe could not write.
 *
 * Every web worker and every CLI run boots and probes, so a line per boot would fill the Events
 * page with one fault. The line is written when the verdict changes from what the last boot
 * recorded, and never for a folder that is writable. On the Windows service a local folder
 * gets Setup's fix from {@see ServiceFolderAdvice}.
 */
final class RefusedAppDirectoryLine
{
    private function __construct() {}

    /** The line to log for this probe, or null when there is nothing new to say. */
    public static function for(
        ?DirectoryWriteProbeRecord $before,
        string                     $path,
        WriteProbeResult           $probe,
        ?InstallShape              $shape,
    ): ?string {
        if ($probe->status !== WriteProbeStatus::NotWritable) {
            return null;
        }
        if ($before !== null && $before->status === $probe->status && $before->detail === $probe->detail) {
            return null;
        }

        $line = sprintf(
            'Tabularr cannot write to its folder %s%s',
            $path,
            $probe->detail === '' ? '.' : ': ' . $probe->detail . '.',
        );
        $advice = ServiceFolderAdvice::forPath($path, $shape, $probe->refusesDelete());

        return $advice === '' ? $line : $line . ' ' . $advice;
    }
}

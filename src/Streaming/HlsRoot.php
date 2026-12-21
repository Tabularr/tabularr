<?php

declare(strict_types=1);

namespace App\Streaming;

use App\Config\AppDataRoot;
use App\Config\Config;

/**
 * The one answer to where HLS session directories live.
 *
 * {@see \App\Web\Controllers\FileStreamController} creates and destroys sessions, and
 * {@see \App\Tasks\Housekeeping\HlsSessionSweeper} deletes them on a schedule. A second copy
 * of this resolution would diverge the first time the legacy fallback or the
 * `transcode_dir` nesting changed, and the sweeper would then walk an empty directory
 * and report nothing to clean while segments piled up somewhere else.
 *
 * The fallback to `runtime/hls` is the pre-`transcode_dir` location. Installs upgraded
 * from that layout still have session directories there, and the sweeper is the only
 * thing that will remove them.
 */
final class HlsRoot
{
    private function __construct() {}

    /** Absolute path of the directory holding one subdirectory per HLS session. */
    public static function path(Config $config): string
    {
        $configured = $config->getTranscodeHlsDir();
        if ($configured !== '') {
            return $configured;
        }

        return AppDataRoot::runtimeDir() . DIRECTORY_SEPARATOR . AppDataRoot::HLS_FOLDER;
    }
}

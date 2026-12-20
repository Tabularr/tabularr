<?php

declare(strict_types=1);

namespace App\Core\Utils;

use App\Config\Config;
use App\Core\Files\FittedFileName;
use App\Core\Files\TempDirectoryNames;
use App\Core\Process\RuntimeProcessContext;

/**
 * The app's own scratch space: `<data root>/temp/scratch-<process token>/`.
 *
 * A processor's output goes to {@see \App\Core\Files\OutputTempPathProvider} instead. What
 * lives here is small, is not media, and is installed nowhere: mediainfo and ffprobe list
 * files, command wrappers, and a sidecar staged for a tool to consume. Its home under the
 * data root is correct because none of it has to end up on the media's filesystem.
 *
 * The per-process token is the collision guard, so two workers touching the same media
 * file can never share a scratch path and clobber it.
 */
class TempPathProvider
{
    public function __construct(
        private readonly Config                $config,
        private readonly RuntimeProcessContext $runtimeProcessContext,
        private readonly DirectoryMaker        $directoryMaker,
    ) {}

    /**
     * The per-process temp directory, `{temp_dir}/scratch-{process token}`, created on demand.
     *
     * The token is stable within a process and unique across processes, so temp files
     * created by two concurrent workers can neither collide nor delete each other.
     */
    public function getProcessTempDir(): string
    {
        $dir = $this->processTempPath();
        $this->directoryMaker->ensureDirectoryExists($dir);

        return $dir;
    }

    /**
     * A new folder inside {@see getProcessTempDir()} for one piece of work, which removes it when it
     * is done. The web server answers several requests in one process, so two of them that name a
     * file alike need a folder each.
     */
    public function newWorkDirectory(string $prefix): string
    {
        $dir = $this->processTempPath() . '/' . $prefix . '-' . bin2hex(random_bytes(8));
        $this->directoryMaker->ensureDirectoryExists($dir);

        return $dir;
    }

    /**
     * Where a track taken out of a video is written, named after the video. The directory is this
     * process's own, so two tasks on two videos of one name never share a file. A directory that
     * cannot be made is left to the tool, which says why it cannot write there.
     */
    public function extractedTrackPath(string $videoPath, string $suffix): string
    {
        $dir = $this->processTempPath();
        $this->directoryMaker->make($dir);

        return $dir . '/' . FittedFileName::fit('.', pathinfo($videoPath, PATHINFO_FILENAME), $suffix);
    }

    private function processTempPath(): string
    {
        return rtrim($this->config->getTempDir(), '/\\') . '/' . TempDirectoryNames::scratchDirectoryName($this->runtimeProcessContext->getProcessToken());
    }
}

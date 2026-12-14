<?php

declare(strict_types=1);

namespace App\Library\Artwork;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ResultHandler;
use App\ImageCache\CoverImage;

/**
 * Reads an album's own cover art, which {@see ArtworkSourceRepository::folderCoversOf()} found in
 * what the library holds: the image file in the album folder, or the picture embedded in a music
 * file, which ffmpeg copies out without converting it. See docs/METADATA_PROVIDERS.md "Provider
 * artwork and credits".
 *
 * Only the artwork route and Write Artwork Files ask it, and the route keeps what it reads in the
 * artwork cache, so a page load never opens the file. Nothing is written into the album folder.
 */
class FolderCoverReader
{
    public function __construct(
        private readonly CommandRunner $runner,
        private readonly ToolPathResolver $toolPaths,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * The cover's picture, or null when the file is gone, too large, or holds no raster image.
     *
     * @param array{path: string, embedded: bool, stamp: string} $cover
     */
    public function read(array $cover): ?CoverImage
    {
        $bytes = $cover['embedded'] ? $this->embedded($cover['path']) : $this->imageFile($cover['path']);
        $image = $bytes === null ? null : CoverImage::fromFetchedBytes($bytes);
        if ($image === null) {
            $this->logger->debug('No cover art could be read from ' . LogText::path($cover['path']), LogCategory::forClass(self::class));
        }

        return $image;
    }

    /** The bytes of an image file in the album folder, or null for one that is gone or too large. */
    private function imageFile(string $path): ?string
    {
        $local = WindowsLongPath::forPhp($path);
        $size = @filesize($local);
        if ($size === false || $size < 1 || $size > SettingsRegistry::MEDIA_ARTWORK_FETCH_MAX_BYTES) {
            return null;
        }
        $bytes = @file_get_contents($local);

        return $bytes === false ? null : $bytes;
    }

    /**
     * The picture embedded in a music file, which is its first video stream, copied out as it is
     * stored. A file whose MediaInfo records a cover that holds no picture, as some MP3 files' tags
     * do, has no such stream, so ffmpeg refuses it and the album has no cover. That is no fault, and
     * neither is a file ffmpeg cannot read, so neither is logged above debug, because a warning would
     * become an Events row for every such album each time its cover is asked about again.
     */
    private function embedded(string $path): ?string
    {
        if (!is_file(WindowsLongPath::forPhp($path))) {
            return null;
        }
        $command = $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
            ->with('-nostdin', '-v', 'error')
            ->with('-i', WindowsLongPath::forToolArgument($path))
            ->with('-map', '0:v:0', '-an', '-c:v', 'copy', '-frames:v', '1', '-f', 'image2pipe', 'pipe:1');
        $run = $this->runner->run(
            $command,
            logDebug: false,
            timeoutSeconds: SettingsRegistry::ALBUM_COVER_READ_TIMEOUT_SECONDS,
            maxOutputBytes: SettingsRegistry::MEDIA_ARTWORK_FETCH_MAX_BYTES,
        )->withLogLevel(LogLevel::Debug)->log($this->resultHandler, __METHOD__);
        if ($run->isFailureOrNoOp()) {
            return null;
        }
        $bytes = $this->runner->stdout();
        $this->runner->clearOutput();

        return $bytes === '' ? null : $bytes;
    }
}

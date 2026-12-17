<?php

declare(strict_types=1);

namespace App\MediaProcessing\MusicTags;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\TempPathProvider;

/**
 * Makes an album cover ready to embed in music files: a JPEG or PNG no larger than the size a
 * person chose, which every format's players show.
 *
 * A JPEG or PNG within the size is embedded byte for byte. A larger one is scaled down with FFmpeg
 * to that many pixels on its longer side, and a WebP, AVIF, GIF, or other image is converted, both
 * to a JPEG, except a PNG with transparent parts, which stays a PNG so its transparency does not
 * turn black. The image goes through scratch files under the app's temp folder, which nothing
 * outside the app reads, and both are deleted before this returns.
 */
class CoverImagePreparer
{
    /** The JPEG quality FFmpeg's encoder takes, where 2 is close to the best and far smaller than a PNG. */
    private const string JPEG_QUALITY = '2';

    public function __construct(
        private readonly CommandRunner $runner,
        private readonly ToolPathResolver $toolPaths,
        private readonly TempPathProvider $tempPaths,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * The cover as a front-cover picture, scaled to `$largestSide` pixels on its longer side when it
     * is larger, or as it is when `$largestSide` is 0.
     *
     * @return Result<EmbeddedPicture>
     */
    public function prepare(string $bytes, int $largestSide): Result
    {
        $size = @getimagesizefromstring($bytes);
        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            return Result::invalidArgumentFailure('The cover is not an image Tabularr can read', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }
        [$width, $height] = [$size[0], $size[1]];
        $mime = EmbeddedPicture::mimeOf($bytes);
        $fits = $largestSide <= 0 || max($width, $height) <= $largestSide;
        if ($mime !== null && $fits) {
            return Result::successWithObject(new EmbeddedPicture(EmbeddedPicture::TYPE_FRONT_COVER, $mime, $bytes), '', LogLevel::Debug);
        }
        $scale = $fits ? 1.0 : $largestSide / max($width, $height);
        $png = $mime === 'image/png' && self::transparent($bytes);

        return $this->convert($bytes, max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)), $png);
    }

    /**
     * The image re-encoded with FFmpeg at the given size, as a PNG or a JPEG.
     *
     * @return Result<EmbeddedPicture>
     */
    private function convert(string $bytes, int $width, int $height, bool $png): Result
    {
        $directory = $this->tempPaths->getProcessTempDir();
        $stem = $directory . DIRECTORY_SEPARATOR . 'cover-' . bin2hex(random_bytes(6));
        $input = $stem . '.in';
        $output = $stem . ($png ? '.png' : '.jpg');
        if (@file_put_contents(WindowsLongPath::forPhp($input), $bytes) !== strlen($bytes)) {
            @unlink(WindowsLongPath::forPhp($input));

            return Result::fileSystemFailure('Could not write the cover to the temp folder')->withCategory(LogCategory::forClass(self::class));
        }
        $command = $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
            ->with('-nostdin', '-hide_banner', '-v', 'error', '-y')
            ->with('-i', WindowsLongPath::forToolArgument($input))
            ->with('-frames:v', '1', '-vf', 'scale=' . $width . ':' . $height . ':flags=lanczos')
            ->withAll($png ? ['-c:v', 'png'] : ['-c:v', 'mjpeg', '-pix_fmt', 'yuvj420p', '-q:v', self::JPEG_QUALITY])
            ->with('-f', 'image2', WindowsLongPath::forToolArgument($output));
        $run = $this->runner->run($command, logDebug: false)->log($this->resultHandler, __METHOD__);
        $this->runner->clearOutput();
        $converted = $run->isSuccess() ? @file_get_contents(WindowsLongPath::forPhp($output)) : false;
        @unlink(WindowsLongPath::forPhp($input));
        @unlink(WindowsLongPath::forPhp($output));
        if ($converted === false || $converted === '') {
            return Result::commandFailure('FFmpeg could not scale the cover')->withCause($run)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithObject(new EmbeddedPicture(EmbeddedPicture::TYPE_FRONT_COVER, $png ? 'image/png' : 'image/jpeg', $converted), '', LogLevel::Debug);
    }

    /**
     * Whether a PNG can hold transparent parts: its color type has an alpha channel, or it carries a
     * transparency chunk.
     */
    private static function transparent(string $png): bool
    {
        $colorType = strlen($png) > 25 ? ord($png[25]) : 0;

        return $colorType === 4 || $colorType === 6 || str_contains(substr($png, 0, 65536), 'tRNS');
    }
}

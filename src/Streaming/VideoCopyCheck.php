<?php

declare(strict_types=1);

namespace App\Streaming;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * Says whether a file's video has to be encoded before any browser can play it, because an HLS
 * stream cannot hold a copy of it.
 *
 * An AVI file stores the order its pictures are decoded in and no display time. The two orders
 * are the same until the video has B-frames, and then ffmpeg has no time to write for a picture
 * and ends the copy before the first one. Asking ffmpeg to make the times up from the decode
 * order plays the pictures out of order, so such a video is encoded. H.264 and HEVC in an AVI
 * without B-frames copy as they do from any other container. Every other codec an AVI holds is
 * one no browser plays from an HLS stream.
 */
final readonly class VideoCopyCheck
{
    private const string AVI = 'avi';

    /** The codecs a browser may play from a copy, as ffprobe names them. */
    private const array PLAYED_CODECS = ['h264', 'hevc'];

    /** The same codecs as MediaInfo names them. */
    private const array PLAYED_FORMATS = ['AVC', 'HEVC'];

    public function __construct(
        private CommandRunner $commands,
        private ToolPathResolver $toolPaths,
        private LoggerInterface $logger,
    ) {}

    /**
     * Whether the video at `$path` has to be encoded. The extension is given because the name of
     * a trash copy does not end with it. `$format` is the video's format in the MediaInfo Tabularr
     * already holds. One that no browser plays answers without ffprobe, which takes seconds when
     * the storage is slow. A file ffprobe cannot read answers false, and the stream's own check,
     * {@see HlsFirstSegment}, judges it when it plays.
     */
    public function needsEncode(string $path, string $extension, ?string $format = null): bool
    {
        if ($path === '' || strtolower(ltrim($extension, '.')) !== self::AVI) {
            return false;
        }
        if ($format !== null && $format !== '' && !in_array($format, self::PLAYED_FORMATS, true)) {
            return true;
        }
        $command = $this->toolPaths->commandLine(ExternalTool::Ffprobe)
            ->with('-v', 'error', '-select_streams', 'v:0')
            ->with('-show_entries', 'stream=codec_name,has_b_frames')
            ->with('-print_format', 'json')
            ->with(WindowsLongPath::forToolArgument($path));
        $result = $this->commands->run($command, logDebug: false, timeoutSeconds: SettingsRegistry::KEYFRAME_PROBE_TIMEOUT_SECONDS);
        $output = $this->commands->output();
        $this->commands->clearOutput();
        if ($result->isFailure()) {
            $this->logger->debug('Video copy check failed: ' . $result->getMessage(), LogChannel::HLS);

            return false;
        }

        $data = Json::decodeValue($output, $jsonError);
        $stream = is_array($data) ? Cast::toList($data['streams'] ?? null)[0] ?? null : null;
        if (!is_array($stream)) {
            return false;
        }

        return !in_array(Cast::toString($stream['codec_name'] ?? ''), self::PLAYED_CODECS, true)
            || Cast::toInt($stream['has_b_frames'] ?? null) > 0;
    }
}

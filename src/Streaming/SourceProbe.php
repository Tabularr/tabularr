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
 * Asks ffprobe for a file's {@see SourceFacts}: where its clock starts, how long the file is, which
 * video track is the film rather than a picture, and whether an H.264 film's decoding parameters are
 * held apart from its pictures, which ffprobe names `is_avc`.
 *
 * The start is the one ffmpeg's `-start_at_zero` takes off, the earliest time of any track, which
 * ffmpeg also takes off the subtitles it reads out of the file. A file ffprobe cannot read is
 * played as before, from its first video track on its own clock.
 */
final class SourceProbe
{
    /** Codecs of still pictures, whose track is a picture when it holds a single frame. */
    private const array PICTURE_CODECS = ['mjpeg', 'png', 'bmp', 'gif', 'webp', 'tiff', 'jpegls', 'jpeg2000', 'qoi', 'targa', 'jpegxl', 'avif'];

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ToolPathResolver $toolPaths,
        private readonly CommandRunner $commands,
    ) {}

    public function read(string $realFilePath): SourceFacts
    {
        $command = $this->toolPaths->commandLine(ExternalTool::Ffprobe)
            ->with('-v', 'quiet')
            ->with('-show_entries', 'format=start_time,duration:stream=codec_type,codec_name,nb_frames,is_avc:stream_disposition=attached_pic,still_image')
            ->with('-print_format', 'json')
            ->with(WindowsLongPath::forToolArgument($realFilePath));
        $ran = $this->commands->run($command, logDebug: false, timeoutSeconds: SettingsRegistry::KEYFRAME_PROBE_TIMEOUT_SECONDS);
        $output = $this->commands->output();
        $this->commands->clearOutput();
        $facts = $ran->isSuccess() ? self::parse($output) : null;
        $this->logger->debug('SourceProbe read() ' . ($facts === null ? 'could not read the file: ' . $ran->getMessage() : $facts->serialize()), LogChannel::HLS);

        return $facts ?? SourceFacts::unknown();
    }

    /** The facts in ffprobe's JSON, or null when it holds none. */
    public static function parse(string $output): ?SourceFacts
    {
        $data = Json::decodeValue($output, $jsonError);
        if (!is_array($data)) {
            return null;
        }
        $format = is_array($data['format'] ?? null) ? $data['format'] : [];
        $start = is_numeric($format['start_time'] ?? null) ? (float) $format['start_time'] : 0.0;
        $streams = is_array($data['streams'] ?? null) ? $data['streams'] : [];
        $videos = array_values(array_filter($streams, static fn(mixed $stream): bool => is_array($stream) && ($stream['codec_type'] ?? null) === 'video'));
        if ($format === [] && $videos === []) {
            return null;
        }
        $played = null;
        $covers = 0;
        foreach ($videos as $index => $video) {
            if (!self::isPicture($video)) {
                $played = $index;
                break;
            }
            $covers += self::isCover($video) ? 1 : 0;
        }

        $length = is_numeric($format['duration'] ?? null) ? (float) $format['duration'] : null;

        return new SourceFacts(
            is_finite($start) ? $start : 0.0,
            $played,
            $played === null ? 0 : $covers,
            $length !== null && is_finite($length) && $length > 0.0 ? $length : null,
            $played !== null && Cast::toBool($videos[$played]['is_avc'] ?? false),
        );
    }

    /**
     * Whether a video track is a cover flagged as one, which a file holds outside its tracks, as
     * an MP4 holds its cover in its tags and an MKV as an attachment.
     *
     * @param array<mixed> $video
     */
    private static function isCover(array $video): bool
    {
        $disposition = is_array($video['disposition'] ?? null) ? $video['disposition'] : [];

        return Cast::toInt($disposition['attached_pic'] ?? 0) === 1;
    }

    /**
     * Whether a video track holds a picture rather than a film: a cover or a still picture flagged
     * as one, or a single frame of a picture's codec. A track of a picture's codec whose frames
     * are not counted, as in an MKV, is taken for a film, because Motion JPEG is one.
     *
     * @param array<mixed> $video
     */
    private static function isPicture(array $video): bool
    {
        $disposition = is_array($video['disposition'] ?? null) ? $video['disposition'] : [];
        if (Cast::toInt($disposition['attached_pic'] ?? 0) === 1 || Cast::toInt($disposition['still_image'] ?? 0) === 1) {
            return true;
        }

        return in_array($video['codec_name'] ?? null, self::PICTURE_CODECS, true)
            && is_numeric($video['nb_frames'] ?? null) && (int) $video['nb_frames'] <= 1;
    }
}

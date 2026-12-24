<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Core\Files\FileExtension;
use App\Core\Files\TempDirectoryNames;

/**
 * The format of each file FFmpeg and mkvmerge write under a waiting name, stated in every run of
 * either.
 *
 * A file that waits for its place ends in {@see TempDirectoryNames::WAITING_ENDING}, which no media
 * server reads, so its own extension is no longer last. FFmpeg chooses the container of an output by
 * the last extension, and some of its formats choose more by it, so an output under a waiting name
 * is given what FFmpeg would have chosen from the extension before the ending: the muxer, the muxer
 * the segment muxer writes each part in, Blu-ray's form of an MPEG transport stream for `.m2ts`, and
 * the encoder of a lone picture. mkvmerge writes Matroska under any name and WebM only for a name that
 * ends in a WebM extension, so a WebM output is told so. Every output therefore holds the same bytes
 * under a waiting name as under its own name, except an `.m4v`. FFmpeg would choose its iPod muxer for
 * one, which refuses H.265 video and E-AC-3 and DTS sound and writes no track title, so the MP4 muxer
 * is named here for every one, under its own name too. An output whose command states its format keeps
 * it.
 *
 * It is stated here, where {@see CommandLine::spawnArgv()} gives every run its arguments, rather than
 * in each command, so no writer can leave it out.
 */
final class ToolOutputFormats
{
    /**
     * The muxer FFmpeg chooses for an output by its extension, as FFmpeg 6.1 and 7.1 choose it, for
     * each extension a library group names that FFmpeg writes, and the MP4 muxer for `.m4v`. FFmpeg
     * writes no file of an extension left out, under its own name or under a waiting name.
     */
    private const array MUXERS = [
        '3g2' => '3g2', '3gp' => '3gp', 'asf' => 'asf', 'avi' => 'avi', 'dv' => 'dv', 'f4v' => 'f4v',
        'flv' => 'flv', 'm2ts' => 'mpegts', 'm2v' => 'mpeg2video', 'm4v' => 'mp4', 'mkv' => 'matroska',
        'mov' => 'mov', 'mp4' => 'mp4', 'mpeg' => 'mpeg', 'mpg' => 'mpeg', 'mts' => 'mpegts', 'ogv' => 'ogv',
        'rm' => 'rm', 'ts' => 'mpegts', 'vob' => 'svcd', 'webm' => 'webm', 'wmv' => 'asf',
        'aac' => 'adts', 'ac3' => 'ac3', 'aif' => 'aiff', 'aifc' => 'aiff', 'aiff' => 'aiff', 'dts' => 'dts',
        'eac3' => 'eac3', 'flac' => 'flac', 'm4a' => 'ipod', 'm4b' => 'ipod', 'mka' => 'matroska', 'mp2' => 'mp2',
        'mp3' => 'mp3', 'oga' => 'oga', 'ogg' => 'ogg', 'opus' => 'opus', 'ra' => 'rm', 'spx' => 'spx',
        'wav' => 'wav', 'wma' => 'asf', 'wv' => 'wv',
        'ass' => 'ass', 'ssa' => 'ass', 'lrc' => 'lrc', 'srt' => 'srt', 'sub' => 'microdvd', 'sup' => 'sup',
        'ttml' => 'ttml', 'vtt' => 'webvtt',
        'avif' => 'avif', 'bmp' => 'image2', 'gif' => 'gif', 'jpeg' => 'image2', 'jpg' => 'image2',
        'jxl' => 'image2', 'png' => 'image2', 'tif' => 'image2', 'tiff' => 'image2', 'webp' => 'webp',
    ];

    /** The encoder FFmpeg's picture muxer chooses by the extension, for an output that names none. */
    private const array PICTURE_ENCODERS = [
        'bmp' => 'bmp', 'jpeg' => 'mjpeg', 'jpg' => 'mjpeg', 'jxl' => 'libjxl', 'png' => 'png', 'tif' => 'tiff', 'tiff' => 'tiff',
    ];

    /** The options that name an output's codec, after which FFmpeg chooses none by the extension. */
    private const array CODEC_OPTIONS = ['-c', '-c:v', '-codec', '-codec:v', '-vcodec'];

    /**
     * The FFmpeg options Tabularr gives that take no value, so a file named right after one is an
     * output. A file named right after any other option is that option's value, such as the list of
     * the segment muxer, and is left as it is.
     */
    private const array FLAGS = [
        '-y', '-n', '-nostdin', '-hide_banner', '-nostats', '-stats', '-copyts', '-start_at_zero',
        '-shortest', '-vn', '-an', '-sn', '-dn', '-accurate_seek', '-noaccurate_seek', '-xerror',
    ];

    /** The extensions mkvmerge writes WebM for, which it reads off the end of the output's name. */
    private const array WEBM_EXTENSIONS = ['webm', 'webma', 'webmv'];

    private function __construct() {}

    /**
     * The argument vector with the format of each output under a waiting name, and of each `.m4v`, stated.
     *
     * @param non-empty-list<string> $argv
     * @return non-empty-list<string>
     */
    public static function state(ExternalTool $tool, array $argv): array
    {
        return match ($tool) {
            ExternalTool::Ffmpeg   => self::stateFfmpeg($argv),
            ExternalTool::MkvMerge => self::stateMkvMerge($argv),
            default                => $argv,
        };
    }

    /**
     * @param non-empty-list<string> $argv
     * @return non-empty-list<string>
     */
    private static function stateFfmpeg(array $argv): array
    {
        $stated = [$argv[0]];
        $options = [];
        $count = count($argv);
        for ($at = 1; $at < $count; $at++) {
            $argument = $argv[$at];
            if ($argument === '-i' && isset($argv[$at + 1])) {
                $stated = [...$stated, ...$options, '-i', $argv[++$at]];
                $options = [];
                continue;
            }
            if ((TempDirectoryNames::isWaitingName($argument) || strtolower(FileExtension::of($argument)) === 'm4v') && self::namesAnOutput($options)) {
                $stated = [...$stated, ...$options, ...self::formatOf($options, $argument), $argument];
                $options = [];
                continue;
            }
            $options[] = $argument;
        }

        return [...$stated, ...$options];
    }

    /**
     * Whether a file named after `$options` is an output rather than the value of the last of them.
     *
     * @param list<string> $options
     */
    private static function namesAnOutput(array $options): bool
    {
        $last = $options === [] ? '' : $options[count($options) - 1];

        // A map that leaves a track out, such as `-map -0:2`, has a value that starts as an option does.
        return $last === '' || !str_starts_with($last, '-') || is_numeric($last) || in_array($last, self::FLAGS, true) || ($options[count($options) - 2] ?? '') === '-map';
    }

    /**
     * What `$output`'s own options leave out of the format FFmpeg would choose by its extension.
     *
     * @param list<string> $options
     * @return list<string>
     */
    private static function formatOf(array $options, string $output): array
    {
        $extension = strtolower(FileExtension::of($output));
        $muxer = self::MUXERS[$extension] ?? null;
        if ($muxer === null) {
            return [];
        }
        $at = array_search('-f', $options, true);
        $statedMuxer = $at === false ? null : ($options[$at + 1] ?? null);
        $added = $statedMuxer === null ? ['-f', $muxer] : [];
        $writes = $statedMuxer ?? $muxer;

        if (in_array($writes, ['segment', 'ssegment', 'stream_segment'], true)) {
            if (!in_array('-segment_format', $options, true)) {
                $added = [...$added, '-segment_format', $muxer];
                if ($extension === 'm2ts' && !in_array('-segment_format_options', $options, true)) {
                    $added = [...$added, '-segment_format_options', 'mpegts_m2ts_mode=1'];
                }
            }

            return $added;
        }
        if ($writes === 'mpegts' && $extension === 'm2ts' && !in_array('-mpegts_m2ts_mode', $options, true)) {
            $added = [...$added, '-mpegts_m2ts_mode', '1'];
        }
        if ($writes === 'image2' && isset(self::PICTURE_ENCODERS[$extension]) && array_intersect(self::CODEC_OPTIONS, $options) === []) {
            $added = [...$added, '-c:v', self::PICTURE_ENCODERS[$extension]];
        }

        return $added;
    }

    /**
     * @param non-empty-list<string> $argv
     * @return non-empty-list<string>
     */
    private static function stateMkvMerge(array $argv): array
    {
        if (in_array('--webm', $argv, true) || in_array('-w', $argv, true)) {
            return $argv;
        }
        $count = count($argv);
        for ($at = 1; $at < $count - 1; $at++) {
            if (in_array($argv[$at], ['-o', '--output'], true)
                && TempDirectoryNames::isWaitingName($argv[$at + 1])
                && in_array(strtolower(FileExtension::of($argv[$at + 1])), self::WEBM_EXTENSIONS, true)) {
                return [...array_slice($argv, 0, $at), '--webm', ...array_slice($argv, $at)];
            }
        }

        return $argv;
    }
}

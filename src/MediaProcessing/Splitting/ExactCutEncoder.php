<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;

/**
 * The encoder an exact cut re-encodes its few seconds with, set as the copied stream is set, so the
 * re-encoded frames play as the frames beside them: the same codec, profile, level, pixel format,
 * bit depth, and colors, and for HDR10 video the same mastering display and light levels.
 *
 * Exact Cuts re-encodes H.264 and H.265 video, the codecs measured to cut, decode, and play across
 * the join (the private verify/exact-cuts-measured-then-built-2026-12-22). A file of another codec,
 * or with interlaced video, keeps the cut a stream copy makes, on a keyframe, and {@see refusal()}
 * says why. Every re-encoded stretch starts on a keyframe of its own, holds no other keyframe, and
 * carries its parameter sets with it, because the copied frames after it carry the source's own.
 */
final class ExactCutEncoder
{
    /** The codecs Exact Cuts re-encodes, by FFmpeg's name, with the name a person reads. */
    public const array CODECS = ['h264' => 'H.264', 'hevc' => 'H.265'];

    /** The name a person reads of the codecs Exact Cuts does not re-encode, by FFmpeg's name. */
    private const array OTHER_NAMES = [
        'mpeg4' => 'MPEG-4 Visual', 'mpeg2video' => 'MPEG-2', 'mpeg1video' => 'MPEG-1', 'vp8' => 'VP8', 'vp9' => 'VP9',
        'av1' => 'AV1', 'vc1' => 'VC-1', 'wmv3' => 'WMV', 'msmpeg4v3' => 'MPEG-4 Visual', 'theora' => 'Theora', 'prores' => 'ProRes',
    ];

    /** x264's name of each H.264 profile ffprobe names. */
    private const array H264_PROFILES = [
        'Constrained Baseline' => 'baseline', 'Baseline' => 'baseline', 'Main' => 'main', 'High' => 'high',
        'High 10' => 'high10', 'High 4:2:2' => 'high422', 'High 4:4:4 Predictive' => 'high444',
    ];

    /** x265's name of each H.265 profile ffprobe names. */
    private const array HEVC_PROFILES = ['Main' => 'main', 'Main 10' => 'main10', 'Rext' => null, 'Main Still Picture' => null];

    /** The constant quality each encoder re-encodes at, a little above what most releases use, so the seconds look like the copied frames beside them. */
    private const array QUALITY = ['h264' => '16', 'hevc' => '18'];

    /**
     * Why a file keeps the cut a stream copy makes, as the end of a sentence such as "because Exact
     * Cuts re-encodes only H.264 and H.265 video, and the video of this file is VP9", or null when
     * Exact Cuts cuts it.
     *
     * @param array<string, mixed> $stream The first video stream, as ffprobe reports it.
     */
    public static function refusal(array $stream): ?string
    {
        $codec = Cast::toString($stream['codec_name'] ?? '');
        if (!isset(self::CODECS[$codec])) {
            $name = self::OTHER_NAMES[$codec] ?? ($codec === '' ? 'not known' : strtoupper($codec));

            return 'because ' . NameMark::of('Exact Cuts') . ' re-encodes only H.264 and H.265 video, and the video of this file is ' . $name;
        }
        if (in_array(Cast::toString($stream['field_order'] ?? ''), ['tt', 'bb', 'tb', 'bt'], true)) {
            return 'because the video of this file is interlaced, which ' . NameMark::of('Exact Cuts') . ' does not re-encode';
        }
        $profile = Cast::toString($stream['profile'] ?? '');
        $known = $codec === 'h264' ? self::H264_PROFILES : self::HEVC_PROFILES;
        if (($known[$profile] ?? null) === null) {
            return 'because ' . NameMark::of('Exact Cuts') . ' does not re-encode ' . self::CODECS[$codec] . ' video of the ' . ($profile === '' ? 'unnamed' : $profile) . ' profile';
        }

        return null;
    }

    /**
     * The FFmpeg output options that re-encode `$frames` frames as the stream is set.
     *
     * @param array<string, mixed> $stream The first video stream, as ffprobe reports it.
     * @param array<string, array<string, mixed>> $sideData Its HDR side data by type, from the stream or its first frame.
     * @return list<string>
     */
    public static function arguments(array $stream, array $sideData, int $frames): array
    {
        $codec = Cast::toString($stream['codec_name'] ?? '');
        $profile = Cast::toString($stream['profile'] ?? '');
        // One keyframe, at the first frame, and none after it, so the copied keyframe is the next.
        $keyint = max(2, $frames + 1);
        $arguments = ['-c:v', $codec === 'hevc' ? 'libx265' : 'libx264', '-preset', 'medium', '-crf', self::QUALITY[$codec] ?? '18'];
        $pixelFormat = Cast::toString($stream['pix_fmt'] ?? '');
        if ($pixelFormat !== '') {
            array_push($arguments, '-pix_fmt', $pixelFormat);
        }
        foreach (['color_primaries' => '-color_primaries', 'color_transfer' => '-color_trc', 'color_space' => '-colorspace', 'color_range' => '-color_range', 'chroma_location' => '-chroma_sample_location'] as $key => $option) {
            $value = Cast::toString($stream[$key] ?? '');
            if ($value !== '' && $value !== 'unknown' && $value !== 'unspecified') {
                array_push($arguments, $option, $value);
            }
        }
        $level = Cast::toInt($stream['level'] ?? 0);
        if ($codec === 'h264') {
            array_push($arguments, '-profile:v', self::H264_PROFILES[$profile] ?? 'high');
            if ($level > 0) {
                array_push($arguments, '-level:v', sprintf('%.1F', $level / 10));
            }
            array_push($arguments, '-x264-params', sprintf('keyint=%d:min-keyint=%d:scenecut=0:open-gop=0', $keyint, $keyint));

            return $arguments;
        }
        array_push($arguments, '-profile:v', self::HEVC_PROFILES[$profile] ?? 'main');
        $params = [sprintf('keyint=%d', $keyint), sprintf('min-keyint=%d', $keyint), 'scenecut=0', 'open-gop=0', 'repeat-headers=1', 'log-level=error'];
        if ($level > 0) {
            // ffprobe gives an H.265 level as thirty times its number, 93 for level 3.1.
            $params[] = sprintf('level-idc=%.1F', $level / 30);
        }
        $mastering = $sideData['Mastering display metadata'] ?? null;
        if ($mastering !== null && isset($mastering['red_x'])) {
            $params[] = 'master-display=' . self::masterDisplay($mastering);
            $params[] = 'hdr10=1';
        }
        $light = $sideData['Content light level metadata'] ?? null;
        if ($light !== null && isset($light['max_content'])) {
            $params[] = sprintf('max-cll=%d,%d', Cast::toInt($light['max_content']), Cast::toInt($light['max_average'] ?? 0));
            $params[] = 'hdr10=1';
        }
        array_push($arguments, '-x265-params', implode(':', array_values(array_unique($params))));

        return $arguments;
    }

    /**
     * The mastering display as x265 takes it, chromaticities in units of 0.00002 and luminance in
     * units of 0.0001 candela per square meter, from ffprobe's fractions.
     *
     * @param array<string, mixed> $mastering
     */
    private static function masterDisplay(array $mastering): string
    {
        $chroma = static fn(string $key): int => (int) round(self::fraction($mastering[$key] ?? '0') / 0.00002);
        $luminance = static fn(string $key): int => (int) round(self::fraction($mastering[$key] ?? '0') / 0.0001);

        return sprintf(
            'G(%d,%d)B(%d,%d)R(%d,%d)WP(%d,%d)L(%d,%d)',
            $chroma('green_x'),
            $chroma('green_y'),
            $chroma('blue_x'),
            $chroma('blue_y'),
            $chroma('red_x'),
            $chroma('red_y'),
            $chroma('white_point_x'),
            $chroma('white_point_y'),
            $luminance('max_luminance'),
            $luminance('min_luminance'),
        );
    }

    /** A value ffprobe writes as a fraction, such as "34000/50000", or as a number. */
    private static function fraction(mixed $value): float
    {
        $text = Cast::toString($value);
        if (preg_match('~^(-?\d+(?:\.\d+)?)/(\d+(?:\.\d+)?)$~', $text, $parts) === 1 && (float) $parts[2] > 0) {
            return (float) $parts[1] / (float) $parts[2];
        }

        return is_numeric($text) ? (float) $text : 0.0;
    }
}

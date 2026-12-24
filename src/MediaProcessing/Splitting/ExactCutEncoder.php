<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\MediaProcessing\Pipeline\Services\Mp4DolbyVision;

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
 *
 * Dolby Vision profile 8, whose metadata lies over an HDR10, SDR, or HLG picture, is re-encoded with
 * the metadata of each frame, which FFmpeg 7.1 reads from the source's frames and libx265 writes into
 * the re-encoded ones when `-dolbyvision` is on, as a lab guest measured on every re-encoded frame
 * of a profile 8.1 file, over HDR10, an 8.2 file, over SDR, and an 8.4 file, over HLG (the private
 * verify/exact-cuts-edit-lists-room-and-dolby-vision-copies-2026-12-22).
 * The other kinds keep the keyframe cut, because the re-encoded seconds would lose what makes them:
 * profile 5 has no HDR10 picture beneath its metadata and FFmpeg cannot set the profile for its
 * re-encode, and profile 7 has an enhancement layer a re-encode of the base layer cannot hold.
 *
 * HDR10+ metadata is written by an x265 that was built with it, from a file of the frames' own, as
 * {@see Hdr10PlusFrames} explains.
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

    /** The side data ffprobe reports a stream's Dolby Vision configuration in. */
    public const string DOLBY_VISION = Mp4DolbyVision::RECORD;

    /** FFmpeg's name of an MPEG program stream, which a VOB and an MPG file are. */
    private const string PROGRAM_STREAM = 'mpeg';

    /** The side data ffprobe reports a frame's HDR10+ metadata in. */
    public const string HDR10_PLUS = 'HDR Dynamic Metadata SMPTE2094-40 (HDR10+)';

    /**
     * The most bits a second and the largest buffer, in kilobits, the Main tier of each H.265 level
     * allows, by the level ffprobe gives, thirty times its number, which x265 needs for Dolby Vision.
     */
    private const array HEVC_MAIN_TIER_KBITS = [
        30 => 128, 60 => 1500, 63 => 3000, 90 => 6000, 93 => 10000, 120 => 12000, 123 => 20000,
        150 => 25000, 153 => 40000, 156 => 60000, 180 => 60000, 183 => 120000, 186 => 240000,
    ];

    /** The buffer x265 is given for Dolby Vision when the stream names no level, that of level 5.1. */
    private const int DEFAULT_KBITS = 40000;

    /**
     * Why a file keeps the cut a stream copy makes, as the end of a sentence such as "because Exact
     * Cuts re-encodes only H.264 and H.265 video, and the video of this file is VP9", or null when
     * Exact Cuts cuts it.
     *
     * @param array<string, mixed> $stream The first video stream, as ffprobe reports it.
     * @param array<string, array<string, mixed>> $sideData Its side data by type, from the stream and its first frame.
     * @param string $format FFmpeg's name of the file's container.
     */
    public static function refusal(array $stream, array $sideData = [], string $format = ''): ?string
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
        $dolbyVision = self::dolbyVisionProfile($sideData);
        if ($dolbyVision === 5) {
            return 'because the video of this file is Dolby Vision profile 5, whose colors ' . NameMark::of('Exact Cuts') . ' cannot keep in the seconds it re-encodes';
        }
        if ($dolbyVision === 7 || Cast::toInt($sideData[self::DOLBY_VISION]['el_present_flag'] ?? 0) === 1) {
            return 'because the video of this file is Dolby Vision profile 7, whose enhancement layer ' . NameMark::of('Exact Cuts') . ' cannot keep in the seconds it re-encodes';
        }
        if ($dolbyVision !== null && ($dolbyVision !== 8 || $codec !== 'hevc')) {
            return sprintf('because the video of this file is Dolby Vision profile %d, which %s does not re-encode', $dolbyVision, NameMark::of('Exact Cuts'));
        }
        if (isset($sideData[self::HDR10_PLUS]) && ($codec !== 'hevc' || !self::isWrittenByX265($sideData[self::HDR10_PLUS]))) {
            return 'because ' . NameMark::of('Exact Cuts') . ' cannot keep the HDR10+ metadata of this file in the seconds it re-encodes';
        }
        // A frame that starts within the packet of the one before it has no time there, so a copy that
        // chooses its frames by their times keeps such frames of every other part too.
        if ($format === self::PROGRAM_STREAM) {
            return 'because this file is an MPEG program stream, such as a VOB or an MPG file, which can hold frames with no time of their own, and ' . NameMark::of('Exact Cuts') . ' finds a frame by its time';
        }

        return null;
    }

    /**
     * Whether the file x265 reads HDR10+ metadata from can hold that of a frame, which it cannot for more than one
     * window and for a share of bright pixels.
     *
     * @param array<string, mixed> $metadata
     */
    private static function isWrittenByX265(array $metadata): bool
    {
        return Cast::toInt($metadata['num_windows'] ?? 1) === 1 && self::fraction($metadata['fraction_bright_pixels'] ?? 0) === 0.0;
    }

    /** Why a file whose frames near a cut name no time keeps the cut a stream copy makes, as {@see refusal()} says it. */
    public static function untimed(): string
    {
        return 'because some frames of this file have no time of their own, and ' . NameMark::of('Exact Cuts') . ' finds a frame by its time';
    }

    /**
     * The Dolby Vision profile of the stream whose side data is `$sideData`, or null when it has no
     * Dolby Vision.
     *
     * @param array<string, array<string, mixed>> $sideData
     */
    public static function dolbyVisionProfile(array $sideData): ?int
    {
        $record = $sideData[self::DOLBY_VISION] ?? null;

        return $record === null ? null : Cast::toInt($record['dv_profile'] ?? 0);
    }

    /**
     * The FFmpeg output options that re-encode `$frames` frames as the stream is set.
     *
     * @param array<string, mixed> $stream The first video stream, as ffprobe reports it.
     * @param array<string, array<string, mixed>> $sideData Its HDR side data by type, from the stream or its first frame.
     * @param string|null $hdr10Plus The file with the HDR10+ metadata of the frames, for a stream that has it.
     * @return list<string>
     */
    public static function arguments(array $stream, array $sideData, int $frames, ?string $hdr10Plus = null): array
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
        $dolbyVision = self::dolbyVisionProfile($sideData) === 8;
        if ($dolbyVision) {
            // x265 writes Dolby Vision only with a buffer and a rate, so the re-encode takes the most
            // the stream's level allows on the Main tier, which every decoder of that level plays.
            $kbits = self::HEVC_MAIN_TIER_KBITS[$level] ?? self::DEFAULT_KBITS;
            array_push($params, sprintf('vbv-maxrate=%d', $kbits), sprintf('vbv-bufsize=%d', $kbits));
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
        if ($hdr10Plus !== null) {
            $params[] = Hdr10PlusFrames::option($hdr10Plus);
        }
        array_push($arguments, '-x265-params', implode(':', array_values(array_unique($params))));
        if ($dolbyVision) {
            array_push($arguments, '-dolbyvision', '1');
        }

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

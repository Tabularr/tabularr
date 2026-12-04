<?php

declare(strict_types=1);

namespace App\MediaInfo\Parsing;

/**
 * Translates ffprobe's names into mediainfo's, because the library already speaks
 * mediainfo's.
 *
 * `format` is a filterable, facetable column on every `mediainfo_*` table, and the two
 * tools disagree on nearly every value:
 *
 *   mediainfo            ffprobe                 rows in the reference library
 *   Matroska             matroska,webm           368,000
 *   MPEG Audio           mp3                     295,000 (general) + 302,000 (audio)
 *   HEVC                 hevc                    366,000
 *   UTF-8                subrip                  329,000
 *   E-AC-3               eac3                    111,000
 *   PGS                  hdmv_pgs_subtitle        18,000
 *
 * An ffprobe-sourced row storing its own spelling would put `HEVC` and `hevc` in the codec
 * filter as two codecs, for a handful of files nobody would think to look for. mediainfo is
 * the authority because it wrote the other 138,000 rows, and the fallback conforms to it.
 *
 * An unknown name passes through verbatim. A true but foreign spelling beats NULL on a row
 * whose purpose is to rescue a file nothing else could describe, and the caller logs it so a
 * missing entry surfaces.
 */
final class FfprobeVocabulary
{
    /**
     * Container `format_name` mapped to `mediainfo_general_tracks.format`.
     *
     * Keyed on the whole comma-joined string ffprobe reports, because `matroska,webm` is one
     * demuxer covering two containers rather than a list to split.
     *
     * @var array<string, string>
     */
    private const array CONTAINERS = [
        'matroska,webm'             => 'Matroska',
        'mp3'                       => 'MPEG Audio',
        'mov,mp4,m4a,3gp,3g2,mj2'   => 'MPEG-4',
        'flac'                      => 'FLAC',
        'ogg'                       => 'Ogg',
        'asf'                       => 'Windows Media',
        'wav'                       => 'Wave',
        'wv'                        => 'WavPack',
        'ape'                       => 'Monkey\'s Audio',
        'mpeg'                      => 'MPEG-PS',
        'mpegts'                    => 'MPEG-TS',
        'avi'                       => 'AVI',
        'srt'                       => 'SubRip',
        'ass'                       => 'ASS',
        'aac'                       => 'ADTS',
        'aiff'                      => 'AIFF',
    ];

    /**
     * Video and image `codec_name` mapped to mediainfo `Format`.
     *
     * @var array<string, string>
     */
    private const array VIDEO_CODECS = [
        'hevc'        => 'HEVC',
        'h264'        => 'AVC',
        'av1'         => 'AV1',
        'vp9'         => 'VP9',
        'vp8'         => 'VP8',
        'mpeg2video'  => 'MPEG Video',
        'mpeg4'       => 'MPEG-4 Visual',
        'vc1'         => 'VC-1',
        'mjpeg'       => 'JPEG',
        'png'         => 'PNG',
        'gif'         => 'GIF',
        'webp'        => 'WebP',
    ];

    /**
     * Audio `codec_name` mapped to mediainfo `Format`.
     *
     * @var array<string, string>
     */
    private const array AUDIO_CODECS = [
        'mp3'      => 'MPEG Audio',
        'mp2'      => 'MPEG Audio',
        'aac'      => 'AAC',
        'ac3'      => 'AC-3',
        'eac3'     => 'E-AC-3',
        'dts'      => 'DTS',
        'truehd'   => 'MLP FBA',
        'opus'     => 'Opus',
        'vorbis'   => 'Vorbis',
        'flac'     => 'FLAC',
        'alac'     => 'ALAC',
        'wmav1'    => 'WMA',
        'wmav2'    => 'WMA',
        'wmapro'   => 'WMA',
        'wavpack'  => 'WavPack',
        'ape'      => 'Monkey\'s Audio',
        'tta'      => 'TTA',
    ];

    /**
     * Subtitle `codec_name` mapped to mediainfo `Format`, for a track inside a media
     * container.
     *
     * `subrip` is the one value that depends on where the track lives. mediainfo calls an SRT
     * track muxed into an MKV `UTF-8`, across 329,000 rows, naming the text encoding because
     * Matroska stores the cues as plain text, and calls a standalone `.srt` file `SubRip`,
     * across 524 rows. ffprobe says `subrip` for both, and {@see subtitleFormat()} keeps the
     * two apart by asking what the container is.
     *
     * @var array<string, string>
     */
    private const array SUBTITLE_CODECS = [
        'subrip'             => 'UTF-8',
        'ass'                => 'ASS',
        'ssa'                => 'SSA',
        'hdmv_pgs_subtitle'  => 'PGS',
        'dvd_subtitle'       => 'VobSub',
        'dvb_subtitle'       => 'DVB Subtitle',
        'mov_text'           => 'Timed Text',
        'webvtt'             => 'WebVTT',
        'eia_608'            => 'EIA-608',
    ];

    /**
     * Containers whose video stream is a still picture rather than a movie.
     *
     * ffprobe reports a JPEG as `codec_type: "video"`, as it reports an HEVC film, while
     * mediainfo reports it as an Image track and counts it in `image_count`. Mapping on
     * `codec_type` alone gives all 20,000 artwork files a `mediainfo_video_tracks` row and a
     * `video_count` of 1, and empties their `image_count`, which is the one clause stopping
     * {@see \App\MediaInfo\Database\MediaInfoRepository::UNUSABLE_MEDIAINFO_ROW} from
     * re-probing every one of them on every scan.
     *
     * ffmpeg names these demuxers `<codec>_pipe`, which {@see isStillImageContainer()}
     * matches by suffix. The explicit entries are the ones that break that convention.
     *
     * @var list<string>
     */
    private const array STILL_IMAGE_CONTAINERS = ['image2', 'gif', 'webp'];

    /**
     * Audio codecs that are mathematically lossless, which is mediainfo's
     * `Compression_Mode`. That column is fully filled on the audio table, and it is
     * derivable here only from the codec.
     *
     * @var list<string>
     */
    private const array LOSSLESS_AUDIO_CODECS = [
        'flac', 'alac', 'truehd', 'wavpack', 'ape', 'tta', 'mlp',
    ];

    /**
     * How a codec's integer `level` becomes mediainfo's dotted `format_level`.
     *
     * HEVC encodes the level times 30, so 186 becomes "6.2", and AVC times 10, so 41 becomes
     * "4.1". A codec not listed has no agreed convention, so its level is left NULL rather
     * than converted by a rule that does not apply to it.
     *
     * @var array<string, int>
     */
    private const array LEVEL_DIVISORS = ['hevc' => 30, 'h264' => 10];

    public static function container(string $formatName): string
    {
        return self::CONTAINERS[$formatName] ?? $formatName;
    }

    public static function videoFormat(string $codecName): string
    {
        return self::VIDEO_CODECS[$codecName] ?? $codecName;
    }

    public static function audioFormat(string $codecName): string
    {
        return self::AUDIO_CODECS[$codecName] ?? $codecName;
    }

    /**
     * A subtitle track's mediainfo `Format`, disambiguating `subrip` by container. See
     * {@see SUBTITLE_CODECS}.
     */
    public static function subtitleFormat(string $codecName, string $formatName): string
    {
        if ($codecName === 'subrip') {
            return $formatName === 'srt' ? 'SubRip' : 'UTF-8';
        }

        return self::SUBTITLE_CODECS[$codecName] ?? $codecName;
    }

    /** Whether every video stream in this container is a still image. */
    public static function isStillImageContainer(string $formatName): bool
    {
        return str_ends_with($formatName, '_pipe')
            || in_array($formatName, self::STILL_IMAGE_CONTAINERS, true);
    }

    /** Whether this format name has a known mediainfo spelling, for unknown-value logging. */
    public static function isKnownContainer(string $formatName): bool
    {
        return isset(self::CONTAINERS[$formatName]);
    }

    public static function compressionMode(string $codecName): string
    {
        return in_array($codecName, self::LOSSLESS_AUDIO_CODECS, true) ? 'Lossless' : 'Lossy';
    }

    /**
     * The MIME type mediainfo records for embedded cover art of this codec.
     *
     * Only the two formats that appear as cover art. Anything else yields null rather than a
     * guessed `image/<codec>`, which would be wrong as often as right.
     */
    public static function imageMimeType(string $codecName): ?string
    {
        return match ($codecName) {
            'mjpeg' => 'image/jpeg',
            'png'   => 'image/png',
            default => null,
        };
    }

    /**
     * Bits per component, read from ffprobe's pixel format.
     *
     * mediainfo fills `mediainfo_video_tracks.bit_depth` for every row. ffprobe reports
     * `bits_per_raw_sample` only sometimes, and never for HEVC in Matroska, while its
     * `pix_fmt` always encodes the same fact. ffmpeg's naming puts the depth after the
     * component layout above 8 bits, as in `yuv420p10le` and `gbrp12le`, and omits it at 8,
     * which is the format's definition: `yuv420p` is 8-bit planar YUV. An empty pix_fmt
     * yields null.
     */
    public static function bitDepth(?string $pixelFormat): ?int
    {
        if ($pixelFormat === null || $pixelFormat === '') {
            return null;
        }

        return preg_match('/(\d+)(?:le|be)$/', $pixelFormat, $m) === 1 ? (int) $m[1] : 8;
    }

    /** mediainfo's dotted level string, or null when the codec has no known convention. */
    public static function formatLevel(string $codecName, ?int $level): ?string
    {
        $divisor = self::LEVEL_DIVISORS[$codecName] ?? null;
        // ffprobe writes its unset sentinel, -99, when a stream carries no level.
        if ($divisor === null || $level === null || $level < 0) {
            return null;
        }

        return rtrim(rtrim(number_format($level / $divisor, 1, '.', ''), '0'), '.') ?: '0';
    }
}

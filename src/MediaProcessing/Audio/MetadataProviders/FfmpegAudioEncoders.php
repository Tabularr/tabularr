<?php

declare(strict_types=1);

namespace App\MediaProcessing\Audio\MetadataProviders;

/**
 * The ffmpeg audio encoder that re-encodes each mkvmerge audio codec, and the codec name of
 * each encoder.
 *
 * {@see AudioTrackProvider} sets a track's encoder from {@see BY_CODEC}, and Fix Audio
 * Delay's `skip_encoders` option compares against that encoder, so the audio codec catalog
 * offers the encoders of {@see NAMES}.
 */
final class FfmpegAudioEncoders
{
    /**
     * The encoder of each mkvmerge codec name, keyed in uppercase.
     *
     * @var array<string, string>
     */
    public const array BY_CODEC = [
        'AAC'                          => 'aac',
        'MP1'                          => 'mp1',
        'A_MPEG/L1'                    => 'mp1',
        'MP2'                          => 'mp2',
        'MP3'                          => 'libmp3lame',
        'AC-3'                         => 'ac3',
        'AC-3 DOLBY SURROUND EX'       => 'ac3',
        'DTS'                          => 'dca',
        'DTS-HD'                       => 'dca',
        'DTS-HD MASTER AUDIO'          => 'dca',
        'DTS-HD HIGH RESOLUTION AUDIO' => 'dca',
        'DTS-ES'                       => 'dca',
        'DTS EXPRESS'                  => 'dca',
        'DTS 96/24'                    => 'dca',
        'DTS:X'                        => 'dca',
        'FLAC'                         => 'flac',
        'OPUS'                         => 'libopus',
        'E-AC-3 JOC'                   => 'eac3',
        'E-AC-3'                       => 'eac3',
        'VORBIS'                       => 'libvorbis',
        'PCM'                          => 'pcm_s16le',
        'WMA'                          => 'wmav2',
        'WMA_PRO'                      => 'wmapro',
        'UNKNOWN, FORMAT TAG 0X0161'   => 'wmav2',
        'ALAC'                         => 'alac',
        'TRUEHD'                       => 'truehd',
        'TRUEHD ATMOS'                 => 'truehd',
    ];

    /**
     * The codec name of each encoder in {@see BY_CODEC}.
     *
     * @var array<string, string>
     */
    public const array NAMES = [
        'aac'        => 'AAC',
        'mp1'        => 'MP1',
        'mp2'        => 'MP2',
        'libmp3lame' => 'MP3',
        'ac3'        => 'AC-3',
        'dca'        => 'DTS',
        'flac'       => 'FLAC',
        'libopus'    => 'Opus',
        'eac3'       => 'E-AC-3',
        'libvorbis'  => 'Vorbis',
        'pcm_s16le'  => 'PCM',
        'wmav2'      => 'WMA',
        'wmapro'     => 'WMA Pro',
        'alac'       => 'ALAC',
        'truehd'     => 'TrueHD',
    ];

    /** The encoder of an mkvmerge codec name, or null for a codec this list does not know. */
    public static function forCodec(string $codec): ?string
    {
        return self::BY_CODEC[strtoupper($codec)] ?? null;
    }

    /**
     * The codec names that map to an encoder, lowercase, for a search to match.
     *
     * @return list<string>
     */
    public static function codecsOf(string $encoder): array
    {
        $codecs = [];
        foreach (self::BY_CODEC as $codec => $mapped) {
            if ($mapped === $encoder) {
                $codecs[] = strtolower($codec);
            }
        }

        return $codecs;
    }
}

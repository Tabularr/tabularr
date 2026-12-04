<?php

declare(strict_types=1);

namespace App\MediaInfo;

/** Resolves a MediaInfo audio track's family before callers choose its display spelling. */
final class AudioCodecFamily
{
    /**
     * The family a MediaInfo audio track belongs to, before each caller picks its spelling.
     *
     * The commercial name decides first, because MediaInfo reports a Blu-ray Dolby Digital
     * Plus track's AC-3 core as its format and names Dolby Digital Plus only commercially.
     * The MPEG layer in the profile decides next, because MediaInfo reads it from the stream
     * while a muxer's codec id can name the wrong layer, and ffprobe, which Sonarr and Radarr
     * read, also names the layer it parses. The codec id decides before the format.
     */
    public static function resolve(
        ?string $format,
        ?string $commercial = null,
        ?string $codecId = null,
        ?string $profile = null,
    ): ?string {
        $commercialFamily = self::namedFamily((string) $commercial);
        if ($commercialFamily !== null) {
            return $commercialFamily;
        }
        $layerFamily = self::mpegLayerFamily($format, $profile);
        if ($layerFamily !== null) {
            return $layerFamily;
        }
        $id = strtoupper(trim((string) $codecId));
        $idFamily = match (true) {
            in_array($id, ['A_EAC3', 'EC-3', 'EC+3'], true) => 'eac3',
            in_array($id, ['A_AC3', 'AC-3', 'AC3', '129'], true) => 'ac3',
            in_array($id, ['A_TRUEHD', 'THD', 'THD+'], true) => 'truehd',
            $id === 'A_DTS' => 'dca',
            str_starts_with($id, 'A_AAC') || str_starts_with($id, 'MP4A-40-') => 'aac',
            $id === 'A_MPEG/L1' => 'mp1',
            $id === 'A_MPEG/L2' => 'mp2',
            in_array($id, ['A_MPEG/L3', '55'], true) => 'libmp3lame',
            $id === 'A_FLAC' => 'flac',
            $id === 'A_OPUS' => 'libopus',
            $id === 'A_VORBIS' => 'libvorbis',
            $id === 'A_ALAC' => 'alac',
            str_starts_with($id, 'A_PCM/') => 'pcm_s16le',
            in_array($id, ['161', 'A_MS/ACM / 161'], true) => 'wmav2',
            $id === '162' => 'wmapro',
            default => self::namedFamily($id),
        };
        if ($idFamily !== null) {
            return $idFamily;
        }

        return self::namedFamily((string) $format);
    }

    /** The family of an MPEG audio track whose profile names its layer, else null. */
    private static function mpegLayerFamily(?string $format, ?string $profile): ?string
    {
        if (strcasecmp(trim((string) $format), 'MPEG Audio') !== 0) {
            return null;
        }

        return match (strtolower(trim((string) $profile))) {
            'layer 1' => 'mp1',
            'layer 2' => 'mp2',
            'layer 3' => 'libmp3lame',
            default => null,
        };
    }

    /** Recognizes family names without choosing a caller's display spelling. */
    private static function namedFamily(string $name): ?string
    {
        $name = strtoupper(trim($name));

        return match (true) {
            str_starts_with($name, 'DOLBY DIGITAL PLUS') || str_contains($name, 'E-AC-3') || $name === 'EAC3' => 'eac3',
            str_starts_with($name, 'DOLBY TRUEHD') || str_contains($name, 'TRUEHD') || $name === 'MLP FBA' => 'truehd',
            str_starts_with($name, 'DOLBY DIGITAL') || str_starts_with($name, 'AC-3') || $name === 'AC3' => 'ac3',
            str_starts_with($name, 'DTS') => 'dca',
            str_starts_with($name, 'HE-AAC') || $name === 'AAC' => 'aac',
            in_array($name, ['PCM', 'LPCM', 'LINEAR PCM'], true) => 'pcm_s16le',
            default => match ($name) {
                'MP1' => 'mp1', 'MP2' => 'mp2', 'MP3' => 'libmp3lame',
                'FLAC' => 'flac', 'OPUS' => 'libopus', 'VORBIS' => 'libvorbis',
                'WMA', 'UNKNOWN, FORMAT TAG 0X0161' => 'wmav2', 'WMA_PRO', 'WMA PRO' => 'wmapro',
                'ALAC' => 'alac',
                default => null,
            },
        };
    }
}

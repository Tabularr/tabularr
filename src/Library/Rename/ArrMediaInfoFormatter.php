<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\MediaInfo\AudioCodecFamily;

/**
 * Maps mediainfo values to the spellings Sonarr and Radarr put in a filename.
 *
 * The JS engine never calls this. Values reach it already resolved.
 */
final class ArrMediaInfoFormatter
{
    /**
     * Sonarr's FormatVideoCodec, which reads the encoder and the scene name and never the
     * codec id.
     *
     * Every Matroska AVC file carries `V_MPEG4/ISO/AVC` in `codec_id`, so a haystack that
     * includes it answers `AVC` for every file whose own name says nothing. The default
     * here is `x264` rather than Sonarr's `h264`, because that is what the token table
     * and docs/FILENAME_TEMPLATE_TOKENS.md promise: "x264 not AVC".
     */
    public static function videoCodec(
        ?string $format,
        ?string $codecId,
        ?string $encodedLibraryName,
        string $sceneName,
    ): string {
        $format = trim((string) $format);
        if ($format === '') {
            return '';
        }
        $library = strtolower(trim((string) $encodedLibraryName));
        $scene = strtolower(pathinfo($sceneName, PATHINFO_FILENAME));
        if (self::isAvc($format, $codecId)) {
            if (str_starts_with($library, 'x264')) {
                return 'x264';
            }

            return self::sceneMatch($scene, ['AVC', 'x264', 'h264'], 'x264');
        }
        if (self::isHevc($format, $codecId)) {
            if (str_starts_with($library, 'x265')) {
                return 'x265';
            }

            return self::sceneMatch($scene, ['HEVC', 'x265', 'h265'], 'x265');
        }
        $upper = strtoupper($format);
        if ($upper === 'AV1') {
            return 'AV1';
        }
        if ($upper === 'VC-1' || $upper === 'VC1') {
            return 'VC1';
        }
        if (str_contains($upper, 'MPEG-2') || $upper === 'MPEG VIDEO') {
            return 'MPEG2';
        }
        if ($upper === 'VP8' || $upper === 'VP9' || $upper === 'VP7') {
            return $upper;
        }
        if (str_starts_with($upper, 'WMV')) {
            return 'WMV';
        }

        return $format;
    }

    public static function audioCodec(
        ?string $format,
        ?string $profile,
        ?string $codecId,
        ?string $additionalFeatures,
        ?string $commercial,
    ): string {
        $format = trim((string) $format);
        if ($format === '') {
            return '';
        }
        $codecId = strtolower((string) $codecId);
        $profile = (string) $profile;
        $extra = strtolower((string) $additionalFeatures . ' ' . (string) $commercial . ' ' . $profile);
        $hasAtmos = str_contains($extra, 'joc') || str_contains($extra, 'atmos');
        $family = AudioCodecFamily::resolve($format, $commercial, $codecId, $profile);

        return match ($family) {
            'truehd' => $hasAtmos || $codecId === 'thd+' ? 'TrueHD Atmos' : 'TrueHD',
            'eac3' => $hasAtmos || $codecId === 'ec+3' ? 'EAC3 Atmos' : 'EAC3',
            'ac3' => 'AC3',
            'dca' => self::dtsLabel($profile, $extra),
            'flac' => 'FLAC',
            'aac' => str_contains(strtoupper($codecId), 'SBR') ? 'HE-AAC' : 'AAC',
            'libmp3lame' => 'MP3',
            'mp2' => 'MP2',
            'mp1' => 'MP1',
            'libopus' => 'Opus',
            'pcm_s16le' => 'PCM',
            'libvorbis' => 'Vorbis',
            default => match (true) {
                strcasecmp($format, 'MPEG Audio') === 0 => 'MP2',
                str_contains(strtolower($format), 'pcm') => 'PCM',
                default => $format,
            },
        };
    }

    public static function audioChannels(?int $channels, ?string $positions): string
    {
        if (is_string($positions) && preg_match('/^(\d+\.\d)/', $positions, $match) === 1) {
            return $match[1];
        }
        if ($channels === null || $channels <= 0) {
            return '';
        }

        return match ($channels) {
            1 => '1.0',
            2 => '2.0',
            3 => '2.1',
            6 => '5.1',
            7 => '6.1',
            8 => '7.1',
            default => number_format($channels, 1, '.', ''),
        };
    }

    public static function videoBitDepth(?int $bitDepth): string
    {
        return (string) ($bitDepth !== null && $bitDepth > 0 ? $bitDepth : 8);
    }

    public static function videoDynamicRange(?string $hdrFormat): string
    {
        return self::videoDynamicRangeType($hdrFormat) === '' ? '' : 'HDR';
    }

    /**
     * The HDR format MediaInfo gave joined to its compatibility, such as `SMPTE ST 2086 / HDR10`,
     * which {@see videoDynamicRangeType()} reads, or null when the format is empty. MediaInfo names
     * HDR10 by its standard, SMPTE ST 2086, and puts HDR10 in the compatibility, so the format alone
     * names no dynamic range for such a file.
     */
    public static function hdrFormatWithCompatibility(?string $hdrFormat, ?string $compatibility): ?string
    {
        $format = trim((string) $hdrFormat);
        if ($format === '') {
            return null;
        }
        $compatibility = trim((string) $compatibility);

        return $compatibility === '' ? $format : $format . ' / ' . $compatibility;
    }

    public static function videoDynamicRangeType(?string $hdrFormat): string
    {
        $value = strtolower((string) $hdrFormat);
        if ($value === '') {
            return '';
        }
        $dolby = str_contains($value, 'dolby vision') || str_contains($value, 'dv');
        $hdr10Plus = str_contains($value, 'hdr10+') || str_contains($value, 'hdr10plus');
        $hdr10 = str_contains($value, 'hdr10') && !$hdr10Plus;
        $hlg = str_contains($value, 'hlg');
        $pq = str_contains($value, 'pq');
        if ($dolby && $hdr10Plus) {
            return 'DV HDR10Plus';
        }
        if ($dolby && $hdr10) {
            return 'DV HDR10';
        }
        if ($dolby && $hlg) {
            return 'DV HLG';
        }
        if ($dolby) {
            return 'DV';
        }
        if ($hdr10Plus) {
            return 'HDR10Plus';
        }
        if ($hdr10) {
            return 'HDR10';
        }
        if ($hlg) {
            return 'HLG';
        }
        if ($pq) {
            return 'PQ';
        }
        if (str_contains($value, 'hdr')) {
            return 'HDR';
        }

        return '';
    }

    /**
     * @param list<string> $codes ISO-639-1 codes, already uppercased
     */
    public static function languageToken(array $codes, bool $skipEnglishOnly, bool $quoted): string
    {
        $unique = [];
        foreach ($codes as $code) {
            $code = strtoupper(trim($code));
            if ($code === '' || $code === 'UN' || $code === 'UND') {
                continue;
            }
            $unique[$code] = $code;
        }
        $list = array_values($unique);
        if ($skipEnglishOnly && $list === ['EN']) {
            return '';
        }
        $joined = implode('+', $list);
        if ($joined === '') {
            return '';
        }

        return $quoted ? '[' . $joined . ']' : $joined;
    }

    private static function isAvc(string $format, ?string $codecId): bool
    {
        $upper = strtoupper($format);

        return $upper === 'AVC' || strcasecmp((string) $codecId, 'x264') === 0 || str_contains($upper, 'AVC');
    }

    private static function isHevc(string $format, ?string $codecId): bool
    {
        $upper = strtoupper($format);

        return $upper === 'HEVC' || strcasecmp((string) $codecId, 'x265') === 0 || str_contains($upper, 'HEVC');
    }

    private static function dtsLabel(string $profile, string $extra): string
    {
        $hay = strtoupper($profile . ' ' . $extra);
        if (str_contains($hay, 'DTS:X') || str_contains($hay, 'DTS-X') || str_contains($hay, 'DTSX')) {
            return 'DTS-X';
        }
        if (str_contains($hay, 'MA') || str_contains($hay, 'MASTER AUDIO')) {
            return 'DTS-HD MA';
        }
        if (str_contains($hay, 'HRA') || str_contains($hay, 'HIGH RESOLUTION')) {
            return 'DTS-HD HRA';
        }
        if (str_contains($hay, 'EXPRESS')) {
            return 'DTS Express';
        }
        if (str_contains($hay, '96/24')) {
            return 'DTS 96/24';
        }
        if (str_contains($hay, 'ES')) {
            return 'DTS-ES';
        }

        return 'DTS';
    }

    /**
     * @param list<string> $tokens
     */
    private static function sceneMatch(string $haystack, array $tokens, string $default): string
    {
        foreach ($tokens as $token) {
            if (str_contains($haystack, strtolower($token))) {
                return $token;
            }
        }

        return $default;
    }

}

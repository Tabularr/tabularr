<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * The words of a file name that are not its title, for {@see FileNameTitle}: the quality names
 * Sonarr, Radarr, and Lidarr write, and the words a scene release puts after its title, such as
 * `1080p`, `WEB-DL`, `x264`, `DDP5.1`, `PROPER`, and a year joined by dots.
 *
 * Sonarr's and Radarr's default formats end with `{Quality Full}` without brackets, as in
 * `Show - S01E01 - Title WEBDL-1080p Proper.mkv` and `Movie (2019) Bluray-1080p.mkv`, and a scene
 * name such as `Show.S01E01.Title.1080p.WEB.x264-GRP.mkv` puts its quality, source, codec, and
 * release group after the title. The title therefore ends before the first of these words, and
 * everything from that word to the end of the name is kept, including words this list does not
 * know, such as a release group or a streaming service.
 *
 * A word that is also English, such as "WEB", "PROPER", or "DUBBED", counts only in the capitals
 * a scene release writes it in, so "Web" or "Proper" in a title stays in the title. "Unknown",
 * the quality Sonarr and Radarr write when they know none, counts only as the last word. A year
 * counts only when dots or underscores join it, because Radarr writes its year in parentheses,
 * which {@see FileNameTitle} keeps anyway. A title that holds one of these words, such as
 * "The DVD Commentary", keeps the words from it onward, so a cut there drops less, never more.
 *
 * The quality names are copied from the `Quality.cs` of each project, Sonarr's and Radarr's
 * `src/NzbDrone.Core/Qualities/Quality.cs` and Lidarr's, as their develop branches had them on
 * 2026-11-30, with the default naming formats of each project's `NamingConfig.cs`.
 */
final class ReleaseNameWords
{
    /** The quality names Sonarr writes for `{Quality Title}`. */
    public const array SONARR_QUALITIES = [
        'Unknown', 'SDTV', 'DVD', 'WEBDL-480p', 'WEBDL-720p', 'WEBDL-1080p', 'WEBDL-2160p',
        'WEBRip-480p', 'WEBRip-720p', 'WEBRip-1080p', 'WEBRip-2160p', 'HDTV-480p', 'HDTV-720p',
        'HDTV-1080p', 'HDTV-2160p', 'Raw-HD', 'Bluray-480p', 'Bluray-576p', 'Bluray-720p',
        'Bluray-1080p', 'Bluray-2160p', 'Bluray-1080p Remux', 'Bluray-2160p Remux',
    ];

    /** The quality names Radarr writes for `{Quality Title}`. */
    public const array RADARR_QUALITIES = [
        'Unknown', 'WORKPRINT', 'CAM', 'TELESYNC', 'TELECINE', 'DVDSCR', 'REGIONAL', 'SDTV', 'DVD',
        'DVD-R', 'HDTV-720p', 'HDTV-1080p', 'HDTV-2160p', 'WEBDL-480p', 'WEBDL-720p', 'WEBDL-1080p',
        'WEBDL-2160p', 'Bluray-480p', 'Bluray-576p', 'Bluray-720p', 'Bluray-1080p', 'Bluray-2160p',
        'Remux-1080p', 'Remux-2160p', 'BR-DISK', 'Raw-HD', 'WEBRip-480p', 'WEBRip-720p',
        'WEBRip-1080p', 'WEBRip-2160p',
    ];

    /** The quality names Lidarr writes for `{Quality Title}`. */
    public const array LIDARR_QUALITIES = [
        'Unknown', 'MP3-8', 'MP3-16', 'MP3-24', 'MP3-32', 'MP3-40', 'MP3-48', 'MP3-56', 'MP3-64',
        'MP3-80', 'MP3-96', 'MP3-112', 'MP3-128', 'MP3-160', 'MP3-192', 'MP3-224', 'MP3-256',
        'MP3-320', 'MP3-VBR-V0', 'MP3-VBR-V2', 'AAC-192', 'AAC-256', 'AAC-320', 'AAC-VBR', 'FLAC',
        'FLAC 24bit', 'ALAC', 'ALAC 24bit', 'WAV', 'WavPack', 'APE', 'WMA', 'OGG Vorbis Q5',
        'OGG Vorbis Q6', 'OGG Vorbis Q7', 'OGG Vorbis Q8', 'OGG Vorbis Q9', 'OGG Vorbis Q10',
    ];

    /**
     * Scene words in any letter case, because no title word is spelled like them: resolutions,
     * sources, codecs, audio formats, and picture formats.
     */
    private const array SCENE_WORDS_ANY_CASE = [
        '\d{3,4}[pi]', '[48]K', 'UHD',
        'WEB-?DL', 'WEB-?Rip', 'WEBCap', 'Blu-?Ray', 'BDRip', 'BRRip', 'BDRemux', 'Remux', 'HDTV', 'PDTV',
        'SDTV', 'HDRip', 'DVDRip', 'DVD-?R', 'DVD9', 'DVD5', 'HD-?DVD', 'TVRip',
        '[xh]\.?26[456]', 'HEVC', 'AVC', 'XviD', 'DivX', 'AV1', 'VP9', 'MPEG-?2', 'VC-?1',
        'DD[P+]?\d\.\d', 'E?AC-?3', 'AAC(?:\d\.\d)?', 'DTS(?:-?HD|-?X|-?ES)?', 'TrueHD', 'Atmos',
        'LPCM', 'FLAC(?:\d\.\d)?', '1[02]-?bit', '8-?bit', 'HDR10(?:\+|Plus)?', 'DoVi', 'HLG',
    ];

    /**
     * Scene words that are also English or common in titles, so they count only in the capitals
     * a scene release writes them in.
     */
    private const array SCENE_WORDS_IN_CAPITALS = [
        'WEB', 'PROPER', 'REPACK', 'RERIP', 'REAL', 'INTERNAL', 'iNTERNAL', 'LIMITED', 'EXTENDED',
        'UNRATED', 'UNCUT', 'REMASTERED', 'DUBBED', 'SUBBED', 'MULTI', 'MULTi', 'DUAL', 'HDR', 'DV',
        'SDR', 'AMZN', 'NF', 'DSNP', 'HMAX', 'ATVP', 'PCOK', 'PMTP', 'HULU', 'DIRFIX', 'NFOFIX',
        'READNFO', 'FRENCH', 'TRUEFRENCH', 'VOSTFR', 'GERMAN', 'ITALIAN', 'SPANISH', 'NORDiC',
        'DUTCH', 'POLISH', 'RUSSIAN', 'JAPANESE', 'KOREAN', 'CHINESE', 'SWEDISH', 'DANISH',
        'FINNISH', 'NORWEGIAN',
    ];

    private static ?string $pattern = null;

    private function __construct() {}

    /**
     * The spans of `$stem` at or after `$start` that are kept because they are not a title, as
     * pairs of a byte offset and a length. Each runs from a release word to the next ` - `, or to
     * the end of `$stem` when no ` - ` follows, because a format may put the title after the
     * quality, as `{Quality Full} - {Episode Title}` does. A word inside brackets, braces, or
     * parentheses is passed over, because {@see FileNameTitle} keeps those whole anyway and a
     * title may follow them. `$stem` is a name without its extension.
     *
     * @return list<array{int, int}>
     */
    public static function keptSpans(string $stem, int $start): array
    {
        preg_match_all('/\[[^\]]*\]|\{[^{}]*\}|\([^()]*\)/', $stem, $enclosed, PREG_OFFSET_CAPTURE);
        $inside = static function (int $offset) use ($enclosed): bool {
            foreach ($enclosed[0] as [$text, $at]) {
                if ($offset > $at && $offset < $at + strlen($text)) {
                    return true;
                }
            }

            return false;
        };
        $spans = [];
        $coveredTo = $start;
        preg_match_all(self::pattern(), $stem, $words, PREG_OFFSET_CAPTURE);
        foreach ($words[0] as [, $offset]) {
            if ($offset < $coveredTo || $inside($offset)) {
                continue;
            }
            $separator = strpos($stem, ' - ', $offset);
            $to = $separator === false ? strlen($stem) : $separator;
            $spans[] = [$offset, $to - $offset];
            $coveredTo = $to;
        }
        // A release group after the last hyphen of a name with no space, as in `Title-GRP`, is
        // kept too. A name with spaces keeps a group only after a space or a closing bracket,
        // which FileNameTitle already does, so "Spider-Man" in a spaced title stays whole.
        if (!str_contains($stem, ' ') && preg_match('/(?<=[\pL\pN])-[^\s.\-\[\](){}]+$/u', $stem, $group, PREG_OFFSET_CAPTURE) === 1 && $group[0][1] >= $coveredTo) {
            $spans[] = [$group[0][1], strlen($group[0][0])];
        }

        return $spans;
    }

    /**
     * One pattern for every word, longest quality name first so `Bluray-1080p Remux` wins over
     * `Bluray-1080p`. A word stands between characters that are neither letters nor digits.
     */
    private static function pattern(): string
    {
        if (self::$pattern !== null) {
            return self::$pattern;
        }
        $qualities = array_values(array_unique([...self::SONARR_QUALITIES, ...self::RADARR_QUALITIES, ...self::LIDARR_QUALITIES]));
        $qualities = array_values(array_filter($qualities, static fn(string $quality): bool => $quality !== 'Unknown'));
        usort($qualities, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        $quoted = array_map(static fn(string $quality): string => preg_quote($quality, '/'), $qualities);
        $words = [
            ...$quoted,
            '(?i:' . implode('|', self::SCENE_WORDS_ANY_CASE) . ')',
            ...self::SCENE_WORDS_IN_CAPITALS,
        ];

        return self::$pattern = '/(?<![\pL\pN])(?:'
            . '(?:' . implode('|', $words) . ')(?![\pL\pN])'
            // A year joined by dots or underscores, as in `Movie.Title.2019.1080p`.
            . '|(?<=[._])(?:19|20)\d{2}(?=[._]|$)'
            // "Unknown" as the last word, with what `{Quality Full}` may add after it.
            . '|Unknown(?:[ ._](?:Proper|REAL|v\d+))*$'
            . ')/u';
    }
}

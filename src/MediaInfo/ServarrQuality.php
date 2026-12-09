<?php

declare(strict_types=1);

namespace App\MediaInfo;

use App\Config\Model\MediaKind;

/**
 * Translates a picture's size into the quality name Sonarr or Radarr gives it, for the one place
 * Tabularr writes something they read: the quality token in a file name, such as `[HDTV-720p]`,
 * and the quality a renamed file is given in Sonarr or Radarr. Everywhere Tabularr shows a
 * resolution, {@see VideoResolution} names it, and this class never names one Tabularr shows.
 *
 * Both rules are ported from Sonarr's and Radarr's own source. {@see resolution()} is their
 * AugmentQualityFromMediaInfo, which reads 2160 from a width of 3200 or a height of 2100, 1080 from
 * 1800 or 1000, 720 from 1200 or 700, 576 from 1000 or 560, and 480 from any other size with both
 * sides. {@see name()} is their QualityFinder::FindBySourceAndResolution over their quality lists,
 * so an HDTV source under 720 lines is SDTV to Sonarr, a WEB-DL under 720 is WEBDL-480p, and a
 * Bluray at 576 is Bluray-576p. Sonarr's and Radarr's lists differ, so a file in Radarr follows
 * Radarr's, which has no SDTV fallback and rolls an HDTV picture of 576 lines up to Bluray-576p.
 *
 * A file takes the list of the media manager of its kind: a series Sonarr's, and a movie Radarr's.
 */
final class ServarrQuality
{
    /**
     * The 2160, 1080, 720, and 576 steps, each with the width or the height that reaches it.
     *
     * @var list<array{int, int, int}>
     */
    private const array STEPS = [[3200, 2100, 2160], [1800, 1000, 1080], [1200, 700, 720], [1000, 560, 576]];

    /** The resolution of a picture of any other size with both sides. */
    private const int LOWEST = 480;

    /**
     * Sonarr's quality list in its own order, each name with its source and resolution.
     *
     * @var array<string, array{string, int}>
     */
    private const array SONARR_QUALITIES = [
        'SDTV'               => ['television', 480],
        'DVD'                => ['dvd', 480],
        'WEBRip-480p'        => ['webrip', 480],
        'WEBDL-480p'         => ['web', 480],
        'Bluray-480p'        => ['bluray', 480],
        'Bluray-576p'        => ['bluray', 576],
        'HDTV-720p'          => ['television', 720],
        'WEBRip-720p'        => ['webrip', 720],
        'WEBDL-720p'         => ['web', 720],
        'Bluray-720p'        => ['bluray', 720],
        'Bluray-1080p'       => ['bluray', 1080],
        'HDTV-1080p'         => ['television', 1080],
        'WEBRip-1080p'       => ['webrip', 1080],
        'WEBDL-1080p'        => ['web', 1080],
        'Raw-HD'             => ['televisionraw', 1080],
        'HDTV-2160p'         => ['television', 2160],
        'WEBRip-2160p'       => ['webrip', 2160],
        'WEBDL-2160p'        => ['web', 2160],
        'Bluray-2160p'       => ['bluray', 2160],
        'Bluray-1080p Remux' => ['blurayraw', 1080],
        'Bluray-2160p Remux' => ['blurayraw', 2160],
    ];

    /**
     * Sonarr's sources in the order of its QualitySource enum, which its fallback compares.
     *
     * @var array<string, int>
     */
    private const array SONARR_SOURCES = ['television' => 1, 'televisionraw' => 2, 'web' => 3, 'webrip' => 4, 'dvd' => 5, 'bluray' => 6, 'blurayraw' => 7];

    /**
     * Radarr's modifier for a remuxed disc, its REMUX, spelled apart from the word a retired task
     * id used.
     */
    private const string REMUXED = 'remuxed';

    /**
     * Radarr's quality list in its own order, each name with its source, resolution, and modifier.
     * A resolution of 0 is a quality that names none.
     *
     * @var array<string, array{string, int, string}>
     */
    private const array RADARR_QUALITIES = [
        'WORKPRINT'    => ['workprint', 0, 'none'],
        'CAM'          => ['cam', 0, 'none'],
        'TELESYNC'     => ['telesync', 0, 'none'],
        'TELECINE'     => ['telecine', 0, 'none'],
        'DVDSCR'       => ['dvd', 480, 'screener'],
        'REGIONAL'     => ['dvd', 480, 'regional'],
        'SDTV'         => ['tv', 480, 'none'],
        'DVD'          => ['dvd', 0, 'none'],
        'DVD-R'        => ['dvd', 480, self::REMUXED],
        'HDTV-720p'    => ['tv', 720, 'none'],
        'HDTV-1080p'   => ['tv', 1080, 'none'],
        'HDTV-2160p'   => ['tv', 2160, 'none'],
        'WEBDL-480p'   => ['webdl', 480, 'none'],
        'WEBDL-720p'   => ['webdl', 720, 'none'],
        'WEBDL-1080p'  => ['webdl', 1080, 'none'],
        'WEBDL-2160p'  => ['webdl', 2160, 'none'],
        'WEBRip-480p'  => ['webrip', 480, 'none'],
        'WEBRip-720p'  => ['webrip', 720, 'none'],
        'WEBRip-1080p' => ['webrip', 1080, 'none'],
        'WEBRip-2160p' => ['webrip', 2160, 'none'],
        'Bluray-480p'  => ['bluray', 480, 'none'],
        'Bluray-576p'  => ['bluray', 576, 'none'],
        'Bluray-720p'  => ['bluray', 720, 'none'],
        'Bluray-1080p' => ['bluray', 1080, 'none'],
        'Bluray-2160p' => ['bluray', 2160, 'none'],
        'Remux-1080p'  => ['bluray', 1080, self::REMUXED],
        'Remux-2160p'  => ['bluray', 2160, self::REMUXED],
        'BR-DISK'      => ['bluray', 1080, 'brdisk'],
        'Raw-HD'       => ['tv', 1080, 'rawhd'],
    ];

    /**
     * Radarr's sources in the order of its QualitySource enum, which its fallback compares.
     *
     * @var array<string, int>
     */
    private const array RADARR_SOURCES = ['cam' => 1, 'telesync' => 2, 'telecine' => 3, 'workprint' => 4, 'dvd' => 5, 'tv' => 6, 'webdl' => 7, 'webrip' => 8, 'bluray' => 9];

    /**
     * The source a quality name names, with no resolution, by its source word in upper case, as
     * Sonarr's source and as Radarr's source and modifier. Null where the service has none.
     *
     * @var array<string, array{?string, ?array{string, string}}>
     */
    private const array NAMED_SOURCES = [
        'SDTV'      => ['television', ['tv', 'none']],
        'HDTV'      => ['television', ['tv', 'none']],
        'DVD'       => ['dvd', ['dvd', 'none']],
        'DVD-R'     => ['dvd', ['dvd', self::REMUXED]],
        'RAW-HD'    => ['televisionraw', ['tv', 'rawhd']],
        'BR-DISK'   => [null, ['bluray', 'brdisk']],
        'WEBDL'     => ['web', ['webdl', 'none']],
        'WEBRIP'    => ['webrip', ['webrip', 'none']],
        'BLURAY'    => ['bluray', ['bluray', 'none']],
        'REMUX'     => ['blurayraw', ['bluray', self::REMUXED]],
        'WORKPRINT' => [null, ['workprint', 'none']],
        'CAM'       => [null, ['cam', 'none']],
        'TELESYNC'  => [null, ['telesync', 'none']],
        'TELECINE'  => [null, ['telecine', 'none']],
        'DVDSCR'    => [null, ['dvd', 'screener']],
        'REGIONAL'  => [null, ['dvd', 'regional']],
    ];

    /**
     * The source words that name a quality only with a resolution after them, such as HDTV in
     * `HDTV-720p`.
     *
     * @var list<string>
     */
    private const array WORDS_WITH_A_RESOLUTION = ['HDTV', 'WEBDL', 'WEBRIP', 'BLURAY', 'REMUX'];

    /**
     * A quality name with a resolution, such as `HDTV-720p` or Sonarr's `Bluray-1080p Remux`,
     * wherever it stands in a name, with its source word and its remux word captured.
     */
    private const string SOURCE_AND_RESOLUTION = '/(?<![A-Za-z0-9])(HDTV|WEBDL|WEBRip|Bluray|Remux)-\d{3,4}p( Remux)?(?![A-Za-z0-9])/i';

    /**
     * A quality name with no resolution, such as `[SDTV]` or `[DVD]`, only at the start of a
     * bracketed tag, because a bare DVD or CAM in a release name is not a quality name.
     */
    private const string NAME_ALONE = '/(?<=\[)(SDTV|DVD-R|DVDSCR|DVD|Raw-HD|BR-DISK|WORKPRINT|CAM|TELESYNC|TELECINE|REGIONAL)(?=[\] ])/i';

    /**
     * The resolution Sonarr and Radarr read from a picture of `$width` by `$height`, or null for a
     * picture they give none, which needs both sides for 480.
     */
    public static function resolution(?int $width, ?int $height): ?int
    {
        $width ??= 0;
        $height ??= 0;
        foreach (self::STEPS as [$minWidth, $minHeight, $resolution]) {
            if ($width >= $minWidth || $height >= $minHeight) {
                return $resolution;
            }
        }

        return $width > 0 && $height > 0 ? self::LOWEST : null;
    }

    /**
     * The quality name the media manager of `$kind`, Sonarr for a series and Radarr for a movie,
     * gives the source of the quality name `$quality` at `$resolution`, or null when the name names
     * no source that media manager knows, it has no quality for that source at that resolution, or
     * `$kind` is neither a series nor a movie.
     */
    public static function name(MediaKind $kind, string $quality, int $resolution): ?string
    {
        $source = self::sourceOf($quality);
        if ($source === null) {
            return null;
        }

        return match ($kind) {
            MediaKind::Series => $source[0] === null ? null : self::sonarrQuality($source[0], $resolution),
            MediaKind::Movie => $source[1] === null ? null : self::radarrQuality($source[1][0], $source[1][1], $resolution),
            default => null,
        };
    }

    /**
     * The quality name a file name carries, such as `HDTV-576p` or `SDTV`, spelled as Sonarr and
     * Radarr spell its source, or null when it carries none.
     */
    public static function nameIn(string $name): ?string
    {
        $found = self::tokenIn($name);

        return $found === null ? null : self::canonical($found[0]);
    }

    /**
     * `$name` with its quality name replaced by the one the media manager of `$kind` gives that
     * name's source at the resolution it reads from a picture of `$width` by `$height`, or `$name`
     * unchanged when it carries no quality name or the media manager gives none. A word after the quality name in the
     * same tag, such as `Proper` or `v2`, stays.
     */
    public static function translateName(MediaKind $kind, string $name, ?int $width, ?int $height): string
    {
        $resolution = self::resolution($width, $height);
        $found = self::tokenIn($name);
        if ($resolution === null || $found === null) {
            return $name;
        }
        [$quality, $offset] = $found;
        $translated = self::name($kind, $quality, $resolution);

        return $translated === null ? $name : substr_replace($name, $translated, $offset, strlen($quality));
    }

    /**
     * The first quality name in `$name` and where it starts, or null.
     *
     * @return array{string, int}|null
     */
    private static function tokenIn(string $name): ?array
    {
        $found = null;
        foreach ([self::SOURCE_AND_RESOLUTION, self::NAME_ALONE] as $pattern) {
            if (preg_match($pattern, $name, $match, PREG_OFFSET_CAPTURE) === 1 && ($found === null || $match[0][1] < $found[1])) {
                $found = [$match[0][0], $match[0][1]];
            }
        }

        return $found;
    }

    /**
     * The source a quality name names, as Sonarr's source and as Radarr's source and modifier.
     *
     * @return array{?string, ?array{string, string}}|null
     */
    private static function sourceOf(string $quality): ?array
    {
        $quality = trim($quality);
        if (preg_match('/^(HDTV|WEBDL|WEBRip|Bluray|Remux)-\d{3,4}p( Remux)?$/i', $quality, $match) === 1) {
            $word = strtoupper($match[1]);
            if ($word === 'BLURAY' && ($match[2] ?? '') !== '') {
                $word = 'REMUX';
            }

            return self::NAMED_SOURCES[$word];
        }

        $word = strtoupper($quality);

        return in_array($word, self::WORDS_WITH_A_RESOLUTION, true) ? null : (self::NAMED_SOURCES[$word] ?? null);
    }

    /** A quality name spelled as Sonarr and Radarr spell its source, such as `HDTV-576p` for `hdtv-576P`. */
    private static function canonical(string $quality): string
    {
        $spellings = ['HDTV' => 'HDTV', 'WEBDL' => 'WEBDL', 'WEBRIP' => 'WEBRip', 'BLURAY' => 'Bluray', 'REMUX' => 'Remux'];
        if (preg_match('/^(HDTV|WEBDL|WEBRip|Bluray|Remux)-(\d{3,4})p( Remux)?$/i', $quality, $match) === 1) {
            return $spellings[strtoupper($match[1])] . '-' . $match[2] . 'p' . (($match[3] ?? '') !== '' ? ' Remux' : '');
        }
        foreach ([...array_keys(self::SONARR_QUALITIES), ...array_keys(self::RADARR_QUALITIES)] as $quality) {
            if (strcasecmp($quality, $quality) === 0) {
                return $quality;
            }
        }

        return $quality;
    }

    /** Sonarr's QualityFinder::FindBySourceAndResolution, or null where it answers Unknown. */
    private static function sonarrQuality(string $source, int $resolution): ?string
    {
        foreach (self::SONARR_QUALITIES as $name => [$qualitySource, $qualityResolution]) {
            if ($qualitySource === $source && $qualityResolution === $resolution) {
                return $name;
            }
        }
        // A television or web source under 720 lines is never rolled up to Bluray-576p.
        if ($resolution < 720) {
            $fallback = ['television' => 'SDTV', 'web' => 'WEBDL-480p', 'webrip' => 'WEBRip-480p'][$source] ?? null;
            if ($fallback !== null) {
                return $fallback;
            }
        }

        return self::nearest(
            array_filter(self::SONARR_QUALITIES, static fn(array $quality): bool => $quality[1] === $resolution),
            self::SONARR_SOURCES,
            $source,
        );
    }

    /** Radarr's QualityFinder::FindBySourceAndResolution, or null where it answers Unknown. */
    private static function radarrQuality(string $source, string $modifier, int $resolution): ?string
    {
        foreach (self::RADARR_QUALITIES as $name => [$qualitySource, $qualityResolution, $qualityModifier]) {
            if ($qualitySource === $source && $qualityResolution === $resolution && $qualityModifier === $modifier) {
                return $name;
            }
        }
        foreach (self::RADARR_QUALITIES as $name => [$qualitySource, $qualityResolution, $qualityModifier]) {
            if ($qualitySource === $source && $qualityResolution === 0 && $qualityModifier === $modifier) {
                return $name;
            }
        }

        return self::nearest(
            array_filter(self::RADARR_QUALITIES, static fn(array $quality): bool => $quality[1] === $resolution && $quality[2] === $modifier),
            self::RADARR_SOURCES,
            $source,
        );
    }

    /**
     * The first of `$qualities`, ordered by source as the service's enum orders them, whose source
     * is no lower than `$source`, or null.
     *
     * @param array<string, array{0: string, 1: int, 2?: string}> $qualities
     * @param array<string, int> $order
     */
    private static function nearest(array $qualities, array $order, string $source): ?string
    {
        // A stable sort, as LINQ's OrderBy is, so two qualities of one source keep the list's order.
        $names = array_keys($qualities);
        usort($names, static fn(string $a, string $b): int => [$order[$qualities[$a][0]] ?? 0, array_search($a, array_keys($qualities), true)]
            <=> [$order[$qualities[$b][0]] ?? 0, array_search($b, array_keys($qualities), true)]);
        foreach ($names as $name) {
            if (($order[$qualities[$name][0]] ?? 0) >= ($order[$source] ?? 0)) {
                return $name;
            }
        }

        return null;
    }
}

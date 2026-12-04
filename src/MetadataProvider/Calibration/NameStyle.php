<?php

declare(strict_types=1);

namespace App\MetadataProvider\Calibration;

use App\Config\Model\MediaKind;
use App\Core\Utils\TitleNormalizer;
use App\Library\Scanner\FolderIdParser;
use App\Library\Scanner\TitleMetadataParser;

/**
 * A way a person names a title folder, applied to a folder name with its ids stripped, so a
 * calibration measures the matcher on names messier than Sonarr's and Radarr's.
 *
 * | Style | From `The Office (US) (2005)` |
 * |---|---|
 * | As named | `The Office (US) (2005)` |
 * | No year | `The Office (US)` |
 * | Release name | `The.Office.US.S01-S09.1080p.WEB-DL.x264-GROUP` |
 * | Lower case, punctuation lost | `the office us` |
 * | Article moved | `Office (US), The (2005)` |
 * | Localized | the title's original-language name with its year |
 * | Typo | one letter dropped or two swapped, chosen by the title's id |
 *
 * A style that would give the As named name again, such as No year on a name without one,
 * does not apply, so its column counts only the titles it changed.
 */
enum NameStyle: string
{
    case AsNamed = 'as_named';
    case NoYear = 'no_year';
    case ReleaseName = 'release_name';
    case LowerCase = 'lower_case';
    case ArticleMoved = 'article_moved';
    case Localized = 'localized';
    case Typo = 'typo';

    private const string ARTICLE_PATTERN = '/^(The|A|An)\s+(.+)$/i';

    public function label(): string
    {
        return match ($this) {
            self::AsNamed      => 'As named',
            self::NoYear       => 'No year',
            self::ReleaseName  => 'Release name',
            self::LowerCase    => 'Lower case, punctuation lost',
            self::ArticleMoved => 'Article moved',
            self::Localized    => 'Localized',
            self::Typo         => 'Typo',
        };
    }

    /** The folder name this style gives a title, or null when the style does not apply to it. */
    public function apply(CalibrationTitle $title): ?string
    {
        $asNamed = self::stripped($title->folderName());
        ['title' => $name, 'year' => $year] = TitleMetadataParser::folderTitleAndYear($asNamed);
        $withYear = static fn(string $base): string => $year === null ? $base : $base . ' (' . $year . ')';

        $styled = match ($this) {
            self::AsNamed      => $asNamed,
            self::NoYear       => $year === null ? null : $name,
            self::ReleaseName  => self::releaseName($name, $year, $title),
            self::LowerCase    => trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($name)) ?? ''),
            self::ArticleMoved => preg_match(self::ARTICLE_PATTERN, $name, $parts) === 1 ? $withYear($parts[2] . ', ' . $parts[1]) : null,
            self::Localized    => $title->originalTitle !== '' && TitleNormalizer::normalize($title->originalTitle) !== TitleNormalizer::normalize($name)
                ? $withYear($title->originalTitle)
                : null,
            self::Typo         => self::typo($name, $title->mediaTitleId, $withYear),
        };

        return $styled === null || $styled === '' || ($this !== self::AsNamed && $styled === $asNamed) ? null : $styled;
    }

    /** @return list<self> */
    public static function fromValues(string ...$values): array
    {
        $styles = [];
        foreach ($values as $value) {
            $style = self::tryFrom(strtolower(trim($value)));
            if ($style !== null && !in_array($style, $styles, true)) {
                $styles[] = $style;
            }
        }

        return $styles;
    }

    /** A folder name with its id tokens removed and its spacing collapsed. */
    private static function stripped(string $folderName): string
    {
        $stripped = FolderIdParser::stripTokens($folderName);

        return trim(preg_replace('/\s+/', ' ', $stripped) ?? $stripped);
    }

    /**
     * A scene release name: the title's words joined by dots, the year for a movie or the season
     * range for a series, and a common quality, source, codec and group.
     */
    private static function releaseName(string $name, ?int $year, CalibrationTitle $title): string
    {
        // A release name drops an apostrophe rather than splitting the word at it.
        $words = preg_split('/[^\p{L}\p{N}]+/u', preg_replace("/['\u{2019}]/u", '', $name) ?? $name, -1, PREG_SPLIT_NO_EMPTY);
        $parts = $words === false ? [] : $words;
        if ($title->kind === MediaKind::Series) {
            $seasons = array_keys(array_filter($title->evidence->seasonEpisodes, static fn(int $episodes, int $season): bool => $season > 0 && $episodes > 0, ARRAY_FILTER_USE_BOTH));
            if ($seasons !== []) {
                $first = min($seasons);
                $last = max($seasons);
                $parts[] = $first === $last ? sprintf('S%02d', $first) : sprintf('S%02d-S%02d', $first, $last);
            }

            return implode('.', [...$parts, '1080p', 'WEB-DL', 'x264-GROUP']);
        }
        if ($year !== null) {
            $parts[] = (string) $year;
        }

        return implode('.', [...$parts, '1080p', 'BluRay', 'x264-GROUP']);
    }

    /**
     * The name with one letter dropped, or swapped with the next, at a place the title's id picks.
     * The first letter is kept, as a person's slip rarely touches it. A name too short to slip
     * does not apply.
     *
     * @param callable(string): string $withYear
     */
    private static function typo(string $name, int $mediaTitleId, callable $withYear): ?string
    {
        $letters = mb_str_split($name);
        $places = [];
        foreach ($letters as $index => $letter) {
            if ($index > 0 && preg_match('/\p{L}/u', $letter) === 1) {
                $places[] = $index;
            }
        }
        if (count($places) < 3) {
            return null;
        }
        $hash = crc32('typo:' . $mediaTitleId);
        $at = $places[$hash % count($places)];
        $next = $letters[$at + 1] ?? null;
        if (($hash >> 8) % 2 === 0 || $next === null || $next === $letters[$at] || preg_match('/\p{L}/u', $next) !== 1) {
            unset($letters[$at]);
        } else {
            [$letters[$at], $letters[$at + 1]] = [$next, $letters[$at]];
        }

        return $withYear(implode('', $letters));
    }
}

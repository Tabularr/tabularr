<?php

declare(strict_types=1);

namespace App\Library\Merge;

use App\Core\Utils\TitleNormalizer;

/**
 * Tells an episode's name from what a tool writes where it knows none: the word for an episode and a
 * number, as `Episode 5`, `5. Bölüm`, or `第5話`, with or without the series' title or a season before
 * them, the word alone, the episode's own number alone, or the file's name, which holds `S01E05`.
 *
 * Jellyfin, Emby, and Kodi write the word of the language their metadata is fetched in. A name that
 * says anything else, a word such as `Chapter` or `Part` included, is a name, and so is a number that
 * is not the episode's own, as `2009` or `11001001`.
 */
final class PlaceholderEpisodeName
{
    /** The most bytes such a name has, which spares every longer one a pattern. */
    private const int LONGEST = 96;

    /** The words for an episode, in lower case, as regular expression alternatives. */
    private const array WORDS = [
        // Latin script, most of them cognates of "episode".
        'episodes?', 'épisodes?', 'ep', 'episodio', 'episódio', 'episodi', 'episodul', 'episod', 'episood', 'episoden?', 'epizoda', 'epizóda',
        'epizód', 'epizod', 'epizodas', 'epizode', 'epizodo', 'epizodi', 'folge', 'aflevering', 'ôflevering', 'avsnitt', 'afsnit', 'odcinek',
        'jakso', 'bölüm', 'bolum', 'sērija', 'serija', 'seriya', 'qism', 'díl', 'diel', 'rész', 'nastavak', 'capítulo', 'capitulo', 'capítol', 'atala',
        'þáttur', 'pennod', 'tập',
        // Cyrillic, Greek, Armenian, and Georgian.
        'эпизод', 'серия', 'выпуск', 'епизод', 'епизода', 'епізод', 'серія', 'эпізод', 'серыя', 'επεισόδιο', 'επεισοδιο', 'սերիա', 'դրվագ', 'ეპიზოდი', 'სერია', 'бөлім', 'анги',
        // Right to left.
        'الحلقة', 'حلقة', 'פרק', 'قسمت', 'قسط', 'ئەڵقە',
        // South and Southeast Asia.
        'एपिसोड', 'कड़ी', 'এপিসোড', 'পর্ব', 'எபிசோட்', 'ఎపిసోడ్', 'എപ്പിസോഡ്', 'ಸಂಚಿಕೆ', 'ตอนที่', 'ตอน', 'ភាគ', 'ຕອນ', 'အပိုင်း', 'කථාංගය',
        // East Asia.
        'エピソード', '에피소드',
    ];

    /** A number in any script's digits or in Chinese numerals. */
    private const string NUMBER = '[\p{Nd}〇零一二三四五六七八九十百千]+';

    private static ?string $pattern = null;

    /** A season before the episode's word, as `Season 2, Episode 8`. */
    private const string SEASON = '/^(?:season|series|staffel|saison|temporada|stagione)\s*\d{1,4}\s*[,.:-]?\s*(?=\S)/u';

    /**
     * Whether a name only numbers its episode, or several episodes a file holds.
     *
     * @param int|null $season The episode's season, where known.
     * @param int|null $episode The episode's number, where known. A number alone counts only as this one.
     */
    public static function is(string $name, string $seriesTitle = '', ?int $season = null, ?int $episode = null): bool
    {
        $name = mb_strtolower(trim($name));
        if ($name === '') {
            return false;
        }
        if (preg_match('/(?<![\p{L}\p{Nd}])s\d{1,4}[ ._-]?e\d{1,5}(?!\d)/iu', $name) === 1) {
            return true;
        }
        if (strlen($name) > self::LONGEST * 2) {
            return false;
        }
        foreach (self::seriesTitles($seriesTitle) as $series) {
            if (str_starts_with($name, $series) && preg_match('/^[^\p{L}\p{Nd}]/u', substr($name, strlen($series))) === 1) {
                $name = ltrim(substr($name, strlen($series)), " \t-:,.");
                break;
            }
        }
        $name = preg_replace(self::SEASON, '', $name) ?? $name;
        if (preg_match('/^(?:' . implode('|', self::WORDS) . ')\.?$/u', $name) === 1) {
            return true;
        }
        if (preg_match('/[\d〇零一二三四五六七八九十百千]|\p{Nd}/u', $name) !== 1) {
            return false;
        }
        if (preg_match('/^#?(\p{Nd}+)\.?$/u', $name, $alone) === 1) {
            return self::isOwnNumber($alone[1], $season, $episode);
        }

        return strlen($name) <= self::LONGEST
            && array_all(explode(' / ', $name), static fn(string $part): bool => preg_match(self::pattern(), trim($part)) === 1);
    }

    /**
     * Whether a name is the series' own title, with or without its year. Some tools write it where they
     * know no episode's name, and a pilot is often named so too, so it gives way only to another name.
     *
     * The two are compared as normalized text, their letters and digits alone, folded to lower case and
     * plain Latin by {@see TitleNormalizer}, because Jellyfin writes some titles with other punctuation,
     * as `'Tis Time for Torture, Princess` for `'Tis Time for "Torture," Princess`. A name with no letter
     * or digit is the title only when it is written the same.
     */
    public static function isSeriesTitle(string $name, string $seriesTitle): bool
    {
        $name = mb_strtolower(trim($name));
        if ($name === '') {
            return false;
        }
        $titles = self::seriesTitles($seriesTitle);
        if (in_array($name, $titles, true)) {
            return true;
        }
        $folded = self::folded($name);

        return $folded !== '' && in_array($folded, array_map(self::folded(...), $titles), true);
    }

    /** A text's letters and digits alone, in lower case and plain Latin. */
    private static function folded(string $text): string
    {
        return preg_replace('/[^\p{L}\p{Nd}]+/u', '', TitleNormalizer::normalize($text)) ?? '';
    }

    /**
     * The series' title in lower case, and without the year in brackets after it.
     *
     * @return list<string>
     */
    private static function seriesTitles(string $seriesTitle): array
    {
        $title = mb_strtolower(trim($seriesTitle));
        $bare = trim(preg_replace('/\s*\(\d{4}\)$/', '', $title) ?? $title);

        return array_values(array_unique(array_filter([$title, $bare], static fn(string $text): bool => $text !== '')));
    }

    /** Whether digits are the episode's number, alone or after its season, as `5`, `105`, or `1012`, or a zero, which names nothing. */
    private static function isOwnNumber(string $digits, ?int $season, ?int $episode): bool
    {
        if ($episode === null || preg_match('/^[0-9]{1,9}$/', $digits) !== 1) {
            return true;
        }
        $number = (int) $digits;

        return $number === 0 || $number === $episode || ($season !== null && $season > 0 && in_array($number, [$season * 100 + $episode, $season * 1000 + $episode], true));
    }

    /** Built from constants alone, so nothing can make it stale. */
    private static function pattern(): string
    {
        if (self::$pattern === null) {
            $words = '(?:' . implode('|', self::WORDS) . ')';
            // `#1.5` is a season and an episode, and `5-6` two episodes.
            $number = '(?:' . self::NUMBER . '\.)?' . self::NUMBER . '(?:\s*[-–&+]\s*' . self::NUMBER . ')*';
            self::$pattern = '/^(?:' . $words . '\.?\s*(?:#|№|nr\.?|no\.?)?\s*' . $number
                . '|' . $number . '\.?\s*(?:-?\p{L}{1,2}\s+)?-?' . $words
                . '|[第제]?\s*' . self::NUMBER . '\s*(?:話|话|集|回|화|회)|#?\p{Nd}+\.?)$/u';
        }

        return self::$pattern;
    }
}

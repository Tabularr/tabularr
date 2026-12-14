<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeMap;

use App\Core\Utils\TitleNormalizer;
use App\Library\Merge\PlaceholderEpisodeName;
use App\Library\Scanner\MediaPartParser;

/**
 * Whether the episode title a file name gives agrees with Sonarr's title of the episode Sonarr
 * has the file on, or with the title a media server shows for it. The card's warning of the files
 * named for other episodes, Rename in Sonarr, and the Same chips of the dialog of the files a media
 * server shows wrong all ask this one question, so a cell that reads Same never stands beside an
 * offer to rename the file.
 *
 * Two titles disagree whenever their words differ, which a similarity score never decides. Letter
 * case, punctuation, colons, spacing, and accents do not count, because Sonarr's own naming writes
 * a colon as a spaced dash or as a dash between dots and leaves out what a file name cannot hold.
 * A part number counts alike in parentheses, after "Part", or alone, as "Maris Returns 1", "Maris
 * Returns, Part 1", and "Maris Returns (1)" do, and "Part 1 of 2" is part 1, because Sonarr writes
 * a part either way. A part ending of the file's own, such as " - part1" or " pt2", which names one
 * file of an episode split in two, is left out when the rest is the whole of Sonarr's title, because
 * Sonarr writes no such ending. A title cut
 * short agrees with the title it is the start of, with "..." at its end or none, because Tabularr's
 * file name shortener writes "..." and Sonarr's {Episode Title:N} cuts a title where N ends.
 *
 * What a media server shows is compared by {@see shownAgrees()}, which takes no cut title and no
 * placeholder, because a server shows whole titles.
 *
 * The titles compared with are those of every episode the file holds, in their order. A file of
 * several episodes agrees with them joined by " + ", "&", or "and", or with the one title Sonarr
 * writes for the parts of one episode, such as "Pilot" for "Pilot (1)" and "Pilot (2)".
 *
 * A title of Sonarr's that is only a placeholder, such as "TBA" or "Episode 5", never makes a file
 * disagree, because Rename in Sonarr would then write the placeholder over a real title, and Sonarr's
 * next refresh gives the episode its title. A file whose own title is a placeholder where Sonarr has a
 * real title still disagrees, because renaming it gives it the real title.
 */
final class EpisodeTitleAgreement
{
    /** A part number after "Part" or "Pt." at the end of a title, which Sonarr writes as "(1)" too. */
    private const string PART_PATTERN = '/[\s,:;(\[-]*\b(?:part|pt)\.?\s*#?\s*(\d{1,2}|one|two|three|four|five|six|seven|eight|nine|ten|i{1,3}|iv|vi{0,3}|ix|x)(?:\s+of\s+\d{1,2})?\s*[)\]]?\s*$/';

    /** The number each part word stands for. */
    private const array PART_WORDS = [
        'one' => '1', 'two' => '2', 'three' => '3', 'four' => '4', 'five' => '5', 'six' => '6', 'seven' => '7', 'eight' => '8',
        'nine' => '9', 'ten' => '10', 'i' => '1', 'ii' => '2', 'iii' => '3', 'iv' => '4', 'v' => '5', 'vi' => '6', 'vii' => '7',
        'viii' => '8', 'ix' => '9', 'x' => '10',
    ];

    /**
     * Titles TheTVDB, and so Sonarr, give an episode before its real title is known, folded. "Episode
     * 5" and its kind in other languages are {@see PlaceholderEpisodeName}'s.
     */
    private const array ANNOUNCED = ['tba', 'tbd', 'tbc', 'tobeannounced', 'tobedetermined', 'tobeconfirmed', 'untitled', 'untitledepisode'];

    /** The part number in parentheses that Sonarr leaves out of each title of a file of several parts. */
    private const string PARENTHESIZED_PART = '/\s*\(\d+\)\s*$/';

    /**
     * Whether the file's title agrees with the titles of its episodes. A title that is missing on
     * either side agrees with nothing, so it is no Same either.
     *
     * @param list<string> $titles The title of each episode the file holds, in their order.
     */
    public static function agrees(string $fileTitle, array $titles): bool
    {
        $file = self::fileFold($fileTitle);
        if ($file === '' || !self::told($titles)) {
            return false;
        }

        if (array_any(self::forms($titles), static fn(string $form): bool => str_starts_with($form, $file))) {
            return true;
        }
        // A part ending, such as " - part1" or " pt2", is how a file of one part of an episode is
        // named, and Sonarr writes no such ending, so the title without it agrees when it is the
        // whole of a title of Sonarr's. The start of a title is no agreement here, because "The
        // Big One Part 2" would then agree with "The Big One (1)".
        $bare = trim(substr($fileTitle, 0, strlen($fileTitle) - strlen(MediaPartParser::partEnding($fileTitle))));

        return $bare !== trim($fileTitle) && in_array(self::fold($bare), self::forms($titles), true);
    }

    /**
     * Whether the episode title a media server shows for a file is Sonarr's title of the episode
     * Sonarr has the file on. A server shows an episode's whole title, so a title that is only the
     * start of Sonarr's names another episode, as "Day 1" does beside "Day 10", and nothing but
     * letter case, punctuation, colons, spacing, and accents may differ. A placeholder on either
     * side, such as "Episode 3", says only a number, so it agrees with nothing.
     *
     * @param list<string> $titles The title of each episode the file holds, in their order.
     */
    public static function shownAgrees(string $shownTitle, array $titles): bool
    {
        $shown = self::fold($shownTitle);
        if ($shown === '' || !self::told($titles) || self::placeholder($shownTitle) || array_any($titles, self::placeholder(...))) {
            return false;
        }

        return in_array($shown, self::forms($titles), true);
    }

    /**
     * Whether the file's title and Sonarr's titles of its episodes disagree, which needs both: a file
     * name that gives no title, or an episode with no title, compares nothing, and so does an episode
     * whose title is only a placeholder.
     *
     * @param list<string> $titles The title of each episode the file holds, in their order.
     */
    public static function differs(string $fileTitle, array $titles): bool
    {
        return self::fileFold($fileTitle) !== '' && self::told($titles)
            && !array_any($titles, self::placeholder(...)) && !self::agrees($fileTitle, $titles);
    }

    /**
     * The key of the episode whose title the file's title gives, among the titles of the episodes it
     * can be, by their keys, or '' where no one episode's title is the one it gives, which Auto Match
     * by Title leaves for a person. The episode the file is on now wins where its title agrees, then
     * the one episode whose whole title the file gives, and then the one episode whose title agrees
     * at all, so a title cut short or with a part ending still finds its episode.
     *
     * @param array<array-key, string> $titles The title of each episode, by its key.
     */
    public static function episodeNamed(string $fileTitle, array $titles, string $now = ''): string
    {
        if (self::fileFold($fileTitle) === '') {
            return '';
        }
        if ($now !== '' && isset($titles[$now]) && self::agrees($fileTitle, [$titles[$now]])) {
            return $now;
        }
        $whole = array_keys(array_filter($titles, static fn(string $title): bool => self::shownAgrees($fileTitle, [$title])));
        if (count($whole) === 1) {
            return (string) $whole[0];
        }
        $agreeing = array_keys(array_filter($titles, static fn(string $title): bool => self::agrees($fileTitle, [$title])));

        return count($agreeing) === 1 ? (string) $agreeing[0] : '';
    }

    /**
     * Whether a title only stands in for one not known yet: "TBA", "TBD", "TBC", or one of them spelled
     * out, "Untitled" alone, or the word for an episode with its number, as "Episode 5", "Season 2,
     * Episode 8", "Folge 12", or "S01E05". A number alone, as "1984", is a title.
     */
    public static function placeholder(string $title): bool
    {
        $title = trim($title);
        if (in_array(self::fold($title), self::ANNOUNCED, true)) {
            return true;
        }

        return preg_match('/^#?\p{Nd}+\.?$/u', $title) !== 1 && PlaceholderEpisodeName::is($title);
    }

    /** The file's title folded, without the "..." of a title cut short, so its start is compared. */
    private static function fileFold(string $fileTitle): string
    {
        return self::fold((string) preg_replace('/(?:\.\.\.|\x{2026})\s*$/u', '', $fileTitle));
    }

    /**
     * Whether each episode has a title to compare with.
     *
     * @param list<string> $titles
     */
    private static function told(array $titles): bool
    {
        return $titles !== [] && !in_array('', array_map(self::fold(...), $titles), true);
    }

    /**
     * The folded forms the file's title may take for these episodes: one title alone, or the titles
     * joined, and for a file of several parts of one episode the one title Sonarr writes for them.
     *
     * @param list<string> $titles
     * @return list<string>
     */
    private static function forms(array $titles): array
    {
        $forms = [self::fold(implode(' + ', $titles))];
        if (count($titles) > 1) {
            $bare = array_values(array_unique(array_map(static fn(string $title): string => trim((string) preg_replace(self::PARENTHESIZED_PART, '', $title)), $titles)));
            $forms[] = self::fold(implode(' + ', $bare));
        }

        return array_values(array_unique($forms));
    }

    /**
     * A title in the form two titles are compared in: in Latin letters and lower case, with "&" and
     * "+" read as "and", because a file of two episodes joins their titles with any of the three, a
     * part after "Part" as its bare number, each number without its leading zeros, as "Episode 07"
     * is "Episode 7", and nothing but its letters and digits.
     */
    private static function fold(string $title): string
    {
        $folded = str_replace(['&', '+'], ' and ', TitleNormalizer::normalize($title));
        $folded = (string) preg_replace_callback(self::PART_PATTERN, static fn(array $part): string => ' ' . (self::PART_WORDS[$part[1]] ?? $part[1]), $folded);

        $folded = (string) preg_replace('/\b0+(?=\d)/', '', $folded);

        return (string) preg_replace('/[^a-z0-9]+/', '', $folded);
    }
}

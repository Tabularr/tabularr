<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;

/**
 * The removable title span between protected filename tokens.
 *
 * The title ends before the first word {@see ReleaseNameWords} knows is not a title, such as a
 * quality name Sonarr or Radarr writes without brackets or the quality, source, or codec of a
 * scene release, so everything from that word on is kept.
 *
 * An episode is marked in every notation the scan reads an episode from, so a cut never drops the
 * number that places the file: `S01E01` and its multi-episode forms, `1x01`, `E01`, `Ep01`, and `Episode 1`, a
 * number after a spaced hyphen such as ` - 07` or the absolute numbers ` - 107` and ` - 107-108`,
 * and the air date of a daily episode, such as `2024-03-15` or `2024.03.15`. The part index of a
 * split video, such as `cd1`, `pt2`, or `Part 1`, is kept too, because two parts differ by
 * nothing else. `ShortenedNameKeepsItsEpisodeTest` has the scan's own readers judge each cut.
 */
final readonly class FileNameTitle
{
    /**
     * An episode's marker: `S01E01` and its multi-episode forms, `1x01`, a daily air date, `E01`,
     * `Ep01`, or `Episode 1`, an absolute number before ` - `, or a number after a spaced hyphen. The air date stands
     * before the number after a spaced hyphen, so a date after one is read whole. Each form is the
     * one `App\Library\Scanner\EpisodeParser` or `AbsoluteEpisodeName` reads, or wider, because a
     * wider marker only keeps more of a name.
     */
    private const string EPISODE_MARKER = '/(?<![\pL\pN])S\d+E\d+(?:E\d+)*(?![\pL\pN])'
        . '|(?<![\dx])\d{1,2}x\d{1,3}(?![\dx])'
        . '|(?<![\pL\pN])(?:19|20)\d{2}(?:-\d{2}-|\.\d{2}\.)\d{2}(?![\pL\pN])'
        . '|(?<![\pL\pN])E(?:p(?:isode)?)?\.?\s?\d{1,4}(?![\pL\pN])'
        . '|^\d+(?= - )'
        . '|(?<= - )\d+(?:-\d+)?(?![\pL\pN])/i';

    /**
     * Two or more episodes in one name, as Sonarr writes them: `S01E01E02`, `S01E01-E02`,
     * `S01E01-02`, `S01E01.S01E02`, `1x01-1x02`, `1x01-02`, or the absolute numbers `107-108`.
     */
    private const string SEVERAL_EPISODES = '/(?<![\pL\pN])S\d+E\d+(?:[-. ]?(?:S\d+)?E\d+|-\d+)+(?![\pL\pN])'
        . '|(?<![\dx])\d{1,2}x\d{1,3}(?:-(?:\d{1,2}x)?\d{1,3})+(?![\dx])'
        . '|^\d+-\d+(?= - )'
        . '|(?<= - )\d+-\d+(?![\pL\pN])/i';

    /**
     * `$kind` says what the title is the title of, so a report can name it. `$joiner` is what
     * joins the titles of the episodes of a name a template wrote for two or more episodes,
     * ` + ` for `{Episode Title}` and ` and ` for `{Episode CleanTitle}` as Sonarr joins them,
     * and empty for any other name. `$episodes` is how many episodes the name's numbers outside
     * the title count, and 0 for a name with no joiner. `$knownTitles` are the titles a rename
     * that wrote the name knows stand joined there, and none when it knows none.
     *
     * @param list<string> $knownTitles
     */
    public function __construct(
        public string $before,
        public string $title,
        public string $after,
        public int $minimum,
        public FileNameTitleKind $kind = FileNameTitleKind::Other,
        public string $joiner = '',
        public int $episodes = 0,
        public array $knownTitles = [],
    ) {}

    /**
     * The titles of the episodes the title joins, in their order, when a template wrote the name
     * for two or more episodes and the title holds two or more of them, and none otherwise. Sonarr
     * writes the title of two episodes once when the two have one title, so a name of two episodes
     * can hold one title. A title of its own can hold the joiner too, as `Pride and Prejudice`
     * does, and the name then holds more pieces than episodes and cannot say where one title ends,
     * so it gives none and the joined titles are cut at their end as one title is, unless the
     * rename that wrote the name knows its titles.
     *
     * @return list<string>
     */
    public function episodeTitles(): array
    {
        if ($this->knownTitles !== []) {
            return $this->knownTitles;
        }
        if ($this->joiner === '') {
            return [];
        }
        $titles = explode($this->joiner, $this->title);

        return count($titles) >= 2 && count($titles) <= $this->episodes ? $titles : [];
    }

    /**
     * The title span of a name a rename wrote with the joined titles of its episodes, which the
     * rename knows, wherever they stand in the stem and whatever template wrote it, or null when
     * the stem does not hold them joined.
     */
    public static function aroundTitles(string $name, EpisodeTitles $known, ?string $compoundExtension = null): ?self
    {
        $extension = $compoundExtension ?? pathinfo($name, PATHINFO_EXTENSION);
        $stem = $extension === '' ? $name : substr($name, 0, -strlen($extension) - 1);
        $found = $known->joinedIn($stem);
        if ($found === null) {
            return null;
        }
        $title = implode($found['joiner'], $found['titles']);

        return new self(
            substr($name, 0, $found['offset']),
            $title,
            substr($name, $found['offset'] + strlen($title)),
            SettingsRegistry::FILE_NAME_EPISODE_MIN_TITLE,
            FileNameTitleKind::Episode,
            $found['joiner'],
            count($found['titles']),
            $found['titles'],
        );
    }

    /** A configured title token takes precedence over the protected token scan. */
    public static function fromName(string $name, string $format, ?string $compoundExtension = null): self
    {
        $extension = $compoundExtension ?? pathinfo($name, PATHINFO_EXTENSION);
        $stem = $extension === '' ? $name : substr($name, 0, -strlen($extension) - 1);
        $episode = preg_match(self::EPISODE_MARKER, $stem) === 1;
        // A scene movie joins its year with dots, as in `Movie.Title.2019.1080p.BluRay`.
        $movie = preg_match('/\(\d{4}\)|(?<=[._])(?:19|20)\d{2}(?=[._]|$)/', $stem) === 1;
        $minimum = $episode ? SettingsRegistry::FILE_NAME_EPISODE_MIN_TITLE : ($movie ? SettingsRegistry::FILE_NAME_MOVIE_MIN_TITLE : 1);
        $kind = $episode ? FileNameTitleKind::Episode : ($movie ? FileNameTitleKind::Movie : FileNameTitleKind::Other);
        $configured = self::fromFormat($stem, $format);
        if ($configured !== null) {
            [$start, $length, $episode, $clean] = $configured;
            // The episode numbers are read outside the title token, because a title such as
            // `1-800-Collect` can look like a range of episodes.
            $episodes = $episode ? max(self::episodesIn(substr($stem, 0, $start)), self::episodesIn(substr($stem, $start + $length))) : 0;
            [$start, $length] = self::titleSpan($stem, $start, $start + $length);
            $joiner = $episodes >= 2 ? ($clean ? ' and ' : ' + ') : '';
            return self::span(
                $name,
                $start,
                $length,
                $episode ? SettingsRegistry::FILE_NAME_EPISODE_MIN_TITLE : SettingsRegistry::FILE_NAME_MOVIE_MIN_TITLE,
                $episode ? FileNameTitleKind::Episode : FileNameTitleKind::Movie,
                $joiner,
                $joiner === '' ? 0 : $episodes,
            );
        }

        $start = 0;
        if ($episode && preg_match(self::EPISODE_MARKER, $stem, $marker, PREG_OFFSET_CAPTURE) === 1) {
            $start = $marker[0][1] + strlen($marker[0][0]);
        }
        [$start, $length] = self::titleSpan($stem, $start, strlen($stem));

        return self::span($name, $start, $length, $minimum, $kind);
    }

    /**
     * How many episodes the most numerous {@see SEVERAL_EPISODES} numbering in the text counts, or
     * 0 when it holds none. A range such as `S01E01-E03` or `107-109` counts every episode from its
     * first to its last, and a list such as `S01E01E02E03` each one it names.
     */
    private static function episodesIn(string $text): int
    {
        if (preg_match_all(self::SEVERAL_EPISODES, $text, $matches) < 1) {
            return 0;
        }
        $most = 0;
        foreach ($matches[0] as $numbering) {
            preg_match_all('/\d+/', (string) preg_replace('/S\d+|\d+x/i', '', $numbering), $numbers);
            $listed = array_map('intval', $numbers[0]);
            if (count($listed) < 2) {
                continue;
            }
            $span = $listed[count($listed) - 1] - $listed[0] + 1;
            $most = max($most, count($listed), $span > 0 && $span <= 100 ? $span : 0);
        }

        return $most;
    }

    /** Finds a separate title before the first year or episode marker and the primary title. */
    public static function beforeIdentity(string $name, self $primary): ?self
    {
        if (preg_match('/\(\d{4}\)|' . substr(self::EPISODE_MARKER, 1, -2) . '/i', $name, $marker, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        $end = min($marker[0][1], strlen($primary->before));
        [$start, $length] = self::titleSpan($name, 0, $end);
        $span = self::span($name, $start, $length, SettingsRegistry::FILE_NAME_SERIES_MIN_TITLE, FileNameTitleKind::Show);

        return $span->title === '' ? null : $span;
    }

    /**
     * Selects the largest unprotected span inside the allowed title region. Brackets, braces,
     * the year, episode markers and a release group after a space or a closing tag are protected,
     * and the region ends before the first word {@see ReleaseNameWords} knows is not a title.
     * @return array{int, int}
     */
    private static function titleSpan(string $stem, int $start, int $end): array
    {
        preg_match_all('/\[[^\]]*\]|\{[^{}]*\}|\(\d+\)|' . substr(self::EPISODE_MARKER, 1, -2) . '|' . self::partIndex() . '|(?: |(?<=[\]}]))-[^\s\[\]{}]+/i', $stem, $matches, PREG_OFFSET_CAPTURE);
        $tokens = [];
        foreach ($matches[0] as [$token, $offset]) {
            $tokens[] = [$offset, strlen($token)];
        }
        $tokens = [...$tokens, ...ReleaseNameWords::keptSpans($stem, $start)];
        usort($tokens, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        $bestStart = $start;
        $bestLength = 0;
        foreach ($tokens as [$offset, $length]) {
            if ($offset + $length <= $start) {
                continue;
            }
            if ($offset >= $end) {
                break;
            }
            if ($offset - $start > $bestLength) {
                $bestStart = $start;
                $bestLength = $offset - $start;
            }
            $start = max($start, $offset + $length);
        }
        if ($end - $start > $bestLength) {
            $bestStart = $start;
            $bestLength = $end - $start;
        }

        return [$bestStart, $bestLength];
    }

    /**
     * The part index of a split video, as one of the part words {@see MediaKind::partTokens()} lists,
     * then one digit from 1 to 9 or a letter from a to h, standing as a word of its own.
     */
    private static function partIndex(): string
    {
        return '(?<![\pL\pN])(?:' . implode('|', MediaKind::Movie->partTokens()) . ')[ ._]*0?[1-9a-h](?![\pL\pN])';
    }

    /**
     * Matches the configured episode or movie title token against the stem. A decorated token
     * such as `{-Release Group}` and the separator before it are optional, because Sonarr and
     * Radarr drop both when the token is empty. The answer is where the title starts, its length,
     * whether it is an episode's title, and whether the token is a clean title.
     * @return array{int, int, bool, bool}|null
     */
    private static function fromFormat(string $stem, string $format): ?array
    {
        if ($format === '') {
            return null;
        }
        preg_match_all('/\{([^{}]+)\}|([^{}]+)/', $format, $tokens, PREG_SET_ORDER);
        $pattern = '';
        $found = false;
        $episode = false;
        $clean = false;
        $optional = false;
        foreach ($tokens as $index => $token) {
            $name = $token[1] ?? '';
            if ($name === '') {
                $literal = $token[2] ?? '';
                $optional = preg_match('/^[\s._-]+$/', $literal) === 1
                    && preg_match('/^[^\pL\pN]|[^\pL\pN]$/u', $tokens[$index + 1][1] ?? '') === 1;
                $pattern .= ($optional ? '(?:' : '') . preg_quote($literal, '~');
                continue;
            }
            $title = preg_match('/^(Episode|Movie) (Clean)?(?:Original)?Title(?:The)?(?:[: ._-]|$)/i', $name, $kind) === 1;
            $pattern .= ($title && !$found ? '(?<title>.*)' : '.*?') . ($optional ? ')?' : '');
            $optional = false;
            if ($title && !$found) {
                $episode = strcasecmp($kind[1], 'Episode') === 0;
                $clean = ($kind[2] ?? '') !== '';
                $found = true;
            }
        }
        if (!$found || preg_match('~^' . $pattern . '$~u', $stem, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        return [$match['title'][1], strlen($match['title'][0]), $episode, $clean];
    }

    /** Separators surrounding the title stay outside its removable span. */
    private static function span(string $name, int $start, int $length, int $minimum, FileNameTitleKind $kind, string $joiner = '', int $episodes = 0): self
    {
        $raw = substr($name, $start, $length);
        $leading = strlen($raw) - strlen(ltrim($raw, ' ._-'));
        $title = rtrim(substr($raw, $leading), ' _-');

        return new self(substr($name, 0, $start + $leading), $title, substr($name, $start + $leading + strlen($title)), $minimum, $kind, $joiner, $episodes);
    }
}

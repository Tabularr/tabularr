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

    /** `$kind` says what the title is the title of, so a report can name it. */
    public function __construct(
        public string $before,
        public string $title,
        public string $after,
        public int $minimum,
        public FileNameTitleKind $kind = FileNameTitleKind::Other,
    ) {}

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
            [$start, $length, $episode] = $configured;
            [$start, $length] = self::titleSpan($stem, $start, $start + $length);
            return self::span(
                $name,
                $start,
                $length,
                $episode ? SettingsRegistry::FILE_NAME_EPISODE_MIN_TITLE : SettingsRegistry::FILE_NAME_MOVIE_MIN_TITLE,
                $episode ? FileNameTitleKind::Episode : FileNameTitleKind::Movie,
            );
        }

        $start = 0;
        if ($episode && preg_match(self::EPISODE_MARKER, $stem, $marker, PREG_OFFSET_CAPTURE) === 1) {
            $start = $marker[0][1] + strlen($marker[0][0]);
        }
        [$start, $length] = self::titleSpan($stem, $start, strlen($stem));

        return self::span($name, $start, $length, $minimum, $kind);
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
     * Radarr drop both when the token is empty.
     * @return array{int, int, bool}|null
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
            $title = preg_match('/^(Episode|Movie) (?:Clean)?(?:Original)?Title(?:The)?(?:[: ._-]|$)/i', $name, $kind) === 1;
            $pattern .= ($title && !$found ? '(?<title>.*)' : '.*?') . ($optional ? ')?' : '');
            $optional = false;
            if ($title && !$found) {
                $episode = strcasecmp($kind[1], 'Episode') === 0;
                $found = true;
            }
        }
        if (!$found || preg_match('~^' . $pattern . '$~u', $stem, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        return [$match['title'][1], strlen($match['title'][0]), $episode];
    }

    /** Separators surrounding the title stay outside its removable span. */
    private static function span(string $name, int $start, int $length, int $minimum, FileNameTitleKind $kind): self
    {
        $raw = substr($name, $start, $length);
        $leading = strlen($raw) - strlen(ltrim($raw, ' ._-'));
        $title = rtrim(substr($raw, $leading), ' _-');

        return new self(substr($name, 0, $start + $leading), $title, substr($name, $start + $leading + strlen($title)), $minimum, $kind);
    }
}

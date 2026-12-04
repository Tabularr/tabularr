<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

/**
 * Finds the episodes a file name names, in the strongest notation it uses.
 *
 * `S01E04` and `Season 1 Episode 4` come first, then `1x04`, then `ep 5` or `E07`, then a
 * lone number such as the `07` of `HL_07_forced`. Only the strongest notation present is
 * returned, so the `720p` beside an `S01E04` is never read. Every episode a name names is
 * returned, and the caller decides that two of them are ambiguous.
 *
 * A lone number counts only when it is the one number left once years, resolutions, codecs
 * and channel layouts such as `5.1` are set aside, because any other reading guesses.
 */
final class EpisodeEvidenceParser
{
    /** The most episodes one range such as `S01E01-E24` may expand to before it is refused. */
    private const int MAX_RANGE = 30;

    private const string SEASON_EPISODE = '/(?<![a-z0-9])s(\d{1,4})[ ._-]?e(\d{1,4})((?:-?e\d{1,4}(?!\d)|-\d{1,4}(?![a-z0-9]))*)(?!\d)/i';
    private const string SEASON_EPISODE_WORDS = '/(?<![a-z0-9])season[ ._-]?(\d{1,2})[ ._-]*episode[ ._-]?(\d{1,3})(?!\d)/i';
    private const string CROSS = '/(?<![\dx])(\d{1,2})x(\d{1,3})(?![\dx])/i';
    private const string EPISODE_WORD = '/(?<![a-z0-9])(?:episode|ep|e)[ ._-]?(\d{1,3})(?!\d)/i';
    private const string CHANNEL_LAYOUT = '/(?<![\d.])\d\.\d(?![\d.])/';
    private const string BARE_NUMBER = '/(?<![a-z0-9])(\d{1,3})(?![a-z0-9])/i';

    /** @return list<EpisodeReference> */
    public function parse(string $fileName): array
    {
        $name = self::withoutExtension($fileName);

        $found = $this->seasonEpisode($name);
        if ($found !== []) {
            return $found;
        }

        $found = $this->simple(self::CROSS, $name, EpisodeNotation::CrossNotation, seasonGroup: 1, episodeGroup: 2);
        if ($found !== []) {
            return $found;
        }

        $found = $this->simple(self::EPISODE_WORD, $name, EpisodeNotation::EpisodeWord, seasonGroup: null, episodeGroup: 1);
        if ($found !== []) {
            return $found;
        }

        return $this->bareNumber($name);
    }

    /** @return list<EpisodeReference> */
    private function seasonEpisode(string $name): array
    {
        $references = [];
        if (preg_match_all(self::SEASON_EPISODE, $name, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $match) {
                foreach (self::chain((int) $match[2], $match[3]) as $episode) {
                    $references[] = new EpisodeReference(EpisodeNotation::SeasonEpisode, (int) $match[1], $episode, $match[0]);
                }
            }
        }

        if (preg_match_all(self::SEASON_EPISODE_WORDS, $name, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $match) {
                $references[] = new EpisodeReference(EpisodeNotation::SeasonEpisode, (int) $match[1], (int) $match[2], $match[0]);
            }
        }

        return $references;
    }

    /**
     * The episodes of an `SxxEyy` token: `E07` adds one and `-E09` or `-09` runs a range.
     *
     * @return list<int>
     */
    private static function chain(int $first, string $rest): array
    {
        $episodes = [$first];
        if ($rest === '' || preg_match_all('/(-?)e?(\d{1,4})/i', $rest, $links, PREG_SET_ORDER) === 0) {
            return $episodes;
        }

        foreach ($links as $link) {
            $previous = (int) end($episodes);
            $next = (int) $link[2];
            if ($link[1] === '-' && $next > $previous && $next - $previous < self::MAX_RANGE) {
                array_push($episodes, ...range($previous + 1, $next));
                continue;
            }
            $episodes[] = $next;
        }

        return array_values(array_unique($episodes));
    }

    /** @return list<EpisodeReference> */
    private function simple(string $pattern, string $name, EpisodeNotation $notation, ?int $seasonGroup, int $episodeGroup): array
    {
        if (preg_match_all($pattern, $name, $matches, PREG_SET_ORDER) === 0) {
            return [];
        }

        $references = [];
        foreach ($matches as $match) {
            $season = $seasonGroup === null ? null : (int) $match[$seasonGroup];
            $references[] = new EpisodeReference($notation, $season, (int) $match[$episodeGroup], $match[0]);
        }

        return $references;
    }

    /** @return list<EpisodeReference> */
    private function bareNumber(string $name): array
    {
        $cleaned = (string) preg_replace(self::CHANNEL_LAYOUT, ' ', $name);
        if (preg_match_all(self::BARE_NUMBER, $cleaned, $matches, PREG_SET_ORDER) === 0) {
            return [];
        }

        $values = array_unique(array_map(static fn(array $match): int => (int) $match[1], $matches));
        if (count($values) !== 1) {
            return [];
        }

        return [new EpisodeReference(EpisodeNotation::BareNumber, null, (int) $matches[0][1], $matches[0][1])];
    }

    private static function withoutExtension(string $fileName): string
    {
        $extension = pathinfo($fileName, PATHINFO_EXTENSION);
        if ($extension === '' || preg_match('/^[a-z0-9]{2,4}$/i', $extension) !== 1 || ctype_digit($extension)) {
            return $fileName;
        }

        return substr($fileName, 0, -strlen($extension) - 1);
    }
}

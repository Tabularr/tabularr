<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Config\SettingsRegistry;

/**
 * Parses a raw top-search string into structured search intent.
 *
 * Turns free text like "lionheart 1980" or "tom & jerry" into AND-combined text
 * tokens plus optional structured clauses: a release year pulled out of a bare
 * 4-digit token, and narrow id operators (imdb:/tvdb:/tmdb:) in the style of
 * Sonarr/Radarr. Parsing lives entirely in the backend so the UI keeps showing
 * the user's original, unmodified query string. It is a stateless utility with no
 * dependencies.
 */
final class SearchQueryParser
{
    /**
     * Connector words, dropped only when they sit between two content words, so
     * "Tom and Jerry" becomes tom and jerry. A leading or trailing occurrence is kept
     * literally, so "and then" is not reduced to "then".
     */
    private const array STOPWORDS = ['and', 'the', 'a', 'an', 'of'];

    /** Characters trimmed from the edges of each token (internal ones kept). */
    private const string EDGE_PUNCTUATION = " \t\n\r\0\x0B.,;:!?\"'()[]{}-";

    /**
     * Parse a raw query string into a {@see ParsedSearchQuery}.
     */
    public function parse(string $raw): ParsedSearchQuery
    {
        $ids = ['imdb' => null, 'tvdb' => null, 'tmdb' => null];

        // Ampersands act as the word "and"; commas are hard separators. Both are
        // normalized to whitespace-delimited tokens so the interior-stopword
        // logic treats them uniformly.
        $normalized = str_replace(['&', ','], [' and ', ' '], $raw);
        $rawTokens = preg_split('/\s+/', trim($normalized)) ?: [];

        $tokens = [];
        foreach ($rawTokens as $token) {
            if ($token === '') {
                continue;
            }
            $operator = $this->matchIdOperator($token);
            if ($operator !== null) {
                [$kind, $value] = $operator;
                if ($value !== '') {
                    $ids[$kind] = $value;
                }
                continue;
            }
            $trimmed = trim($token, self::EDGE_PUNCTUATION);
            if ($trimmed !== '') {
                $tokens[] = $trimmed;
            }
        }

        $tokens = $this->dropInteriorStopwords($tokens);
        [$terms, $year] = $this->extractYear($tokens);

        return new ParsedSearchQuery(
            self::distinctWords($terms),
            $year,
            $ids['imdb'],
            $ids['tvdb'],
            $ids['tmdb'],
        );
    }

    /**
     * The words a name is tested for: each once, whatever its letter case, and no more than
     * {@see SettingsRegistry::SEARCH_QUERY_WORDS}, so a long paste costs what that many words cost.
     *
     * @param list<string> $terms
     * @return list<string>
     */
    private static function distinctWords(array $terms): array
    {
        $distinct = [];
        foreach ($terms as $term) {
            // A name that is not UTF-8 is told apart by its bytes, which mb_strtolower() would replace.
            $distinct[mb_check_encoding($term, 'UTF-8') ? mb_strtolower($term) : strtolower($term)] ??= $term;
        }

        return array_slice(array_values($distinct), 0, SettingsRegistry::SEARCH_QUERY_WORDS);
    }

    /**
     * Detect an id operator token (imdb:tt123 / tvdb:456 / tmdb:789) and return
     * its normalized value, or null when the token is not an operator.
     *
     * @return array{0: 'imdb'|'tvdb'|'tmdb', 1: string}|null
     */
    private function matchIdOperator(string $token): ?array
    {
        if (preg_match('/^(imdb|tvdb|tmdb):(.+)$/i', $token, $matches) !== 1) {
            return null;
        }

        $kind = strtolower($matches[1]);
        if ($kind === 'imdb') {
            // IMDb ids are "tt" + digits; accept the value with or without the
            // prefix and strip anything else so it is safe to inline later.
            $digits = preg_replace('/\D/', '', $matches[2]) ?? '';
            /** @var array{0: 'imdb', 1: string} */
            return ['imdb', $digits === '' ? '' : 'tt' . $digits];
        }

        $digits = preg_replace('/\D/', '', $matches[2]) ?? '';
        /** @var array{0: 'tvdb'|'tmdb', 1: string} */
        return [$kind, $digits];
    }

    /**
     * Drops a stopword flanked by non-stopword tokens on both sides. A leading or trailing
     * stopword is kept, so a title starting with one, such as "And Then There Were None",
     * still matches.
     *
     * @param list<string> $tokens
     * @return list<string>
     */
    private function dropInteriorStopwords(array $tokens): array
    {
        $isStopword = [];
        foreach ($tokens as $i => $token) {
            $isStopword[$i] = in_array(strtolower($token), self::STOPWORDS, true);
        }
        $count = count($tokens);

        $kept = [];
        foreach ($tokens as $i => $token) {
            if (!$isStopword[$i]) {
                $kept[] = $token;
                continue;
            }

            $contentBefore = false;
            for ($j = 0; $j < $i; $j++) {
                if (!$isStopword[$j]) {
                    $contentBefore = true;
                    break;
                }
            }
            $contentAfter = false;
            for ($k = $i + 1; $k < $count; $k++) {
                if (!$isStopword[$k]) {
                    $contentAfter = true;
                    break;
                }
            }

            if ($contentBefore && $contentAfter) {
                continue; // An interior connector is dropped.
            }
            $kept[] = $token;
        }

        return $kept;
    }

    /**
     * Pulls a bare 4-digit year in the 19xx or 20xx range out of the tokens into its own
     * clause, and only when other text tokens remain, so searching "1999" alone still does
     * a text search rather than an empty one.
     *
     * @param list<string> $tokens
     * @return array{0: list<string>, 1: int|null}
     */
    private function extractYear(array $tokens): array
    {
        $yearIndex = null;
        foreach ($tokens as $i => $token) {
            if (preg_match('/^(?:19|20)\d{2}$/', $token) === 1) {
                $yearIndex = $i;
                break;
            }
        }
        if ($yearIndex === null) {
            return [$tokens, null];
        }

        $others = array_values(array_filter(
            $tokens,
            static fn(int $i): bool => $i !== $yearIndex,
            ARRAY_FILTER_USE_KEY,
        ));
        if ($others === []) {
            return [$tokens, null]; // year-only query stays a text search
        }

        return [$others, (int) $tokens[$yearIndex]];
    }
}

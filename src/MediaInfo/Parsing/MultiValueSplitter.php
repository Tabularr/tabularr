<?php

declare(strict_types=1);

namespace App\MediaInfo\Parsing;

/**
 * Splits a joined multi-value tag, such as people, genres or ISRCs, into its parts.
 *
 * It is format-agnostic by construction. Every tag dialect the app reads, being ID3v2.3 and
 * v2.4, APEv2, Vorbis comments, MP4 and iTunes atoms, and WMA, arrives here already
 * flattened into one string by mediainfo, so this class is the single place tag delimiters
 * are decided; see docs/METADATA_SOURCES.md "Music tags". The separator set is the union of
 * what those dialects use rather than a per-format table:
 *
 *   - `NUL`, the native multi-value separator of ID3v2.4, APEv2 and WMA. mediainfo re-joins
 *     these with ` / `, and a raw NUL that slips through is unambiguous, because no text tag
 *     legitimately contains one.
 *   - `\\`, Mp3tag's multi-value separator, which is how it renders ID3 multi-values as one
 *     string.
 *   - ` \ `, a lone backslash with surrounding spaces, as in `Joe Hisaishi \ Arr. Toshio
 *     Mashima`. A bare `\` is not a separator, because that is how a corrupted ISRC such as
 *     `<c\`40400026` and any Windows path fragment spell themselves.
 *   - `//` and ` / `, the MusicBrainz join phrase, which is a slash with surrounding spaces.
 *   - ` | `, a pipe with surrounding spaces, the Jellyfin, Emby and Kodi convention.
 *   - `;`, bare, since a semicolon is never part of a name.
 *
 * A bare `/`, `|` or `\` is never a separator, so `AC/DC`, `M|A|R|R|S` and `Qverktett:||`
 * each survive as one value. Measured across the `mediainfo_music_tags` table of a large library: 537 of
 * the 540 rows carrying a pipe spell it ` | `, and the three that do not are artist names
 * rather than lists. A comma is not a separator either, because 148,000 `performer_sort` rows
 * are `Surname, Forename`, which splitting on `,` would shred.
 *
 * Stateless and pure, with no dependencies, so callers `new` it freely or reuse the static
 * helpers. The people router and the genre routing both build on this.
 */
final class MultiValueSplitter
{
    /**
     * The separator alternation, consuming any surrounding whitespace so the returned parts
     * are clean. Written as a nowdoc under `/x` so each alternative can carry its own note and
     * no PHP-level backslash doubling obscures the pattern.
     *
     * Order matters: the doubled forms `\\` and `//` precede their single-character
     * counterparts, or the single form matches first and leaves a stray delimiter behind.
     */
    private const string SEPARATOR_PATTERN = <<<'REGEX'
        ~
            \s* \x00   \s*    # ID3v2.4 / APEv2 / WMA native multi-value separator
          | \s* \\{2}  \s*    # Mp3tag's multi-value separator
          | \s+ \\     \s+    # spaced lone backslash; a bare \ is not a separator
          | \s* //     \s*    # MusicBrainz double slash
          | \s+ /      \s+    # MusicBrainz join phrase; a bare / keeps AC/DC whole
          | \s+ \|     \s+    # Jellyfin/Emby/Kodi pipe; a bare | keeps M|A|R|R|S whole
          | \s* ;      \s*    # semicolon, never part of a name
        ~xu
        REGEX;

    /**
     * Splits into trimmed, non-empty parts. `AC/DC` gives `['AC/DC']`, and an empty or
     * whitespace string gives `[]`.
     *
     * @return list<string>
     */
    public static function split(string $value): array
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return [];
        }

        $parts = preg_split(self::SEPARATOR_PATTERN, $trimmed);
        if ($parts === false) {
            return [$trimmed];
        }

        $out = [];
        foreach ($parts as $part) {
            $clean = trim($part);
            if ($clean !== '') {
                $out[] = $clean;
            }
        }

        return $out;
    }

    /**
     * Splits, then peels a trailing annotation in parentheses off each value into a separate
     * credit detail, so `"Marion Raven (percussion)"` gives `['Marion Raven', 'percussion']`.
     * A value with no parenthetical keeps a null detail, and a bare name is returned
     * unchanged. The name identifies the person and the detail is the instrument or role.
     *
     * @return list<array{name: string, credit_detail: string|null}>
     */
    public static function splitWithCredits(string $value): array
    {
        $out = [];
        foreach (self::split($value) as $part) {
            if (preg_match('~^(.*?)\s*\(([^()]*)\)\s*$~u', $part, $matches) === 1) {
                $name = trim($matches[1]);
                $detail = trim($matches[2]);
                // A leading parenthetical would leave an empty name, so the raw part is kept.
                if ($name !== '') {
                    $out[] = ['name' => $name, 'credit_detail' => $detail === '' ? null : $detail];
                    continue;
                }
            }
            $out[] = ['name' => $part, 'credit_detail' => null];
        }

        return $out;
    }
}

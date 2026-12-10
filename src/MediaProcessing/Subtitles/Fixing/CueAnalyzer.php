<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

/**
 * Derives a cue's classification flags and metrics from its text and timing.
 *
 * Every method here is a pure function: it reads only its arguments and returns a value.
 * These heuristics are the core of SubFixer, and keeping them here makes them callable,
 * and therefore testable, without running the entire plugin pipeline over a real file.
 *
 * The class holds no state and has no constructor dependencies, so it is safe to share.
 * `SubFixerOptions` is per-run, so the methods that need a tuning knob take it as an
 * argument rather than latching it, the same rule that keeps {@see SubFixerRunner} reusable
 * across runs.
 *
 * It does not own the derived state. `SrtLine` assigns its own properties from these return
 * values, so nothing outside the line can write its derived fields. Do not add a method
 * that mutates an SrtLine.
 */
class CueAnalyzer
{
    /**
     * True when the whole cue is a bracketed or parenthesised aside, ignoring any wrapping
     * ASS `{...}` or HTML `<...>` tags.
     *
     * @param string $text
     * @return bool
     */
    public function containsSdhOrParenthesis(string $text): bool
    {
        return (bool) preg_match('/^((\{.+?})|(<.+?>)|\h)*\(.+?\)((<.+?>)|\h)*$/m', $text)
            || (bool) preg_match('/^((\{.+?})|(<.+?>)|\h)*\[.+?\]((<.+?>)|\h)*$/m', $text);
    }

    /**
     * @param string $textCleanKeepSymbols
     * @return bool
     */
    public function isSdh(string $textCleanKeepSymbols): bool
    {
        return (bool) preg_match('/\A\s*\[.+\]\s*\Z/sm', $textCleanKeepSymbols);
    }

    /**
     * @param string $textCleanKeepSymbols
     * @return bool
     */
    public function isParenthesis(string $textCleanKeepSymbols): bool
    {
        return (bool) preg_match('/\A\s*\(.+\)\s*\Z/sm', $textCleanKeepSymbols);
    }

    /**
     * @param string $text
     * @return bool
     */
    public function isSentenceEnd(string $text): bool
    {
        return (bool) preg_match('/((?<!\.)\.|\?|\!)\Z/m', $text);
    }

    /**
     * @param string $text
     * @return bool
     */
    public function isAn8(string $text): bool
    {
        return str_starts_with($text, "{\an8}");
    }

    /**
     * A translator's note marker: `(note:`, `[TN:`, `(idiom:` and friends.
     *
     * @param string $text
     * @return bool
     */
    public function hasNote(string $text): bool
    {
        return (bool) preg_match('/(\(|\[)\s*(idiom|note|t(\\\\|\/)?n)\s*\:/uim', $text);
    }

    /**
     * @param string $text
     * @return bool
     */
    public function isLyric(string $text): bool
    {
        return (bool) preg_match('/[♫♪♬].+[♫♪♬]/sum', $text);
    }

    /**
     * True when every line of the cue is a sound in brackets or parentheses, a dash before it
     * allowed, as "- [Clang]" over "- [Dog whimpers]", which {@see isSdh()} does not read as one
     * aside because the cue does not start with a bracket.
     */
    public function isSoundOnEveryLine(string $textCleanKeepSymbols): bool
    {
        $lines = array_filter(array_map('trim', explode("\n", $textCleanKeepSymbols)), static fn(string $line): bool => $line !== '');

        return $lines !== [] && array_all($lines, static fn(string $line): bool => preg_match('/\A-?\s*(?:\[[^\]]*\]|\([^)]*\))\z/u', $line) === 1);
    }

    /**
     * True when the cue holds a music note, which a subtitle writes alone for music and around or
     * before the lines of a song, also when a song line runs on into the next cue unclosed.
     * {@see isLyric()} asks for a note on each side and so misses those.
     */
    public function isSongLine(string $text): bool
    {
        return preg_match('/[\x{2669}-\x{266C}]/u', $text) === 1;
    }

    /**
     * A dash that sits inside brackets is punctuation, not a dialog marker, so it
     * disqualifies the line even if a dialog dash was matched first.
     *
     * @param string $text
     * @param SubFixerOptions $options
     * @return bool
     */
    public function isDashDialog(string $text, SubFixerOptions $options): bool
    {
        // A dash with no space after it marks a speaker too, as a streaming service writes
        // -Yeah., but only where it opens a row, because inside a row it joins two words.
        if (!preg_match('/(?:^| )' . $options->DASH_DIALOG_STYLE . '/m', $text)
            && !preg_match('/^(?:\{[^}]*\}|<[^>]+>)*-(?=[^\s\-\d])/mu', $text)) {
            return false;
        }

        return !preg_match('/[\[(].*?-.*?[)\]]/m', $text);
    }

    /**
     * True when the second display row is disproportionately shorter than the first.
     *
     * @param int $breaksCount
     * @param string $textClean
     * @param SubFixerOptions $options
     * @return bool
     */
    public function isTopHeavy(int $breaksCount, string $textClean, SubFixerOptions $options): bool
    {
        if ($breaksCount <= 1) {
            return false;
        }
        $breaks = explode("\n", $textClean);
        if (!isset($breaks[0], $breaks[1]) || $breaks[0] === '' || $breaks[1] === '') {
            return false;
        }
        $ratio = number_format((float) (mb_strlen($breaks[1]) / mb_strlen($breaks[0])), 2, '.', '');

        return $ratio < $options->MIN_RATIO_TOP_HEAVY;
    }

    /**
     * Shortest display row over longest. Falls back to 1.0, perfectly balanced, when there
     * is no longest row to divide by. The caller reports that case.
     *
     * @param int $shortestBreak
     * @param int $longestBreak
     * @return float
     */
    public function breakRatio(int $shortestBreak, int $longestBreak): float
    {
        if ($longestBreak === 0) {
            return 1.0;
        }

        return (float) number_format(($shortestBreak / $longestBreak), 2, '.', '');
    }

    /**
     * Reading speed. The caller must guarantee a positive duration. A zero or negative one
     * is a data error the caller reports, not something this method corrects.
     *
     * @param int $charCount
     * @param int $duration
     * @return float
     */
    public function charPerSec(int $charCount, int $duration): float
    {
        return (float) number_format($charCount / $duration * 1000, 2, '.', '');
    }

    /**
     * How long the cue would ideally stay up, floored at the configured minimum.
     * Lyric-ish cues get extra padding so overlapping music stays readable.
     *
     * @param int $charCount
     * @param bool $needsLyricPadding
     * @param SubFixerOptions $options
     * @return int
     */
    public function idealDuration(int $charCount, bool $needsLyricPadding, SubFixerOptions $options): int
    {
        if ($needsLyricPadding) {
            $idealDuration = (int) ($charCount / $options->TARGET_CHAR_PER_SEC * 1000) + $options->LYRICS_DURATION_PADDING;
        } else {
            $idealDuration = (int) ($charCount / $options->TARGET_CHAR_PER_SEC * 1000);
        }
        if ($idealDuration < $options->MINIMUM_DURATION) {
            $idealDuration = $options->MINIMUM_DURATION;
        }

        return $idealDuration;
    }
}

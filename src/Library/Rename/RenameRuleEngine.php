<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\InvalidUtf8;
use App\Core\Utils\NameMark;
use App\Core\Utils\TitleCase;
use App\Library\Release\MediaTokenSpellings;

/**
 * The authoritative filename transformer for the bulk-rename modal.
 *
 * It is the single source of truth for how a {@see RenameRules} set turns an original filename
 * into a new one. The front-end preview engine in `web/assets/js/app/rename-rules.js` mirrors
 * this logic so the user's live preview matches the server outcome, and the server recomputes
 * here from the submitted rules rather than trusting a client-computed name.
 *
 * The order of operations stays in step with the JavaScript mirror:
 *
 *   1. Split the extension off, unless includeExtension is set, and operate on the stem.
 *   2. Remove removeCount characters starting at the 1-indexed removePosition. From the
 *      end, position 1 is the last character and the count runs left from it.
 *   3. Replace `find` with `replaceWith` as matchMode says. Literal and regex replace all,
 *      the first or the last match, as occurrence says. A wildcard matches the whole stem.
 *   4. Insert `insertText` at `insertPos`, counted from the start or the end.
 *   5. Apply `prefix` and `suffix`.
 *   6. Clean up, replacing problematic path characters, then removing empty brackets, then
 *      collapsing whitespace runs, then trimming the ends.
 *   7. Remove diacritics, then replace Unicode symbols.
 *   8. Transform case, keeping it or making it lower, upper, title or sentence case. Title
 *      and sentence case keep the media tokens in {@see MediaTokenSpellings}.
 *   9. Pad each standalone number shorter than padNumbersWidth with leading zeros.
 *  10. Insert the sequential number as a prefix, a suffix or at a position counted from
 *      the start or the end.
 *  11. Re-attach the extension, then transform the final trailing extension, keeping it or
 *      making it lowercase or replacing it.
 *
 * Every position counts Unicode characters through the `mb_*` functions, and a position
 * past either end of the name clamps to that end.
 */
final class RenameRuleEngine
{
    /** The Windows-invalid filename characters, plus the slash and NUL that Linux also refuses. */
    private const string PROBLEMATIC_PATH_CHARS_PATTERN = '/[<>:"\/\\\\|?*\x00-\x1F\x7F]+/u';
    /** A word for title and sentence case: letters, marks and digits, with inner apostrophes. */
    private const string CASE_WORD_PATTERN = "/[\p{L}\p{N}][\p{L}\p{M}\p{N}]*(?:['’][\p{L}\p{M}\p{N}]+)*/u";
    /** The text before a word that starts a phrase, where a small word takes a capital. */
    private const string PHRASE_START_PATTERN = '/(?: - |[(\[]) *$/';
    /** Words title case keeps lowercase unless they start the name or a phrase. */
    private const array SMALL_WORDS = TitleCase::SMALL_WORDS;
    /** Known spellings that are also ordinary title words, as in `Mad Max`, which the word rules case instead. */
    private const array ORDINARY_WORDS = ['abs', 'bet', 'fox', 'max'];
    /** A run of digits with a space, a hyphen, an underscore, a bracket or a name edge on both sides. */
    private const string STANDALONE_NUMBER_PATTERN = '/(?<![^ \-_()\[\]{}])[0-9]+(?![^ \-_()\[\]{}])/';
    /** The digit runs and the runs between them that the natural sort compares one by one. */
    private const string NATURAL_RUN_PATTERN = '/[0-9]+|[^0-9]+/u';

    /**
     * Computes the new filename for a single file with the number index $index.
     *
     * $index is 0-based and drives the numbering, where the number is start plus index times
     * increment. {@see numberIndexes()} gives each file of a batch its index.
     *
     * A byte of the name that is not UTF-8 counts as one character and keeps its value.
     */
    public function computeName(string $filename, RenameRules $rules, int $index): string
    {
        [$stem, $extension] = $this->splitExtension(InvalidUtf8::hold($filename), $rules->includeExtension);

        $stem = $this->applyRemove($stem, $rules);
        $stem = $this->applyReplace($stem, $rules);
        $stem = $this->applyInsert($stem, $rules);
        $stem = $rules->prefix . $stem . $rules->suffix;
        $stem = $this->applyCleanup($stem, $rules);
        $stem = $this->applyCharacterCleanup($stem, $rules);
        $stem = $this->applyCase($stem, $rules);
        $stem = $this->applyPadNumbers($stem, $rules);
        $stem = $this->applyNumbering($stem, $rules, $index);

        $name = $this->applyExtensionTransform($stem . $extension, $rules);

        return InvalidUtf8::isIn($filename) ? InvalidUtf8::release($name) : $name;
    }

    /**
     * Computes new names for a whole batch in selection order, where each file's number index
     * is its position.
     *
     * @param list<string> $filenames
     * @return list<string>
     */
    public function computeBatch(array $filenames, RenameRules $rules): array
    {
        $names = [];
        foreach (array_values($filenames) as $index => $filename) {
            $names[] = $this->computeName($filename, $rules, $index);
        }
        return $names;
    }

    /**
     * The number index of each file in the batch, in the batch's own order.
     *
     * The files take their numbers in numberOrder, and with numberRestartPerFolder each folder
     * counts from 0 again. Name is a natural sort of the filename. Modified sorts oldest first.
     * Episode sorts by season and episode, with the files that have none last. Every order
     * breaks a tie by name and then by selection order.
     *
     * @param list<RenameNumberingFile> $files
     * @return list<int>
     */
    public function numberIndexes(array $files, RenameRules $rules): array
    {
        $order = array_keys($files);
        if ($rules->numberOrder !== 'selection') {
            usort($order, fn(int $a, int $b): int => $this->compareForNumbering($files[$a], $files[$b], $rules->numberOrder) ?: $a <=> $b);
        }
        $indexes = [];
        $next = [];
        foreach ($order as $key) {
            $folder = $rules->numberRestartPerFolder ? $files[$key]->directory : '';
            $indexes[$key] = $next[$folder] ?? 0;
            $next[$folder] = $indexes[$key] + 1;
        }
        ksort($indexes);
        return array_values($indexes);
    }

    /** Compares two files in a numbering order other than selection, before the selection tie break. */
    private function compareForNumbering(RenameNumberingFile $a, RenameNumberingFile $b, string $order): int
    {
        if ($order === 'modified' && $a->modified !== $b->modified) {
            return $a->modified <=> $b->modified;
        }
        if ($order === 'season_episode' && ($a->hasEpisode() || $b->hasEpisode())) {
            if (!$a->hasEpisode() || !$b->hasEpisode()) {
                return $a->hasEpisode() ? -1 : 1;
            }
            $episode = [$a->season, $a->episode] <=> [$b->season, $b->episode];
            if ($episode !== 0) {
                return $episode;
            }
        }
        return self::naturalCompare($a->filename, $b->filename);
    }

    /**
     * Compares two names so that `Ep 2` sorts before `Ep 10`.
     *
     * The names are compared lowercase in runs of digits and runs of other characters. Two
     * digit runs compare by value, and other runs by code point. Names equal by those rules
     * compare by their exact code points.
     */
    public static function naturalCompare(string $a, string $b): int
    {
        $left = self::naturalRuns(mb_strtolower($a));
        $right = self::naturalRuns(mb_strtolower($b));
        for ($i = 0, $count = min(count($left), count($right)); $i < $count; $i++) {
            $compared = ctype_digit($left[$i]) && ctype_digit($right[$i])
                ? self::compareDigits($left[$i], $right[$i])
                : strcmp($left[$i], $right[$i]) <=> 0;
            if ($compared !== 0) {
                return $compared;
            }
        }
        return (count($left) <=> count($right)) ?: strcmp($a, $b) <=> 0;
    }

    /** @return list<string> */
    private static function naturalRuns(string $name): array
    {
        return preg_match_all(self::NATURAL_RUN_PATTERN, $name, $matches) > 0 ? $matches[0] : [];
    }

    /** Compares two runs of digits by value, however long they are. */
    private static function compareDigits(string $a, string $b): int
    {
        $a = ltrim($a, '0');
        $b = ltrim($b, '0');
        return (strlen($a) <=> strlen($b)) ?: strcmp($a, $b) <=> 0;
    }

    /**
     * Validates the rules for problems the caller surfaces inline before applying, returning a
     * user-facing message or null when the rules are safe to run.
     *
     * The problems are an invalid regex pattern and a wildcard With that uses more captures
     * than its Find makes. The engine treats either as a replace that does nothing, so the
     * preview never fatals, and the apply path rejects rather than skipping the replace.
     */
    public function validate(RenameRules $rules): ?string
    {
        if ($rules->find === '') {
            return null;
        }
        if ($rules->matchMode === 'regex' && $this->buildRegex($rules) === null) {
            return 'Invalid regular expression: ' . $rules->find;
        }
        if ($rules->matchMode === 'wildcard') {
            $made = $this->wildcardCount($rules->find);
            $used = $this->wildcardCount($rules->replaceWith);
            if ($used > $made) {
                return sprintf(
                    NameMark::fromStars('With uses %s and *Find* has %s. Remove the extra ones from With.'),
                    CountFormatter::withNoun($used, 'wildcard', 'wildcards'),
                    CountFormatter::format($made),
                );
            }
        }
        return null;
    }

    /**
     * @return array{0: string, 1: string} [stem, extension] where extension includes the leading dot.
     */
    private function splitExtension(string $filename, bool $includeExtension): array
    {
        if ($includeExtension) {
            return [$filename, ''];
        }
        $dot = mb_strrpos($filename, '.');
        // A leading dot marks a dotfile, and no dot means there is no extension to
        // preserve.
        if ($dot === false || $dot === 0) {
            return [$filename, ''];
        }
        return [mb_substr($filename, 0, $dot), mb_substr($filename, $dot)];
    }

    private function applyRemove(string $stem, RenameRules $rules): string
    {
        if ($rules->removePosition < 1 || $rules->removeCount < 1) {
            return $stem;
        }
        $length = mb_strlen($stem);
        $end = $rules->removeFrom === 'end'
            ? $length - $rules->removePosition + 1
            : $rules->removePosition - 1 + $rules->removeCount;
        $start = max(0, min($end - $rules->removeCount, $length));
        $end = max(0, min($end, $length));
        return mb_substr($stem, 0, $start) . mb_substr($stem, $end);
    }

    private function applyReplace(string $stem, RenameRules $rules): string
    {
        if ($rules->find === '') {
            return $stem;
        }
        return match ($rules->matchMode) {
            'regex' => $this->replaceRegex($stem, $rules),
            'wildcard' => $this->replaceWildcard($stem, $rules),
            default => $this->replaceLiteral($stem, $rules),
        };
    }

    /**
     * Replaces the literal matches occurrence names, found left to right without overlap.
     * Without caseSensitive the match folds Unicode case, so `É` finds `é`.
     */
    private function replaceLiteral(string $stem, RenameRules $rules): string
    {
        $matches = $rules->caseSensitive ? $this->byteMatches($stem, $rules->find) : $this->caselessMatches($stem, $rules->find);
        if ($matches === []) {
            return $stem;
        }
        $chosen = match ($rules->occurrence) {
            'first' => [$matches[0]],
            'last' => [$matches[count($matches) - 1]],
            default => $matches,
        };
        $result = '';
        $end = 0;
        foreach ($chosen as [$offset, $length]) {
            $result .= substr($stem, $end, $offset - $end) . $rules->replaceWith;
            $end = $offset + $length;
        }
        return $result . substr($stem, $end);
    }

    /**
     * The byte offset and length of each exact match of $find, left to right without overlap.
     *
     * @return list<array{0: int, 1: int}>
     */
    private function byteMatches(string $stem, string $find): array
    {
        $matches = [];
        $offset = 0;
        while (($found = strpos($stem, $find, $offset)) !== false) {
            $matches[] = [$found, strlen($find)];
            $offset = $found + strlen($find);
        }
        return $matches;
    }

    /**
     * The byte offset and length of each caseless match of $find, left to right without overlap.
     * A name that is not valid UTF-8 folds ASCII alone.
     *
     * @return list<array{0: int, 1: int}>
     */
    private function caselessMatches(string $stem, string $find): array
    {
        if (@preg_match_all('/' . preg_quote($find, '/') . '/iu', $stem, $found, PREG_OFFSET_CAPTURE) === false) {
            $matches = [];
            $offset = 0;
            while (($at = stripos($stem, $find, $offset)) !== false) {
                $matches[] = [$at, strlen($find)];
                $offset = $at + strlen($find);
            }
            return $matches;
        }
        return array_map(static fn(array $match): array => [$match[1], strlen($match[0])], $found[0]);
    }

    /**
     * Replaces the regex matches occurrence names, expanding `$1` references as preg_replace does.
     *
     * The last match is replaced by comparing preg_replace limited to every match with it
     * limited to all but the last. The two agree up to the end of the second last match.
     */
    private function replaceRegex(string $stem, RenameRules $rules): string
    {
        $pattern = $this->buildRegex($rules);
        if ($pattern === null) {
            // An invalid pattern does nothing here, because the apply path rejects it
            // through validate().
            return $stem;
        }
        if ($rules->occurrence !== 'last') {
            $result = @preg_replace($pattern, $rules->replaceWith, $stem, $rules->occurrence === 'first' ? 1 : -1);
            return is_string($result) ? $result : $stem;
        }
        $count = @preg_match_all($pattern, $stem, $matches, PREG_OFFSET_CAPTURE);
        if ($count === false || $count === 0) {
            return $stem;
        }
        $all = @preg_replace($pattern, $rules->replaceWith, $stem, $count);
        if (!is_string($all) || $count === 1) {
            return is_string($all) ? $all : $stem;
        }
        $allButLast = @preg_replace($pattern, $rules->replaceWith, $stem, $count - 1);
        if (!is_string($allButLast)) {
            return $stem;
        }
        [$previous, $previousOffset] = $matches[0][$count - 2];
        $kept = $previousOffset + strlen($previous);
        $replacedPrefix = strlen($allButLast) - (strlen($stem) - $kept);
        return substr($stem, 0, $kept) . substr($all, $replacedPrefix);
    }

    /**
     * Replaces the whole stem when it matches the wildcard pattern, and keeps it otherwise.
     *
     * Each `*` or `?` in With puts back the next capture of Find. A With that uses more
     * captures than Find makes does nothing here, because the apply path rejects it through
     * validate().
     */
    private function replaceWildcard(string $stem, RenameRules $rules): string
    {
        if ($this->wildcardCount($rules->replaceWith) > $this->wildcardCount($rules->find)) {
            return $stem;
        }
        $pattern = '/^';
        foreach ($this->wildcardTokens($rules->find) as [$token, $isWildcard]) {
            $pattern .= !$isWildcard ? preg_quote($token, '/') : ($token === '*' ? '(.*?)' : '(.)');
        }
        $pattern .= '\z/su' . ($rules->caseSensitive ? '' : 'i');
        if (@preg_match($pattern, $stem, $captures) !== 1) {
            return $stem;
        }
        $result = '';
        $next = 1;
        foreach ($this->wildcardTokens($rules->replaceWith) as [$token, $isWildcard]) {
            $result .= $isWildcard ? ($captures[$next++] ?? '') : $token;
        }
        return $result;
    }

    /** The number of unescaped `*` and `?` in a wildcard pattern. */
    private function wildcardCount(string $pattern): int
    {
        return count(array_filter($this->wildcardTokens($pattern), static fn(array $part): bool => $part[1]));
    }

    /**
     * Splits a wildcard pattern into characters, each flagged when it is a `*` or `?` wildcard.
     * A backslash before `*` or `?` makes that character literal and is dropped.
     *
     * @return list<array{0: string, 1: bool}>
     */
    private function wildcardTokens(string $pattern): array
    {
        $characters = mb_str_split($pattern);
        $tokens = [];
        for ($i = 0, $count = count($characters); $i < $count; $i++) {
            $character = $characters[$i];
            $next = $characters[$i + 1] ?? '';
            if ($character === '\\' && ($next === '*' || $next === '?')) {
                $tokens[] = [$next, false];
                $i++;
                continue;
            }
            $tokens[] = [$character, $character === '*' || $character === '?'];
        }
        return $tokens;
    }

    /**
     * Builds the PCRE pattern for a regex-mode replace, or null when the pattern is invalid.
     * The `u` flag is always set, and `i` is set unless caseSensitive is. A `/` the pattern
     * leaves unescaped is escaped, so it cannot end the pattern early.
     */
    private function buildRegex(RenameRules $rules): ?string
    {
        $flags = 'u' . ($rules->caseSensitive ? '' : 'i');
        $body = preg_replace_callback(
            '~\\\\.|/~s',
            static fn(array $match): string => $match[0] === '/' ? '\\/' : $match[0],
            $rules->find,
        );
        if (!is_string($body)) {
            return null;
        }
        $pattern = '/' . $body . '/' . $flags;
        if (@preg_match($pattern, '') === false) {
            return null;
        }
        return $pattern;
    }

    private function applyInsert(string $stem, RenameRules $rules): string
    {
        if ($rules->insertText === '') {
            return $stem;
        }
        $pos = $this->insertOffset($rules->insertPos, $rules->insertFrom, $stem);
        return mb_substr($stem, 0, $pos) . $rules->insertText . mb_substr($stem, $pos);
    }

    /**
     * The cleanup pass, which replaces problematic path characters, removes empty brackets,
     * collapses whitespace and trims. Each step is gated by its own rule flag.
     */
    private function applyCleanup(string $stem, RenameRules $rules): string
    {
        if ($rules->cleanupProblematicChars) {
            $result = preg_replace_callback(
                self::PROBLEMATIC_PATH_CHARS_PATTERN,
                static fn(array $matches): string => $rules->cleanupProblematicReplacement,
                $stem,
            );
            $stem = is_string($result) ? $result : $stem;
        }
        if ($rules->cleanupEmptyBrackets) {
            $result = preg_replace('/(?:\(\s*\)|\[\s*\]|\{\s*\})/u', '', $stem);
            $stem = is_string($result) ? $result : $stem;
        }
        if ($rules->cleanupCollapseSpaces) {
            $result = preg_replace('/\s+/u', ' ', $stem);
            $stem = is_string($result) ? $result : $stem;
        }
        if ($rules->cleanupTrim) {
            $stem = trim($stem);
        }
        return $stem;
    }

    /**
     * Applies a standards-based Unicode cleanup that transliterates no script and changes no
     * case. Canonical decomposition exposes the Latin accent marks for removal, and the symbol
     * category covers the math, currency, music, technical and emoji symbols.
     */
    private function applyCharacterCleanup(string $stem, RenameRules $rules): string
    {
        if ($rules->normalizeDiacritics) {
            $decomposed = \Normalizer::normalize($stem, \Normalizer::FORM_D);
            if (is_string($decomposed)) {
                $withoutMarks = preg_replace('/(\p{Latin})\p{M}+/u', '$1', $decomposed);
                $recomposed = is_string($withoutMarks)
                    ? \Normalizer::normalize($withoutMarks, \Normalizer::FORM_C)
                    : false;
                $stem = is_string($recomposed) ? $recomposed : $stem;
            }
        }
        if ($rules->replaceSymbols) {
            $result = preg_replace_callback(
                '/\p{S}[\p{S}\p{M}\x{200D}]*/u',
                static fn(array $matches): string => $rules->symbolReplacement,
                $stem,
            );
            $stem = is_string($result) ? $result : $stem;
        }
        return $stem;
    }

    private function applyCase(string $stem, RenameRules $rules): string
    {
        return match ($rules->caseTransform) {
            'lower' => mb_strtolower($stem),
            'upper' => mb_strtoupper($stem),
            'title' => $this->recase($stem, false),
            'sentence' => $this->recase($stem, true),
            default => $stem, // 'keep'
        };
    }

    /**
     * The words title case reads as data, which the bulk rename dialog passes to the JavaScript
     * preview so the list exists once.
     *
     * @return array{spellings: array<string, string>, audioCodecs: list<string>, smallWords: list<string>}
     */
    public static function caseVocabulary(): array
    {
        $media = MediaTokenSpellings::vocabulary();
        return [
            'spellings' => array_diff_key($media['spellings'], array_flip(self::ORDINARY_WORDS)),
            'audioCodecs' => $media['audioCodecs'],
            'smallWords' => self::SMALL_WORDS,
        ];
    }

    /**
     * The text in title case, which a case edit in the direct editor applies to its range.
     *
     * The text is read as a whole name, so its first word takes a capital even when it is a
     * small word.
     */
    public function titleCase(string $text): string
    {
        return $this->recase($text, false);
    }

    /**
     * Recases each word of the stem and keeps every character between words.
     *
     * A word takes the first rule that matches it: a known spelling, an episode token, a word
     * in capitals in a name that also holds lowercase letters, a small word in title case, and
     * last a capital first letter. Sentence case lowercases every word after the first instead
     * of the last two rules. The first word is the first that holds a letter, and a word a fixed
     * spelling owns does not count toward lowercase.
     */
    private function recase(string $stem, bool $sentence): string
    {
        if (preg_match_all(self::CASE_WORD_PATTERN, $stem, $matches, PREG_OFFSET_CAPTURE) === false) {
            return $stem;
        }
        $words = $matches[0];
        $fixed = [];
        $holdsLowercase = false;
        $first = null;
        foreach ($words as $index => [$word]) {
            $fixed[$index] = $this->fixedSpelling($word);
            if ($fixed[$index] === null && preg_match('/\p{Ll}/u', $word) === 1) {
                $holdsLowercase = true;
            }
            if ($first === null && preg_match('/\p{L}/u', $word) === 1) {
                $first = $index;
            }
        }

        $result = '';
        $end = 0;
        foreach ($words as $index => [$word, $offset]) {
            $gap = substr($stem, $end, $offset - $end);
            $result .= $gap . ($fixed[$index] ?? $this->caseWord($word, $index === $first, $gap, $holdsLowercase, $sentence));
            $end = $offset + strlen($word);
        }
        return $result . substr($stem, $end);
    }

    /** The spelling a word keeps in both title and sentence case, or null when no such rule matches. */
    private function fixedSpelling(string $word): ?string
    {
        $lower = mb_strtolower($word);
        $spelling = in_array($lower, self::ORDINARY_WORDS, true) ? null : MediaTokenSpellings::spell($lower);
        if ($spelling !== null) {
            return $spelling;
        }
        if (preg_match('/^s\d+(?:e\d+)+$/', $lower) === 1) {
            return strtoupper($lower);
        }
        if (preg_match('/^\d+x\d+$/', $lower) === 1) {
            return $lower;
        }
        return null;
    }

    /** Cases one word that no fixed spelling owns. */
    private function caseWord(string $word, bool $first, string $gap, bool $holdsLowercase, bool $sentence): string
    {
        if ($holdsLowercase && preg_match_all('/\p{Lu}/u', $word) >= 2 && preg_match('/\p{Ll}/u', $word) === 0) {
            return $word;
        }
        $lower = mb_strtolower($word);
        if ($sentence) {
            return $first ? $this->capitalize($lower) : $lower;
        }
        $startsPhrase = $first || preg_match(self::PHRASE_START_PATTERN, $gap) === 1;
        if (!$startsPhrase && in_array($lower, self::SMALL_WORDS, true)) {
            return $lower;
        }
        return $this->capitalize($lower);
    }

    private function capitalize(string $lower): string
    {
        return mb_strtoupper(mb_substr($lower, 0, 1)) . mb_substr($lower, 1);
    }

    /** Pads each standalone number shorter than the width with leading zeros, so `5.1` and `H.264` stay as they are. */
    private function applyPadNumbers(string $stem, RenameRules $rules): string
    {
        if (!$rules->padNumbers) {
            return $stem;
        }
        $result = preg_replace_callback(
            self::STANDALONE_NUMBER_PATTERN,
            static fn(array $matches): string => str_pad($matches[0], $rules->padNumbersWidth, '0', STR_PAD_LEFT),
            $stem,
        );
        return is_string($result) ? $result : $stem;
    }

    private function applyNumbering(string $stem, RenameRules $rules, int $index): string
    {
        if (!$rules->numberEnabled) {
            return $stem;
        }
        $value = $rules->numberStart + $index * $rules->numberIncrement;
        $number = $this->padNumber($value, $rules->numberPadding);

        $pos = $this->insertOffset($rules->numberPos, $rules->numberPosFrom, $stem);

        return match ($rules->numberPlacement) {
            'prefix' => $number . $rules->numberSeparator . $stem,
            'pos' => mb_substr($stem, 0, $pos)
                . $rules->numberSeparator . $number . $rules->numberSeparator
                . mb_substr($stem, $pos),
            default => $stem . $rules->numberSeparator . $number, // 'suffix'
        };
    }

    /**
     * Transforms the final trailing extension of the completed name.
     *
     * It operates on the name's own last `.<ext>` whatever includeExtension says, so it also
     * lowercases or replaces the extension when the stem operations ran across it. A name with
     * no extension, or a leading-dot dotfile, is left alone.
     */
    private function applyExtensionTransform(string $name, RenameRules $rules): string
    {
        if ($rules->extTransform === 'keep') {
            return $name;
        }
        $dot = mb_strrpos($name, '.');
        if ($dot === false || $dot === 0) {
            return $name;
        }
        $stem = mb_substr($name, 0, $dot);
        $ext = mb_substr($name, $dot); // includes the leading dot

        return match ($rules->extTransform) {
            'lower' => $stem . mb_strtolower($ext),
            'replace' => $stem . $rules->extReplace,
            default => $name,
        };
    }

    /** Zero-pads the absolute value to the given width, keeping a leading minus sign. */
    private function padNumber(int $value, int $width): string
    {
        $sign = $value < 0 ? '-' : '';
        $digits = (string) abs($value);
        return $sign . str_pad($digits, $width, '0', STR_PAD_LEFT);
    }

    /** The character offset a 0-indexed position counted from $from names in the stem, clamped to the stem. */
    private function insertOffset(int $pos, string $from, string $stem): int
    {
        $length = mb_strlen($stem);
        $offset = $from === 'end' ? $length - $pos : $pos;
        return max(0, min($offset, $length));
    }
}

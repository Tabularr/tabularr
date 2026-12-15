<?php

declare(strict_types=1);

namespace App\Core\Utils;

use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\ScriptTaskApi;

/**
 * Decides whether a track's language tag is one of a selection of language codes.
 *
 * A base code covers its regions, so `en` matches `en`, `eng`, `English`, `en-US` and
 * `en-GB`, while `en-US` matches only `en-US`. A base code {@see LanguageUtils} does not
 * know, such as `tlh`, compares case-insensitively and still covers `tlh-Latn`. A blank tag
 * reads as `und`, so `und` selects untagged tracks.
 *
 * A language also covers its written forms, so `no` matches `nb` and `nn` as well, while `nb`
 * matches Bokmål alone, and a regional tag covers the other tags {@see LanguageUtils::wholeTag()}
 * reads as it, so `pt-BR` matches `pob`.
 *
 * {@see matches()} answers for one track and {@see sqlCondition()} builds the same test for
 * a search query, and the two agree row for row. A query-mode task's prefilter that
 * disagreed with its per-file check would drop files the check would process.
 */
#[ScriptTaskApi('The only correct way to match a track language against an option.')]
final readonly class LanguageMatcher
{
    /** The tag a blank language reads as. */
    public const string UNDETERMINED = 'und';

    /** A selected code holding a region or script subtag, which matches that tag and no wider one. */
    private const string KIND_EXACT = 'exact';

    /** A selected base code the map knows, which matches every tag of that language. */
    private const string KIND_ISO2 = 'iso2';

    /** A selected base code the map does not know, which matches itself and its regions. */
    private const string KIND_BASE = 'base';

    /** The shape of a BCP-47 tag with at least one subtag after the language. */
    private const string REGIONAL_PATTERN = '/^[a-z]{2,3}(-[a-z0-9]{1,8})+$/';

    public function __construct(
        private LanguageUtils $languageUtils,
    ) {}

    /**
     * Whether a track tagged `$tag` is one of the selected languages. An empty selection
     * matches nothing, so a caller that means every language does not call this.
     *
     * @param list<string> $selection
     */
    public function matches(?string $tag, array $selection): bool
    {
        $text = self::canonical($tag ?? '');
        if ($text === '') {
            $text = self::UNDETERMINED;
        }

        foreach ($this->entries($selection) as [$kind, $value]) {
            $matched = match ($kind) {
                self::KIND_EXACT => $text === $value,
                self::KIND_ISO2  => $this->languageUtils->normalizeToIso2($text) === $value,
                default          => $text === $value || str_starts_with($text, $value . '-'),
            };
            if ($matched) {
                return true;
            }
        }

        return false;
    }

    /**
     * The SQL form of {@see matches()} over a raw tag column and its normalized twin.
     *
     * `$normalizedColumn` holds `LanguageUtils::normalizeToIso2()` of the raw tag, as the
     * MediaInfo parsers write `language_normalized`. Both column names are identifiers and
     * are interpolated, and every selected value is bound. An empty selection is `1 = 0`.
     *
     * @param list<string> $selection
     */
    public function sqlCondition(
        string $rawColumn,
        string $normalizedColumn,
        array $selection,
        SqlPlaceholderAllocator $allocator,
    ): SqlFragment {
        $canonical = "REPLACE(LOWER(TRIM({$rawColumn})), '_', '-')";
        $parts = [];
        foreach ($this->entries($selection) as [$kind, $value]) {
            if ($kind === self::KIND_ISO2) {
                $parts[] = self::bound($normalizedColumn . ' = %s', [$value], $allocator);
                continue;
            }
            if ($kind === self::KIND_EXACT) {
                $parts[] = self::bound($canonical . ' = %s', [$value], $allocator);
                continue;
            }
            $sql = '(' . $canonical . ' = %s OR INSTR(' . $canonical . ', %s) = 1';
            if ($value === self::UNDETERMINED) {
                $sql .= " OR {$rawColumn} IS NULL OR TRIM({$rawColumn}) = ''";
            }
            $parts[] = self::bound($sql . ')', [$value, $value . '-'], $allocator);
        }

        if ($parts === []) {
            return SqlFragment::raw('1 = 0');
        }

        return SqlFragment::merge('', SqlFragment::raw('('), SqlFragment::merge(' OR ', ...$parts), SqlFragment::raw(')'));
    }

    /**
     * Each selected code with the kind of test it takes, in selection order, followed by one test
     * for each other way its language is written. Blanks are dropped, and a code naming a
     * language already listed, as `eng` after `en`, is too. {@see matches()} and
     * {@see sqlCondition()} both read this list, so a written form counts in both or in neither.
     *
     * @param list<string> $selection
     * @return list<array{0: string, 1: string}>
     */
    private function entries(array $selection): array
    {
        $entries = [];
        foreach ($selection as $code) {
            $text = self::canonical($code);
            if ($text === '') {
                continue;
            }
            $iso2 = $this->languageUtils->normalizeToIso2($text);
            [$kind, $values] = match (true) {
                preg_match(self::REGIONAL_PATTERN, $text) === 1 => [self::KIND_EXACT, [$text, ...$this->languageUtils->otherTagsFor($text)]],
                $iso2 === null                                  => [self::KIND_BASE, [$text]],
                default                                         => [self::KIND_ISO2, [$iso2, ...array_map(strtoupper(...), $this->languageUtils->writtenFormsOf($iso2))]],
            };
            $tests = array_map(static fn(string $value): array => [$kind, $value], $values);
            if ($kind === self::KIND_ISO2) {
                foreach ($this->languageUtils->tagsStoredUnreadFor($values[0]) as $tag) {
                    $tests[] = [self::KIND_EXACT, $tag];
                }
            }
            foreach ($tests as $test) {
                if (!in_array($test, $entries, true)) {
                    $entries[] = $test;
                }
            }
        }

        return $entries;
    }

    /** A tag lowercased and trimmed of spaces, with `_` read as `-`, as the SQL form reads it. */
    private static function canonical(string $tag): string
    {
        return str_replace('_', '-', strtolower(trim($tag, ' ')));
    }

    /**
     * One condition with its `%s` holes filled by fresh placeholders bound to `$values`.
     *
     * @param list<string> $values
     */
    private static function bound(string $sql, array $values, SqlPlaceholderAllocator $allocator): SqlFragment
    {
        $names = [];
        $bindings = [];
        foreach ($values as $value) {
            $name = $allocator->next();
            $names[] = $name;
            $bindings[$name] = [$value, SQLITE3_TEXT];
        }

        return new SqlFragment(vsprintf($sql, $names), $bindings);
    }
}
